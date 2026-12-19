<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';
require_once __DIR__ . '/../lib/ingest.php';

const GUARD_INTERVAL = 60;    // detik; job penutup sesi tanpa check-out / pelanggaran
const RECALC_INTERVAL = 5;    // detik; cek unit yang perlu dihitung ulang (satu unit per giliran)

const MAX_DATA_LEN = 65535;   // batas panjang data 1 paket
const IDLE_TIMEOUT = 3900;    // detik; koneksi diam lebih lama dari ini ditutup

$listenIp = '0.0.0.0';
$listenPort = 5027;

// Antrean koneksi diperbesar (bawaan PHP 32) supaya banyak unit bisa menyambung bersamaan
$server = stream_socket_server("tcp://{$listenIp}:{$listenPort}", $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['socket' => ['backlog' => 511]]));
if (!$server) {
    die("Gagal membuka socket TCP: $errstr ($errno). Pastikan Traccar tidak memakai port {$listenPort}.\n");
}
stream_set_blocking($server, false);
logLine("Teltonika TCP Listener aktif di {$listenIp}:{$listenPort}");

$clients = [];
$states = [];
$lastGuard = 0;
$nextRecalc = 0;
logLine('Zona waktu: ' . tzLabel());

while (true) {
    $read = array_values($clients);
    $read[] = $server;
    $write = null;
    $except = null;

    if (@stream_select($read, $write, $except, 1) > 0) {
        foreach ($read as $conn) {
            if ($conn === $server) {
                $new = @stream_socket_accept($server, 0);
                if ($new) {
                    stream_set_blocking($new, false);
                    $id = (int)$new;
                    $clients[$id] = $new;
                    $states[$id] = ['imei' => null, 'device_id' => null, 'buffer' => '', 'seen' => time()];
                    logLine("Koneksi baru #$id");
                }
                continue;
            }

            $id = (int)$conn;
            $data = @fread($conn, 8192);
            if ($data === false || ($data === '' && feof($conn))) {
                closeClient($id, $clients, $states, 'terputus');
                continue;
            }

            $states[$id]['buffer'] .= $data;
            $states[$id]['seen'] = time();

            // Error pada satu unit tidak boleh menghentikan listener
            try {
                ensureDb($pdo);
                if (!processClientBuffer($conn, $states[$id], $pdo)) {
                    closeClient($id, $clients, $states, 'ditutup');
                }
            } catch (Throwable $e) {
                logLine("ERROR koneksi #$id: " . $e->getMessage());
                // Tanpa ACK, device akan mengirim ulang datanya
                closeClient($id, $clients, $states, 'ditutup karena error');
            }
        }
    }

    foreach ($states as $id => $s) {
        if (time() - $s['seen'] > IDLE_TIMEOUT) {
            closeClient($id, $clients, $states, 'timeout');
        }
    }

    // Hitung ulang data terlambat satu unit per giliran, supaya unit lain tetap dilayani di antaranya
    if (time() >= $nextRecalc) {
        $nextRecalc = time() + RECALC_INTERVAL;
        try {
            ensureDb($pdo);
            if (processRecalcs($pdo, 1) > 0) {
                logLine('Hitung ulang 1 unit selesai');
                $nextRecalc = 0;   // langsung lanjut ke unit berikutnya setelah melayani koneksi
            }
        } catch (Throwable $e) {
            logLine('ERROR hitung ulang: ' . $e->getMessage());
        }
    }

    if (time() - $lastGuard >= GUARD_INTERVAL) {
        $lastGuard = time();
        try {
            ensureDb($pdo);
            $n = runSessionGuard($pdo, 0);
            if ($n > 0) logLine("Session guard: $n sesi ditutup otomatis (timesheet terblokir diterbitkan)");
        } catch (Throwable $e) {
            logLine('ERROR session guard: ' . $e->getMessage());
        }
    }
}

function logLine(string $msg): void
{
    echo '[' . date('Y-m-d H:i:s') . "] $msg\n";
}

function closeClient(int $id, array &$clients, array &$states, string $reason): void
{
    if (isset($clients[$id])) @fclose($clients[$id]);
    unset($clients[$id], $states[$id]);
    logLine("Koneksi #$id $reason");
}

/** MySQL memutus koneksi yang lama menganggur, jadi sambungkan ulang bila perlu. Sekaligus mengikuti zona waktu terbaru. */
function ensureDb(PDO &$pdo): void
{
    try {
        $before = tzLabel();
        @applyTimezone($pdo);
        if (tzLabel() !== $before) logLine("Zona waktu diganti: $before -> " . tzLabel());
    } catch (PDOException $e) {
        $pdo = db_connect();
        logLine('Koneksi database disambungkan ulang');
    }
}

/** Return false bila koneksi harus ditutup */
function processClientBuffer($conn, array &$state, PDO $pdo): bool
{
    // Handshake IMEI
    if ($state['imei'] === null) {
        if (strlen($state['buffer']) < 2) return true;
        $imeiLen = unpack('n', $state['buffer'])[1];
        if ($imeiLen < 10 || $imeiLen > 20) return false;
        if (strlen($state['buffer']) < 2 + $imeiLen) return true;

        $imei = substr($state['buffer'], 2, $imeiLen);
        $state['buffer'] = substr($state['buffer'], 2 + $imeiLen);
        if (!ctype_digit($imei)) return false;

        $stmt = $pdo->prepare("SELECT id, name FROM devices WHERE imei = ? LIMIT 1");
        $stmt->execute([$imei]);
        $device = $stmt->fetch();

        if (!$device) {
            fwrite($conn, "\x00");
            logLine("IMEI ditolak (belum terdaftar): $imei");
            return false;
        }

        $state['imei'] = $imei;
        $state['device_id'] = (int)$device['id'];
        $peer = stream_socket_get_name($conn, true) ?: '';
        $pdo->prepare("UPDATE devices SET last_seen_at = NOW(), last_ip = ? WHERE id = ?")
            ->execute([substr($peer, 0, 45), $state['device_id']]);
        fwrite($conn, "\x01");
        logLine("IMEI diterima: $imei ({$device['name']}) dari $peer");
    }

    // Paket AVL (Codec 8 / Codec 8 Extended)
    while (strlen($state['buffer']) >= 12) {
        if (substr($state['buffer'], 0, 4) !== "\x00\x00\x00\x00") {
            $state['buffer'] = substr($state['buffer'], 1);
            continue;
        }

        $dataLen = unpack('N', substr($state['buffer'], 4, 4))[1];
        if ($dataLen < 3 || $dataLen > MAX_DATA_LEN) return false;
        if (strlen($state['buffer']) < 12 + $dataLen) break;

        $payload = substr($state['buffer'], 8, $dataLen);
        $crc = unpack('N', substr($state['buffer'], 8 + $dataLen, 4))[1];
        $state['buffer'] = substr($state['buffer'], 12 + $dataLen);

        if (crc16ibm($payload) !== $crc) {
            fwrite($conn, pack('N', 0)); // device akan kirim ulang
            logLine("IMEI {$state['imei']}: CRC salah, paket ditolak");
            continue;
        }

        // Device bisa saja sudah dihapus / diganti dari dashboard
        $stmt = $pdo->prepare("SELECT id FROM devices WHERE id = ? AND imei = ?");
        $stmt->execute([$state['device_id'], $state['imei']]);
        if (!$stmt->fetch()) return false;

        $records = parseTeltonikaPacket($payload);
        saveRecords($records, $state['device_id'], $state['imei'], $pdo);

        $pdo->prepare("UPDATE devices SET last_seen_at = NOW() WHERE id = ?")
            ->execute([$state['device_id']]);

        fwrite($conn, pack('N', count($records)));
        logLine("IMEI {$state['imei']}: " . count($records) . " record diterima");
    }

    return true;
}

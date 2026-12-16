<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';

const GUARD_INTERVAL = 60;    // detik; job penutup sesi tanpa check-out / pelanggaran

const MAX_DATA_LEN = 65535;   // batas panjang data 1 paket
const IDLE_TIMEOUT = 3900;    // detik; koneksi diam lebih lama dari ini ditutup

$listenIp = '0.0.0.0';
$listenPort = 5027;

$server = stream_socket_server("tcp://{$listenIp}:{$listenPort}", $errno, $errstr);
if (!$server) {
    die("Gagal membuka socket TCP: $errstr ($errno). Pastikan Traccar tidak memakai port {$listenPort}.\n");
}
stream_set_blocking($server, false);
logLine("Teltonika TCP Listener aktif di {$listenIp}:{$listenPort}");

$clients = [];
$states = [];
$lastGuard = 0;
$workSource = opsSettings($pdo)['work_source'];   // diperbarui tiap GUARD_INTERVAL
logLine("Sumber deteksi kerja: $workSource");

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

    if (time() - $lastGuard >= GUARD_INTERVAL) {
        $lastGuard = time();
        try {
            ensureDb($pdo);
            $ws = opsSettings($pdo)['work_source'];
            if ($ws !== $workSource) {
                logLine("Sumber deteksi kerja diganti: $workSource -> $ws");
                $workSource = $ws;
            }
            $n = runSessionGuard($pdo);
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

/** MySQL memutus koneksi yang lama menganggur, jadi sambungkan ulang bila perlu */
function ensureDb(PDO &$pdo): void
{
    try {
        @$pdo->query('SELECT 1')->fetchAll();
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

function crc16ibm(string $data): int
{
    $crc = 0;
    $len = strlen($data);
    for ($i = 0; $i < $len; $i++) {
        $crc ^= ord($data[$i]);
        for ($b = 0; $b < 8; $b++) {
            $crc = ($crc & 1) ? (($crc >> 1) ^ 0xA001) : ($crc >> 1);
        }
    }
    return $crc;
}

function readBytes(string $buf, int &$offset, int $len): string
{
    if ($offset + $len > strlen($buf)) {
        throw new RuntimeException('Paket AVL terpotong');
    }
    $slice = substr($buf, $offset, $len);
    $offset += $len;
    return $slice;
}

function readUnsigned(string $buf, int &$offset, int $len): int
{
    $slice = readBytes($buf, $offset, $len);
    return match ($len) {
        1 => ord($slice),
        2 => unpack('n', $slice)[1],
        4 => unpack('N', $slice)[1],
        8 => unpack('J', $slice)[1],
    };
}

function readSigned32(string $buf, int &$offset): int
{
    $v = readUnsigned($buf, $offset, 4);
    return $v >= 0x80000000 ? $v - 0x100000000 : $v;
}

function parseTeltonikaPacket(string $payload): array
{
    $offset = 0;
    $codecId = readUnsigned($payload, $offset, 1);
    if ($codecId !== 0x08 && $codecId !== 0x8E) {
        throw new RuntimeException(sprintf('Codec 0x%02X tidak didukung', $codecId));
    }
    $isExt = ($codecId === 0x8E);
    $size = $isExt ? 2 : 1;
    $numRecords = readUnsigned($payload, $offset, 1);
    $records = [];

    for ($i = 0; $i < $numRecords; $i++) {
        $start = $offset;
        $timestampMs = readUnsigned($payload, $offset, 8);
        readUnsigned($payload, $offset, 1); // priority
        $longitude = readSigned32($payload, $offset) / 10000000.0;
        $latitude  = readSigned32($payload, $offset) / 10000000.0;
        $altitude  = readUnsigned($payload, $offset, 2);
        if ($altitude >= 0x8000) $altitude -= 0x10000;
        $angle      = readUnsigned($payload, $offset, 2);
        $satellites = readUnsigned($payload, $offset, 1);
        $speed      = readUnsigned($payload, $offset, 2);

        readUnsigned($payload, $offset, $size); // event IO id
        readUnsigned($payload, $offset, $size); // total IO

        $io = [];
        foreach ([1, 2, 4, 8] as $valLen) {
            $count = readUnsigned($payload, $offset, $size);
            for ($g = 0; $g < $count; $g++) {
                $ioId = readUnsigned($payload, $offset, $size);
                $io[$ioId] = readUnsigned($payload, $offset, $valLen);
            }
        }
        if ($isExt) {
            $count = readUnsigned($payload, $offset, 2);
            for ($g = 0; $g < $count; $g++) {
                $ioId = readUnsigned($payload, $offset, 2);
                $len = readUnsigned($payload, $offset, 2);
                $io[$ioId] = bin2hex(readBytes($payload, $offset, $len));
            }
        }

        global $workSource;
        $cls = classifyStatus($io, $speed, $workSource ?? 'MOVEMENT');
        $ignition = $cls['ignition'];
        $movement = $cls['movement'];
        $status = $cls['status'];

        // 449 = Ignition On Counter (detik) → sumber HM unit (lihat hmStep di lib/ops.php)
        $ignitionCounterSec = isset($io[449]) ? (int)$io[449] : null;

        $records[] = [
            'gps_time' => date('Y-m-d H:i:s', intdiv($timestampMs, 1000)),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'altitude' => $altitude,
            'angle' => $angle,
            'satellites' => $satellites,
            'speed' => $speed,
            'ignition' => $ignition,
            'movement' => $movement,
            'ignition_counter_sec' => $ignitionCounterSec,
            'status' => $status,
            'raw_io' => json_encode($io),
            'hash' => sha1(substr($payload, $start, $offset - $start)),
        ];
    }

    if (readUnsigned($payload, $offset, 1) !== $numRecords) {
        throw new RuntimeException('Jumlah record tidak cocok');
    }
    return $records;
}

function saveRecords(array $records, int $deviceId, string $imei, PDO $pdo): void
{
    $insert = $pdo->prepare("
        INSERT INTO telemetry_logs
        (device_id, imei, gps_time, latitude, longitude, altitude, angle, satellites, speed, ignition, movement, engine_hours_sec, ignition_counter_sec, hm_total_sec, status_label, raw_io, record_hash)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE id = id
    ");
    usort($records, fn($a, $b) => strcmp($a['gps_time'], $b['gps_time']));

    $pdo->beginTransaction();
    try {
        // State HM unit dikunci agar 2 koneksi dari IMEI sama tidak menghitung ganda
        $st = $pdo->prepare("SELECT hm_total_sec, hm_last_counter_sec, hm_last_gps_time, hm_last_ignition FROM devices WHERE id = ? FOR UPDATE");
        $st->execute([$deviceId]);
        $dev = $st->fetch();
        $hmTotal = (int)$dev['hm_total_sec'];
        $lastCounter = $dev['hm_last_counter_sec'] !== null ? (int)$dev['hm_last_counter_sec'] : null;
        $lastTs = $dev['hm_last_gps_time'] !== null ? strtotime($dev['hm_last_gps_time']) : null;
        $lastIgn = $dev['hm_last_ignition'] !== null ? (int)$dev['hm_last_ignition'] : null;

        $activeSess = $pdo->prepare("SELECT id FROM operator_sessions WHERE device_id = ? AND status = 'ACTIVE' AND check_out_at IS NULL LIMIT 1");
        $activeSess->execute([$deviceId]);
        $hasActive = (bool)$activeSess->fetch();
        $prevRowStmt = $pdo->prepare("
            SELECT gps_time, status_label, engine_hours_sec FROM telemetry_logs
            WHERE device_id = ? AND gps_time < ? ORDER BY gps_time DESC, id DESC LIMIT 1
        ");

        foreach ($records as $r) {
            $ts = strtotime($r['gps_time']);
            $inOrder = ($lastTs === null || $ts >= $lastTs);
            $step = $inOrder ? hmStep($lastCounter, $lastTs, $r['ignition_counter_sec'], $ts) : ['delta' => 0, 'event' => null];
            $newTotal = $inOrder ? $hmTotal + $step['delta'] : null;

            // Engine hours = akumulasi WORK + IDLE hari itu sampai record ini
            $prevRowStmt->execute([$deviceId, $r['gps_time']]);
            $engineDay = engineDayStep($prevRowStmt->fetch() ?: null, $ts);

            $insert->execute([
                $deviceId, $imei, $r['gps_time'], $r['latitude'], $r['longitude'], $r['altitude'],
                $r['angle'], $r['satellites'], $r['speed'], $r['ignition'], $r['movement'],
                $engineDay, $r['ignition_counter_sec'], $newTotal, $r['status'], $r['raw_io'], $r['hash'],
            ]);
            // Paket kiriman ulang (duplikat) & record terlambat tidak menambah HM
            if ($insert->rowCount() === 0 || !$inOrder) continue;

            $hmTotal = $newTotal;
            if ($step['event']) {
                logHmEvent($pdo, $deviceId, $hmTotal, $step['event'], $r['gps_time']);
                logLine("HM unit #$deviceId: {$step['event']}");
            }
            if ($r['ignition_counter_sec'] !== null) $lastCounter = $r['ignition_counter_sec'];
            $lastTs = $ts;
            $lastIgn = $r['ignition'];

            // Kontrol sistem: unit hidup tanpa sesi Check-In → interval pelanggaran
            if ($hasActive) continue;
            $viol = openViolation($pdo, $deviceId, true);
            if (($r['status'] === 'WORK' || $r['status'] === 'IDLE') && !$viol) {
                $pdo->prepare("
                    INSERT INTO operator_sessions
                    (device_id, operator_code, operator_name, check_in_at, hm_start_sec, status, notes)
                    VALUES (?, 'UNASSIGNED', 'Tanpa Check-In Barcode', ?, ?, 'UNASSIGNED_VIOLATION', 'Terdeteksi unit aktif tanpa sesi check-in')
                ")->execute([$deviceId, $r['gps_time'], $hmTotal]);
                logLine("PELANGGARAN: unit #$deviceId hidup tanpa Check-In ({$r['gps_time']})");
            } elseif ($r['status'] === 'OFF' && $viol) {
                closeViolation($pdo, $viol, $r['gps_time'], $hmTotal);
                logLine("Pelanggaran unit #$deviceId ditutup ({$r['gps_time']}), timesheet BLOCKED_NO_CHECKIN terbit");
            }
        }

        $pdo->prepare("UPDATE devices SET hm_total_sec = ?, hm_last_counter_sec = ?, hm_last_gps_time = ?, hm_last_ignition = ? WHERE id = ?")
            ->execute([$hmTotal, $lastCounter, $lastTs !== null ? date('Y-m-d H:i:s', $lastTs) : null, $lastIgn, $deviceId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
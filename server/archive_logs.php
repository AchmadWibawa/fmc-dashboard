<?php
/**
 * Arsip & penipisan data log lama (telemetry_logs), per bulan. Jalankan dari terminal, bukan dari browser.
 *
 *   php server/archive_logs.php                  Uji coba: bulan mana yang memenuhi syarat & perkiraan hasilnya. Tidak mengubah apa pun.
 *   php server/archive_logs.php --execute        Arsipkan lalu tipiskan semua bulan yang memenuhi syarat.
 *   php server/archive_logs.php --month=2026-06  Hanya bulan itu (bisa digabung dengan --execute).
 *   php server/archive_logs.php --restore=FILE   Kembalikan seluruh isi file arsip ke database.
 *
 * Opsi: --dir=FOLDER   folder arsip (bawaan: env FMC_ARCHIVE_DIR, atau <induk folder web>/data/fmc_archive)
 *       --keep=N       masa simpan log lengkap dalam bulan (bawaan: setelan log_keep_months, 6)
 *       --today=Y-m-d  anggap hari ini tanggal itu (untuk pengujian)
 *
 * Sebuah bulan hanya diproses bila: usianya melewati masa simpan, semua timesheet-nya ACC Manager,
 * tidak ada sesi yang masih terbuka, dan tidak ada data terlambat yang menunggu dihitung ulang.
 * Urutan per bulan: kunci angka timesheet → tulis arsip lengkap (.jsonl.gz) → baca ulang & cocokkan arsip →
 * tipiskan per unit per hari, masing-masing hanya bila isinya masih sama dengan arsip dan lama WORK/IDLE/OFF/
 * tanpa data terbukti tidak berubah. Jalankan di luar jam sibuk. Folder arsip WAJIB ikut backup.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';
require_once __DIR__ . '/../lib/timesheet_days.php';
require_once __DIR__ . '/../lib/log_archive.php';

$opt = getopt('', ['execute', 'month:', 'dir:', 'keep:', 'today:', 'restore:']);
$dir = rtrim($opt['dir'] ?? (getenv('FMC_ARCHIVE_DIR') ?: dirname(__DIR__, 3) . '/data/fmc_archive'), '/\\');

if (isset($opt['restore'])) {
    restoreArchive($pdo, $opt['restore']);
    exit;
}

$keep = (int)($opt['keep'] ?? opsSettings($pdo)['log_keep_months']);
$today = $opt['today'] ?? date('Y-m-d');
if ($keep < 3 || $keep > 24) exit("Masa simpan harus 3-24 bulan.\n");
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $today)) exit("Format --today harus YYYY-MM-DD.\n");
$cutoff = date('Y-m', strtotime(date('Y-m-01', strtotime($today)) . " -$keep months")); // bulan sebelum ini boleh diproses
$execute = isset($opt['execute']);

if (isset($opt['month'])) {
    if (!preg_match('/^\d{4}-\d{2}$/', $opt['month'])) exit("Format --month harus YYYY-MM.\n");
    $months = [$opt['month']];
} else {
    $months = [];
    $first = $pdo->query("SELECT DATE_FORMAT(MIN(gps_time), '%Y-%m') FROM telemetry_logs")->fetchColumn();
    for ($m = $first; $m && $m < $cutoff; $m = date('Y-m', strtotime("$m-01 +1 month"))) $months[] = $m;
}

echo ($execute ? "MODE JALAN" : "MODE UJI COBA (tidak mengubah apa pun; tambahkan --execute untuk menjalankan)") . "\n";
echo "Masa simpan log lengkap: $keep bulan. Bulan yang boleh diproses: sebelum $cutoff. Folder arsip: $dir\n\n";
if (!$months) echo "Belum ada bulan yang cukup lama.\n";
foreach ($months as $m) processMonth($pdo, $m, $m < $cutoff, $execute, $dir, isset($opt['month']));

// ─────────────────────────────────────────────────────────────

function processMonth(PDO $pdo, string $m, bool $oldEnough, bool $execute, string $dir, bool $named): void
{
    $ms = "$m-01 00:00:00";
    $me = date('Y-m-01 00:00:00', strtotime("$m-01 +1 month"));
    $q = $pdo->prepare("SELECT device_id, DATE(gps_time) AS d, COUNT(*) AS n FROM telemetry_logs
                        WHERE gps_time >= ? AND gps_time < ? GROUP BY device_id, d ORDER BY device_id, d");
    $q->execute([$ms, $me]);
    $days = $q->fetchAll();
    $total = array_sum(array_column($days, 'n'));
    if (!$days) {
        if ($named) echo "$m: tidak ada data log.\n";
        return;
    }

    $why = [];
    if (!$oldEnough) $why[] = 'belum melewati masa simpan';
    $why = array_merge($why, monthBlockers($pdo, $m, $ms, $me));
    if ($why) {
        echo "$m: DILEWATI ($total record) - " . implode('; ', $why) . "\n";
        return;
    }

    $unlocked = unlockedIds($pdo, $ms, $me);
    if (!$execute) {
        $kept = 0;
        foreach ($days as $d) {
            $rows = dayRows($pdo, (int)$d['device_id'], $d['d'], false);
            $windows = sessionWindows($pdo, (int)$d['device_id'], $d['d']);
            $kept += count(array_filter(thinKeep($rows, array_merge(...array_map(fn($w) => [$w[0], $w[1]], $windows ?: [[0, 0]])))));
        }
        printf("%s: MEMENUHI SYARAT. %d record -> sekitar %d tersisa (hemat %d%%), %d hari unit, %d timesheet akan dikunci.\n",
            $m, $total, $kept, 100 - (int)round(100 * $kept / $total), count($days), count($unlocked));
        return;
    }

    // 1. Kunci angka timesheet bulan ini
    $pdo->beginTransaction();
    lockTimesheets($pdo, $unlocked);
    $left = unlockedIds($pdo, $ms, $me);
    if ($left) {
        $pdo->rollBack();
        echo "$m: DIBATALKAN - " . count($left) . " timesheet gagal dikunci (id " . implode(', ', array_slice($left, 0, 10)) . ").\n";
        return;
    }
    $pdo->commit();

    // 2. Arsip lengkap, lalu 3. baca ulang & cocokkan
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) exit("Folder arsip $dir tidak bisa dibuat.\n");
    $file = "$dir/telemetry_{$m}_" . date('Ymd_His') . '.jsonl.gz';
    $written = writeArchive($pdo, $file, $days);
    if ($written === null) {
        @unlink($file);
        echo "$m: DIBATALKAN - arsip gagal ditulis ke $file.\n";
        return;
    }
    $read = readArchiveFingerprints($file);
    if (is_array($read)) ksort($read);
    ksort($written);
    if ($read !== $written) {
        echo "$m: DIBATALKAN - isi arsip $file tidak cocok saat dibaca ulang. Tidak ada data yang dihapus.\n";
        return;
    }
    $sha = hash_file('sha256', $file);
    $pdo->prepare("INSERT INTO log_archives (month, file_name, file_sha256, rows_archived, days_total, note) VALUES (?, ?, ?, ?, ?, ?)")
        ->execute([$m, basename($file), $sha, $total, count($days), "Folder: $dir"]);
    $archiveId = (int)$pdo->lastInsertId();

    // 4. Tipiskan per unit per hari
    $kept = 0;
    $skipped = [];
    foreach ($days as $d) {
        $key = $d['device_id'] . '|' . $d['d'];
        $pdo->beginTransaction();
        $rows = dayRows($pdo, (int)$d['device_id'], $d['d'], true);
        $fp = archiveFingerprint(array_map(fn($r) => [$r['id'], $r['hash']], $rows));
        if ($fp !== ($written[$key] ?? null)) {
            $pdo->rollBack();
            $skipped[] = "$key (data berubah sejak diarsipkan)";
            $kept += count($rows);
            continue;
        }
        $windows = sessionWindows($pdo, (int)$d['device_id'], $d['d']);
        $flags = thinKeep($rows, array_merge(...array_map(fn($w) => [$w[0], $w[1]], $windows ?: [[0, 0]])));
        $keepRows = array_values(array_filter($rows, fn($i) => $flags[$i], ARRAY_FILTER_USE_KEY));
        $same = statusCoverage($rows) === statusCoverage($keepRows);
        foreach ($windows as [$a, $b]) $same = $same && windowStats($rows, $a, $b) === windowStats($keepRows, $a, $b);
        if (!$same) {
            $pdo->rollBack();
            $skipped[] = "$key (lama status akan berubah)";
            $kept += count($rows);
            continue;
        }
        $drop = array_column(array_filter($rows, fn($i) => !$flags[$i], ARRAY_FILTER_USE_KEY), 'id');
        foreach (array_chunk($drop, 1000) as $chunk) {
            $pdo->exec("DELETE FROM telemetry_logs WHERE id IN (" . implode(',', array_map('intval', $chunk)) . ")");
        }
        $pdo->commit();
        $kept += count($keepRows);
    }

    $pdo->prepare("UPDATE log_archives SET status = 'DONE', rows_kept = ?, days_skipped = ?, finished_at = NOW(), note = ? WHERE id = ?")
        ->execute([$kept, count($skipped), mb_substr("Folder: $dir" . ($skipped ? '. Dilewati: ' . implode(', ', $skipped) : ''), 0, 500), $archiveId]);
    printf("%s: SELESAI. %d record -> %d tersisa (hemat %d%%). Arsip: %s%s\n", $m, $total, $kept,
        100 - (int)round(100 * $kept / $total), $file, $skipped ? "\n   Hari unit yang tidak ditipiskan: " . implode(', ', $skipped) : '');
}

/** Alasan sebuah bulan belum boleh diproses */
function monthBlockers(PDO $pdo, string $m, string $ms, string $me): array
{
    $why = [];
    $q = $pdo->prepare("SELECT COUNT(*) FROM log_archives WHERE month = ? AND status = 'DONE' AND days_skipped = 0");
    $q->execute([$m]);
    if ($q->fetchColumn() > 0) $why[] = 'sudah ditipiskan';

    $q = $pdo->prepare("SELECT COUNT(*) FROM timesheets t LEFT JOIN operator_sessions s ON s.id = t.session_id
        WHERE t.approval_status NOT IN ('ACC_MANAGER', 'MERGED')
          AND ((t.check_in_at < ? AND COALESCE(t.check_out_at, s.check_out_at, t.check_in_at) >= ?) OR (t.timesheet_date >= ? AND t.timesheet_date < ?))");
    $q->execute([$me, $ms, substr($ms, 0, 10), substr($me, 0, 10)]);
    if ($n = (int)$q->fetchColumn()) $why[] = "$n timesheet belum ACC Manager";

    $q = $pdo->prepare("SELECT COUNT(*) FROM operator_sessions WHERE check_out_at IS NULL AND check_in_at < ?");
    $q->execute([$me]);
    if ($n = (int)$q->fetchColumn()) $why[] = "$n sesi masih terbuka";

    $q = $pdo->prepare("SELECT COUNT(*) FROM devices WHERE recalc_from IS NOT NULL AND recalc_from < ?");
    $q->execute([$me]);
    if ($n = (int)$q->fetchColumn()) $why[] = "$n unit punya data terlambat yang belum dihitung ulang";
    return $why;
}

/** Timesheet ACC Manager di bulan itu yang angkanya belum dikunci */
function unlockedIds(PDO $pdo, string $ms, string $me): array
{
    $q = $pdo->prepare("SELECT t.id FROM timesheets t LEFT JOIN operator_sessions s ON s.id = t.session_id
        WHERE t.approval_status = 'ACC_MANAGER' AND t.locked_at IS NULL
          AND ((t.check_in_at < ? AND COALESCE(t.check_out_at, s.check_out_at, t.check_in_at) >= ?) OR (t.timesheet_date >= ? AND t.timesheet_date < ?))");
    $q->execute([$me, $ms, substr($ms, 0, 10), substr($me, 0, 10)]);
    return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Rentang check-in s/d check-out (timesheet, sesi, dan jam scan asli) yang bersinggungan dengan hari itu,
 * dipotong ke hari itu: [[mulai, selesai], ...] unix ts. Ujung-ujungnya wajib tetap punya record.
 */
function sessionWindows(PDO $pdo, int $deviceId, string $day): array
{
    $q = $pdo->prepare("
        SELECT t.check_in_at AS a, COALESCE(t.check_out_at, s.check_out_at, t.check_in_at) AS b FROM timesheets t
          LEFT JOIN operator_sessions s ON s.id = t.session_id WHERE t.device_id = ?
        UNION ALL SELECT scan_check_in_at, scan_check_in_at FROM timesheets WHERE device_id = ? AND scan_check_in_at IS NOT NULL
        UNION ALL SELECT check_in_at, COALESCE(check_out_at, check_in_at) FROM operator_sessions WHERE device_id = ?");
    $q->execute([$deviceId, $deviceId, $deviceId]);
    $start = strtotime($day);
    $end = strtotime("$day +1 day");
    $out = [];
    foreach ($q->fetchAll() as $r) {
        $a = strtotime((string)$r['a']);
        $b = strtotime((string)$r['b']);
        if (!$a || $b < $start || $a >= $end) continue;
        $out[] = [max($a, $start), min($b, $end)];
    }
    return $out;
}

/** Record satu unit satu hari untuk penipisan: id, ts, status, speed, HM kosong?, hash (hex) */
function dayRows(PDO $pdo, int $deviceId, string $day, bool $forUpdate): array
{
    $q = $pdo->prepare("SELECT id, gps_time, status_label, speed, hm_total_sec IS NULL AS hmnull, HEX(record_hash) AS hash
        FROM telemetry_logs FORCE INDEX (idx_device_time_status)
        WHERE device_id = ? AND gps_time >= ? AND gps_time < DATE_ADD(?, INTERVAL 1 DAY)
        ORDER BY gps_time, id" . ($forUpdate ? ' FOR UPDATE' : ''));
    $q->execute([$deviceId, $day, $day]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'ts' => strtotime($r['gps_time']), 'status' => (string)$r['status_label'],
        'speed' => (int)$r['speed'], 'hmnull' => (bool)$r['hmnull'], 'hash' => (string)$r['hash']], $q->fetchAll());
}

function logColumns(PDO $pdo): array
{
    return $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'telemetry_logs'
                        ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
}

/** Tulis semua record bulan itu (semua kolom; record_hash sebagai hex) ke file .jsonl.gz. Hasil: sidik per unit per hari. */
function writeArchive(PDO $pdo, string $file, array $days): ?array
{
    $cols = array_values(array_diff(logColumns($pdo), ['record_hash']));
    $select = implode(', ', array_map(fn($c) => "`$c`", $cols)) . ', HEX(record_hash) AS record_hash_hex';
    $q = $pdo->prepare("SELECT $select FROM telemetry_logs FORCE INDEX (idx_device_time_status)
        WHERE device_id = ? AND gps_time >= ? AND gps_time < DATE_ADD(?, INTERVAL 1 DAY) ORDER BY gps_time, id");
    $gz = @gzopen($file, 'wb6');
    if (!$gz) return null;
    $fps = [];
    foreach ($days as $d) {
        $q->execute([$d['device_id'], $d['d'], $d['d']]);
        $ids = [];
        while ($r = $q->fetch()) {
            $line = json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($line === false || gzwrite($gz, $line . "\n") === false) {
                gzclose($gz);
                return null;
            }
            $ids[] = [(int)$r['id'], (string)$r['record_hash_hex']];
        }
        $fps[$d['device_id'] . '|' . $d['d']] = archiveFingerprint($ids);
    }
    return gzclose($gz) ? $fps : null;
}

/** Baca ulang file arsip dan hitung sidik per unit per hari */
function readArchiveFingerprints(string $file): ?array
{
    $gz = @gzopen($file, 'rb');
    if (!$gz) return null;
    $groups = [];
    while (($line = gzgets($gz)) !== false) {
        if (trim($line) === '') continue;
        $r = json_decode($line, true);
        if (!is_array($r) || !isset($r['id'], $r['device_id'], $r['gps_time'])) {
            gzclose($gz);
            return null;
        }
        $groups[$r['device_id'] . '|' . substr($r['gps_time'], 0, 10)][] = [(int)$r['id'], (string)$r['record_hash_hex']];
    }
    gzclose($gz);
    return array_map('archiveFingerprint', $groups);
}

/** Kembalikan isi file arsip. Record yang masih ada di database dilewati (id & kode anti-duplikat sama). */
function restoreArchive(PDO $pdo, string $file): void
{
    $gz = is_file($file) ? @gzopen($file, 'rb') : false;
    if (!$gz) exit("File arsip $file tidak bisa dibuka.\n");
    $valid = logColumns($pdo);
    $cols = null;
    $batch = [];
    $read = 0;
    $inserted = 0;
    $flush = function () use (&$batch, &$cols, &$inserted, $pdo) {
        if (!$batch) return;
        $one = '(' . implode(', ', array_map(fn($c) => $c === 'record_hash' ? 'UNHEX(?)' : '?', $cols)) . ')';
        $st = $pdo->prepare("INSERT IGNORE INTO telemetry_logs (" . implode(', ', array_map(fn($c) => "`$c`", $cols)) . ") VALUES "
            . implode(', ', array_fill(0, count($batch), $one)));
        $st->execute(array_merge(...$batch));
        $inserted += $st->rowCount();
        $batch = [];
    };
    $pdo->beginTransaction();
    while (($line = gzgets($gz)) !== false) {
        if (trim($line) === '') continue;
        $r = json_decode($line, true);
        if (!is_array($r)) {
            $pdo->rollBack();
            exit("Baris ke-" . ($read + 1) . " di arsip rusak. Tidak ada yang dikembalikan.\n");
        }
        $r['record_hash'] = $r['record_hash_hex'] ?? null;
        unset($r['record_hash_hex']);
        if ($cols === null) {
            $cols = array_keys($r);
            if (array_diff($cols, $valid)) {
                $pdo->rollBack();
                exit("Kolom arsip tidak cocok dengan tabel: " . implode(', ', array_diff($cols, $valid)) . "\n");
            }
        }
        $batch[] = array_map(fn($c) => $r[$c] ?? null, $cols);
        $read++;
        if (count($batch) >= 500) $flush();
    }
    $flush();
    gzclose($gz);
    $pdo->prepare("UPDATE log_archives SET status = 'RESTORED', finished_at = NOW() WHERE file_name = ?")->execute([basename($file)]);
    $pdo->commit();
    echo "Selesai: $read record di arsip, $inserted dikembalikan, " . ($read - $inserted) . " sudah ada di database.\n";
}

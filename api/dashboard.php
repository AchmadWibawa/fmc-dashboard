<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';

// Status (WORK/IDLE/OFF) hanya dianggap berlaku selama ini sejak record terakhir.
// Harus LEBIH BESAR dari interval kirim device (lihat catatan konfigurasi).
const MAX_GAP_SEC = 600;

$date      = $_GET['date'] ?? '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
$deviceId  = isset($_GET['device_id']) && $_GET['device_id'] !== '' ? (int)$_GET['device_id'] : null;
$statusFlt = $_GET['status'] ?? '';

// Window harian: 00:00 s/d 24:00 tanggal terpilih (dipotong di "sekarang" bila hari ini)
$dayStartTs = strtotime("$date 00:00:00");
$dayEndTs   = min(strtotime("$date 00:00:00 +1 day"), time());

$opsSettings = opsSettings($pdo);
$devices = $pdo->query("
    SELECT id, name, imei, last_seen_at, last_ip, hm_total_sec, hm_last_counter_sec, work_source, category, trip_max_hours, recalc_from,
        CASE WHEN last_seen_at IS NOT NULL AND TIMESTAMPDIFF(SECOND, last_seen_at, NOW()) <= 300
             THEN 1 ELSE 0 END AS is_online
    FROM devices
    ORDER BY is_online DESC, last_seen_at DESC, id ASC
")->fetchAll();

$latestStmt = $pdo->prepare("
    SELECT * FROM telemetry_logs WHERE device_id = ?
    ORDER BY gps_time DESC, id DESC LIMIT 1
");
// Posisi valid terakhir (tanpa GPS fix, device bisa mengirim 0,0)
$posStmt = $pdo->prepare("
    SELECT latitude, longitude FROM telemetry_logs
    WHERE device_id = ? AND (latitude <> 0 OR longitude <> 0)
    ORDER BY gps_time DESC, id DESC LIMIT 1
");
$prevStmt = $pdo->prepare("
    SELECT gps_time, status_label FROM telemetry_logs
    WHERE device_id = ? AND gps_time < ?
    ORDER BY gps_time DESC, id DESC LIMIT 1
");
$shiftStmt = $pdo->prepare("
    SELECT gps_time, status_label FROM telemetry_logs
    WHERE device_id = ? AND gps_time BETWEEN ? AND ?
    ORDER BY gps_time ASC, id ASC
");

$openSessStmt = $pdo->prepare("
    SELECT id, operator_code, operator_name, check_in_at, check_out_at, hm_start_sec, hm_end_sec, status FROM operator_sessions
    WHERE device_id = ? AND check_out_at IS NULL AND status IN ('ACTIVE','UNASSIGNED_VIOLATION')
    ORDER BY (status = 'ACTIVE') DESC, id DESC LIMIT 1
");
// Bila tidak ada sesi terbuka: sesi terakhir yang dimulai pada tanggal terpilih
$lastSessStmt = $pdo->prepare("
    SELECT id, operator_code, operator_name, check_in_at, check_out_at, hm_start_sec, hm_end_sec, status FROM operator_sessions
    WHERE device_id = ? AND check_in_at >= ? AND check_in_at < DATE_ADD(?, INTERVAL 1 DAY)
    ORDER BY check_in_at DESC, id DESC LIMIT 1
");
$hmBeforeStmt = $pdo->prepare("
    SELECT hm_total_sec FROM telemetry_logs
    WHERE device_id = ? AND gps_time <= ? AND hm_total_sec IS NOT NULL
    ORDER BY gps_time DESC, id DESC LIMIT 1
");
$hmFirstStmt = $pdo->prepare("
    SELECT hm_total_sec FROM telemetry_logs
    WHERE device_id = ? AND gps_time BETWEEN ? AND ? AND hm_total_sec IS NOT NULL
    ORDER BY gps_time ASC, id ASC LIMIT 1
");

/** Durasi WORK/IDLE/OFF/NODATA dalam window [start, end] + engine hours */
$windowSummary = function (int $dId, int $startTs, int $endTs) use ($prevStmt, $shiftStmt): array {
    $dur = ['OFF' => 0, 'IDLE' => 0, 'WORK' => 0, 'NODATA' => 0];
    if ($endTs > $startTs) {
        $prevStmt->execute([$dId, date('Y-m-d H:i:s', $startTs)]);
        $prev = $prevStmt->fetch() ?: null;
        $shiftStmt->execute([$dId, date('Y-m-d H:i:s', $startTs), date('Y-m-d H:i:s', $endTs)]);
        $dur = shiftDurations($prev, $shiftStmt->fetchAll(), $startTs, $endTs);
    }
    return [
        'start' => date('Y-m-d H:i:s', $startTs),
        'end' => date('Y-m-d H:i:s', max($startTs, $endTs)),
        'engine_sec' => $dur['WORK'] + $dur['IDLE'],
        'work_sec' => $dur['WORK'],
        'idle_sec' => $dur['IDLE'],
        'off_sec' => $dur['OFF'],
        'nodata_sec' => $dur['NODATA'],
    ];
};

$deviceSummaries = [];

foreach ($devices as $dev) {
    $dId = (int)$dev['id'];
    $hmNow = (int)$dev['hm_total_sec'];

    $latestStmt->execute([$dId]);
    $latest = $latestStmt->fetch();
    $posStmt->execute([$dId]);
    $position = $posStmt->fetch();

    // ── Harian ──
    $day = $windowSummary($dId, $dayStartTs, $dayEndTs);
    $hmBeforeStmt->execute([$dId, $day['start']]);
    $hmDayStart = $hmBeforeStmt->fetchColumn();
    if ($hmDayStart === false) {
        $hmFirstStmt->execute([$dId, $day['start'], $day['end']]);
        $hmDayStart = $hmFirstStmt->fetchColumn();
    }
    $hmBeforeStmt->execute([$dId, $day['end']]);
    $hmDayEnd = $hmBeforeStmt->fetchColumn();
    $day['hm_start_sec'] = $hmDayStart === false ? null : (int)$hmDayStart;
    $day['hm_end_sec'] = $hmDayEnd === false ? null : (int)$hmDayEnd;
    $day['hm_used_sec'] = ($day['hm_start_sec'] !== null && $day['hm_end_sec'] !== null) ? max(0, $day['hm_end_sec'] - $day['hm_start_sec']) : 0;

    // ── Sesi: sesi terbuka (check-in s/d sekarang) atau sesi terakhir tanggal itu (check-in s/d check-out) ──
    $openSessStmt->execute([$dId]);
    $openSess = $openSessStmt->fetch() ?: null;
    if ($openSess && $openSess['status'] === 'ACTIVE') {
        $openSess['auto_close_at'] = date('Y-m-d H:i:s', deviceCutoffTs($opsSettings, $dev, strtotime($openSess['check_in_at'])));
    }
    $sess = ($date === date('Y-m-d')) ? $openSess : null;
    if (!$sess) {
        $lastSessStmt->execute([$dId, $date, $date]);
        $sess = $lastSessStmt->fetch() ?: null;
    }
    $session = null;
    if ($sess) {
        $isOpen = $sess['check_out_at'] === null;
        $session = $windowSummary($dId, strtotime($sess['check_in_at']), $isOpen ? time() : strtotime($sess['check_out_at']));
        $hmEnd = $isOpen ? $hmNow : (int)($sess['hm_end_sec'] ?? $sess['hm_start_sec']);
        $session += [
            'id' => (int)$sess['id'],
            'operator_code' => $sess['operator_code'],
            'operator_name' => $sess['operator_name'],
            'status' => $sess['status'],
            'is_open' => $isOpen,
            'hm_start_sec' => (int)$sess['hm_start_sec'],
            'hm_end_sec' => $hmEnd,
            'hm_used_sec' => max(0, $hmEnd - (int)$sess['hm_start_sec']),
        ];
    }

    $deviceSummaries[] = [
        'id' => $dId,
        'name' => $dev['name'],
        'imei' => $dev['imei'],
        'is_online' => (bool)$dev['is_online'],
        'has_connected' => $dev['last_seen_at'] !== null,
        'last_seen_at' => $dev['last_seen_at'] ?: 'Belum pernah terhubung',
        'latest' => $latest ?: null,
        'work_source' => $dev['work_source'],
        'category' => $dev['category'],
        'trip_max_hours' => (int)$dev['trip_max_hours'],
        // Mesin hidup pada record terakhir tapi data berhenti masuk → device offline, angkanya belum lengkap
        'stalled_since' => ($latest && $latest['status_label'] !== 'OFF' && time() - strtotime($latest['gps_time']) > MAX_GAP_SEC) ? $latest['gps_time'] : null,
        'recalc_pending' => $dev['recalc_from'] !== null,
        'position' => $position ?: null,
        'hm_total_sec' => $hmNow,
        'hm_counter_sec' => $dev['hm_last_counter_sec'] !== null ? (int)$dev['hm_last_counter_sec'] : null,
        'hm_offset_sec' => $hmNow - (int)($dev['hm_last_counter_sec'] ?? 0),
        'open_session' => $openSess,
        'day' => $day,          // 00:00–24:00 tanggal terpilih
        'session' => $session,  // sesi terbuka, atau sesi terakhir yang dimulai pada tanggal terpilih
    ];
}

$where = ["DATE(t.gps_time) = ?"];
$params = [$date];
if ($deviceId !== null) {
    $where[] = "t.device_id = ?";
    $params[] = $deviceId;
}
if (in_array($statusFlt, ['OFF', 'IDLE', 'WORK'], true)) {
    $where[] = "t.status_label = ?";
    $params[] = $statusFlt;
}

$logStmt = $pdo->prepare("
    SELECT t.*, d.name AS device_name
    FROM telemetry_logs t
    JOIN devices d ON d.id = t.device_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY t.gps_time DESC, t.id DESC
    LIMIT 200
");
$logStmt->execute($params);

echo json_encode([
    'status' => 'ok',
    'date' => $date,
    'devices' => $deviceSummaries,
    'logs' => $logStmt->fetchAll()
]);

function shiftDurations(?array $prev, array $points, int $start, int $end): array
{
    $dur = ['OFF' => 0, 'IDLE' => 0, 'WORK' => 0, 'NODATA' => 0];
    $cursor = $start;
    $status = $prev['status_label'] ?? null;
    $recordTs = $prev ? strtotime($prev['gps_time']) : $start;

    $add = function (int $to) use (&$dur, &$cursor, &$status, &$recordTs) {
        if ($to <= $cursor) return;
        $span = $to - $cursor;
        if ($status === null) {
            $dur['NODATA'] += $span;
        } else {
            $counted = max(0, min($to, $recordTs + MAX_GAP_SEC) - $cursor);
            $dur[$status] += $counted;
            $dur['NODATA'] += $span - $counted;
        }
        $cursor = $to;
    };

    foreach ($points as $pt) {
        $ts = strtotime($pt['gps_time']);
        $add($ts);
        $status = $pt['status_label'];
        $recordTs = $ts;
    }
    $add($end);

    return $dur;
}

function formatDuration(int $seconds): string
{
    if ($seconds <= 0) return '0j 0m';
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    $s = $seconds % 60;
    return ($h > 0 ? "{$h}j " : "") . "{$m}m {$s}d";
}
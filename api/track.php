<?php
/**
 * Riwayat rute satu unit: GET device_id, date (Y-m-d), from & to (H:i).
 * Jam selesai lebih kecil / sama dengan jam mulai = lewat tengah malam (shift malam). to 24:00 = akhir hari.
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/track.php';

$deviceId = (int)($_GET['device_id'] ?? 0);
$date = (string)($_GET['date'] ?? '');
$from = (string)($_GET['from'] ?? '00:00');
$to = (string)($_GET['to'] ?? '24:00');
$d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
$validTime = fn(string $t) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) === 1;

if ($deviceId <= 0 || !$d || $d->format('Y-m-d') !== $date || !$validTime($from) || !($to === '24:00' || $validTime($to))) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Unit, tanggal, atau jam tidak valid.']);
    exit;
}

$startTs = strtotime("$date $from:00");
$endTs = $to === '24:00' ? strtotime("$date 00:00:00 +1 day") : strtotime("$date $to:00");
if ($endTs <= $startTs) $endTs = strtotime('+1 day', $endTs);

try {
    $st = $pdo->prepare("
        SELECT gps_time, latitude, longitude, speed, satellites, status_label FROM telemetry_logs
        WHERE device_id = ? AND gps_time >= ? AND gps_time < ?
        ORDER BY gps_time ASC, ignition_counter_sec ASC, id ASC
    ");
    $st->execute([$deviceId, date('Y-m-d H:i:s', $startTs), date('Y-m-d H:i:s', $endTs)]);
    $rows = [];
    while ($r = $st->fetch()) {
        $rows[] = ['ts' => strtotime($r['gps_time']), 'lat' => (float)$r['latitude'], 'lng' => (float)$r['longitude'],
                   'speed' => (int)$r['speed'], 'sat' => (int)$r['satellites'], 'status' => $r['status_label']];
    }
    $track = buildTrack($rows);

    // Jam dikirim sebagai teks zona aktif (WIB/WITA/WIT) agar tidak bergantung zona waktu browser
    $at = fn(?int $ts) => $ts === null ? null : date('Y-m-d H:i:s', $ts);
    echo json_encode([
        'status' => 'ok',
        'from' => $at($startTs),
        'to' => $at($endTs),
        'points' => array_map(fn($p) => [$p['lat'], $p['lng'], $at($p['ts']), $p['kmh'], $p['status'], $p['gap'] ? 1 : 0], $track['points']),
        'stops' => array_map(fn($s) => ['lat' => $s['lat'], 'lng' => $s['lng'], 'from' => $at($s['from']), 'to' => $at($s['to']),
            'sec' => $s['to'] - $s['from'], 'on_sec' => $s['on']], $track['stops']),
        'summary' => ['first_at' => $at($track['summary']['first_ts']), 'last_at' => $at($track['summary']['last_ts'])] + $track['summary'],
    ]);
} catch (Throwable $e) {
    error_log('track.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Gagal memuat riwayat rute.']);
}

<?php
/**
 * Rincian per tanggal untuk timesheet Unit Luar Site: HM, Work, Idle, Off, tanpa data, dan jarak tempuh.
 * Perjalanan boleh lebih dari 24 jam; rinciannya dipotong tiap jam 00:00.
 * Hasilnya disimpan di timesheets.daily_detail. Isinya dikosongkan setiap angka timesheet berubah, lalu dihitung lagi saat dibaca.
 */
require_once __DIR__ . '/ops.php';
require_once __DIR__ . '/track.php';
require_once __DIR__ . '/timesheet_days.php';

/** Potong rentang [$from, $to] tiap tengah malam: [[mulai, selesai], ...] */
function splitByDate(int $from, int $to): array
{
    $out = [];
    for ($a = $from; $a < $to; $a = $b) {
        $b = min($to, strtotime(date('Y-m-d', $a) . ' +1 day'));
        $out[] = [$a, $b];
    }
    return $out ?: [[$from, $to]];
}

/** Hitung rincian per tanggal satu timesheet (baris TS_ROW_SELECT) */
function tripDetail(PDO $pdo, array $t): array
{
    $dId = (int)$t['device_id'];
    $from = strtotime($t['check_in_at']);
    $to = strtotime($t['end_at']);
    $at = fn(int $ts) => date('Y-m-d H:i:s', $ts);
    $tele = telemetryRanges($pdo, $dId, $from, $to);

    $parts = [];
    $hm = (int)$t['hm_start_sec'];
    $windows = splitByDate($from, $to);
    foreach ($windows as $i => [$a, $b]) {
        $hmEnd = $i === count($windows) - 1 ? (int)$t['hm_end_sec']
            : min((int)$t['hm_end_sec'], max($hm, hmAt($pdo, $dId, $at($b)) ?? $hm));
        $parts[] = ['date' => date('Y-m-d', $a), 'from' => $at($a), 'to' => $at($b),
            'hm_start_sec' => $hm, 'hm_end_sec' => $hmEnd, 'hm_delta_sec' => $hmEnd - $hm, 'work_sec' => 0, 'idle_sec' => 0,
        ] + splitOffTime([[$a, $b]], [], $tele['off'], $tele['nodata']) + ['distance_m' => 0, 'gap_distance_m' => 0];
        $hm = $hmEnd;
    }

    // Work / Idle dengan aturan yang sama seperti telemetryStats, tetapi dibagi ke tanggalnya
    $add = function (int $a, int $b, string $status) use (&$parts, $windows) {
        if ($status === 'OFF') return;
        $key = $status === 'WORK' ? 'work_sec' : 'idle_sec';
        foreach ($windows as $i => [$x, $y]) $parts[$i][$key] += max(0, min($b, $y) - max($a, $x));
    };
    $finishTrack = function (int $i, array $rows) use (&$parts) {
        $s = buildTrack($rows)['summary'];
        $parts[$i]['distance_m'] = $s['distance_m'];
        $parts[$i]['gap_distance_m'] = $s['gap_distance_m'];
    };
    $q = $pdo->prepare("SELECT gps_time, latitude, longitude, speed, satellites, status_label FROM telemetry_logs
                        WHERE device_id = ? AND gps_time BETWEEN ? AND ? ORDER BY gps_time ASC, id ASC");
    $q->execute([$dId, $t['check_in_at'], $t['end_at']]);
    $i = 0;
    $track = [];
    $prev = null;
    while ($r = $q->fetch()) {
        $p = ['ts' => strtotime($r['gps_time']), 'lat' => (float)$r['latitude'], 'lng' => (float)$r['longitude'],
              'speed' => (int)$r['speed'], 'sat' => (int)$r['satellites'], 'status' => $r['status_label']];
        if ($prev) $add($prev['ts'], min($p['ts'], $prev['ts'] + OPS_STATUS_GAP_SEC), $prev['status']);
        while ($i < count($windows) - 1 && $p['ts'] >= $windows[$i][1]) {
            $finishTrack($i++, $track);
            $track = $prev ? [$prev] : [];   // sambung dari posisi terakhir, supaya jarak saat ganti tanggal tidak hilang
        }
        $track[] = $p;
        $prev = $p;
    }
    if ($prev) $add($prev['ts'], min($to, $prev['ts'] + OPS_STATUS_GAP_SEC), $prev['status']);
    $finishTrack($i, $track);
    return $parts;
}

/** Rincian tersimpan, atau dihitung lalu disimpan. Unit Site tidak punya rincian ini. */
function loadTripDetail(PDO $pdo, array $t): array
{
    if ($t['category'] !== 'LUAR_SITE') return [];
    if ($t['daily_detail'] !== null) return json_decode($t['daily_detail'], true);
    $parts = tripDetail($pdo, $t);
    // Hanya disimpan bila timesheet-nya belum berubah sejak dibaca
    $pdo->prepare("UPDATE timesheets SET daily_detail = ? WHERE id = ? AND daily_detail IS NULL AND check_in_at = ? AND hm_end_sec = ? AND work_sec = ? AND idle_sec = ?")
        ->execute([json_encode($parts), $t['id'], $t['check_in_at'], $t['hm_end_sec'], $t['work_sec'], $t['idle_sec']]);
    return $parts;
}

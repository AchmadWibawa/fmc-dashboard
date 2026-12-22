<?php
/**
 * Timesheet harian = semua sesi dengan tanggal, unit, dan NIK operator yang sama, ditampilkan & di-ACC sebagai satu.
 * Baris sesi di tabel timesheets tetap utuh; gabungannya dihitung saat ditampilkan.
 *
 * Mesin OFF hari itu dihitung dari mulai sesi pertama s/d akhir sesi terakhir, termasuk jeda antar sesi.
 * Waktu tanpa data device dipisahkan, dan waktu unit dipakai operator lain tidak ikut dihitung.
 * Off diambil langsung dari status OFF di telemetri, BUKAN sisa dari Work + Idle yang tersimpan: kalau Work/Idle
 * dihitung sebelum data terlambat masuk, selisihnya akan salah terbaca sebagai mesin mati.
 * Unit Luar Site: satu perjalanan (check-in s/d check-out) = satu timesheet, boleh lebih dari 24 jam; rincian per
 * tanggalnya dari lib/trip.php.
 * Timesheet ACC Manager dikunci (lockTimesheets): off/nodata, rincian harian & jarak, dan angka hariannya
 * dibaca dari locked_detail, tidak dihitung ulang dari log (log lama bisa sudah ditipiskan).
 * Dipakai api/operations.php & lib/timesheet_report.php. Butuh lib/ops.php.
 */
require_once __DIR__ . '/trip.php';

const TS_STAGES = [   // tahap ACC => [status sebelum, status sesudah]
    'OPERATOR' => ['DRAFT', 'ACC_OPERATOR'],
    'SPV'      => ['ACC_OPERATOR', 'ACC_SPV'],
    'MANAGER'  => ['ACC_SPV', 'ACC_MANAGER'],
];
/** Kolom yang dibutuhkan buildTimesheetDays; end_at = jam tutup otomatis bila operator tidak check-out */
const TS_ROW_SELECT = "SELECT t.*, d.name AS device_name, d.imei, COALESCE(t.check_out_at, s.check_out_at, t.check_in_at) AS end_at
    FROM timesheets t JOIN devices d ON d.id = t.device_id LEFT JOIN operator_sessions s ON s.id = t.session_id";

// ── Operasi rentang waktu [[mulai, selesai], ...] dalam unix ts ──

function rangesUnion(array $r): array
{
    $r = array_filter($r, fn($x) => $x[1] > $x[0]);
    usort($r, fn($a, $b) => $a[0] <=> $b[0]);
    $out = [];
    foreach ($r as [$a, $b]) {
        $k = count($out) - 1;
        if ($k >= 0 && $a <= $out[$k][1]) $out[$k][1] = max($out[$k][1], $b);
        else $out[] = [$a, $b];
    }
    return $out;
}

function rangesSubtract(array $base, array $cut): array
{
    $base = rangesUnion($base);
    foreach (rangesUnion($cut) as [$c, $d]) {
        $next = [];
        foreach ($base as [$a, $b]) {
            if ($d <= $a || $c >= $b) { $next[] = [$a, $b]; continue; }
            if ($c > $a) $next[] = [$a, $c];
            if ($d < $b) $next[] = [$d, $b];
        }
        $base = $next;
    }
    return $base;
}

/** Rentang yang bersinggungan dengan [$from, $to]. $r harus urut dan tidak tumpang tindih (hasil rangesUnion). */
function rangesWithin(array $r, int $from, int $to): array
{
    $lo = 0;
    $hi = count($r);
    while ($lo < $hi) { // pencarian biner: rentang pertama yang selesai sesudah $from
        $mid = intdiv($lo + $hi, 2);
        if ($r[$mid][1] <= $from) $lo = $mid + 1;
        else $hi = $mid;
    }
    $out = [];
    for ($n = count($r); $lo < $n && $r[$lo][0] < $to; $lo++) $out[] = $r[$lo];
    return $out;
}

function rangesLength(array $r): int
{
    return array_sum(array_map(fn($x) => $x[1] - $x[0], rangesUnion($r)));
}

/** Lama mesin OFF & tanpa data pada rentang kerja. $own = sesi sendiri, $others = sesi lain di unit yang sama. */
function splitOffTime(array $own, array $others, array $off, array $noData): array
{
    $span = [[min(array_column($own, 0)), max(array_column($own, 1))]];
    $window = rangesUnion(array_merge(rangesSubtract($span, $others), $own));
    $overlap = fn(array $r) => rangesLength($window) - rangesLength(rangesSubtract($window, $r));
    return ['off_sec' => $overlap($off), 'nodata_sec' => $overlap($noData)];
}

/**
 * Rentang mesin OFF dan rentang tanpa data device dari telemetri.
 * Status terakhir berlaku sampai record berikutnya, maksimal OPS_STATUS_GAP_SEC; sisanya tanpa data.
 */
function telemetryRanges(PDO $pdo, int $deviceId, int $from, int $to): array
{
    $at = fn(int $ts) => date('Y-m-d H:i:s', $ts);
    $q = $pdo->prepare("SELECT (SELECT MAX(gps_time) FROM telemetry_logs WHERE device_id = ? AND gps_time <= ?) AS a,
                               (SELECT MIN(gps_time) FROM telemetry_logs WHERE device_id = ? AND gps_time >= ?) AS b");
    $q->execute([$deviceId, $at($from), $deviceId, $at($to)]);
    $edge = $q->fetch();

    $q = $pdo->prepare("SELECT gps_time, status_label FROM telemetry_logs WHERE device_id = ? AND gps_time BETWEEN ? AND ? ORDER BY gps_time, id");
    $q->execute([$deviceId, $edge['a'] ?? $at($from), $edge['b'] ?? $at($to)]);
    $off = [];
    $noData = [];
    $first = null;
    $prev = null;
    $isOff = false;
    $add = function (int $start, int $next, bool $isOff) use (&$off, &$noData) {
        $hold = min($next, $start + OPS_STATUS_GAP_SEC);
        if ($isOff) {
            $k = count($off) - 1;
            if ($k >= 0 && $off[$k][1] === $start) $off[$k][1] = $hold; // sambung dengan OFF sebelumnya
            else $off[] = [$start, $hold];
        }
        if ($next > $hold) $noData[] = [$hold, $next];
    };
    while ($r = $q->fetch(PDO::FETCH_NUM)) {
        $ts = strtotime($r[0]);
        $first ??= $ts;
        if ($prev !== null) $add($prev, $ts, $isOff);
        $prev = $ts;
        $isOff = $r[1] === 'OFF';
    }
    if ($prev !== null) $add($prev, max($to, $prev), $isOff);
    if ($first === null) return ['off' => [], 'nodata' => [[$from, $to]]];
    $noData[] = [$from, $first]; // belum ada data sebelum record pertama (kosong bila sudah ada)
    return ['off' => rangesUnion($off), 'nodata' => rangesUnion($noData)];
}

function timesheetDayKey(array $t): string
{
    return $t['timesheet_date'] . '|' . $t['device_id'] . '|' . mb_strtoupper(trim($t['operator_code'])) . ($t['is_trip'] ? '|T' . $t['id'] : '');
}

/** Status ACC harian. Tahap berikutnya mengikuti sesi yang paling tertinggal; semua sesi harus valid dulu. */
function dayApproval(array $sessions): array
{
    $order = ['DRAFT', 'ACC_OPERATOR', 'ACC_SPV', 'ACC_MANAGER'];
    $counts = array_count_values(array_column($sessions, 'approval_status'));
    $lowest = null;
    foreach ($order as $s) if (isset($counts[$s])) { $lowest = $s; break; }
    $stage = null;
    foreach (TS_STAGES as $name => [$from]) if ($from === $lowest) $stage = $name;
    $blocked = array_filter($sessions, fn($t) => $t['validation_status'] !== 'VALID' || empty($t['check_out_at']));
    return [
        'approval_status' => $lowest ?? (string)array_key_first($counts),
        'approval_counts' => $counts,
        'next_stage' => $stage,
        'acc_ids' => $stage ? array_values(array_map(fn($t) => (int)$t['id'], array_filter($sessions, fn($t) => $t['approval_status'] === $lowest))) : [],
        'blocked' => count($blocked),
        'can_acc' => $stage !== null && !$blocked,
    ];
}

/**
 * Gabungkan baris sesi (hasil TS_ROW_SELECT, sudah urut) menjadi timesheet harian; urutan hari mengikuti baris pertamanya.
 * Tiap sesi & tiap hari mendapat off_sec dan nodata_sec. $unitDays diisi rekap per unit per tanggal (untuk laporan).
 */
function buildTimesheetDays(PDO $pdo, array $rows, ?array &$unitDays = null): array
{
    $unitDays = [];
    if (!$rows) return [];
    $range = fn(array $t) => [strtotime($t['check_in_at']), strtotime($t['end_at'])];

    // Sesi lain & rentang tanpa data diambil sekali per unit
    $bounds = [];
    foreach ($rows as $t) {
        [$a, $b] = $range($t);
        $k = $t['device_id'];
        $bounds[$k] = isset($bounds[$k]) ? [min($bounds[$k][0], $a), max($bounds[$k][1], $b)] : [$a, $b];
    }
    $tele = [];
    $unitRows = [];
    foreach ($bounds as $dId => [$a, $b]) {
        $tele[$dId] = telemetryRanges($pdo, (int)$dId, $a, $b);
        $q = $pdo->prepare("SELECT t.id, t.check_in_at, COALESCE(t.check_out_at, s.check_out_at, t.check_in_at) AS end_at
                            FROM timesheets t LEFT JOIN operator_sessions s ON s.id = t.session_id
                            WHERE t.device_id = ? AND t.approval_status <> 'MERGED' AND t.check_in_at <= ?
                            HAVING end_at >= ? ORDER BY t.check_in_at");
        $q->execute([$dId, date('Y-m-d H:i:s', $b), date('Y-m-d H:i:s', $a)]);
        $unitRows[$dId] = array_map(fn($t) => [...$range($t), (int)$t['id']], $q->fetchAll());
    }
    $split = function (array $sessions) use ($range, $tele, $unitRows): array {
        $dId = $sessions[0]['device_id'];
        $ids = array_flip(array_column($sessions, 'id'));
        $own = array_map($range, $sessions);
        $from = min(array_column($own, 0));
        $to = max(array_column($own, 1));
        $others = [];
        foreach ($unitRows[$dId] as [$a, $b, $id]) {
            if ($a >= $to) break; // urut menurut jam mulai
            if ($b > $from && !isset($ids[$id])) $others[] = [$a, $b];
        }
        return splitOffTime($own, $others, rangesWithin($tele[$dId]['off'], $from, $to), rangesWithin($tele[$dId]['nodata'], $from, $to));
    };

    // Angka harian terkunci dipakai hanya bila semua sesinya terkunci bersama (susunan sesinya sama)
    $dayLock = function (array $list): ?array {
        $ids = array_map('intval', array_column($list, 'id'));
        sort($ids);
        foreach ($list as $t) if (($t['_lock']['day']['ids'] ?? null) !== $ids) return null;
        return $list[0]['_lock']['day'];
    };

    $groups = [];
    $units = [];
    foreach ($rows as $t) {
        $lock = isset($t['locked_detail']) ? json_decode($t['locked_detail'], true) : null;
        if ($lock) {
            $t['parts'] = $lock['parts'];
            $t['off_sec'] = $lock['off_sec'];
            $t['nodata_sec'] = $lock['nodata_sec'];
            $t['_lock'] = $lock;
        } else {
            $t['parts'] = loadTripDetail($pdo, $t);
        }
        unset($t['daily_detail'], $t['locked_detail']);
        if (!$lock) $t += $split([$t]);
        $groups[timesheetDayKey($t)][] = $t;
        $units[$t['timesheet_date'] . '|' . $t['device_id']][] = $t;
    }
    foreach ($units as $list) {
        $unitDays[] = ['device_name' => $list[0]['device_name'], 'date' => $list[0]['timesheet_date']] + $split($list);
    }

    $days = [];
    foreach ($groups as $key => $list) {
        usort($list, fn($a, $b) => [$a['check_in_at'], $a['id']] <=> [$b['check_in_at'], $b['id']]);
        $parts = array_merge([], ...array_column($list, 'parts'));
        $locked = $dayLock($list);
        $list = array_map(fn($t) => array_diff_key($t, ['_lock' => 1]), $list);
        $days[] = [
            'key' => $key,
            'category' => $list[0]['category'],
            'is_trip' => (bool)$list[0]['is_trip'],
            'distance_m' => $parts ? array_sum(array_column($parts, 'distance_m')) : null,
            'gap_distance_m' => array_sum(array_column($parts, 'gap_distance_m')),
            'timesheet_date' => $list[0]['timesheet_date'],
            'device_id' => (int)$list[0]['device_id'],
            'device_name' => $list[0]['device_name'],
            'imei' => $list[0]['imei'],
            'operator_code' => $list[0]['operator_code'],
            'operator_name' => $list[0]['operator_name'],
            'first_at' => $list[0]['check_in_at'],
            'last_at' => max(array_column($list, 'end_at')),
            'session_count' => count($list),
            'hm_start_sec' => (int)$list[0]['hm_start_sec'],
            'hm_end_sec' => (int)end($list)['hm_end_sec'],
            'hm_delta_sec' => array_sum(array_column($list, 'hm_delta_sec')),
            'work_sec' => array_sum(array_column($list, 'work_sec')),
            'idle_sec' => array_sum(array_column($list, 'idle_sec')),
        ] + ($locked ? ['off_sec' => (int)$locked['off_sec'], 'nodata_sec' => (int)$locked['nodata_sec']] : $split($list))
          + dayApproval($list) + ['sessions' => $list];
    }
    return $days;
}

/**
 * Kunci angka timesheet harian yang SEMUA sesinya sudah ACC Manager (dipanggil saat ACC Manager & oleh
 * server/archive_logs.php). $ids = sesi mana saja; seluruh sesi pada timesheet hariannya ikut dikunci.
 * Hasil: jumlah sesi yang baru dikunci.
 */
function lockTimesheets(PDO $pdo, array $ids): int
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return 0;
    $keys = $pdo->query("SELECT DISTINCT timesheet_date, device_id, operator_code, IF(is_trip, id, 0) AS trip
                         FROM timesheets WHERE id IN (" . implode(',', $ids) . ") AND approval_status <> 'MERGED'")->fetchAll();
    $q = $pdo->prepare(TS_ROW_SELECT . " WHERE t.timesheet_date = ? AND t.device_id = ? AND t.operator_code = ?
                        AND IF(t.is_trip, t.id, 0) = ? AND t.approval_status <> 'MERGED' ORDER BY t.check_in_at, t.id");
    $upd = $pdo->prepare("UPDATE timesheets SET locked_at = NOW(), locked_detail = ? WHERE id = ? AND locked_at IS NULL AND approval_status = 'ACC_MANAGER'");
    $done = 0;
    foreach ($keys as $k) {
        $q->execute([$k['timesheet_date'], $k['device_id'], $k['operator_code'], $k['trip']]);
        $rows = $q->fetchAll();
        if (!$rows || array_diff(array_column($rows, 'approval_status'), ['ACC_MANAGER'])) continue;
        foreach (buildTimesheetDays($pdo, $rows) as $day) {
            $dayIds = array_map('intval', array_column($day['sessions'], 'id'));
            sort($dayIds);
            foreach ($day['sessions'] as $s) {
                if ($s['locked_at'] !== null) continue;
                $upd->execute([json_encode([
                    'off_sec' => (int)$s['off_sec'], 'nodata_sec' => (int)$s['nodata_sec'], 'parts' => $s['parts'],
                    'day' => ['ids' => $dayIds, 'off_sec' => (int)$day['off_sec'], 'nodata_sec' => (int)$day['nodata_sec']],
                ]), $s['id']]);
                $done += $upd->rowCount();
            }
        }
    }
    return $done;
}

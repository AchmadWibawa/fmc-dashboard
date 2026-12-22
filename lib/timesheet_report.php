<?php
/**
 * Data laporan timesheet (dipakai cetak PDF & export Excel agar isinya selalu sama).
 * Filter dari query string: from, to (Y-m-d), device_id, operator_code, category.
 * 'days' = timesheet harian (lihat lib/timesheet_days.php), 'rows' = rincian sesinya.
 */
require_once __DIR__ . '/timesheet_days.php';

/** Periode laporan dari query string: [from, to], from <= to */
function rangeOf(array $q): array
{
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $q['from'] ?? '') ? $q['from'] : date('Y-m-d');
    $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $q['to'] ?? '') ? $q['to'] : $from;
    return $to < $from ? [$to, $from] : [$from, $to];
}

/** Hentikan cetak / export bila periodenya melebihi OPS_REPORT_MAX_DAYS */
function guardReportRange(array $q): void
{
    if ($msg = reportRangeError(...rangeOf($q))) {
        http_response_code(400);
        header('Content-Type: text/html; charset=utf-8');
        echo '<p style="font-family:sans-serif;padding:1rem">' . htmlspecialchars($msg) . '</p>';
        exit;
    }
}

function timesheetReport(PDO $pdo, array $q): array
{
    [$from, $to] = rangeOf($q);
    $deviceId = isset($q['device_id']) && $q['device_id'] !== '' ? (int)$q['device_id'] : null;
    $opCode = trim((string)($q['operator_code'] ?? ''));

    $sql = TS_ROW_SELECT . " WHERE t.timesheet_date BETWEEN ? AND ? AND t.approval_status <> 'MERGED'";
    $params = [$from, $to];
    if ($deviceId) { $sql .= " AND t.device_id = ?"; $params[] = $deviceId; }
    if ($opCode !== '') { $sql .= " AND t.operator_code = ?"; $params[] = $opCode; }
    $category = in_array($q['category'] ?? '', OPS_CATEGORIES, true) ? $q['category'] : '';
    if ($category !== '') { $sql .= " AND t.category = ?"; $params[] = $category; }
    $sql .= " ORDER BY t.timesheet_date ASC, t.check_in_at ASC, t.id ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $days = buildTimesheetDays($pdo, $stmt->fetchAll(), $unitDays);
    $rows = array_merge([], ...array_column($days, 'sessions'));

    $unitLabel = ['' => 'Semua Unit', 'SITE' => 'Semua Unit Site', 'LUAR_SITE' => 'Semua Unit Luar Site'][$category];
    if ($deviceId) {
        $u = $pdo->prepare("SELECT name FROM devices WHERE id = ?");
        $u->execute([$deviceId]);
        $unitLabel = $u->fetchColumn() ?: "Unit #$deviceId";
    }
    $opLabel = 'Semua Operator';
    if ($opCode !== '') {
        $opLabel = $opCode === 'UNASSIGNED'
            ? 'Tanpa Check-In (belum dikoreksi)'
            : trim($opCode . ' - ' . ($rows[0]['operator_name'] ?? ''), ' -');
    }

    // Rekap per operator & per unit (operator gantian di 1 unit / operator pindah unit)
    $zero = ['days' => 0, 'n' => 0, 'valid' => 0, 'hm' => 0, 'work' => 0, 'idle' => 0, 'off' => 0, 'nodata' => 0, 'distance' => 0];
    $byOp = [];
    $byUnit = [];
    $sum = $zero;
    foreach ($days as $d) {
        $add = ['n' => $d['session_count'], 'valid' => $d['session_count'] - $d['blocked'], 'distance' => (int)$d['distance_m'],
                'hm' => $d['hm_delta_sec'], 'work' => $d['work_sec'], 'idle' => $d['idle_sec']];
        $ok = mb_strtoupper(trim($d['operator_code']));
        $uk = $d['device_name'];
        $byOp[$ok] ??= ['name' => $d['operator_name'], 'units' => [], 'dates' => []] + $zero;
        $byUnit[$uk] ??= ['ops' => []] + $zero;
        foreach ($add as $k => $v) {
            $sum[$k] += $v;
            $byOp[$ok][$k] += $v;
            $byUnit[$uk][$k] += $v;
        }
        $byOp[$ok]['off'] += $d['off_sec'];
        $byOp[$ok]['nodata'] += $d['nodata_sec'];
        $byOp[$ok]['units'][$uk] = true;
        // Jumlah hari = tanggal berbeda; perjalanan dihitung sebanyak tanggal yang dilalui
        foreach ($d['is_trip'] ? array_column($d['sessions'][0]['parts'], 'date') : [$d['timesheet_date']] as $date) $byOp[$ok]['dates'][$date] = true;
        $byOp[$ok]['days'] = count($byOp[$ok]['dates']);
        $byUnit[$uk]['ops'][operatorLabel($d['operator_code'], $d['operator_name'])] = true;
    }
    // OFF per unit dihitung dari gabungan semua operator, supaya jeda yang sama tidak terhitung dua kali
    foreach ($unitDays as $u) {
        $byUnit[$u['device_name']]['off'] += $u['off_sec'];
        $byUnit[$u['device_name']]['nodata'] += $u['nodata_sec'];
        $sum['off'] += $u['off_sec'];
        $sum['nodata'] += $u['nodata_sec'];
    }

    return compact('from', 'to', 'deviceId', 'opCode', 'days', 'rows', 'unitLabel', 'opLabel', 'byOp', 'byUnit', 'sum');
}

function operatorLabel(string $code, ?string $name): string
{
    return $code === 'UNASSIGNED' ? 'Tanpa Check-In (belum dikoreksi)' : "$code - $name";
}

/** Ringkasan status ACC harian, mis. "DRAFT" atau "DRAFT (1), ACC_MANAGER (13)" */
function dayApprovalLabel(array $day): string
{
    $c = $day['approval_counts'];
    if (count($c) === 1) return (string)array_key_first($c);
    return implode(', ', array_map(fn($s, $n) => "$s ($n)", array_keys($c), $c));
}

/** Jam mulai–selesai satu potongan tanggal; akhir hari ditulis 24:00 */
function partHours(array $p): string
{
    $end = substr($p['to'], 0, 10) !== $p['date'] ? '24:00' : substr($p['to'], 11, 5);
    return substr($p['from'], 11, 5) . ' - ' . $end;
}

function kmLabel(?int $m): string
{
    return $m === null ? '-' : number_format($m / 1000, 1, ',', '.') . ' km';
}

/** Durasi detik → "j:mm" tanpa batas 24 jam */
function hms(int $sec): string
{
    $sec = max(0, $sec);
    return sprintf('%d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60));
}

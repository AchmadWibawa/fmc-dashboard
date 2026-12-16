<?php
/**
 * Data laporan timesheet (dipakai cetak PDF & export Excel agar isinya selalu sama).
 * Filter dari query string: from, to (Y-m-d), device_id, operator_code.
 */
function timesheetReport(PDO $pdo, array $q): array
{
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $q['from'] ?? '') ? $q['from'] : date('Y-m-d');
    $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $q['to'] ?? '') ? $q['to'] : $from;
    if ($to < $from) [$from, $to] = [$to, $from];
    $deviceId = isset($q['device_id']) && $q['device_id'] !== '' ? (int)$q['device_id'] : null;
    $opCode = trim((string)($q['operator_code'] ?? ''));

    $sql = "SELECT t.*, d.name AS device_name, d.imei
            FROM timesheets t JOIN devices d ON d.id = t.device_id
            WHERE t.timesheet_date BETWEEN ? AND ? AND t.approval_status <> 'MERGED'";
    $params = [$from, $to];
    if ($deviceId) { $sql .= " AND t.device_id = ?"; $params[] = $deviceId; }
    if ($opCode !== '') { $sql .= " AND t.operator_code = ?"; $params[] = $opCode; }
    $sql .= " ORDER BY t.timesheet_date ASC, t.check_in_at ASC, t.id ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $unitLabel = 'Semua Unit';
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
    $byOp = [];
    $byUnit = [];
    $sum = ['hm' => 0, 'work' => 0, 'idle' => 0];
    foreach ($rows as $r) {
        $hm = (int)$r['hm_delta_sec'];
        $work = (int)$r['work_sec'];
        $idle = (int)$r['idle_sec'];
        $sum['hm'] += $hm; $sum['work'] += $work; $sum['idle'] += $idle;

        $ok = $r['operator_code'];
        $byOp[$ok] ??= ['name' => $r['operator_name'], 'n' => 0, 'valid' => 0, 'hm' => 0, 'work' => 0, 'idle' => 0, 'units' => []];
        $byOp[$ok]['n']++;
        $byOp[$ok]['hm'] += $hm; $byOp[$ok]['work'] += $work; $byOp[$ok]['idle'] += $idle;
        $byOp[$ok]['units'][$r['device_name']] = true;
        if ($r['validation_status'] === 'VALID') $byOp[$ok]['valid']++;

        $uk = $r['device_name'];
        $byUnit[$uk] ??= ['n' => 0, 'hm' => 0, 'work' => 0, 'idle' => 0, 'ops' => []];
        $byUnit[$uk]['n']++;
        $byUnit[$uk]['hm'] += $hm; $byUnit[$uk]['work'] += $work; $byUnit[$uk]['idle'] += $idle;
        $byUnit[$uk]['ops'][operatorLabel($r['operator_code'], $r['operator_name'])] = true;
    }

    return compact('from', 'to', 'deviceId', 'opCode', 'rows', 'unitLabel', 'opLabel', 'byOp', 'byUnit', 'sum');
}

function operatorLabel(string $code, ?string $name): string
{
    return $code === 'UNASSIGNED' ? 'Tanpa Check-In (belum dikoreksi)' : "$code - $name";
}

/** Durasi detik → "j:mm" tanpa batas 24 jam */
function hms(int $sec): string
{
    $sec = max(0, $sec);
    return sprintf('%d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60));
}

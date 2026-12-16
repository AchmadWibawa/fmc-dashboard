<?php
/**
 * Hitung ulang dari telemetri yang sudah tersimpan:
 *  - telemetry_logs.hm_total_sec & devices.hm_total_sec  (HM = I/O 449 + offset kalibrasi)
 *  - telemetry_logs.engine_hours_sec                      (akumulasi WORK + IDLE harian)
 *  - HM awal/akhir sesi & timesheet yang masih DRAFT
 * Kalibrasi manual di hm_adjustments diterapkan ulang pada waktunya; event otomatis (SISTEM) dibuat ulang.
 * Aman dijalankan ulang. Sebaiknya listener dihentikan dulu:   php server/backfill_hm.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';

$upd = $pdo->prepare("UPDATE telemetry_logs SET hm_total_sec = ?, engine_hours_sec = ? WHERE id = ?");
foreach ($pdo->query("SELECT id, name FROM devices")->fetchAll() as $dev) {
    $dId = (int)$dev['id'];
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM hm_adjustments WHERE device_id = ? AND adjusted_by = 'SISTEM'")->execute([$dId]);

    $adjQ = $pdo->prepare("SELECT adjusted_at, hm_after_sec, reason LIKE 'RESET KALIBRASI%' AS is_reset FROM hm_adjustments WHERE device_id = ? ORDER BY adjusted_at ASC, id ASC");
    $adjQ->execute([$dId]);
    $adjs = $adjQ->fetchAll();

    $total = 0; $lastCounter = null; $lastTs = null; $lastIgn = null; $prev = null; $n = 0; $events = 0;
    $q = $pdo->prepare("SELECT id, gps_time, ignition, status_label, ignition_counter_sec FROM telemetry_logs WHERE device_id = ? ORDER BY gps_time ASC, id ASC");
    $q->execute([$dId]);
    foreach ($q->fetchAll() as $r) {
        $ts = strtotime($r['gps_time']);
        while ($adjs && strtotime($adjs[0]['adjusted_at']) <= $ts) {
            $a = array_shift($adjs);
            // Reset kalibrasi = offset 0 → HM = I/O 449 saat itu; kalibrasi biasa = set HM ke angka meter fisik
            $total = ($a['is_reset'] && $lastCounter !== null) ? $lastCounter : (int)$a['hm_after_sec'];
        }
        $counter = $r['ignition_counter_sec'] !== null ? (int)$r['ignition_counter_sec'] : null;
        $step = hmStep($lastCounter, $lastTs, $counter, $ts);
        $total += $step['delta'];
        if ($step['event']) { logHmEvent($pdo, $dId, $total, $step['event'], $r['gps_time']); $events++; }

        $engine = engineDayStep($prev, $ts);
        $upd->execute([$total, $engine, $r['id']]);

        if ($counter !== null) $lastCounter = $counter;
        $lastTs = $ts;
        $lastIgn = (int)$r['ignition'];
        $prev = ['gps_time' => $r['gps_time'], 'status_label' => $r['status_label'], 'engine_hours_sec' => $engine];
        $n++;
    }
    foreach ($adjs as $a) { // kalibrasi setelah record terakhir
        $total = ($a['is_reset'] && $lastCounter !== null) ? $lastCounter : (int)$a['hm_after_sec'];
    }

    $pdo->prepare("UPDATE devices SET hm_total_sec = ?, hm_last_counter_sec = ?, hm_last_gps_time = ?, hm_last_ignition = ? WHERE id = ?")
        ->execute([$total, $lastCounter, $lastTs ? date('Y-m-d H:i:s', $lastTs) : null, $lastIgn, $dId]);

    // Selaraskan HM sesi & timesheet yang belum masuk proses ACC
    $sq = $pdo->prepare("SELECT id, check_in_at, check_out_at FROM operator_sessions WHERE device_id = ?");
    $sq->execute([$dId]);
    foreach ($sq->fetchAll() as $s) {
        $start = hmAt($pdo, $dId, $s['check_in_at']);
        $end = $s['check_out_at'] ? max($start, hmAt($pdo, $dId, $s['check_out_at'])) : null;
        $pdo->prepare("UPDATE operator_sessions SET hm_start_sec = ?, hm_end_sec = ? WHERE id = ?")->execute([$start, $end, $s['id']]);
    }
    $tq = $pdo->prepare("SELECT t.id, t.check_in_at, COALESCE(t.check_out_at, s.check_out_at) AS end_at
                         FROM timesheets t JOIN operator_sessions s ON s.id = t.session_id
                         WHERE t.device_id = ? AND t.approval_status = 'DRAFT'");
    $tq->execute([$dId]);
    foreach ($tq->fetchAll() as $t) {
        $start = hmAt($pdo, $dId, $t['check_in_at']);
        $end = max($start, hmAt($pdo, $dId, $t['end_at']));
        $pdo->prepare("UPDATE timesheets SET hm_start_sec = ?, hm_end_sec = ?, hm_delta_sec = ? WHERE id = ?")
            ->execute([$start, $end, $end - $start, $t['id']]);
    }
    $pdo->commit();

    printf("%s: %d record, HM = %.2f jam (I/O 449 terakhir %s), %d event otomatis\n",
        $dev['name'], $n, $total / 3600, $lastCounter ?? '-', $events);
}

<?php
/**
 * Aturan penipisan data log lama (dipakai server/archive_logs.php & tests/run.php).
 *
 * Record yang DISIMPAN dari satu unit satu hari (urut gps_time, id):
 *  - record pertama & terakhir hari itu (HM awal/akhir hari dan batas tengah malam tetap sama);
 *  - record terakhir sebelum status berubah dan record pertama sesudahnya (WORK / IDLE / OFF, juga saat HM
 *    mulai / berhenti terbaca);
 *  - record terakhir pada/sebelum dan record pertama pada/sesudah setiap jam check-in / check-out ($pins),
 *    supaya Work/Idle & HM timesheet yang dihitung ulang dari log tetap sama;
 *  - cukup record supaya jarak antar record tersisa tidak lebih dari LOG_THIN_SPACING_SEC,
 *    otomatis termasuk record sebelum & sesudah jeda data;
 *  - saat unit bergerak, satu record tiap LOG_THIN_MOVING_SEC supaya rute masih mengikuti jalan.
 * Karena status dianggap berlaku sampai record berikutnya (maks OPS_STATUS_GAP_SEC), lama WORK, IDLE, OFF dan
 * tanpa data tidak berubah. statusCoverage() dipakai untuk membuktikannya pada setiap hari sebelum record dihapus.
 * Yang berubah: rute lebih kasar dan jarak yang dihitung dari titik ke titik (jarak timesheet sudah dikunci).
 */
require_once __DIR__ . '/ops.php';
require_once __DIR__ . '/timesheet_days.php';

const LOG_THIN_SPACING_SEC = 240;
const LOG_THIN_MOVING_SEC  = 60;
const LOG_THIN_MOVING_KMH  = 3;

/**
 * $rows = [['ts' => int, 'status' => string, 'speed' => int, 'hmnull' => bool], ...] urut waktu; $pins = [unix ts, ...].
 * Hasil: [bool, ...] simpan / hapus.
 */
function thinKeep(array $rows, array $pins = []): array
{
    $n = count($rows);
    if ($n <= 2) return array_fill(0, $n, true);
    $keep = array_fill(0, $n, false);
    $keep[0] = $keep[$n - 1] = true;
    $kind = fn(array $r) => $r['status'] . (empty($r['hmnull']) ? '' : '|tanpa HM');
    for ($i = 1; $i < $n; $i++) {
        if ($kind($rows[$i]) !== $kind($rows[$i - 1])) $keep[$i - 1] = $keep[$i] = true;
    }
    foreach ($pins as $p) {
        $lo = 0;
        $hi = $n;
        while ($lo < $hi) {   // record pertama dengan ts >= $p
            $mid = intdiv($lo + $hi, 2);
            if ($rows[$mid]['ts'] < $p) $lo = $mid + 1;
            else $hi = $mid;
        }
        if ($lo < $n) $keep[$lo] = true;
        $last = $lo < $n && $rows[$lo]['ts'] === $p ? $lo : $lo - 1;   // record terakhir dengan ts <= $p
        for ($j = $lo; $j + 1 < $n && $rows[$j + 1]['ts'] === $p; $j++) $last = $j + 1;
        if ($last >= 0) $keep[$last] = true;
    }
    // Record dibuang hanya bila record sesudahnya masih dalam LOG_THIN_SPACING_SEC dari record terakhir yang disimpan
    $last = $rows[0]['ts'];
    for ($i = 1; $i < $n - 1; $i++) {
        if (!$keep[$i]) {
            $moving = $rows[$i]['speed'] > LOG_THIN_MOVING_KMH && $rows[$i]['ts'] - $last >= LOG_THIN_MOVING_SEC;
            $keep[$i] = $moving || $rows[$i + 1]['ts'] - $last > LOG_THIN_SPACING_SEC;
        }
        if ($keep[$i]) $last = $rows[$i]['ts'];
    }
    return $keep;
}

/** Rentang tiap status & tanpa data, dengan aturan yang sama seperti telemetryRanges / telemetryStats */
function statusCoverage(array $rows): array
{
    $out = ['NODATA' => []];
    for ($i = 0, $n = count($rows); $i < $n; $i++) {
        $a = $rows[$i]['ts'];
        $next = $i + 1 < $n ? $rows[$i + 1]['ts'] : $a + OPS_STATUS_GAP_SEC;
        $hold = min($next, $a + OPS_STATUS_GAP_SEC);
        $out[$rows[$i]['status']][] = [$a, $hold];
        if ($next > $hold) $out['NODATA'][] = [$hold, $next];
    }
    ksort($out);
    return array_map('rangesUnion', $out);
}

/** Work & Idle dalam [$from, $to] dengan aturan yang sama seperti telemetryStats (lib/ops.php) */
function windowStats(array $rows, int $from, int $to): array
{
    $work = $idle = 0;
    $prevTs = $from;
    $prevSt = null;
    foreach ($rows as $r) {
        if ($r['ts'] < $from || $r['ts'] > $to) continue;
        if ($prevSt === 'WORK') $work += min($r['ts'] - $prevTs, OPS_STATUS_GAP_SEC);
        if ($prevSt === 'IDLE') $idle += min($r['ts'] - $prevTs, OPS_STATUS_GAP_SEC);
        $prevTs = $r['ts'];
        $prevSt = $r['status'];
    }
    if ($prevSt === 'WORK') $work += min(max(0, $to - $prevTs), OPS_STATUS_GAP_SEC);
    if ($prevSt === 'IDLE') $idle += min(max(0, $to - $prevTs), OPS_STATUS_GAP_SEC);
    return [$work, $idle];
}

/** Sidik isi satu kelompok record: jumlah & SHA-1 dari "id:hash" berurutan */
function archiveFingerprint(array $idHashes): array
{
    $ctx = hash_init('sha1');
    foreach ($idHashes as [$id, $hex]) hash_update($ctx, $id . ':' . strtoupper($hex) . "\n");
    return ['n' => count($idHashes), 'sha1' => hash_final($ctx)];
}

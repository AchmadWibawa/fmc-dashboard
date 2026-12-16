<?php
/**
 * Logika bersama HM & sesi operator.
 * Dipakai oleh: server/listener.php, server/session_guard.php, server/backfill_hm.php, api/operations.php
 */

const OPS_STATUS_GAP_SEC     = 600;      // status telemetri dianggap berlaku maks 10 menit sejak record terakhir
const OPS_VIOLATION_STALE    = 1800;     // pelanggaran tanpa data 30 menit → ditutup otomatis
const OPS_OVERTIME_MAX_SEC   = 4 * 3600; // check-in di luar jam shift: batas sesi sebelum ditutup otomatis
const OPS_HM_TOLERANCE_SEC   = 900;      // selisih HM vs durasi mesin hidup yang masih diterima
const OPS_HM_TOLERANCE_RATIO = 0.2;

/**
 * HM unit = I/O 449 (Ignition On Counter) + offset kalibrasi.
 * devices.hm_total_sec selalu = 449 terakhir + offset, jadi HM cukup bertambah sebesar kenaikan 449.
 * - Record pertama yang membawa 449 (lastCounter null): HM ikut nilai 449 penuh (offset awal 0).
 * - Record tanpa 449: HM tidak berubah.
 * - 449 turun (device reset / ganti unit): HM tetap lanjut dari nilai terakhir (offset menyesuaikan),
 *   kejadian dicatat sebagai event agar tercatat di riwayat kalibrasi.
 * - 449 melonjak melebihi waktu berlalu (mis. counter di-set via konfigurator): tetap diikuti, dicatat sebagai event.
 * Return ['delta' => detik, 'event' => ?string]
 */
function hmStep(?int $lastCounter, ?int $lastTs, ?int $counter, int $ts): array
{
    if ($counter === null) return ['delta' => 0, 'event' => null];
    if ($lastCounter === null) return ['delta' => $counter, 'event' => null];

    if ($counter < $lastCounter) {
        return ['delta' => 0, 'event' => sprintf('Auto: I/O 449 turun dari %d ke %d detik (reset device). HM dilanjutkan, offset disesuaikan.', $lastCounter, $counter)];
    }
    $d = $counter - $lastCounter;
    $gap = $lastTs !== null ? $ts - $lastTs : null;
    if ($gap !== null && $gap >= 0 && $d > $gap + 120) {
        return ['delta' => $d, 'event' => sprintf('Auto: I/O 449 melonjak +%.2f jam dalam %d menit (counter diubah di device?).', $d / 3600, intdiv($gap, 60))];
    }
    return ['delta' => $d, 'event' => null];
}

/**
 * Engine hours harian (detik) pada sebuah record = akumulasi WORK + IDLE sejak 00:00 hari itu.
 * Status record sebelumnya dianggap berlaku sampai record ini (maks OPS_STATUS_GAP_SEC), sama dengan dashboard.
 * $prev = ['gps_time' => ..., 'status_label' => ..., 'engine_hours_sec' => ...] atau null
 */
function engineDayStep(?array $prev, int $ts): int
{
    if (!$prev) return 0;
    $prevTs = strtotime($prev['gps_time']);
    $on = in_array($prev['status_label'], ['WORK', 'IDLE'], true);
    if (date('Y-m-d', $prevTs) === date('Y-m-d', $ts)) {
        return (int)$prev['engine_hours_sec'] + ($on ? min(max(0, $ts - $prevTs), OPS_STATUS_GAP_SEC) : 0);
    }
    $dayStart = strtotime(date('Y-m-d 00:00:00', $ts));
    return $on ? max(0, min($ts, $prevTs + OPS_STATUS_GAP_SEC) - $dayStart) : 0;
}

function logHmEvent(PDO $pdo, int $deviceId, int $hmSec, string $reason, string $at): void
{
    $pdo->prepare("INSERT INTO hm_adjustments (device_id, hm_before_sec, hm_after_sec, reason, adjusted_by, adjusted_at) VALUES (?, ?, ?, ?, 'SISTEM', ?)")
        ->execute([$deviceId, $hmSec, $hmSec, mb_substr($reason, 0, 255), $at]);
}

/**
 * Status unit dari satu record AVL.
 *  Ignition (I/O 239) = sumber ignition di configurator → DIN1 ke alternator (D+/L): ON hanya saat mesin hidup.
 *  Sumber kerja ($workSource):
 *   - MOVEMENT : I/O 240 Movement dari akselerometer bawaan FMC920 (default)
 *   - DIN2     : I/O 2 dari pressure switch hidrolik (AIN1 dikonfigurasi sebagai DIN2);
 *                bila record tidak membawa I/O 2, kembali ke MOVEMENT
 *  Travel (kecepatan > 3 km/j) selalu dihitung WORK.
 */
function classifyStatus(array $io, int $speed, string $workSource): array
{
    $ignition = isset($io[239]) ? (int)$io[239] : ($speed > 3 ? 1 : 0);
    $movement = isset($io[240]) ? (int)$io[240] : 0;
    $din2 = isset($io[2]) ? (int)$io[2] : null;

    if ($ignition === 0) {
        $status = 'OFF';
    } else {
        $working = ($workSource === 'DIN2' && $din2 !== null) ? ($din2 === 1) : ($movement === 1);
        $status = ($working || $speed > 3) ? 'WORK' : 'IDLE';
    }
    return ['ignition' => $ignition, 'movement' => $movement, 'status' => $status];
}

const OPS_WORK_SOURCES = ['MOVEMENT', 'DIN2'];

function opsSettings(PDO $pdo): array
{
    $s = ['work_start' => '08:00', 'work_end' => '16:00', 'checkout_grace_min' => '60', 'work_source' => 'MOVEMENT'];
    foreach ($pdo->query("SELECT setting_key, setting_value FROM app_settings")->fetchAll() as $r) {
        $s[$r['setting_key']] = $r['setting_value'];
    }
    return $s;
}

/** Batas waktu sesi ACTIVE harus sudah check-out (unix ts) */
function sessionCutoffTs(array $settings, int $checkInTs): int
{
    $d = date('Y-m-d', $checkInTs);
    $start = strtotime("$d {$settings['work_start']}:00");
    $end = strtotime("$d {$settings['work_end']}:00");
    if ($end <= $start) {
        $end += 86400;                                   // shift malam
        if ($end - 86400 > $checkInTs) $end -= 86400;    // check-in dini hari = shift kemarin
    }
    if ($checkInTs >= $end) $end = $checkInTs + OPS_OVERTIME_MAX_SEC; // lembur di luar shift
    return $end + 60 * max(0, (int)$settings['checkout_grace_min']);
}

function deviceHmNow(PDO $pdo, int $deviceId): int
{
    $st = $pdo->prepare("SELECT hm_total_sec FROM devices WHERE id = ?");
    $st->execute([$deviceId]);
    return (int)$st->fetchColumn();
}

/** HM kumulatif unit pada waktu tertentu (record terakhir sebelum/sama dengan waktu itu) */
function hmAt(PDO $pdo, int $deviceId, string $at): int
{
    $st = $pdo->prepare("
        SELECT hm_total_sec FROM telemetry_logs
        WHERE device_id = ? AND gps_time <= ? AND hm_total_sec IS NOT NULL
        ORDER BY gps_time DESC, id DESC LIMIT 1
    ");
    $st->execute([$deviceId, $at]);
    $v = $st->fetchColumn();
    return $v === false ? deviceHmNow($pdo, $deviceId) : (int)$v;
}

/** Durasi WORK & IDLE dari status telemetri dalam rentang waktu */
function telemetryStats(PDO $pdo, int $deviceId, string $from, string $to): array
{
    $q = $pdo->prepare("
        SELECT gps_time, status_label FROM telemetry_logs
        WHERE device_id = ? AND gps_time BETWEEN ? AND ?
        ORDER BY gps_time ASC, id ASC
    ");
    $q->execute([$deviceId, $from, $to]);
    $work = 0;
    $idle = 0;
    $prevTs = strtotime($from);
    $prevSt = null;
    foreach ($q->fetchAll() as $pt) {
        $ts = strtotime($pt['gps_time']);
        if ($prevSt === 'WORK') $work += min($ts - $prevTs, OPS_STATUS_GAP_SEC);
        if ($prevSt === 'IDLE') $idle += min($ts - $prevTs, OPS_STATUS_GAP_SEC);
        $prevTs = $ts;
        $prevSt = $pt['status_label'];
    }
    $endTs = strtotime($to);
    if ($prevSt === 'WORK') $work += min(max(0, $endTs - $prevTs), OPS_STATUS_GAP_SEC);
    if ($prevSt === 'IDLE') $idle += min(max(0, $endTs - $prevTs), OPS_STATUS_GAP_SEC);
    return ['work_sec' => $work, 'idle_sec' => $idle];
}

/**
 * Terbitkan timesheet untuk satu sesi. $checkOutAt = null berarti operator tidak check-out.
 * Status VALID otomatis diturunkan ke BLOCKED_HM bila HM tidak sesuai durasi mesin hidup.
 */
function issueTimesheet(PDO $pdo, array $sess, string $endAt, ?string $checkOutAt, int $hmEnd, string $valStatus, string $valNote): array
{
    $dId = (int)$sess['device_id'];
    $hmStart = (int)($sess['hm_start_sec'] ?? 0);
    if ($hmEnd < $hmStart) $hmEnd = $hmStart;
    $hmDelta = $hmEnd - $hmStart;
    $stats = telemetryStats($pdo, $dId, $sess['check_in_at'], $endAt);
    $engineOn = $stats['work_sec'] + $stats['idle_sec'];

    if ($valStatus === 'VALID') {
        $diff = abs($hmDelta - $engineOn);
        if ($diff > OPS_HM_TOLERANCE_SEC && $diff > OPS_HM_TOLERANCE_RATIO * max($hmDelta, $engineOn)) {
            $valStatus = 'BLOCKED_HM';
            $valNote = sprintf('HM unit (+%.2f j) tidak sesuai durasi mesin hidup telemetri (%.2f j)', $hmDelta / 3600, $engineOn / 3600);
        }
    }

    $pdo->prepare("UPDATE operator_sessions SET hm_end_sec = ?, work_sec = ?, idle_sec = ? WHERE id = ?")
        ->execute([$hmEnd, $stats['work_sec'], $stats['idle_sec'], $sess['id']]);

    $pdo->prepare("
        INSERT INTO timesheets
        (session_id, timesheet_date, device_id, operator_code, operator_name, check_in_at, check_out_at,
         hm_start_sec, hm_end_sec, hm_delta_sec, work_sec, idle_sec, validation_status, validation_note, approval_status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'DRAFT')
        ON DUPLICATE KEY UPDATE id = id
    ")->execute([
        $sess['id'], date('Y-m-d', strtotime($sess['check_in_at'])), $dId, $sess['operator_code'], $sess['operator_name'],
        $sess['check_in_at'], $checkOutAt, $hmStart, $hmEnd, $hmDelta, $stats['work_sec'], $stats['idle_sec'], $valStatus, $valNote,
    ]);

    return ['hm_start_sec' => $hmStart, 'hm_end_sec' => $hmEnd, 'hm_delta_sec' => $hmDelta,
            'work_sec' => $stats['work_sec'], 'idle_sec' => $stats['idle_sec'],
            'validation_status' => $valStatus, 'validation_note' => $valNote];
}

/** Tutup interval pemakaian tanpa check-in & terbitkan timesheet terblokir */
function closeViolation(PDO $pdo, array $viol, string $endAt, ?int $hmEnd = null): void
{
    if (strtotime($endAt) < strtotime($viol['check_in_at'])) $endAt = $viol['check_in_at'];
    $hmEnd = $hmEnd ?? hmAt($pdo, (int)$viol['device_id'], $endAt);
    $pdo->prepare("UPDATE operator_sessions SET check_out_at = ? WHERE id = ? AND check_out_at IS NULL")
        ->execute([$endAt, $viol['id']]);
    issueTimesheet($pdo, $viol, $endAt, $endAt, $hmEnd, 'BLOCKED_NO_CHECKIN',
        'Unit dioperasikan tanpa Check-In barcode (' . $viol['check_in_at'] . ' s/d ' . $endAt . ')');
}

/** Sesi pelanggaran yang masih terbuka pada unit */
function openViolation(PDO $pdo, int $deviceId, bool $lock = false): ?array
{
    $st = $pdo->prepare("
        SELECT * FROM operator_sessions
        WHERE device_id = ? AND status = 'UNASSIGNED_VIOLATION' AND check_out_at IS NULL
        ORDER BY id DESC LIMIT 1" . ($lock ? " FOR UPDATE" : ""));
    $st->execute([$deviceId]);
    return $st->fetch() ?: null;
}

/**
 * Job penjaga (dipanggil listener tiap menit, endpoint timesheet, atau CLI):
 * 1. Sesi ACTIVE yang melewati jam shift + toleransi → INVALID_NO_CHECKOUT + timesheet BLOCKED_NO_CHECKOUT
 * 2. Pelanggaran terbuka yang unitnya sudah mati / tidak kirim data / sudah ada check-in → ditutup
 * Return jumlah sesi yang ditutup.
 */
function runSessionGuard(PDO $pdo): int
{
    $settings = opsSettings($pdo);
    $closed = 0;
    $now = time();

    $active = $pdo->query("SELECT id, check_in_at FROM operator_sessions WHERE status = 'ACTIVE' AND check_out_at IS NULL")->fetchAll();
    foreach ($active as $a) {
        $cutoff = sessionCutoffTs($settings, strtotime($a['check_in_at']));
        if ($now < $cutoff) continue;

        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT * FROM operator_sessions WHERE id = ? AND status = 'ACTIVE' AND check_out_at IS NULL FOR UPDATE");
            $st->execute([$a['id']]);
            if ($sess = $st->fetch()) {
                $cutoffAt = date('Y-m-d H:i:s', $cutoff);
                $pdo->prepare("UPDATE operator_sessions SET status = 'INVALID_NO_CHECKOUT', check_out_at = ?, notes = ? WHERE id = ?")
                    ->execute([$cutoffAt, 'Ditutup otomatis sistem: operator tidak Check-Out', $sess['id']]);
                issueTimesheet($pdo, $sess, $cutoffAt, null, hmAt($pdo, (int)$sess['device_id'], $cutoffAt), 'BLOCKED_NO_CHECKOUT',
                    "Operator tidak Check-Out. Sesi ditutup otomatis pada $cutoffAt (jam kerja + toleransi {$settings['checkout_grace_min']} mnt)");
                $closed++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    $viols = $pdo->query("SELECT * FROM operator_sessions WHERE status = 'UNASSIGNED_VIOLATION' AND check_out_at IS NULL")->fetchAll();
    foreach ($viols as $v) {
        $dId = (int)$v['device_id'];
        $cands = [];

        $q = $pdo->prepare("SELECT MIN(gps_time) FROM telemetry_logs WHERE device_id = ? AND gps_time > ? AND status_label = 'OFF'");
        $q->execute([$dId, $v['check_in_at']]);
        if ($t = $q->fetchColumn()) $cands[] = $t;

        $q = $pdo->prepare("SELECT MIN(check_in_at) FROM operator_sessions WHERE device_id = ? AND id <> ? AND status <> 'UNASSIGNED_VIOLATION' AND check_in_at >= ?");
        $q->execute([$dId, $v['id'], $v['check_in_at']]);
        if ($t = $q->fetchColumn()) $cands[] = $t;

        $q = $pdo->prepare("SELECT MAX(gps_time) FROM telemetry_logs WHERE device_id = ?");
        $q->execute([$dId]);
        $last = $q->fetchColumn();
        if ($last && $now - strtotime($last) > OPS_VIOLATION_STALE) $cands[] = $last;

        if (!$cands) continue;
        usort($cands, fn($a, $b) => strtotime($a) <=> strtotime($b));

        $pdo->beginTransaction();
        try {
            closeViolation($pdo, $v, $cands[0]);
            $pdo->commit();
            $closed++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
    return $closed;
}

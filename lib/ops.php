<?php
/**
 * Logika bersama HM & sesi operator.
 * Dipakai oleh: lib/ingest.php, server/*.php, api/operations.php, api/settings.php, api/devices.php
 */

const OPS_STATUS_GAP_SEC     = 600;      // status telemetri dianggap berlaku maks 10 menit sejak record terakhir
const OPS_VIOLATION_STALE    = 1800;     // pelanggaran tanpa data 30 menit → ditutup otomatis
const OPS_OVERTIME_MAX_SEC   = 4 * 3600; // check-in di luar jam shift: batas sesi sebelum ditutup otomatis
const OPS_HM_TOLERANCE_SEC   = 900;      // selisih HM vs durasi mesin hidup yang masih diterima
const OPS_HM_TOLERANCE_RATIO = 0.2;
const OPS_RECALC_QUIET_SEC   = 60;       // hitung ulang setelah kiriman data terlambat berhenti selama ini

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
 *  Sumber kerja ($workSource, dipilih per unit di devices.work_source):
 *   - MOVEMENT : I/O 240 Movement dari akselerometer bawaan FMC920 (default)
 *   - DIN2     : I/O 2 dari pressure switch hidrolik (AIN1 dikonfigurasi sebagai DIN2);
 *                bila record tidak membawa I/O 2, kembali ke MOVEMENT
 *   - MOVE_OR_DIN2 : bergerak ATAU DIN2 aktif (truk: pompa / PTO menyala saat unit diam)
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
        if ($workSource === 'MOVE_OR_DIN2' && $din2 === 1) $working = true;
        $status = ($working || $speed > 3) ? 'WORK' : 'IDLE';
    }
    return ['ignition' => $ignition, 'movement' => $movement, 'status' => $status];
}

const OPS_WORK_SOURCES = ['MOVEMENT', 'DIN2', 'MOVE_OR_DIN2'];
const OPS_CATEGORIES = ['SITE', 'LUAR_SITE'];
const OPS_TRIP_MAX_HOURS = 336;          // batas tertinggi yang boleh diisi untuk satu perjalanan (14 hari)

function opsSettings(PDO $pdo): array
{
    $s = ['work_start' => '08:00', 'work_end' => '16:00', 'checkout_grace_min' => '60', 'timezone' => APP_TIMEZONE_DEFAULT,
          'alert_on_min' => '15', 'alert_off_hours' => '2', 'alert_sleep_hours' => '24',
          'log_keep_months' => '6'];
    foreach ($pdo->query("SELECT setting_key, setting_value FROM app_settings")->fetchAll() as $r) {
        $s[$r['setting_key']] = $r['setting_value'];
    }
    return $s;
}

/**
 * Peringatan unit berhenti mengirim data. Batasnya mengikuti kondisi terakhir:
 * ON (mesin hidup) alert_on_min, OFF alert_off_hours, SLEEP (OFF & device tidur, I/O 200 > 0) alert_sleep_hours.
 * Patokannya kapan device terakhir terhubung, jadi unit yang sedang mengirim data tertunda tidak dianggap berhenti.
 * null = masih wajar, atau unit belum pernah mengirim data.
 */
function silenceAlert(array $settings, ?string $lastStatus, int $sleepMode, ?int $lastSeenTs, int $now): ?array
{
    if ($lastSeenTs === null || $lastStatus === null) return null;
    $mode = $lastStatus !== 'OFF' ? 'ON' : ($sleepMode > 0 ? 'SLEEP' : 'OFF');
    $limit = ['ON' => 60 * (int)$settings['alert_on_min'], 'OFF' => 3600 * (int)$settings['alert_off_hours'], 'SLEEP' => 3600 * (int)$settings['alert_sleep_hours']][$mode];
    $silent = $now - $lastSeenTs;
    if ($silent < $limit) return null;
    return ['mode' => $mode, 'since' => date('Y-m-d H:i:s', $lastSeenTs), 'silent_sec' => $silent];
}

/**
 * Semua unit diam bersamaan → kemungkinan listener / server / jaringannya, bukan alatnya.
 * $units = [['alert' => silenceAlert(), 'silent_sec' => int], ...] hanya unit yang pernah mengirim data.
 */
function allUnitsSilent(array $settings, array $units): bool
{
    if (count($units) < 2 || !array_filter(array_column($units, 'alert'))) return false;
    return min(array_column($units, 'silent_sec')) >= 60 * (int)$settings['alert_on_min'];
}

/** Rentang tanggal terpanjang untuk daftar timesheet, cetak PDF, dan export Excel (sekitar 3 bulan) */
const OPS_REPORT_MAX_DAYS = 92;

/** Pesan bila rentang from..to (Y-m-d, from <= to) terlalu panjang; null = boleh */
function reportRangeError(string $from, string $to): ?string
{
    $days = (int)((strtotime("$to 12:00") - strtotime("$from 12:00")) / 86400) + 1;
    return $days > OPS_REPORT_MAX_DAYS
        ? "Rentang tanggal maksimal " . OPS_REPORT_MAX_DAYS . " hari (dipilih $days hari). Untuk periode lebih panjang, tarik per 3 bulan."
        : null;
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

/** Batas sesi menurut kategori unit: SITE ikut jam kerja, LUAR_SITE ikut batas lama perjalanan unit itu */
function deviceCutoffTs(array $settings, array $dev, int $checkInTs): int
{
    if ($dev['category'] === 'LUAR_SITE') return $checkInTs + 3600 * max(1, (int)$dev['trip_max_hours']);
    return sessionCutoffTs($settings, $checkInTs);
}

function deviceHmNow(PDO $pdo, int $deviceId): int
{
    $st = $pdo->prepare("SELECT hm_total_sec FROM devices WHERE id = ?");
    $st->execute([$deviceId]);
    return (int)$st->fetchColumn();
}

/**
 * Nilai $col pada record terakhir ($last) atau pertama yang memenuhi $when (syarat gps_time).
 * Bila ada beberapa record di detik yang sama: nilai terbesar (terakhir) / terkecil (pertama).
 * Sengaja tidak memakai "ORDER BY gps_time, $col": itu mengurutkan seluruh data unit, bukan sekadar membaca ujung indeks.
 */
function edgeRecord(PDO $pdo, int $deviceId, string $col, string $when, array $params, bool $last = true): ?array
{
    [$dir, $pick] = $last ? ['DESC', 'MAX'] : ['ASC', 'MIN'];
    $st = $pdo->prepare("
        SELECT l.gps_time, $pick(l.$col) AS val
        FROM (SELECT gps_time FROM telemetry_logs WHERE device_id = ? AND $when AND $col IS NOT NULL ORDER BY gps_time $dir LIMIT 1) e
        JOIN telemetry_logs l ON l.device_id = ? AND l.gps_time = e.gps_time
        GROUP BY l.gps_time
    ");
    $st->execute([$deviceId, ...$params, $deviceId]);
    return $st->fetch() ?: null;
}

/**
 * HM kumulatif unit pada waktu tertentu: record terakhir sebelum/sama dengan waktu itu,
 * atau angka kalibrasi manual bila kalibrasi dilakukan sesudah record tersebut. null = belum ada data.
 */
function hmAt(PDO $pdo, int $deviceId, string $at): ?int
{
    $row = edgeRecord($pdo, $deviceId, 'hm_total_sec', 'gps_time <= ?', [$at]);

    $st = $pdo->prepare("
        SELECT hm_after_sec FROM hm_adjustments
        WHERE device_id = ? AND adjusted_by <> 'SISTEM' AND adjusted_at <= ? AND adjusted_at > ?
        ORDER BY adjusted_at DESC, id DESC LIMIT 1
    ");
    $st->execute([$deviceId, $at, $row ? $row['gps_time'] : '1000-01-01 00:00:00']);
    $adj = $st->fetchColumn();
    if ($adj !== false) return (int)$adj;
    return $row ? (int)$row['val'] : null;
}

/** HM awal & akhir sebuah rentang. $fallback dipakai bila belum ada telemetri sama sekali. */
function hmRange(PDO $pdo, int $deviceId, string $from, string $to, int $fallback): array
{
    $start = hmAt($pdo, $deviceId, $from);
    if ($start === null) { // unit baru: data pertama masuk sesudah rentang dimulai
        $first = edgeRecord($pdo, $deviceId, 'hm_total_sec', 'gps_time BETWEEN ? AND ?', [$from, $to], false);
        $start = $first ? (int)$first['val'] : $fallback;
    }
    return [$start, max($start, hmAt($pdo, $deviceId, $to) ?? $start)];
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
 * Apakah data device sudah mencakup sampai $endTs? Ya bila ada record pada/sesudah waktu itu,
 * atau mesin sudah OFF pada record terakhir yang masih baru (OFF: HM & Work/Idle tidak bertambah lagi).
 */
function dataCovers(?int $lastTs, ?string $lastStatus, int $endTs): bool
{
    if ($lastTs === null) return false;
    return $lastTs >= $endTs || ($lastStatus === 'OFF' && $endTs - $lastTs <= OPS_STATUS_GAP_SEC);
}

/** null = data sudah lengkap sampai $endAt; selain itu keterangan kenapa harus menunggu */
function missingDataNote(PDO $pdo, int $deviceId, string $endAt): ?string
{
    $st = $pdo->prepare("SELECT gps_time, status_label FROM telemetry_logs WHERE device_id = ? ORDER BY gps_time DESC, id DESC LIMIT 1");
    $st->execute([$deviceId]);
    $last = $st->fetch() ?: null;
    if (dataCovers($last ? strtotime($last['gps_time']) : null, $last['status_label'] ?? null, strtotime($endAt))) return null;
    return ($last ? "Data device baru sampai {$last['gps_time']}" : 'Device belum pernah mengirim data')
        . '. HM/Work/Idle dihitung ulang otomatis setelah data masuk.';
}

/** Validasi timesheet yang check-in & check-out-nya lengkap. Return [status, catatan] */
function evaluateTimesheet(int $hmDelta, int $engineOn, ?string $missing): array
{
    if ($missing !== null) return ['WAITING_DATA', $missing];
    $diff = abs($hmDelta - $engineOn);
    if ($diff > OPS_HM_TOLERANCE_SEC && $diff > OPS_HM_TOLERANCE_RATIO * max($hmDelta, $engineOn)) {
        return ['BLOCKED_HM', sprintf('HM unit (+%.2f j) tidak sesuai durasi mesin hidup telemetri (%.2f j)', $hmDelta / 3600, $engineOn / 3600)];
    }
    return ['VALID', 'Sesi lengkap & HM terverifikasi'];
}

/**
 * Terbitkan timesheet untuk satu sesi. $checkOutAt = null berarti operator tidak check-out.
 * $blocked = [status, catatan] untuk sesi terblokir; null = sesi lengkap, divalidasi dari HM & data device.
 */
function issueTimesheet(PDO $pdo, array $sess, string $endAt, ?string $checkOutAt, ?array $blocked = null): array
{
    $dId = (int)$sess['device_id'];
    [$hmStart, $hmEnd] = hmRange($pdo, $dId, $sess['check_in_at'], $endAt, (int)($sess['hm_start_sec'] ?? 0));
    $hmDelta = $hmEnd - $hmStart;
    $stats = telemetryStats($pdo, $dId, $sess['check_in_at'], $endAt);
    [$valStatus, $valNote] = $blocked
        ?? evaluateTimesheet($hmDelta, $stats['work_sec'] + $stats['idle_sec'], missingDataNote($pdo, $dId, $endAt));

    $pdo->prepare("UPDATE operator_sessions SET hm_start_sec = ?, hm_end_sec = ?, work_sec = ?, idle_sec = ? WHERE id = ?")
        ->execute([$hmStart, $hmEnd, $stats['work_sec'], $stats['idle_sec'], $sess['id']]);

    $st = $pdo->prepare("SELECT category FROM devices WHERE id = ?");
    $st->execute([$dId]);
    $category = $st->fetchColumn();

    $pdo->prepare("
        INSERT INTO timesheets
        (session_id, timesheet_date, device_id, operator_code, operator_name, check_in_at, check_out_at,
         hm_start_sec, hm_end_sec, hm_delta_sec, work_sec, idle_sec, validation_status, validation_note, category, is_trip, approval_status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'DRAFT')
        ON DUPLICATE KEY UPDATE id = id
    ")->execute([
        $sess['id'], date('Y-m-d', strtotime($sess['check_in_at'])), $dId, $sess['operator_code'], $sess['operator_name'],
        $sess['check_in_at'], $checkOutAt, $hmStart, $hmEnd, $hmDelta, $stats['work_sec'], $stats['idle_sec'], $valStatus, $valNote,
        $category, (int)($category === 'LUAR_SITE' && $sess['operator_code'] !== 'UNASSIGNED'),
    ]);

    return ['hm_start_sec' => $hmStart, 'hm_end_sec' => $hmEnd, 'hm_delta_sec' => $hmDelta,
            'work_sec' => $stats['work_sec'], 'idle_sec' => $stats['idle_sec'],
            'validation_status' => $valStatus, 'validation_note' => $valNote];
}

/** Hitung ulang angka & validasi satu timesheet DRAFT dari telemetri terbaru. Yang sudah di-ACC tidak disentuh. */
function refreshDraftTimesheet(PDO $pdo, int $timesheetId): void
{
    $st = $pdo->prepare("
        SELECT t.*, s.check_in_at AS s_in, s.check_out_at AS s_out, s.hm_start_sec AS s_hm
        FROM timesheets t JOIN operator_sessions s ON s.id = t.session_id
        WHERE t.id = ? AND t.approval_status = 'DRAFT' FOR UPDATE
    ");
    $st->execute([$timesheetId]);
    $t = $st->fetch();
    $end = $t ? ($t['check_out_at'] ?? $t['s_out']) : null;
    if (!$end) return;
    $dId = (int)$t['device_id'];

    [$hmStart, $hmEnd] = hmRange($pdo, $dId, $t['check_in_at'], $end, (int)$t['hm_start_sec']);
    $stats = telemetryStats($pdo, $dId, $t['check_in_at'], $end);
    $status = $t['validation_status'];
    $note = $t['validation_note'];

    if (in_array($status, ['VALID', 'BLOCKED_HM', 'WAITING_DATA'], true)) {
        $missing = missingDataNote($pdo, $dId, $end);
        if ($t['original_validation_status'] !== null) {
            // Sudah dikoreksi SPV: keputusan & catatannya dipertahankan, hanya menunggu datanya lengkap
            if ($status === 'WAITING_DATA' && $missing === null) $status = 'VALID';
        } else {
            [$status, $newNote] = evaluateTimesheet($hmEnd - $hmStart, $stats['work_sec'] + $stats['idle_sec'], $missing);
            // Catatan penggabungan pra-scan tetap disimpan selama timesheet-nya valid
            if ($status !== 'VALID' || $t['corrected_at'] === null) $note = $newNote;
        }
    }
    $pdo->prepare("UPDATE timesheets SET hm_start_sec = ?, hm_end_sec = ?, hm_delta_sec = ?, work_sec = ?, idle_sec = ?, validation_status = ?, validation_note = ?, daily_detail = NULL WHERE id = ?")
        ->execute([$hmStart, $hmEnd, $hmEnd - $hmStart, $stats['work_sec'], $stats['idle_sec'], $status, $note, $timesheetId]);

    // Angka sesi memakai rentang scan aslinya (bisa berbeda dari timesheet gabungan / koreksi)
    [$sStart, $sEnd] = hmRange($pdo, $dId, $t['s_in'], $t['s_out'], (int)$t['s_hm']);
    $sStats = telemetryStats($pdo, $dId, $t['s_in'], $t['s_out']);
    $pdo->prepare("UPDATE operator_sessions SET hm_start_sec = ?, hm_end_sec = ?, work_sec = ?, idle_sec = ? WHERE id = ?")
        ->execute([$sStart, $sEnd, $sStats['work_sec'], $sStats['idle_sec'], $t['session_id']]);
}

/** Tutup interval pemakaian tanpa check-in & terbitkan timesheet terblokir */
function closeViolation(PDO $pdo, array $viol, string $endAt): void
{
    if (strtotime($endAt) < strtotime($viol['check_in_at'])) $endAt = $viol['check_in_at'];
    $pdo->prepare("UPDATE operator_sessions SET check_out_at = ? WHERE id = ? AND check_out_at IS NULL")
        ->execute([$endAt, $viol['id']]);
    issueTimesheet($pdo, $viol, $endAt, $endAt, ['BLOCKED_NO_CHECKIN',
        'Unit dioperasikan tanpa Check-In barcode (' . $viol['check_in_at'] . ' s/d ' . $endAt . ')']);
}

/** Buka interval pemakaian tanpa check-in. Return baris sesinya. */
function startViolation(PDO $pdo, int $deviceId, string $at, int $hmSec): array
{
    $pdo->prepare("
        INSERT INTO operator_sessions (device_id, operator_code, operator_name, check_in_at, hm_start_sec, status, notes)
        VALUES (?, 'UNASSIGNED', 'Tanpa Check-In Barcode', ?, ?, 'UNASSIGNED_VIOLATION', 'Terdeteksi unit aktif tanpa sesi check-in')
    ")->execute([$deviceId, $at, $hmSec]);
    return ['id' => (int)$pdo->lastInsertId(), 'device_id' => $deviceId, 'operator_code' => 'UNASSIGNED',
            'operator_name' => 'Tanpa Check-In Barcode', 'check_in_at' => $at, 'hm_start_sec' => $hmSec];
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

/** Rentang [mulai, selesai|null] sesi operator (bukan pelanggaran) yang menyentuh waktu >= $from */
function operatorCovers(PDO $pdo, int $deviceId, string $from): array
{
    $st = $pdo->prepare("SELECT check_in_at, check_out_at FROM operator_sessions
                         WHERE device_id = ? AND status <> 'UNASSIGNED_VIOLATION' AND (check_out_at IS NULL OR check_out_at >= ?)");
    $st->execute([$deviceId, $from]);
    return array_map(fn($r) => [strtotime($r['check_in_at']), $r['check_out_at'] ? strtotime($r['check_out_at']) : null], $st->fetchAll());
}

function isCovered(array $covers, int $ts): bool
{
    foreach ($covers as [$in, $out]) {
        if ($in <= $ts && ($out === null || $out >= $ts)) return true;
    }
    return false;
}

/** Awal sesi operator pertama dalam ($after, $until], null bila tidak ada */
function firstCoverStart(array $covers, int $after, int $until): ?int
{
    $starts = array_filter(array_column($covers, 0), fn($in) => $in > $after && $in <= $until);
    return $starts ? min($starts) : null;
}

/**
 * Interval pemakaian tanpa check-in dari deretan record. Penentunya jam kejadian (gps_time), bukan jam data diterima.
 * $points = [[ts, status], ...] urut waktu; $covers = rentang sesi operator.
 * Return [[mulai, selesai|null], ...]; selesai null = masih berjalan pada record terakhir.
 */
function violationIntervals(array $points, array $covers): array
{
    $out = [];
    $open = null;
    $prev = null;
    foreach ($points as [$ts, $status]) {
        $on = $status !== 'OFF';
        if ($open !== null) {
            $ends = [];
            if ($ts - $prev > OPS_VIOLATION_STALE) $ends[] = $prev;
            if (($c = firstCoverStart($covers, $open, $ts)) !== null) $ends[] = $c;
            if (!$on) $ends[] = $ts;
            if ($ends) {
                $out[] = [$open, min($ends)];
                $open = null;
            }
        }
        if ($open === null && $on && !isCovered($covers, $ts)) $open = $ts;
        $prev = $ts;
    }
    if ($open !== null) $out[] = [$open, null];
    return $out;
}

/** Tandai unit untuk dihitung ulang mulai $from (dikerjakan runSessionGuard setelah kiriman data tenang) */
function markRecalc(PDO $pdo, int $deviceId, string $from): void
{
    $pdo->prepare("UPDATE devices SET recalc_from = LEAST(COALESCE(recalc_from, ?), ?), recalc_marked_at = NOW() WHERE id = ?")
        ->execute([$from, $from, $deviceId]);
}

/** Ada data terlambat yang belum selesai dihitung & menyentuh rentang sampai $endAt? */
function recalcPending(PDO $pdo, int $deviceId, ?string $endAt): bool
{
    $st = $pdo->prepare("SELECT recalc_from FROM devices WHERE id = ?");
    $st->execute([$deviceId]);
    $from = $st->fetchColumn();
    return $from && ($endAt === null || $from <= $endAt);
}

/**
 * Hitung ulang HM & engine hours per record sesuai urutan waktu kejadian, mulai $from (null = semua data).
 * Kalibrasi manual diterapkan pada waktunya; event otomatis (SISTEM) dibuat ulang.
 * Return ['records' => jumlah, 'events' => jumlah event, 'hm' => HM terakhir]
 */
function rebuildHm(PDO $pdo, int $deviceId, ?string $from = null): array
{
    $total = 0;
    $lastCounter = null;
    $lastTs = null;
    $lastIgn = null;
    $prev = null;
    $since = '1000-01-01 00:00:00';

    if ($from !== null) {
        // Lanjutkan dari record terakhir sebelum $from yang HM-nya sudah dihitung
        if ($seed = edgeRecord($pdo, $deviceId, 'hm_total_sec', 'gps_time < ?', [$from])) {
            $since = $seed['gps_time'];
            $total = (int)$seed['val'];
            $pdo->prepare("UPDATE telemetry_logs SET hm_total_sec = ? WHERE device_id = ? AND gps_time = ? AND hm_total_sec IS NULL")
                ->execute([$total, $deviceId, $since]);
            $c = edgeRecord($pdo, $deviceId, 'ignition_counter_sec', 'gps_time <= ?', [$since]);
            $lastCounter = $c ? (int)$c['val'] : null;
            $q = $pdo->prepare("SELECT gps_time, status_label, engine_hours_sec, ignition FROM telemetry_logs WHERE device_id = ? AND gps_time = ?
                                ORDER BY ignition_counter_sec DESC, id DESC LIMIT 1");
            $q->execute([$deviceId, $since]);
            $prev = $q->fetch();
            $lastTs = strtotime($since);
            $lastIgn = (int)$prev['ignition'];
        }
    }

    $pdo->prepare("DELETE FROM hm_adjustments WHERE device_id = ? AND adjusted_by = 'SISTEM' AND adjusted_at > ?")->execute([$deviceId, $since]);
    $q = $pdo->prepare("SELECT adjusted_at, hm_after_sec, reason LIKE 'RESET KALIBRASI%' AS is_reset FROM hm_adjustments
                        WHERE device_id = ? AND adjusted_at > ? ORDER BY adjusted_at ASC, id ASC");
    $q->execute([$deviceId, $since]);
    $adjs = $q->fetchAll();
    // Reset kalibrasi = offset 0 → HM = I/O 449 saat itu; kalibrasi biasa = set HM ke angka meter fisik
    $applyAdj = function (array $a) use (&$total, &$lastCounter) {
        $total = ($a['is_reset'] && $lastCounter !== null) ? $lastCounter : (int)$a['hm_after_sec'];
    };

    // Ditulis per kelompok: data tertunda 2 hari bisa belasan ribu record
    $changes = [];
    $flush = function () use ($pdo, &$changes) {
        if (!$changes) return;
        $pdo->exec("UPDATE telemetry_logs l JOIN (VALUES " . implode(',', $changes) . ") v (id, hm, engine) ON v.id = l.id
                    SET l.hm_total_sec = v.hm, l.engine_hours_sec = v.engine");
        $changes = [];
    };
    // Detik yang sama diurutkan menurut counter agar tidak terbaca sebagai "449 turun"
    $q = $pdo->prepare("SELECT id, gps_time, ignition, status_label, ignition_counter_sec, hm_total_sec, engine_hours_sec FROM telemetry_logs
                        WHERE device_id = ? AND gps_time > ? ORDER BY gps_time ASC, ignition_counter_sec ASC, id ASC");
    $q->execute([$deviceId, $since]);
    $n = 0;
    $events = 0;
    while ($r = $q->fetch()) {
        $ts = strtotime($r['gps_time']);
        while ($adjs && strtotime($adjs[0]['adjusted_at']) <= $ts) $applyAdj(array_shift($adjs));
        $counter = $r['ignition_counter_sec'] !== null ? (int)$r['ignition_counter_sec'] : null;
        $step = hmStep($lastCounter, $lastTs, $counter, $ts);
        $total += $step['delta'];
        if ($step['event']) {
            logHmEvent($pdo, $deviceId, $total, $step['event'], $r['gps_time']);
            $events++;
        }

        $engine = engineDayStep($prev, $ts);
        if ($r['hm_total_sec'] === null || (int)$r['hm_total_sec'] !== $total || (int)$r['engine_hours_sec'] !== $engine) {
            $changes[] = sprintf('ROW(%d,%d,%d)', $r['id'], $total, $engine);
            if (count($changes) >= 500) $flush();
        }
        if ($counter !== null) $lastCounter = $counter;
        $lastTs = $ts;
        $lastIgn = (int)$r['ignition'];
        $prev = ['gps_time' => $r['gps_time'], 'status_label' => $r['status_label'], 'engine_hours_sec' => $engine];
        $n++;
    }
    $flush();
    foreach ($adjs as $a) $applyAdj($a); // kalibrasi setelah record terakhir

    $pdo->prepare("UPDATE devices SET hm_total_sec = ?, hm_last_counter_sec = ?, hm_last_gps_time = ?, hm_last_ignition = ? WHERE id = ?")
        ->execute([$total, $lastCounter, $lastTs !== null ? date('Y-m-d H:i:s', $lastTs) : null, $lastIgn, $deviceId]);
    return ['records' => $n, 'events' => $events, 'hm' => $total];
}

/**
 * Susun ulang pelanggaran "hidup tanpa check-in" mulai $from berdasarkan jam kejadian.
 * Pelanggaran yang sudah dikoreksi SPV / masuk ACC dikunci dan tidak diubah.
 */
function reconcileViolations(PDO $pdo, int $deviceId, string $from): void
{
    // Pelanggaran yang berakhir tepat di record sebelum $from bisa jadi terpotong, jadi ikut disusun ulang
    $q = $pdo->prepare("SELECT MAX(gps_time) FROM telemetry_logs WHERE device_id = ? AND gps_time < ?");
    $q->execute([$deviceId, $from]);
    $p = $q->fetchColumn();
    $touch = ($p && strtotime($from) - strtotime($p) <= OPS_VIOLATION_STALE) ? $p : $from;

    $q = $pdo->prepare("
        SELECT s.*, t.id AS ts_id,
               (t.id IS NULL OR (t.approval_status = 'DRAFT' AND t.corrected_at IS NULL AND t.validation_status = 'BLOCKED_NO_CHECKIN')) AS editable
        FROM operator_sessions s LEFT JOIN timesheets t ON t.session_id = s.id
        WHERE s.device_id = ? AND s.status = 'UNASSIGNED_VIOLATION' AND (s.check_out_at IS NULL OR s.check_out_at >= ?)
        ORDER BY s.check_in_at, s.id FOR UPDATE
    ");
    $q->execute([$deviceId, $touch]);
    $existing = [];
    $locked = [];
    foreach ($q->fetchAll() as $v) {
        if ($v['editable']) {
            $existing[] = $v;
            $from = min($from, $v['check_in_at']);
        } else {
            $locked[] = [strtotime($v['check_in_at']), $v['check_out_at'] ? strtotime($v['check_out_at']) : null];
        }
    }
    $covers = array_merge(operatorCovers($pdo, $deviceId, $from), $locked);

    $q = $pdo->prepare("SELECT gps_time, status_label FROM telemetry_logs WHERE device_id = ? AND gps_time >= ? ORDER BY gps_time ASC, ignition_counter_sec ASC, id ASC");
    $q->execute([$deviceId, $from]);
    $points = [];
    while ($r = $q->fetch()) $points[] = [strtotime($r['gps_time']), $r['status_label']];

    $dropTimesheet = $pdo->prepare("DELETE FROM timesheets WHERE session_id = ?");
    foreach (violationIntervals($points, $covers) as [$startTs, $endTs]) {
        $startAt = date('Y-m-d H:i:s', $startTs);
        $endAt = $endTs !== null ? date('Y-m-d H:i:s', $endTs) : null;
        $viol = null;
        foreach ($existing as $k => $v) {
            if ($v['check_in_at'] === $startAt) {
                $viol = $v;
                unset($existing[$k]);
                break;
            }
        }
        if ($viol && $viol['ts_id'] && $viol['check_out_at'] === $endAt) { // rentang sama, cukup angkanya
            refreshDraftTimesheet($pdo, (int)$viol['ts_id']);
            continue;
        }
        if ($viol) {
            $dropTimesheet->execute([$viol['id']]);
            $pdo->prepare("UPDATE operator_sessions SET check_out_at = NULL, hm_end_sec = NULL WHERE id = ?")->execute([$viol['id']]);
        } else {
            $viol = startViolation($pdo, $deviceId, $startAt, hmAt($pdo, $deviceId, $startAt) ?? 0);
        }
        if ($endAt !== null) closeViolation($pdo, $viol, $endAt);
    }
    foreach ($existing as $v) { // ternyata ada sesi operator pada jam itu → bukan pelanggaran
        $dropTimesheet->execute([$v['id']]);
        $pdo->prepare("DELETE FROM operator_sessions WHERE id = ?")->execute([$v['id']]);
    }
}

/** Hitung ulang semua timesheet DRAFT & sesi berjalan unit yang menyentuh waktu >= $from */
function refreshDeviceDrafts(PDO $pdo, int $deviceId, string $from): void
{
    $q = $pdo->prepare("
        SELECT t.id FROM timesheets t JOIN operator_sessions s ON s.id = t.session_id
        WHERE t.device_id = ? AND t.approval_status = 'DRAFT' AND COALESCE(t.check_out_at, s.check_out_at) >= ?
    ");
    $q->execute([$deviceId, $from]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) refreshDraftTimesheet($pdo, (int)$id);

    $q = $pdo->prepare("SELECT id, check_in_at FROM operator_sessions WHERE device_id = ? AND check_out_at IS NULL");
    $q->execute([$deviceId]);
    foreach ($q->fetchAll() as $s) {
        $hm = hmAt($pdo, $deviceId, $s['check_in_at']);
        if ($hm !== null) $pdo->prepare("UPDATE operator_sessions SET hm_start_sec = ? WHERE id = ?")->execute([$hm, $s['id']]);
    }
}

/**
 * Data terlambat (device sempat offline lalu mengirim isi memorinya) → HM, pelanggaran, dan timesheet DRAFT
 * disusun ulang menurut jam kejadian. Return jumlah unit yang diproses.
 */
function processRecalcs(PDO $pdo, int $maxUnits = 1000): int
{
    $done = 0;
    $q = $pdo->prepare("SELECT id FROM devices WHERE recalc_from IS NOT NULL AND (recalc_marked_at IS NULL OR recalc_marked_at <= ?)
                        ORDER BY recalc_marked_at, id LIMIT $maxUnits");
    $q->execute([date('Y-m-d H:i:s', time() - OPS_RECALC_QUIET_SEC)]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $dId) {
        $dId = (int)$dId;
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT recalc_from FROM devices WHERE id = ? FOR UPDATE");
            $st->execute([$dId]);
            if ($from = $st->fetchColumn()) { // bisa saja sudah dikerjakan proses lain
                rebuildHm($pdo, $dId, $from);
                reconcileViolations($pdo, $dId, $from);
                refreshDeviceDrafts($pdo, $dId, $from);
                $pdo->prepare("UPDATE devices SET recalc_from = NULL, recalc_marked_at = NULL WHERE id = ?")->execute([$dId]);
                $done++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
    return $done;
}

/** Timesheet WAITING_DATA yang data device-nya sudah sampai jam check-out → dihitung & divalidasi */
function finalizeWaitingTimesheets(PDO $pdo): void
{
    $rows = $pdo->query("
        SELECT t.id, t.device_id, t.check_out_at FROM timesheets t JOIN devices d ON d.id = t.device_id
        WHERE t.validation_status = 'WAITING_DATA' AND t.approval_status = 'DRAFT' AND t.check_out_at IS NOT NULL AND d.recalc_from IS NULL
    ")->fetchAll();
    foreach ($rows as $t) {
        if (missingDataNote($pdo, (int)$t['device_id'], $t['check_out_at']) !== null) continue;
        $pdo->beginTransaction();
        try {
            $pdo->prepare("SELECT id FROM devices WHERE id = ? FOR UPDATE")->execute([$t['device_id']]);
            refreshDraftTimesheet($pdo, (int)$t['id']);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

/**
 * Job penjaga (dipanggil listener tiap menit, endpoint timesheet, atau CLI):
 * 0. Unit yang menerima data terlambat → HM, pelanggaran & timesheet DRAFT dihitung ulang
 * 1. Sesi ACTIVE yang melewati jam shift + toleransi (Unit Luar Site: batas lama perjalanan) → INVALID_NO_CHECKOUT + timesheet BLOCKED_NO_CHECKOUT
 * 2. Pelanggaran terbuka yang unitnya sudah mati / tidak kirim data / sudah ada check-in → ditutup
 * 3. Timesheet yang menunggu data device → diselesaikan bila datanya sudah masuk
 * Return jumlah sesi yang ditutup.
 */
function runSessionGuard(PDO $pdo, int $maxRecalcs = 1000): int
{
    processRecalcs($pdo, $maxRecalcs);
    $settings = opsSettings($pdo);
    $closed = 0;
    $now = time();

    $active = $pdo->query("SELECT s.id, s.device_id, s.check_in_at, d.category, d.trip_max_hours FROM operator_sessions s JOIN devices d ON d.id = s.device_id
                           WHERE s.status = 'ACTIVE' AND s.check_out_at IS NULL")->fetchAll();
    foreach ($active as $a) {
        $cutoff = deviceCutoffTs($settings, $a, strtotime($a['check_in_at']));
        if ($now < $cutoff) continue;

        $pdo->beginTransaction();
        try {
            $pdo->prepare("SELECT id FROM devices WHERE id = ? FOR UPDATE")->execute([$a['device_id']]);
            $st = $pdo->prepare("SELECT * FROM operator_sessions WHERE id = ? AND status = 'ACTIVE' AND check_out_at IS NULL FOR UPDATE");
            $st->execute([$a['id']]);
            if ($sess = $st->fetch()) {
                $cutoffAt = date('Y-m-d H:i:s', $cutoff);
                $pdo->prepare("UPDATE operator_sessions SET status = 'INVALID_NO_CHECKOUT', check_out_at = ?, notes = ? WHERE id = ?")
                    ->execute([$cutoffAt, 'Ditutup otomatis sistem: operator tidak Check-Out', $sess['id']]);
                $limit = $a['category'] === 'LUAR_SITE' ? "batas perjalanan {$a['trip_max_hours']} jam" : "jam kerja + toleransi {$settings['checkout_grace_min']} mnt";
                issueTimesheet($pdo, $sess, $cutoffAt, null, ['BLOCKED_NO_CHECKOUT',
                    "Operator tidak Check-Out. Sesi ditutup otomatis pada $cutoffAt ($limit)"]);
                $closed++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    $viols = $pdo->query("
        SELECT s.*, d.last_seen_at FROM operator_sessions s JOIN devices d ON d.id = s.device_id
        WHERE s.status = 'UNASSIGNED_VIOLATION' AND s.check_out_at IS NULL AND d.recalc_from IS NULL
    ")->fetchAll();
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
        // Device yang sedang mengirim isi memorinya (record lama, tapi baru saja terhubung) belum dianggap berhenti
        $seen = max((int)strtotime((string)$last), (int)strtotime((string)$v['last_seen_at']));
        if ($last && $now - $seen > OPS_VIOLATION_STALE) $cands[] = $last;

        if (!$cands) continue;
        usort($cands, fn($a, $b) => strtotime($a) <=> strtotime($b));

        $pdo->beginTransaction();
        try {
            $pdo->prepare("SELECT id FROM devices WHERE id = ? FOR UPDATE")->execute([$dId]);
            $open = openViolation($pdo, $dId, true);   // bisa saja sudah ditutup proses lain
            if ($open && (int)$open['id'] === (int)$v['id']) {
                closeViolation($pdo, $open, $cands[0]);
                $closed++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
    finalizeWaitingTimesheets($pdo);
    return $closed;
}

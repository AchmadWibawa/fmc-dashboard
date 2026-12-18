<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = $_POST;
if ($action === '' && isset($input['action'])) $action = (string)$input['action'];

function respond(int $code, array $body): void {
    http_response_code($code);
    echo json_encode($body);
    exit;
}
function fail(int $code, string $msg): void {
    global $pdo;
    if ($pdo->inTransaction()) $pdo->rollBack();
    respond($code, ['status' => 'error', 'message' => $msg]);
}

function resolveDevice(PDO $pdo, array $src): ?array {
    $deviceId = isset($src['device_id']) && $src['device_id'] !== '' ? (int)$src['device_id'] : 0;
    $rawCode = trim((string)($src['barcode'] ?? $src['imei'] ?? ''));

    // Barcode "UNIT|IMEI:352093081234567" atau IMEI langsung → cocok persis
    if (preg_match('/(\d{10,20})/', $rawCode, $m)) {
        $stmt = $pdo->prepare("SELECT id, name, imei FROM devices WHERE imei = ? LIMIT 1");
        $stmt->execute([$m[1]]);
        if ($row = $stmt->fetch()) return $row;
    }
    if ($rawCode !== '') {
        $stmt = $pdo->prepare("SELECT id, name, imei FROM devices WHERE name = ? LIMIT 1");
        $stmt->execute([$rawCode]);
        if ($row = $stmt->fetch()) return $row;
        return null; // barcode diisi tapi tidak dikenal: jangan jatuh ke pilihan manual
    }
    if ($deviceId > 0) {
        $stmt = $pdo->prepare("SELECT id, name, imei FROM devices WHERE id = ? LIMIT 1");
        $stmt->execute([$deviceId]);
        return $stmt->fetch() ?: null;
    }
    return null;
}

function validDate(?string $v, string $fallback): string {
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? $v : $fallback;
}

try {
    // ───────────── GET: daftar timesheet periode ─────────────
    if ($method === 'GET' && $action === 'timesheet') {
        try { runSessionGuard($pdo); } catch (Throwable $e) { error_log('session guard: ' . $e->getMessage()); }

        $from = validDate($_GET['from'] ?? '', date('Y-m-d'));
        $to = validDate($_GET['to'] ?? '', $from);
        if ($to < $from) [$from, $to] = [$to, $from];
        $deviceId = isset($_GET['device_id']) && $_GET['device_id'] !== '' ? (int)$_GET['device_id'] : null;
        $statusFlt = trim((string)($_GET['approval_status'] ?? ''));
        $opFlt = trim((string)($_GET['operator_code'] ?? ''));

        $sql = "SELECT t.*, d.name AS device_name, d.imei FROM timesheets t JOIN devices d ON d.id = t.device_id
                WHERE t.timesheet_date BETWEEN ? AND ? AND t.approval_status <> 'MERGED'";
        $params = [$from, $to];
        if ($deviceId) { $sql .= " AND t.device_id = ?"; $params[] = $deviceId; }
        if ($opFlt !== '') { $sql .= " AND t.operator_code = ?"; $params[] = $opFlt; }
        if ($statusFlt !== '') { $sql .= " AND t.approval_status = ?"; $params[] = $statusFlt; }

        // Pagination server-side
        $perPage = (int)($_GET['per_page'] ?? 20);
        if (!in_array($perPage, [20, 50, 100], true)) $perPage = 20;
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM (" . $sql . ") c");
        $cnt->execute($params);
        $total = (int)$cnt->fetchColumn();
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min(max(1, (int)($_GET['page'] ?? 1)), $pages);

        $sql .= " ORDER BY t.timesheet_date DESC, t.check_in_at DESC, t.id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        // Sesi yang masih terbuka (operator sedang bekerja / unit hidup tanpa check-in), semua tanggal
        $sessSql = "SELECT s.*, d.name AS device_name, d.imei, d.hm_total_sec AS hm_now_sec
                    FROM operator_sessions s JOIN devices d ON d.id = s.device_id
                    WHERE s.check_out_at IS NULL AND s.status IN ('ACTIVE','UNASSIGNED_VIOLATION')";
        $sessParams = [];
        if ($deviceId) { $sessSql .= " AND s.device_id = ?"; $sessParams[] = $deviceId; }
        $sStmt = $pdo->prepare($sessSql . " ORDER BY s.check_in_at DESC");
        $sStmt->execute($sessParams);

        respond(200, [
            'status' => 'ok', 'from' => $from, 'to' => $to,
            'timesheets' => $stmt->fetchAll(),
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'pages' => $pages],
            'open_sessions' => $sStmt->fetchAll(),
        ]);
    }

    // ───────────── GET: daftar operator yang pernah tercatat di timesheet / sesi ─────────────
    if ($method === 'GET' && $action === 'operators') {
        $rows = $pdo->query("
            SELECT operator_code, MAX(operator_name) AS operator_name FROM (
                SELECT operator_code, operator_name FROM timesheets WHERE approval_status <> 'MERGED'
                UNION ALL
                SELECT operator_code, operator_name FROM operator_sessions
            ) x GROUP BY operator_code ORDER BY (operator_code = 'UNASSIGNED'), operator_code
        ")->fetchAll();
        respond(200, ['status' => 'ok', 'operators' => $rows]);
    }

    // ───────────── GET: riwayat HM unit ─────────────
    if ($method === 'GET' && $action === 'hm_history') {
        $dId = (int)($_GET['device_id'] ?? 0);
        $from = validDate($_GET['from'] ?? '', date('Y-m-d', strtotime('-6 days')));
        $to = validDate($_GET['to'] ?? '', date('Y-m-d'));
        if ($to < $from) [$from, $to] = [$to, $from];

        $dev = $pdo->prepare("SELECT id, name, imei, hm_total_sec, hm_last_gps_time FROM devices WHERE id = ?");
        $dev->execute([$dId]);
        $device = $dev->fetch();
        if (!$device) fail(404, 'Unit tidak ditemukan.');

        $daily = $pdo->prepare("
            SELECT DATE(gps_time) AS day, MIN(hm_total_sec) AS hm_min_sec, MAX(hm_total_sec) AS hm_max_sec,
                   MIN(gps_time) AS first_at, MAX(gps_time) AS last_at, COUNT(*) AS records
            FROM telemetry_logs
            WHERE device_id = ? AND gps_time >= ? AND gps_time < DATE_ADD(?, INTERVAL 1 DAY) AND hm_total_sec IS NOT NULL
            GROUP BY DATE(gps_time) ORDER BY day DESC
        ");
        $daily->execute([$dId, $from, $to]);

        $adj = $pdo->prepare("SELECT * FROM hm_adjustments WHERE device_id = ? ORDER BY adjusted_at DESC LIMIT 50");
        $adj->execute([$dId]);

        $sess = $pdo->prepare("
            SELECT timesheet_date, operator_code, operator_name, check_in_at, check_out_at, hm_start_sec, hm_end_sec, hm_delta_sec, validation_status
            FROM timesheets WHERE device_id = ? AND timesheet_date BETWEEN ? AND ? AND approval_status <> 'MERGED' ORDER BY check_in_at DESC
        ");
        $sess->execute([$dId, $from, $to]);

        respond(200, ['status' => 'ok', 'device' => $device, 'from' => $from, 'to' => $to,
            'daily' => $daily->fetchAll(), 'adjustments' => $adj->fetchAll(), 'sessions' => $sess->fetchAll()]);
    }

    // ───────────── POST: Check-In ─────────────
    if ($method === 'POST' && $action === 'checkin') {
        $dev = resolveDevice($pdo, $input);
        if (!$dev) fail(404, 'Unit / barcode tidak ditemukan.');
        $opCode = trim((string)($input['operator_code'] ?? ''));
        $opName = trim((string)($input['operator_name'] ?? ''));
        if ($opCode === '' || $opName === '') fail(400, 'NIK/ID dan Nama Operator wajib diisi.');
        if (strtoupper($opCode) === 'UNASSIGNED') fail(400, 'Kode operator tidak valid.');
        $dId = (int)$dev['id'];

        $pdo->beginTransaction();
        $pdo->prepare("SELECT id FROM devices WHERE id = ? FOR UPDATE")->execute([$dId]); // serialisasi per unit

        $chk = $pdo->prepare("SELECT operator_name, check_in_at FROM operator_sessions WHERE device_id = ? AND status = 'ACTIVE' AND check_out_at IS NULL LIMIT 1");
        $chk->execute([$dId]);
        if ($ex = $chk->fetch()) {
            fail(409, "Unit {$dev['name']} masih memiliki sesi aktif ({$ex['operator_name']}) sejak {$ex['check_in_at']}. Lakukan Check-Out dulu.");
        }
        $chk = $pdo->prepare("SELECT d.name, s.check_in_at FROM operator_sessions s JOIN devices d ON d.id = s.device_id
                              WHERE s.operator_code = ? AND s.status = 'ACTIVE' AND s.check_out_at IS NULL LIMIT 1");
        $chk->execute([$opCode]);
        if ($ex = $chk->fetch()) {
            fail(409, "Operator {$opCode} masih Check-In di unit {$ex['name']} sejak {$ex['check_in_at']}. Check-Out dari unit itu dulu.");
        }

        $note = '';
        if ($viol = openViolation($pdo, $dId, true)) {
            closeViolation($pdo, $viol, date('Y-m-d H:i:s'));
            $note = " Catatan: unit sudah hidup tanpa Check-In sejak {$viol['check_in_at']} — tercatat sebagai pelanggaran.";
        }

        $hmStart = deviceHmNow($pdo, $dId);
        $pdo->prepare("INSERT INTO operator_sessions (device_id, operator_code, operator_name, check_in_at, hm_start_sec, status)
                       VALUES (?, ?, ?, NOW(), ?, 'ACTIVE')")->execute([$dId, $opCode, $opName, $hmStart]);
        $sid = $pdo->lastInsertId();
        $pdo->commit();

        respond(200, ['status' => 'ok', 'session_id' => $sid, 'hm_start_sec' => $hmStart,
            'message' => sprintf('Check-In berhasil untuk %s (%s). HM awal: %.2f jam.%s', $dev['name'], $opName, $hmStart / 3600, $note)]);
    }

    // ───────────── POST: Check-Out ─────────────
    if ($method === 'POST' && $action === 'checkout') {
        $dev = resolveDevice($pdo, $input);
        if (!$dev) fail(404, 'Unit / barcode tidak ditemukan.');
        $dId = (int)$dev['id'];

        // Kunci sesi agar 2 klik / 2 scan bersamaan tidak menerbitkan 2 timesheet
        $pdo->beginTransaction();
        $pdo->prepare("SELECT id FROM devices WHERE id = ? FOR UPDATE")->execute([$dId]); // serialisasi per unit
        $chk = $pdo->prepare("SELECT * FROM operator_sessions WHERE device_id = ? AND status = 'ACTIVE' AND check_out_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $chk->execute([$dId]);
        $sess = $chk->fetch();
        if (!$sess) fail(400, "Tidak ada sesi Check-In aktif pada unit {$dev['name']}.");

        $opCode = trim((string)($input['operator_code'] ?? ''));
        if ($opCode !== '' && strcasecmp($opCode, $sess['operator_code']) !== 0) {
            fail(403, "Sesi aktif unit ini milik {$sess['operator_code']} - {$sess['operator_name']}, bukan {$opCode}.");
        }

        $now = date('Y-m-d H:i:s');
        $pdo->prepare("UPDATE operator_sessions SET check_out_at = ?, status = 'COMPLETED' WHERE id = ?")->execute([$now, $sess['id']]);
        $ts = issueTimesheet($pdo, $sess, $now, $now);
        $pdo->commit();

        $msg = sprintf('Check-Out berhasil. Timesheet %s diterbitkan. HM %.2f → %.2f (+%.2f jam).',
            date('Y-m-d', strtotime($sess['check_in_at'])), $ts['hm_start_sec'] / 3600, $ts['hm_end_sec'] / 3600, $ts['hm_delta_sec'] / 3600);
        if ($ts['validation_status'] === 'WAITING_DATA') $msg .= ' Angka sementara: ' . $ts['validation_note'];
        elseif ($ts['validation_status'] !== 'VALID') $msg .= ' PERHATIAN: ' . $ts['validation_note'];
        respond(200, ['status' => 'ok', 'message' => $msg] + $ts);
    }

    // ───────────── POST: ACC berjenjang ─────────────
    if ($method === 'POST' && $action === 'approve') {
        $id = (int)($input['id'] ?? 0);
        $stage = (string)($input['stage'] ?? '');
        $approver = trim((string)($input['approver_name'] ?? ''));

        $stmt = $pdo->prepare("SELECT * FROM timesheets WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $ts = $stmt->fetch();
        if (!$ts) fail(404, 'Timesheet tidak ditemukan.');
        if ($ts['validation_status'] !== 'VALID' || empty($ts['check_out_at'])) {
            fail(422, 'ACC diblokir sistem: ' . ($ts['validation_note'] ?: 'Sesi belum Check-Out / tidak valid.')
                . ($ts['validation_status'] === 'WAITING_DATA' ? '' : ' Perlu Koreksi SPV dulu.'));
        }
        if (recalcPending($pdo, (int)$ts['device_id'], $ts['check_out_at'])) {
            fail(409, 'Data terlambat dari device sedang dihitung ulang. Coba lagi dalam 1-2 menit.');
        }

        // Urutan wajib: DRAFT -> ACC_OPERATOR -> ACC_SPV -> ACC_MANAGER
        $flow = [
            'OPERATOR' => ['from' => 'DRAFT',        'sql' => "approval_status = 'ACC_OPERATOR', acc_operator_at = NOW()"],
            'SPV'      => ['from' => 'ACC_OPERATOR', 'sql' => "approval_status = 'ACC_SPV', acc_spv_by = ?, acc_spv_at = NOW()"],
            'MANAGER'  => ['from' => 'ACC_SPV',      'sql' => "approval_status = 'ACC_MANAGER', acc_manager_by = ?, acc_manager_at = NOW()"],
        ];
        if (!isset($flow[$stage])) fail(400, 'Tahap ACC tidak dikenali.');
        if ($ts['approval_status'] !== $flow[$stage]['from']) {
            fail(409, "ACC {$stage} hanya bisa dari status {$flow[$stage]['from']} (saat ini {$ts['approval_status']}).");
        }
        $params = [];
        if ($stage === 'SPV') $params[] = $approver !== '' ? $approver : 'Pengawas Lapangan';
        if ($stage === 'MANAGER') $params[] = $approver !== '' ? $approver : 'Atasan Terkait';
        array_push($params, $id, $flow[$stage]['from']);
        $upd = $pdo->prepare("UPDATE timesheets SET {$flow[$stage]['sql']} WHERE id = ? AND approval_status = ? AND validation_status = 'VALID'");
        $upd->execute($params);
        if ($upd->rowCount() === 0) fail(409, 'Status timesheet sudah berubah, muat ulang data.');

        respond(200, ['status' => 'ok', 'message' => "Timesheet di-ACC pada tahap {$stage}."]);
    }

    // ───────────── POST: Koreksi SPV untuk timesheet terblokir ─────────────
    if ($method === 'POST' && $action === 'correct') {
        $id = (int)($input['id'] ?? 0);
        $reason = trim((string)($input['reason'] ?? ''));
        $by = trim((string)($input['corrected_by'] ?? ''));
        if (mb_strlen($reason) < 10) fail(400, 'Alasan koreksi wajib diisi (minimal 10 karakter).');
        if ($by === '') fail(400, 'Nama SPV yang mengoreksi wajib diisi.');

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT * FROM timesheets WHERE id = ? FOR UPDATE");
        $stmt->execute([$id]);
        $ts = $stmt->fetch();
        if (!$ts) fail(404, 'Timesheet tidak ditemukan.');
        if ($ts['validation_status'] === 'VALID') fail(409, 'Timesheet sudah valid, tidak perlu koreksi.');
        if ($ts['approval_status'] !== 'DRAFT') fail(409, 'Timesheet sudah masuk proses ACC.');
        if (recalcPending($pdo, (int)$ts['device_id'], $ts['check_out_at'])) {
            fail(409, 'Data terlambat dari device sedang dihitung ulang. Coba lagi dalam 1-2 menit.');
        }

        $set = [];
        $vals = [];
        $dId = (int)$ts['device_id'];
        $newStatus = 'VALID';

        if ($ts['validation_status'] === 'BLOCKED_NO_CHECKIN') {
            // SPV wajib menyebut siapa operator yang sebenarnya menjalankan unit
            $opCode = trim((string)($input['operator_code'] ?? ''));
            $opName = trim((string)($input['operator_name'] ?? ''));
            if ($opCode === '' || $opName === '' || strtoupper($opCode) === 'UNASSIGNED') {
                fail(400, 'Untuk pemakaian tanpa Check-In, NIK & Nama operator yang sebenarnya wajib diisi.');
            }

            // Operator ini Check-In tepat setelah periode tanpa check-in (lupa scan di awal)? → gabung jadi 1 timesheet
            $act = $pdo->prepare("SELECT check_in_at FROM operator_sessions
                                  WHERE device_id = ? AND operator_code = ? AND status = 'ACTIVE' AND check_out_at IS NULL
                                    AND ABS(TIMESTAMPDIFF(SECOND, check_in_at, ?)) <= 60 LIMIT 1");
            $act->execute([$dId, $opCode, $ts['check_out_at']]);
            if ($a = $act->fetch()) {
                fail(409, "Operator {$opCode} masih Check-In sejak {$a['check_in_at']}. Lakukan koreksi setelah operator Check-Out agar pemakaian sebelum scan bisa digabung ke timesheet-nya.");
            }
            $nx = $pdo->prepare("SELECT * FROM timesheets
                                 WHERE device_id = ? AND id <> ? AND operator_code = ? AND merged_into_id IS NULL
                                   AND ABS(TIMESTAMPDIFF(SECOND, check_in_at, ?)) <= 60
                                 ORDER BY id ASC LIMIT 1 FOR UPDATE");
            $nx->execute([$dId, $id, $opCode, $ts['check_out_at']]);
            $next = $nx->fetch();

            if ($next && $next['approval_status'] === 'DRAFT') {
                $period = substr($ts['check_in_at'], 11, 8) . '–' . substr($ts['check_out_at'], 11, 8);
                $note = "Digabung: unit sudah dipakai sebelum scan Check-In ($period), koreksi SPV $by: $reason. " . ($next['validation_note'] ?? '');
                $pdo->prepare("
                    UPDATE timesheets SET
                        scan_check_in_at = COALESCE(scan_check_in_at, check_in_at),
                        check_in_at = ?, hm_start_sec = ?, hm_delta_sec = GREATEST(0, CAST(hm_end_sec AS SIGNED) - ?),
                        work_sec = work_sec + ?, idle_sec = idle_sec + ?,
                        validation_note = ?, corrected_by = ?, corrected_at = NOW(), correction_reason = ?
                    WHERE id = ?
                ")->execute([
                    $ts['check_in_at'], $ts['hm_start_sec'], $ts['hm_start_sec'], $ts['work_sec'], $ts['idle_sec'],
                    mb_substr($note, 0, 255), $by, $reason, $next['id'],
                ]);
                $pdo->prepare("
                    UPDATE timesheets SET operator_code = ?, operator_name = ?,
                        original_validation_status = validation_status, validation_status = 'VALID', approval_status = 'MERGED', merged_into_id = ?,
                        validation_note = ?, corrected_by = ?, corrected_at = NOW(), correction_reason = ?
                    WHERE id = ?
                ")->execute([$opCode, $opName, $next['id'], "Digabung ke timesheet #{$next['id']} ($opCode)", $by, $reason, $id]);
                $pdo->commit();
                respond(200, ['status' => 'ok', 'merged_into_id' => (int)$next['id'],
                    'message' => "Pemakaian {$period} digabung ke timesheet {$opName}. Scan Check-In asli tetap tercatat ({$next['check_in_at']})."]);
            }

            array_push($set, 'operator_code = ?', 'operator_name = ?');
            array_push($vals, $opCode, $opName);
            if ($next) $reason .= " [tidak digabung: timesheet #{$next['id']} sudah {$next['approval_status']}]";
        }

        if ($ts['validation_status'] === 'BLOCKED_NO_CHECKOUT') {
            // Jam check-out aktual (opsional); default = waktu sesi ditutup otomatis. Angka HM dihitung ulang sistem.
            $sStmt = $pdo->prepare("SELECT check_out_at FROM operator_sessions WHERE id = ?");
            $sStmt->execute([$ts['session_id']]);
            $autoEnd = $sStmt->fetchColumn();
            $raw = trim(str_replace('T', ' ', (string)($input['check_out_at'] ?? '')));
            $end = $raw !== '' ? date('Y-m-d H:i:s', strtotime($raw)) : $autoEnd;
            if (!$end || strtotime($end) <= strtotime($ts['check_in_at']) || ($autoEnd && strtotime($end) > strtotime($autoEnd))) {
                fail(400, "Jam Check-Out koreksi harus setelah Check-In ({$ts['check_in_at']}) dan tidak melewati $autoEnd.");
            }
            [$hmStart, $hmEnd] = hmRange($pdo, $dId, $ts['check_in_at'], $end, (int)$ts['hm_start_sec']);
            $stats = telemetryStats($pdo, $dId, $ts['check_in_at'], $end);
            array_push($set, 'check_out_at = ?', 'hm_start_sec = ?', 'hm_end_sec = ?', 'hm_delta_sec = ?', 'work_sec = ?', 'idle_sec = ?');
            array_push($vals, $end, $hmStart, $hmEnd, $hmEnd - $hmStart, $stats['work_sec'], $stats['idle_sec']);
            if (missingDataNote($pdo, $dId, $end) !== null) $newStatus = 'WAITING_DATA'; // jadi VALID sendiri begitu data masuk
        }

        array_push($set, "validation_status = '$newStatus'", 'validation_note = ?', 'original_validation_status = COALESCE(original_validation_status, ?)',
            'corrected_by = ?', 'corrected_at = NOW()', 'correction_reason = ?');
        array_push($vals, "Dikoreksi SPV ($by): $reason", $ts['validation_status'], $by, $reason, $id);
        $pdo->prepare("UPDATE timesheets SET " . implode(', ', $set) . " WHERE id = ?")->execute($vals);
        $pdo->commit();

        respond(200, ['status' => 'ok', 'message' => "Timesheet dikoreksi oleh $by" . ($newStatus === 'VALID' ? ' dan bisa diajukan ACC.' : '. ACC terbuka otomatis setelah data device masuk.')]);
    }

    // ───────────── POST: Kalibrasi HM unit ke angka meter fisik ─────────────
    if ($method === 'POST' && $action === 'hm_calibrate') {
        $dId = (int)($input['device_id'] ?? 0);
        $hours = $input['hm_hours'] ?? null;
        $reason = trim((string)($input['reason'] ?? ''));
        $by = trim((string)($input['adjusted_by'] ?? ''));
        if (!is_numeric($hours) || $hours < 0 || $hours > 1000000) fail(400, 'HM (jam) tidak valid.');
        if (mb_strlen($reason) < 5 || $by === '') fail(400, 'Alasan & nama petugas kalibrasi wajib diisi.');

        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT id, name, hm_total_sec FROM devices WHERE id = ? FOR UPDATE");
        $st->execute([$dId]);
        $dev = $st->fetch();
        if (!$dev) fail(404, 'Unit tidak ditemukan.');
        $open = $pdo->prepare("SELECT COUNT(*) FROM operator_sessions WHERE device_id = ? AND check_out_at IS NULL AND status IN ('ACTIVE','UNASSIGNED_VIOLATION')");
        $open->execute([$dId]);
        if ((int)$open->fetchColumn() > 0) fail(409, 'Kalibrasi hanya bisa saat unit tidak punya sesi terbuka (Check-Out dulu).');

        $before = (int)$dev['hm_total_sec'];
        $after = (int)round((float)$hours * 3600);
        $pdo->prepare("UPDATE devices SET hm_total_sec = ? WHERE id = ?")->execute([$after, $dId]);
        $pdo->prepare("INSERT INTO hm_adjustments (device_id, hm_before_sec, hm_after_sec, reason, adjusted_by, adjusted_at) VALUES (?, ?, ?, ?, ?, NOW())")
            ->execute([$dId, $before, $after, $reason, $by]);
        $pdo->commit();

        $cq = $pdo->prepare("SELECT hm_last_counter_sec FROM devices WHERE id = ?");
        $cq->execute([$dId]);
        $offset = $after - (int)$cq->fetchColumn();
        respond(200, ['status' => 'ok', 'message' => sprintf('HM %s dikalibrasi: %.2f → %.2f jam (offset terhadap I/O 449: %.2f jam).',
            $dev['name'], $before / 3600, $after / 3600, $offset / 3600)]);
    }

    // ───────────── POST: Reset kalibrasi → HM kembali = I/O 449 (offset 0) ─────────────
    if ($method === 'POST' && $action === 'hm_reset') {
        $dId = (int)($input['device_id'] ?? 0);
        $reason = trim((string)($input['reason'] ?? ''));
        $by = trim((string)($input['adjusted_by'] ?? ''));
        if (mb_strlen($reason) < 5 || $by === '') fail(400, 'Alasan & nama petugas reset wajib diisi.');

        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT id, name, hm_total_sec, hm_last_counter_sec FROM devices WHERE id = ? FOR UPDATE");
        $st->execute([$dId]);
        $dev = $st->fetch();
        if (!$dev) fail(404, 'Unit tidak ditemukan.');
        if ($dev['hm_last_counter_sec'] === null) fail(409, 'Unit belum pernah mengirim I/O 449 (Ignition On Counter), HM tidak bisa direset ke nilai counter.');
        $open = $pdo->prepare("SELECT COUNT(*) FROM operator_sessions WHERE device_id = ? AND check_out_at IS NULL AND status IN ('ACTIVE','UNASSIGNED_VIOLATION')");
        $open->execute([$dId]);
        if ((int)$open->fetchColumn() > 0) fail(409, 'Reset hanya bisa saat unit tidak punya sesi terbuka (Check-Out dulu).');

        $before = (int)$dev['hm_total_sec'];
        $after = (int)$dev['hm_last_counter_sec'];
        if ($before === $after) fail(409, 'HM sudah sama dengan I/O 449 (offset 0), tidak ada yang direset.');
        $pdo->prepare("UPDATE devices SET hm_total_sec = ? WHERE id = ?")->execute([$after, $dId]);
        $pdo->prepare("INSERT INTO hm_adjustments (device_id, hm_before_sec, hm_after_sec, reason, adjusted_by, adjusted_at) VALUES (?, ?, ?, ?, ?, NOW())")
            ->execute([$dId, $before, $after, mb_substr('RESET KALIBRASI (offset 0): ' . $reason, 0, 255), $by]);
        $pdo->commit();

        respond(200, ['status' => 'ok', 'message' => sprintf('Kalibrasi %s direset: HM %.2f → %.2f jam (= I/O 449).', $dev['name'], $before / 3600, $after / 3600)]);
    }

    fail(400, 'Action tidak valid.');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('operations.php: ' . $e->getMessage());
    respond(500, ['status' => 'error', 'message' => 'Terjadi kesalahan server. Detail tercatat di log.']);
}

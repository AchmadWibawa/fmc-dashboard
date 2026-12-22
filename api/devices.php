<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';
require_once __DIR__ . '/../lib/dash_cache.php';
dashCacheClearAfterWrite();

$method = $_SERVER['REQUEST_METHOD'];

/** Pengaturan unit dari form; yang tidak dikirim = null (tidak diubah). Nilai tidak valid → 400. */
function unitSettings(array $input): array
{
    $error = null;
    $source = $input['work_source'] ?? null;
    $category = $input['category'] ?? null;
    $hours = $input['trip_max_hours'] ?? null;
    if ($source !== null && !in_array($source, OPS_WORK_SOURCES, true)) $error = 'Pilihan deteksi kerja tidak valid.';
    if ($category !== null && !in_array($category, OPS_CATEGORIES, true)) $error = 'Kategori unit tidak valid.';
    if ($hours !== null && (!is_scalar($hours) || !preg_match('/^\d{1,3}$/', (string)$hours) || (int)$hours < 1 || (int)$hours > OPS_TRIP_MAX_HOURS)) {
        $error = 'Batas perjalanan harus 1 sampai ' . OPS_TRIP_MAX_HOURS . ' jam.';
    }
    if ($error !== null) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => $error]);
        exit;
    }
    return [$source, $category, $hours === null ? null : (int)$hours];
}

if ($method === 'GET') {
    $stmt = $pdo->query("
        SELECT 
            id, name, imei, work_source, category, trip_max_hours, last_seen_at, last_ip, created_at,
            CASE 
                WHEN last_seen_at IS NOT NULL AND TIMESTAMPDIFF(SECOND, last_seen_at, NOW()) <= 300 THEN 1 
                ELSE 0 
            END AS is_online
        FROM devices 
        ORDER BY is_online DESC, last_seen_at DESC, id ASC
    ");
    echo json_encode(['status' => 'ok', 'devices' => $stmt->fetchAll()]);
    exit;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $name = trim($input['name'] ?? '');
    [$workSource, $category, $tripHours] = unitSettings($input);
    $imei = preg_replace('/\D/', '', $input['imei'] ?? '');

    if ($name === '' || strlen($imei) < 10) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Nama device dan IMEI (minimal 10 digit) wajib diisi.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO devices (name, imei, work_source, category, trip_max_hours) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$name, $imei, $workSource ?? 'MOVEMENT', $category ?? 'SITE', $tripHours ?? 72]);
        echo json_encode(['status' => 'ok', 'id' => $pdo->lastInsertId()]);
    } catch (PDOException $e) {
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'IMEI sudah terdaftar.']);
    }
    exit;
}

if ($method === 'PUT') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $id = (int)($input['id'] ?? 0);
    $name = trim($input['name'] ?? '');
    [$workSource, $category, $tripHours] = unitSettings($input);
    $imei = preg_replace('/\D/', '', $input['imei'] ?? '');

    if ($id <= 0 || $name === '' || strlen($imei) < 10) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'ID, nama device, dan IMEI (minimal 10 digit) wajib diisi.']);
        exit;
    }

    try {
        // Aturan sesi tidak boleh berganti di tengah pemakaian (batas jam perjalanan boleh)
        $pdo->beginTransaction();
        $cur = $pdo->prepare("SELECT category FROM devices WHERE id = ? FOR UPDATE");
        $cur->execute([$id]);
        $old = $cur->fetchColumn();
        $open = $pdo->prepare("SELECT 1 FROM operator_sessions WHERE device_id = ? AND status = 'ACTIVE' AND check_out_at IS NULL LIMIT 1");
        $open->execute([$id]);
        if ($old !== false && $category !== null && $category !== $old && $open->fetchColumn()) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => 'error', 'message' => 'Kategori belum bisa diganti karena operator masih Check-In di unit ini. Check-Out dulu.']);
            exit;
        }
        $stmt = $pdo->prepare("UPDATE devices SET name = ?, imei = ?, work_source = COALESCE(?, work_source), category = COALESCE(?, category),
                               trip_max_hours = COALESCE(?, trip_max_hours) WHERE id = ?");
        $stmt->execute([$name, $imei, $workSource, $category, $tripHours, $id]);
        $pdo->commit();

        if ($stmt->rowCount() === 0) {
            $check = $pdo->prepare("SELECT id FROM devices WHERE id = ?");
            $check->execute([$id]);
            if (!$check->fetch()) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Device tidak ditemukan.']);
                exit;
            }
        }

        echo json_encode(['status' => 'ok', 'message' => 'Device berhasil diperbarui.']);
    } catch (PDOException $e) {
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'IMEI sudah terdaftar pada device lain.']);
    }
    exit;
}

if ($method === 'DELETE') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $id = (int)($input['id'] ?? ($_GET['id'] ?? 0));

    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'ID device tidak valid.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("DELETE FROM devices WHERE id = ?");
        $stmt->execute([$id]);

        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Device tidak ditemukan.']);
            exit;
        }

        echo json_encode(['status' => 'ok', 'message' => 'Device berhasil dihapus.']);
    } catch (PDOException $e) {
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'Device tidak dapat dihapus karena masih memiliki data terkait.']);
    }
    exit;
}
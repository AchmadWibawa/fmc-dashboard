<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $stmt = $pdo->query("
        SELECT 
            id, name, imei, work_source, last_seen_at, last_ip, created_at,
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
    $workSource = $input['work_source'] ?? null;   // tidak dikirim = tidak diubah
    if ($workSource !== null && !in_array($workSource, OPS_WORK_SOURCES, true)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Pilihan deteksi kerja tidak valid.']);
        exit;
    }
    $imei = preg_replace('/\D/', '', $input['imei'] ?? '');

    if ($name === '' || strlen($imei) < 10) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Nama device dan IMEI (minimal 10 digit) wajib diisi.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO devices (name, imei, work_source) VALUES (?, ?, ?)");
        $stmt->execute([$name, $imei, $workSource ?? 'MOVEMENT']);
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
    $workSource = $input['work_source'] ?? null;   // tidak dikirim = tidak diubah
    if ($workSource !== null && !in_array($workSource, OPS_WORK_SOURCES, true)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Pilihan deteksi kerja tidak valid.']);
        exit;
    }
    $imei = preg_replace('/\D/', '', $input['imei'] ?? '');

    if ($id <= 0 || $name === '' || strlen($imei) < 10) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'ID, nama device, dan IMEI (minimal 10 digit) wajib diisi.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("UPDATE devices SET name = ?, imei = ?, work_source = COALESCE(?, work_source) WHERE id = ?");
        $stmt->execute([$name, $imei, $workSource, $id]);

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
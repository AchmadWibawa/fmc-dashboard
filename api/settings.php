<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';
require_once __DIR__ . '/../lib/dash_cache.php';
dashCacheClearAfterWrite();

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    echo json_encode(['status' => 'ok', 'settings' => opsSettings($pdo)]);
    exit;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $validators = [
        'work_start'         => fn($v) => preg_match('/^\d{2}:\d{2}$/', $v) === 1,
        'work_end'           => fn($v) => preg_match('/^\d{2}:\d{2}$/', $v) === 1,
        'checkout_grace_min' => fn($v) => ctype_digit($v) && (int)$v <= 720,
        'timezone'           => fn($v) => isset(APP_TIMEZONES[$v]),
        // Batas peringatan unit berhenti mengirim data (lihat silenceAlert di lib/ops.php)
        'alert_on_min'       => fn($v) => ctype_digit($v) && (int)$v >= 5 && (int)$v <= 1440,
        'alert_off_hours'    => fn($v) => ctype_digit($v) && (int)$v >= 1 && (int)$v <= 720,
        'alert_sleep_hours'  => fn($v) => ctype_digit($v) && (int)$v >= 1 && (int)$v <= 720,
        // Masa simpan log lengkap sebelum boleh ditipiskan (server/archive_logs.php)
        'log_keep_months'    => fn($v) => ctype_digit($v) && (int)$v >= 3 && (int)$v <= 24,
    ];

    $save = [];
    foreach ($validators as $key => $isValid) {
        if (!array_key_exists($key, $input)) continue;
        $v = trim((string)$input[$key]);
        if (!$isValid($v)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => "Nilai $key tidak valid."]);
            exit;
        }
        $save[$key] = $v;
    }
    if (!$save) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Tidak ada pengaturan yang dikirim.']);
        exit;
    }

    if (isset($save['timezone'])) { // jam yang sudah tersimpan ikut dikonversi, lihat lib/timezone.php
        set_time_limit(0);
        changeTimezone($pdo, $save['timezone']);
        unset($save['timezone']);
    }
    $stmt = $pdo->prepare("REPLACE INTO app_settings (setting_key, setting_value) VALUES (?, ?)");
    foreach ($save as $k => $v) $stmt->execute([$k, $v]);

    echo json_encode(['status' => 'ok', 'settings' => opsSettings($pdo)]);
    exit;
}

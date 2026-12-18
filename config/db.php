<?php
require_once __DIR__ . '/../lib/timezone.php';
date_default_timezone_set(APP_TIMEZONE_DEFAULT);   // diganti zona tersimpan begitu database tersambung

/**
 * Kredensial default = Laragon lokal (root tanpa password).
 * Untuk server lain JANGAN ubah file ini: salin config/db.local.example.php
 * menjadi config/db.local.php (tidak ikut ke git) lalu isi kredensialnya.
 */
function db_config(): array
{
    $cfg = ['host' => '127.0.0.1', 'name' => 'fmc_telemetry', 'user' => 'root', 'pass' => ''];
    $local = __DIR__ . '/db.local.php';
    if (is_file($local)) {
        $override = require $local;
        if (is_array($override)) $cfg = array_merge($cfg, $override);
    }
    return $cfg;
}

function db_connect(): PDO
{
    $c = db_config();
    $pdo = new PDO("mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    applyTimezone($pdo);   // jam PHP & MySQL (NOW()) = zona yang dipilih di dashboard
    return $pdo;
}

try {
    $pdo = db_connect();
} catch (PDOException $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    die("Database connection failed\n");
}

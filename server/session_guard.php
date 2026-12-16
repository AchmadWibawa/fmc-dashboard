<?php
/**
 * Penutup otomatis sesi tanpa Check-Out & pelanggaran tanpa Check-In.
 * Listener sudah menjalankan ini tiap menit; file ini untuk dijalankan manual / Task Scheduler
 * bila listener tidak aktif:   php server/session_guard.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';

$n = runSessionGuard($pdo);
echo '[' . date('Y-m-d H:i:s') . "] $n sesi ditutup otomatis\n";

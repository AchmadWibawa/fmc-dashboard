<?php
/**
 * Hasil api/dashboard.php dipakai bersama semua pengguna selama DASH_CACHE_TTL detik,
 * jadi beban database tidak naik mengikuti jumlah tab dashboard yang terbuka.
 * Perubahan lewat aplikasi (unit, check-in/out, ACC, koreksi, HM, pengaturan) langsung
 * menghapusnya; data baru dari listener paling lambat tampil setelah DASH_CACHE_TTL detik.
 */
const DASH_CACHE_TTL = 10;

function dashCacheDir(): string
{
    $c = db_config();
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fmc_dash_' . substr(md5($c['host'] . '|' . $c['name'] . '|' . __DIR__), 0, 12);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return $dir;
}

/** Penanda perubahan: hasil yang mulai dihitung sebelum perubahan tidak boleh disimpan sesudahnya */
function dashCacheGen(): string
{
    return (string)@file_get_contents(dashCacheDir() . '/gen');
}

function dashCacheClear(): void
{
    $dir = dashCacheDir();
    @file_put_contents($dir . '/gen', uniqid('', true), LOCK_EX);
    foreach (glob($dir . '/*.json') ?: [] as $f) @unlink($f);
}

/** Dipanggil di awal API yang mengubah data: cache dihapus setelah permintaan selesai */
function dashCacheClearAfterWrite(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') register_shutdown_function('dashCacheClear');
}

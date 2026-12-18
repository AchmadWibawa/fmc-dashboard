<?php
/**
 * Hitung ulang dari seluruh telemetri yang sudah tersimpan:
 *  - HM & engine hours tiap record (HM = I/O 449 + offset kalibrasi)
 *  - angka & validasi timesheet yang masih DRAFT (yang sudah di-ACC tidak diubah)
 * Normalnya tidak perlu: data terlambat dihitung ulang otomatis. Aman dijalankan ulang;
 * sebaiknya listener dihentikan dulu:   php server/backfill_hm.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';

foreach ($pdo->query("SELECT id, name FROM devices")->fetchAll() as $dev) {
    $dId = (int)$dev['id'];
    $pdo->beginTransaction();
    $pdo->prepare("SELECT id FROM devices WHERE id = ? FOR UPDATE")->execute([$dId]);
    $r = rebuildHm($pdo, $dId);
    refreshDeviceDrafts($pdo, $dId, '1000-01-01 00:00:00');
    $pdo->commit();
    printf("%s: %d record, HM = %.2f jam, %d event otomatis\n", $dev['name'], $r['records'], $r['hm'] / 3600, $r['events']);
}

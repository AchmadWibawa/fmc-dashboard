<?php
/**
 * Test alur data dengan MySQL: data terlambat, menunggu data, deteksi per unit, zona waktu.
 * Memakai database sementara (fmc_test_...) yang dibuat dari sql/install.sql lalu dihapus;
 * database asli tidak disentuh. Jalankan dari folder proyek:
 *   C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe tests\integration.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../lib/ops.php';
require __DIR__ . '/../lib/ingest.php';
require __DIR__ . '/../lib/timesheet_days.php';

function logLine(string $msg): void {}

$db = 'fmc_test_' . getmypid();
$pdo->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `$db`");
if ($pdo->query("SELECT DATABASE()")->fetchColumn() !== $db) exit("Gagal memakai database test\n");
register_shutdown_function(function () use ($pdo, $db) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $pdo->exec("DROP DATABASE IF EXISTS `$db`");
});
$schema = preg_replace(['/^--.*$/m', '/^CREATE DATABASE.*?;/ms', '/^USE .*?;/m'], '', file_get_contents(__DIR__ . '/../sql/install.sql'));
foreach (array_filter(array_map('trim', preg_split('/;\s*$/m', $schema))) as $q) $pdo->exec($q);
applyTimezone($pdo);

$ok = 0;
$bad = 0;
function check(string $name, $got, $exp): void
{
    global $ok, $bad;
    if ($got === $exp) { $ok++; return; }
    $bad++;
    echo "  FAIL $name: dapat " . json_encode($got) . ", harusnya " . json_encode($exp) . "\n";
}

$imeiSeq = 100000000000000;
function unit(string $workSource = 'MOVEMENT'): int
{
    global $pdo, $imeiSeq;
    $pdo->prepare("INSERT INTO devices (name, imei, work_source) VALUES (?, ?, ?)")->execute(['U' . ++$imeiSeq, (string)$imeiSeq, $workSource]);
    return (int)$pdo->lastInsertId();
}
/** Record tiap 60 detik; $plan = [[menit mulai, status], ...]; counter 449 naik selama hidup */
function timeline(int $base, array $plan, int $endMin, int $counter0 = 1000): array
{
    $out = [];
    $c = $counter0;
    $prevOn = false;
    for ($m = $plan[0][0]; $m <= $endMin; $m++) {
        $st = 'OFF';
        foreach ($plan as [$from, $s]) if ($m >= $from) $st = $s;
        if ($prevOn) $c += 60;
        $out[] = rec($base + $m * 60, $st, $c);
        $prevOn = $st !== 'OFF';
    }
    return $out;
}
function rec(int $ts, string $st, int $counter, array $io = []): array
{
    return ['ts' => $ts, 'latitude' => -7.4, 'longitude' => 112.7, 'altitude' => 0, 'angle' => 0, 'satellites' => 9, 'speed' => 0,
            'ignition_counter_sec' => $counter, 'io' => $io + [239 => $st === 'OFF' ? 0 : 1, 240 => $st === 'WORK' ? 1 : 0, 449 => $counter],
            'hash' => sha1("$ts|$st|$counter|" . json_encode($io))];
}
function send(int $dev, array $records, int $perPacket = 20): void
{
    global $pdo;
    foreach (array_chunk($records, $perPacket) as $p) saveRecords($p, $dev, 'x', $pdo);
}
function guard(): void
{
    global $pdo;
    $pdo->exec("UPDATE devices SET recalc_marked_at = NULL");   // anggap kiriman sudah tenang
    runSessionGuard($pdo);
}
function session(int $dev, int $in, ?int $out, string $op = 'OP-1'): int
{
    global $pdo;
    $inAt = date('Y-m-d H:i:s', $in);
    $pdo->prepare("INSERT INTO operator_sessions (device_id, operator_code, operator_name, check_in_at, hm_start_sec, status) VALUES (?, ?, 'Uji', ?, ?, 'ACTIVE')")
        ->execute([$dev, $op, $inAt, deviceHmNow($pdo, $dev)]);
    $id = (int)$pdo->lastInsertId();
    if ($out !== null) checkout($id, $out);
    return $id;
}
function checkout(int $sid, int $out): array
{
    global $pdo;
    $at = date('Y-m-d H:i:s', $out);
    $sess = $pdo->query("SELECT * FROM operator_sessions WHERE id = $sid")->fetch();
    $pdo->exec("UPDATE operator_sessions SET status = 'COMPLETED', check_out_at = '$at' WHERE id = $sid");
    return issueTimesheet($pdo, $sess, $at, $at);
}
function ts(int $sid): array|false { global $pdo; return $pdo->query("SELECT * FROM timesheets WHERE session_id = $sid")->fetch(); }
function viols(int $dev, int $base): array
{
    global $pdo;
    return array_map(fn($r) => [(strtotime($r['check_in_at']) - $base) / 60, $r['check_out_at'] ? (strtotime($r['check_out_at']) - $base) / 60 : null, $r['validation_status']],
        $pdo->query("SELECT s.check_in_at, s.check_out_at, t.validation_status FROM operator_sessions s LEFT JOIN timesheets t ON t.session_id = s.id
                     WHERE s.device_id = $dev AND s.status = 'UNASSIGNED_VIOLATION' ORDER BY s.check_in_at")->fetchAll());
}
$base = strtotime('yesterday 08:00');

// ─────────────────────────────────────────────
echo "• Data langsung (tidak terlambat)\n";
$d = unit();
send($d, timeline($base, [[-30, 'OFF'], [-20, 'IDLE'], [-10, 'OFF']], -1), 1);
check('hidup tanpa check-in → 1 pelanggaran', viols($d, $base), [[-20, -10, 'BLOCKED_NO_CHECKIN']]);

// ─────────────────────────────────────────────
echo "• Offline selama sesi, check-out sebelum data masuk, data datang terbalik\n";
$d = unit();
$all = timeline($base, [[-10, 'OFF'], [5, 'WORK'], [120, 'IDLE'], [150, 'WORK'], [300, 'OFF']], 500);
send($d, array_slice($all, 0, 10));
$s = session($d, $base, null);
send($d, array_slice($all, 10, 30));                      // online s/d menit 29
$r = checkout($s, $base + 330 * 60);
check('check-out saat offline → menunggu data', $r['validation_status'], 'WAITING_DATA');
guard();
check('tetap menunggu selama data belum masuk', ts($s)['validation_status'], 'WAITING_DATA');
$late = array_chunk(array_slice($all, 40), 15);
foreach (array_reverse($late) as $p) send($d, $p);         // terbaru dulu, seperti di lapangan
check('belum ada pelanggaran palsu selama kiriman', viols($d, $base), []);
check('unit ditandai hitung ulang', recalcPending($pdo, $d, date('Y-m-d H:i:s', $base + 330 * 60)), true);
guard();
$t = ts($s);
check('timesheet jadi VALID', $t['validation_status'], 'VALID');
check('HM sesi = 295 menit', (int)$t['hm_delta_sec'], 295 * 60);
check('Work = 265 menit', (int)$t['work_sec'], 265 * 60);
check('Idle = 30 menit', (int)$t['idle_sec'], 30 * 60);
check('tidak ada pelanggaran palsu', viols($d, $base), []);
check('tidak ada event HM palsu', (int)$pdo->query("SELECT COUNT(*) FROM hm_adjustments WHERE device_id = $d")->fetchColumn(), 0);
check('semua record punya HM', (int)$pdo->query("SELECT COUNT(*) FROM telemetry_logs WHERE device_id = $d AND hm_total_sec IS NULL")->fetchColumn(), 0);
$before = $pdo->query("SELECT * FROM timesheets WHERE device_id = $d")->fetchAll();
markRecalc($pdo, $d, date('Y-m-d H:i:s', $base));
guard();
check('hitung ulang lagi → hasil sama', $pdo->query("SELECT * FROM timesheets WHERE device_id = $d")->fetchAll(), $before);

// ─────────────────────────────────────────────
echo "• Pemakaian sebelum & sesudah sesi yang datanya terlambat tetap tercatat\n";
$d = unit();
$s = session($d, $base, $base + 60 * 60);
send($d, array_reverse(timeline($base, [[-60, 'OFF'], [-20, 'WORK'], [80, 'OFF'], [90, 'WORK'], [100, 'OFF']], 120)), 7);
guard();
check('pra-scan, lanjut setelah check-out, dan pemakaian berikutnya', viols($d, $base),
    [[-20, 0, 'BLOCKED_NO_CHECKIN'], [61, 80, 'BLOCKED_NO_CHECKIN'], [90, 100, 'BLOCKED_NO_CHECKIN']]);
check('HM awal sesi dari data yang terlambat', (int)ts($s)['hm_start_sec'], 1000 + 20 * 60);

// ─────────────────────────────────────────────
echo "• Timesheet yang sudah di-ACC tidak berubah\n";
$d = unit();
$all = timeline($base, [[-10, 'OFF'], [5, 'WORK'], [100, 'OFF']], 200);
send($d, array_filter($all, fn($r) => $r['ts'] < $base + 30 * 60 || $r['ts'] > $base + 50 * 60));
$s = session($d, $base, $base + 120 * 60);
$pdo->exec("UPDATE timesheets SET approval_status = 'ACC_MANAGER' WHERE session_id = $s");
$before = ts($s);
send($d, $all);
guard();
check('angka & status ACC tetap', ts($s), $before);

// ─────────────────────────────────────────────
echo "• Lupa check-out saat offline, dikoreksi SPV sebelum data masuk\n";
$d = unit();
$all = timeline($base, [[-10, 'OFF'], [5, 'WORK'], [300, 'OFF']], 600);
send($d, array_slice($all, 0, 30));
$s = session($d, $base, null);
guard();
check('ditutup otomatis', ts($s)['validation_status'], 'BLOCKED_NO_CHECKOUT');
$pdo->exec("UPDATE timesheets SET validation_status = 'WAITING_DATA', original_validation_status = 'BLOCKED_NO_CHECKOUT', corrected_at = NOW(),
            validation_note = 'Dikoreksi SPV', check_out_at = '" . date('Y-m-d H:i:s', $base + 310 * 60) . "' WHERE session_id = $s");
send($d, array_slice($all, 30));                           // berurutan, tapi semuanya data lama
guard();
$t = ts($s);
check('VALID setelah data masuk, catatan SPV tetap', [$t['validation_status'], $t['validation_note'], (int)$t['work_sec']], ['VALID', 'Dikoreksi SPV', 295 * 60]);
check('tidak ada pelanggaran palsu', viols($d, $base), []);

// ─────────────────────────────────────────────
echo "• Pelanggaran terpotong karena offline disambung lagi\n";
$d = unit();
$all = timeline($base, [[0, 'OFF'], [10, 'WORK'], [200, 'OFF']], 210);
send($d, array_slice($all, 0, 50));
guard();
check('ditutup sementara di data terakhir', viols($d, $base), [[10, 49, 'BLOCKED_NO_CHECKIN']]);
send($d, array_slice($all, 50));
guard();
check('jadi satu pelanggaran utuh', viols($d, $base), [[10, 200, 'BLOCKED_NO_CHECKIN']]);

// ─────────────────────────────────────────────
echo "• Pelanggaran yang sudah dikoreksi SPV dikunci\n";
$pdo->exec("UPDATE timesheets SET operator_code = 'OP-9', corrected_at = NOW(), validation_status = 'VALID', original_validation_status = 'BLOCKED_NO_CHECKIN' WHERE device_id = $d");
send($d, [rec($base + 20 * 60 + 30, 'WORK', 1000 + 630)]);
guard();
check('tidak ditimpa & tidak dobel', viols($d, $base), [[10, 200, 'VALID']]);

// ─────────────────────────────────────────────
echo "• Detik yang sama & kalibrasi HM\n";
$d = unit();
send($d, [rec($base, 'WORK', 101)]);
send($d, [rec($base, 'WORK', 100)]);
guard();
check('counter lebih kecil pada detik yang sama bukan reset device', (int)$pdo->query("SELECT COUNT(*) FROM hm_adjustments WHERE device_id = $d")->fetchColumn(), 0);
$d = unit();
$all = timeline($base, [[0, 'OFF'], [10, 'WORK'], [100, 'OFF']], 160);
send($d, array_slice($all, 0, 30));
$pdo->exec("UPDATE devices SET hm_total_sec = 360000 WHERE id = $d");
$pdo->exec("INSERT INTO hm_adjustments (device_id, hm_before_sec, hm_after_sec, reason, adjusted_by, adjusted_at) VALUES ($d, 0, 360000, 'kalibrasi', 'Oni', '" . date('Y-m-d H:i:s', $base + 120 * 60) . "')");
check('HM setelah kalibrasi, sebelum ada record baru', hmAt($pdo, $d, date('Y-m-d H:i:s', $base + 130 * 60)), 360000);
send($d, array_slice($all, 30));
guard();
check('pemakaian sebelum jam kalibrasi tidak dihitung dua kali', deviceHmNow($pdo, $d), 360000);

// ─────────────────────────────────────────────
echo "• Deteksi kerja per unit\n";
$io = [2 => 0];
$mov = unit();
$din = unit('DIN2');
foreach ([$mov, $din] as $x) send($x, [rec($base, 'WORK', 10, $io)]);
$st = fn($x) => $pdo->query("SELECT status_label FROM telemetry_logs WHERE device_id = $x")->fetchColumn();
check('paket sama, unit akselerometer → WORK', $st($mov), 'WORK');
check('paket sama, unit pressure switch → IDLE', $st($din), 'IDLE');

// ─────────────────────────────────────────────
echo "• Ganti zona waktu\n";
$d = unit();
$s = session($d, $base, $base + 60 * 60);
$in = fn() => $pdo->query("SELECT check_in_at FROM timesheets WHERE session_id = $s")->fetchColumn();
$dump = fn() => $pdo->query("SELECT * FROM timesheets ORDER BY id")->fetchAll();
$orig = $dump();
changeTimezone($pdo, 'Asia/Makassar');
check('08:00 WIB → 09:00 WITA', substr($in(), 11), '09:00:00');
check('label', tzLabel(), 'WITA');
check('jam di catatan sama dengan kolomnya', (int)$pdo->query("SELECT COUNT(*) FROM timesheets WHERE validation_status = 'BLOCKED_NO_CHECKIN' AND validation_note NOT LIKE CONCAT('%(', check_in_at, ' s/d ', check_out_at, ')')")->fetchColumn(), 0);
check('jam MySQL = jam PHP', abs(strtotime($pdo->query("SELECT NOW()")->fetchColumn()) - time()) <= 2, true);
date_default_timezone_set('Asia/Jakarta');                 // listener yang belum membaca zona baru
send($d, [rec($base + 120 * 60, 'OFF', 5)]);
check('record baru memakai zona terbaru', $pdo->query("SELECT gps_time FROM telemetry_logs WHERE device_id = $d")->fetchColumn(), date('Y-m-d', $base) . ' 11:00:00');
changeTimezone($pdo, 'Asia/Jakarta');
check('kembali ke WIB → data persis semula', $dump(), $orig);

// ─────────────────────────────────────────────
echo "• Unit Luar Site: perjalanan lebih dari 24 jam\n";
$trip0 = strtotime('-5 days 08:00');
$newTruck = function (int $hours) use ($pdo): int {
    $d = unit('MOVE_OR_DIN2');
    $pdo->exec("UPDATE devices SET category = 'LUAR_SITE', trip_max_hours = $hours WHERE id = $d");
    return $d;
};
$d = $newTruck(200);
// Jalan 08:00-12:00, OFF s/d 20:00, jalan lagi 20:00-02:00 (lewat tengah malam), OFF, idle 10:00-11:00 hari kedua
$rows = timeline($trip0, [[0, 'WORK'], [240, 'OFF'], [720, 'WORK'], [1080, 'OFF'], [1560, 'IDLE'], [1620, 'OFF']], 1800);
$lat = -7.4;
foreach ($rows as $i => &$r) { if ($i && $rows[$i - 1]['io'][240]) $lat += 0.005; $r['latitude'] = $lat; }   // ± 556 m per menit saat jalan
unset($r);
$sid = session($d, $trip0, null);
send($d, $rows);
guard();
check('masih berjalan setelah lewat jam kerja & 24 jam', $pdo->query("SELECT status FROM operator_sessions WHERE id = $sid")->fetchColumn(), 'ACTIVE');
checkout($sid, $trip0 + 1800 * 60);
$days = fn(int $dev) => buildTimesheetDays($pdo, $pdo->query(TS_ROW_SELECT . " WHERE t.device_id = $dev ORDER BY t.check_in_at")->fetchAll());
$day = $days($d)[0];
$parts = $day['sessions'][0]['parts'];
check('satu perjalanan, dua tanggal', [$day['is_trip'], count($parts), $parts[0]['to'], $day['sessions'][0]['validation_status']], [true, 2, date('Y-m-d 00:00:00', $trip0 + 86400), 'VALID']);
check('work per tanggal', array_column($parts, 'work_sec'), [8 * 3600, 2 * 3600]);
check('idle per tanggal', array_column($parts, 'idle_sec'), [0, 3600]);
check('off per tanggal', array_column($parts, 'off_sec'), [8 * 3600, 11 * 3600]);
check('HM per tanggal', array_column($parts, 'hm_delta_sec'), [8 * 3600, 3 * 3600]);
foreach (['work_sec', 'idle_sec', 'off_sec', 'nodata_sec', 'hm_delta_sec'] as $k) check("jumlah $k = totalnya", array_sum(array_column($parts, $k)), (int)$day[$k]);
check('jarak ± 333,6 km', abs($day['distance_m'] - 333585) < 700, true);
check('tersimpan & sama saat dibaca lagi', $days($d)[0]['sessions'][0]['parts'] == $parts, true);
changeTimezone($pdo, 'Asia/Jayapura');
$shifted = $days($d)[0];
check('zona waktu berganti → batas tanggal ikut bergeser, total tetap', [array_column($shifted['sessions'][0]['parts'], 'work_sec'), (int)$shifted['work_sec']], [[6 * 3600, 4 * 3600], 10 * 3600]);
changeTimezone($pdo, 'Asia/Jakarta');

// Dua perjalanan pada tanggal yang sama tidak digabung; di Unit Site digabung
foreach ([[$newTruck(72), 2], [unit(), 1]] as [$d, $n]) {
    session($d, $base, $base + 3600);
    session($d, $base + 7200, $base + 10800);
    check("dua sesi sehari → $n timesheet", count($days($d)), $n);
}
// Batas jam diubah saat perjalanan berlangsung
$d = $newTruck(200);
$sid = session($d, $trip0, null);
guard();
check('batas 200 jam belum lewat', $pdo->query("SELECT status FROM operator_sessions WHERE id = $sid")->fetchColumn(), 'ACTIVE');
$pdo->exec("UPDATE devices SET trip_max_hours = 30 WHERE id = $d");
guard();
check('batas diturunkan ke 30 jam → ditutup pada jam ke-30', $pdo->query("SELECT CONCAT(status, ' ', check_out_at) FROM operator_sessions WHERE id = $sid")->fetchColumn(),
    'INVALID_NO_CHECKOUT ' . date('Y-m-d H:i:s', $trip0 + 30 * 3600));
check('catatan menyebut batasnya', str_contains(ts($sid)['validation_note'], 'batas perjalanan 30 jam'), true);

// ─────────────────────────────────────────────
echo "• Acak: data terlambat & teracak = hasil data langsung\n";
mt_srand(920);
for ($i = 0; $i < 25; $i++) {
    $plan = [[0, 'OFF']];
    for ($m = 0; $m < 480;) { $m += mt_rand(3, 60); $plan[] = [$m, ['OFF', 'IDLE', 'WORK'][mt_rand(0, 2)]]; }
    $all = timeline($base, $plan, 540);
    if ($i % 2) { $cut = mt_rand(50, 300); array_splice($all, $cut, mt_rand(5, 80)); }   // ada data yang memang hilang
    $in1 = mt_rand(10, 100); $out1 = $in1 + mt_rand(20, 150); $in2 = $out1 + mt_rand(5, 60); $out2 = $in2 + mt_rand(20, 150);
    $res = [];
    foreach (['urut', 'acak'] as $mode) {
        $d = unit();
        $sA = session($d, $base + $in1 * 60, $base + $out1 * 60 + 30);
        $sB = session($d, $base + $in2 * 60, $base + $out2 * 60 + 30);
        $rows = $all;
        if ($mode === 'acak') {
            $chunks = array_chunk($rows, mt_rand(5, 40));
            shuffle($chunks);
            foreach ($chunks as $n => $c) { send($d, $c); if ($n % 5 === 0) guard(); }
        } else {
            send($d, $rows);
        }
        guard();
        $pick = fn($t) => [$t['validation_status'], $t['hm_start_sec'], $t['hm_end_sec'], $t['work_sec'], $t['idle_sec']];
        $res[$mode] = [viols($d, $base), $pick(ts($sA)), $pick(ts($sB)), deviceHmNow($pdo, $d)];
    }
    check("putaran $i", $res['acak'], $res['urut']);
    $expect = violationIntervals(array_map(fn($r) => [$r['ts'], $r['io'][239] ? 'WORK' : 'OFF'], $all),
        [[$base + $in1 * 60, $base + $out1 * 60 + 30], [$base + $in2 * 60, $base + $out2 * 60 + 30]]);
    check("putaran $i jumlah pelanggaran", count($res['acak'][0]), count($expect));
}

// edgeRecord: beberapa record di detik yang sama, dan HM yang belum dihitung dilewati
$pdo->exec("INSERT INTO devices (name, imei) VALUES ('Edge', '990000000000001')");
$eId = (int)$pdo->lastInsertId();
$st = $pdo->prepare("INSERT INTO telemetry_logs (device_id, imei, gps_time, latitude, longitude, hm_total_sec, record_hash) VALUES (?, '990000000000001', ?, 0, 0, ?, UNHEX(?))");
foreach ([['08:00:00', 120], ['08:00:00', 100], ['09:00:00', 300], ['09:00:00', 280], ['10:00:00', null]] as $i => [$jam, $hm]) $st->execute([$eId, "2026-01-01 $jam", $hm, sha1("edge$i")]);
check('edgeRecord terakhir = nilai terbesar', (int)edgeRecord($pdo, $eId, 'hm_total_sec', 'gps_time <= ?', ['2026-01-01 11:00:00'])['val'], 300);
check('edgeRecord pertama = nilai terkecil', (int)edgeRecord($pdo, $eId, 'hm_total_sec', 'gps_time >= ?', ['2026-01-01 00:00:00'], false)['val'], 100);
check('edgeRecord tanpa data', edgeRecord($pdo, $eId, 'hm_total_sec', 'gps_time < ?', ['2026-01-01 08:00:00']), null);

// Hitung ulang: lebih dari satu kelompok tulis (500 record), dan dibatasi satu unit per giliran
$pdo->exec("INSERT INTO devices (name, imei) VALUES ('Batch A', '990000000000002'), ('Batch B', '990000000000003')");
$ids = $pdo->query("SELECT id FROM devices WHERE imei IN ('990000000000002', '990000000000003') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$st = $pdo->prepare("INSERT INTO telemetry_logs (device_id, imei, gps_time, latitude, longitude, ignition, status_label, ignition_counter_sec, record_hash) VALUES (?, 'x', ?, 0, 0, 1, 'WORK', ?, UNHEX(?))");
$t0 = strtotime('2026-01-02 08:00:00');
foreach ($ids as $id) {
    for ($i = 0; $i < 1203; $i++) $st->execute([$id, date('Y-m-d H:i:s', $t0 + $i * 10), 5000 + $i * 10, sha1("batch$id-$i")]);
    $pdo->prepare("UPDATE devices SET recalc_from = '2026-01-02 08:00:00', recalc_marked_at = NULL WHERE id = ?")->execute([$id]);
}
check('processRecalcs dibatasi 1 unit', processRecalcs($pdo, 1), 1);
check('satu unit masih menunggu', (int)$pdo->query("SELECT COUNT(*) FROM devices WHERE recalc_from IS NOT NULL AND id IN ($ids[0], $ids[1])")->fetchColumn(), 1);
check('giliran berikutnya', processRecalcs($pdo, 1), 1);
check('HM & engine hours semua record benar', (int)$pdo->query("SELECT COUNT(*) FROM telemetry_logs WHERE device_id IN ($ids[0], $ids[1])
    AND CAST(hm_total_sec AS SIGNED) - 5000 = ignition_counter_sec - 5000 AND engine_hours_sec = ignition_counter_sec - 5000")->fetchColumn(), 2406);

echo "\n$ok lulus, $bad gagal\n";
exit($bad ? 1 : 0);

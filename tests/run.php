<?php
/**
 * Test logika inti (tanpa database). Jalankan dari folder proyek:
 *   C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe tests\run.php
 * Exit code 0 = semua lulus, 1 = ada yang gagal.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . '/../lib/ops.php';
require_once __DIR__ . '/../lib/xlsx.php';
require_once __DIR__ . '/../lib/timesheet_report.php';
require_once __DIR__ . '/../lib/track.php';

$ok = 0;
$bad = 0;
$group = '';
function group(string $name): void { global $group; $group = $name; echo "• $name\n"; }
function check(string $name, $got, $exp): void
{
    global $ok, $bad, $group;
    if ($got === $exp) { $ok++; return; }
    $bad++;
    echo "  FAIL [$group] $name: dapat " . json_encode($got) . ", harusnya " . json_encode($exp) . "\n";
}

// ─────────────────────────────────────────────
group('HM: I/O 449 + offset (hmStep)');
$t = strtotime('2026-12-15 10:00:00');
check('449 pertama → ikut nilainya', hmStep(null, null, 5000, $t), ['delta' => 5000, 'event' => null]);
check('record tanpa 449 → tidak berubah', hmStep(100, $t, null, $t + 60)['delta'], 0);
check('naik normal +60', hmStep(100, $t, 160, $t + 60), ['delta' => 60, 'event' => null]);
$r = hmStep(5000, $t, 30, $t + 60);
check('counter turun → delta 0', $r['delta'], 0);
check('counter turun → dicatat', $r['event'] !== null, true);
$r = hmStep(100, $t, 100 + 36000, $t + 60);
check('lompatan besar → diikuti', $r['delta'], 36000);
check('lompatan besar → dicatat', $r['event'] !== null, true);

// ─────────────────────────────────────────────
group('Engine hours harian (engineDayStep)');
check('record pertama', engineDayStep(null, $t), 0);
check('IDLE +60 detik', engineDayStep(['gps_time' => '2026-12-15 10:00:00', 'status_label' => 'IDLE', 'engine_hours_sec' => 120], $t + 60), 180);
check('OFF tidak menambah', engineDayStep(['gps_time' => '2026-12-15 10:00:00', 'status_label' => 'OFF', 'engine_hours_sec' => 120], $t + 60), 120);
check('jeda data dibatasi 600 detik', engineDayStep(['gps_time' => '2026-12-15 10:00:00', 'status_label' => 'WORK', 'engine_hours_sec' => 0], $t + 3600), 600);
check('lewat tengah malam → dipotong', engineDayStep(['gps_time' => '2026-12-14 23:58:00', 'status_label' => 'WORK', 'engine_hours_sec' => 9999], strtotime('2026-12-15 00:01:00')), 60);
check('hari baru setelah OFF → 0', engineDayStep(['gps_time' => '2026-12-14 23:58:00', 'status_label' => 'OFF', 'engine_hours_sec' => 9999], strtotime('2026-12-15 00:01:00')), 0);

// ─────────────────────────────────────────────
group('Status WORK / IDLE / OFF (classifyStatus)');
$cases = [
    // [io, speed, sumber, harapan, keterangan]
    [[239 => 0, 240 => 1, 2 => 1], 0, 'MOVEMENT', 'OFF', 'ignition off'],
    [[239 => 1, 240 => 0], 0, 'MOVEMENT', 'IDLE', 'hidup diam'],
    [[239 => 1, 240 => 1], 0, 'MOVEMENT', 'WORK', 'hidup + gerak'],
    [[239 => 1, 240 => 0], 5, 'MOVEMENT', 'WORK', 'travel (speed > 3)'],
    [[239 => 1, 240 => 1, 2 => 0], 0, 'DIN2', 'IDLE', 'getar tapi hidrolik diam'],
    [[239 => 1, 240 => 0, 2 => 1], 0, 'DIN2', 'WORK', 'pressure switch aktif'],
    [[239 => 1, 240 => 1], 0, 'DIN2', 'WORK', 'I/O 2 tidak dikirim → fallback movement'],
    [[239 => 1, 240 => 0, 2 => 1], 0, 'MOVE_OR_DIN2', 'WORK', 'truk diam, pompa menyala'],
    [[239 => 1, 240 => 1, 2 => 0], 0, 'MOVE_OR_DIN2', 'WORK', 'truk bergerak, pompa mati'],
    [[239 => 1, 240 => 0, 2 => 0], 0, 'MOVE_OR_DIN2', 'IDLE', 'truk diam, pompa mati'],
    [[], 0, 'MOVEMENT', 'OFF', 'tanpa I/O'],
];
foreach ($cases as [$io, $spd, $src, $exp, $label]) {
    check($label, classifyStatus($io, $spd, $src)['status'], $exp);
}

// ─────────────────────────────────────────────
group('Format jam laporan');
check('0 detik', hms(0), '0:00');
check('1j 30m', hms(5400), '1:30');
check('> 24 jam tidak kembali ke 0', hms(31 * 3600 + 20 * 60), '31:20');
check('negatif dianggap 0', hms(-50), '0:00');
check('label operator', operatorLabel('OP-1', 'Budi'), 'OP-1 - Budi');
check('label tanpa check-in', operatorLabel('UNASSIGNED', null), 'Tanpa Check-In (belum dikoreksi)');

// ─────────────────────────────────────────────
group('Export Excel (SimpleXlsx)');
$x = new SimpleXlsx();
$x->addSheet('Data/Uji:1', [['Nama', 'Jam'], ['A & <B> "c"', 7.5], ['Budi', 3]], ['header_row' => 1, 'widths' => [20, 10]]);
$x->addSheet('Kedua', [['x']]);
$bin = $x->build();
check('diawali signature ZIP', substr($bin, 0, 4), "PK\x03\x04");

// Baca isi ZIP (local file header) tanpa ekstensi zip
$entries = [];
for ($p = 0; substr($bin, $p, 4) === "PK\x03\x04";) {
    $h = unpack('vver/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen', substr($bin, $p + 4, 26));
    $name = substr($bin, $p + 30, $h['nlen']);
    $data = gzinflate(substr($bin, $p + 30 + $h['nlen'] + $h['elen'], $h['csize']));
    $entries[$name] = ['data' => $data, 'crc_ok' => crc32($data) === $h['crc'] && strlen($data) === $h['size']];
    $p += 30 + $h['nlen'] + $h['elen'] + $h['csize'];
}
check('7 file di dalam xlsx (5 inti + 2 sheet)', count($entries), 7);
check('semua CRC cocok', array_sum(array_map(fn($e) => (int)$e['crc_ok'], $entries)), count($entries));
$allXmlOk = true;
foreach ($entries as $e) { if (@simplexml_load_string($e['data']) === false) $allXmlOk = false; }
check('semua XML valid', $allXmlOk, true);
$s1 = $entries['xl/worksheets/sheet1.xml']['data'] ?? '';
check('karakter khusus di-escape', str_contains($s1, 'A &amp; &lt;B&gt; &quot;c&quot;'), true);
check('angka desimal disimpan sebagai angka', str_contains($s1, '<c r="B2" s="2"><v>7.5</v></c>'), true);
check('header di-freeze', str_contains($s1, 'state="frozen"'), true);
check('autofilter', str_contains($s1, '<autoFilter ref="A1:B3"/>'), true);
check('nama sheet dibersihkan', str_contains($entries['xl/workbook.xml']['data'], 'name="Data Uji 1"'), true);
check('ZIP ditutup end-of-central-directory', substr($bin, -22, 4), "PK\x05\x06");

// ─────────────────────────────────────────────
group('Riwayat rute (buildTrack)');
// posisi dalam meter ke utara dari titik awal
$g = fn(int $sec, float $m, string $st = 'WORK', int $spd = 0, int $sat = 12) =>
    ['ts' => $t + $sec, 'lat' => -7.48 + $m / 111194.93, 'lng' => 112.71, 'speed' => $spd, 'sat' => $sat, 'status' => $st];
check('tanpa data', buildTrack([])['summary']['distance_m'], 0);
$r = buildTrack([$g(0, 0), $g(10, 100, 'WORK', 36), $g(20, 200, 'WORK', 40)]);
check('jarak 200 m', $r['summary']['distance_m'], 200);
check('kecepatan ruas 36 km/j', $r['points'][1]['kmh'], 36);
check('kecepatan tertinggi', $r['summary']['max_kmh'], 40);
$r = buildTrack([$g(0, 0, 'OFF'), $g(60, 8, 'OFF'), $g(120, 30, 'OFF'), $g(180, 5, 'OFF'), $g(240, 0, 'OFF')]);
check('GPS bergeser saat mesin mati tidak menambah jarak', $r['summary']['distance_m'], 0);
check('terbaca 1 titik berhenti 4 menit', [count($r['stops']), $r['stops'][0]['to'] - $r['stops'][0]['from'], $r['stops'][0]['on']], [1, 240, 0]);
$r = buildTrack([$g(0, 0, 'IDLE'), $g(100, 0, 'IDLE'), $g(200, 0, 'OFF'), $g(300, 0, 'OFF'), $g(310, 100, 'WORK')]);
check('lama mesin hidup saat berhenti', [$r['stops'][0]['to'] - $r['stops'][0]['from'], $r['stops'][0]['on']], [300, 200]);
$r = buildTrack([$g(0, 0), $g(10, 5000), $g(20, 100), $g(30, 200)]);
check('satu titik melompat dibuang', [$r['summary']['distance_m'], $r['summary']['dropped']], [200, 1]);
$r = buildTrack([$g(0, 0), $g(10, 50000), $g(20, 50100), $g(30, 50200), $g(40, 50300)]);
check('posisi awal yang salah tidak membuang sisa rute', [count($r['points']), $r['summary']['distance_m']], [5, 300]);
$r = buildTrack([$g(0, 0), $g(10, 900, 'WORK', 0, 0), $g(20, 100)]);
check('tanpa fix satelit diabaikan', $r['summary']['distance_m'], 100);
$r = buildTrack([$g(0, 0), $g(3600, 2000), $g(3610, 2100)]);
check('jeda data: jarak dipisah', [$r['summary']['distance_m'], $r['summary']['gap_distance_m'], $r['points'][1]['gap']], [100, 2000, true]);

// ─────────────────────────────────────────────
group('Lama mesin OFF & ACC harian');
check('gabung rentang', rangesUnion([[5, 9], [0, 3], [3, 6]]), [[0, 9]]);
check('potong rentang', rangesSubtract([[0, 10]], [[2, 4], [8, 20]]), [[0, 2], [4, 8]]);
// sesi 0-100 & 300-400, mesin OFF 100-300
$own = [[0, 100], [300, 400]];
check('jeda antar sesi dihitung off', splitOffTime($own, [], [[100, 300]], []), ['off_sec' => 200, 'nodata_sec' => 0]);
check('pemakaian operator lain dikeluarkan', splitOffTime($own, [[150, 250]], [[100, 150], [250, 300]], []), ['off_sec' => 100, 'nodata_sec' => 0]);
check('tanpa data dipisah', splitOffTime($own, [], [[100, 120], [200, 300]], [[120, 200]]), ['off_sec' => 120, 'nodata_sec' => 80]);
check('di luar sesi pertama & terakhir tidak dihitung', splitOffTime($own, [], [[-500, -1], [100, 300], [400, 900]], []), ['off_sec' => 200, 'nodata_sec' => 0]);
check('mesin hidup terus → off 0', splitOffTime([[0, 100]], [], [], []), ['off_sec' => 0, 'nodata_sec' => 0]);
$s = fn($id, $acc, $val = 'VALID') => ['id' => $id, 'approval_status' => $acc, 'validation_status' => $val, 'check_out_at' => 'x'];
$a = dayApproval([$s(1, 'DRAFT'), $s(2, 'DRAFT')]);
check('semua draft → ACC OPERATOR', [$a['next_stage'], $a['acc_ids'], $a['can_acc']], ['OPERATOR', [1, 2], true]);
$a = dayApproval([$s(1, 'ACC_MANAGER'), $s(2, 'DRAFT')]);
check('sesi susulan di-ACC sendiri', [$a['next_stage'], $a['acc_ids']], ['OPERATOR', [2]]);
$a = dayApproval([$s(1, 'DRAFT'), $s(2, 'DRAFT', 'WAITING_DATA')]);
check('ada yang belum valid → ACC dikunci', [$a['can_acc'], $a['blocked']], [false, 1]);
$a = dayApproval([$s(1, 'ACC_MANAGER')]);
check('selesai', [$a['next_stage'], $a['can_acc']], [null, false]);

// rangesWithin: hanya rentang yang bersinggungan
$r = [[0, 10], [20, 30], [40, 50]];
check('rangesWithin tengah', rangesWithin($r, 25, 45), [[20, 30], [40, 50]]);
check('rangesWithin batas tidak ikut', rangesWithin($r, 10, 20), []);
check('rangesWithin kosong', rangesWithin([], 0, 5), []);

// Peringatan unit berhenti mengirim data
$set = ['alert_on_min' => '15', 'alert_off_hours' => '2', 'alert_sleep_hours' => '24'];
$mode = fn(?string $st, int $sleep, ?int $silent) => silenceAlert($set, $st, $sleep, $silent === null ? null : 1000000 - $silent, 1000000)['mode'] ?? null;
check('mesin hidup, diam 14 menit → wajar', $mode('WORK', 0, 14 * 60), null);
check('mesin hidup, diam 15 menit → peringatan', $mode('IDLE', 0, 15 * 60), 'ON');
check('OFF, diam 1 jam 59 menit → wajar', $mode('OFF', 0, 119 * 60), null);
check('OFF, diam 2 jam → peringatan', $mode('OFF', 0, 7200), 'OFF');
check('OFF & tidur, diam 10 jam → wajar', $mode('OFF', 3, 36000), null);
check('OFF & tidur, diam 24 jam → peringatan', $mode('OFF', 3, 86400), 'SLEEP');
check('belum pernah mengirim data', [$mode(null, 0, null), $mode(null, 0, 99999)], [null, null]);
$u = fn(?string $st, int $sleep, int $silent) => ['alert' => silenceAlert($set, $st, $sleep, 1000000 - $silent, 1000000), 'silent_sec' => $silent];
check('semua diam → server', allUnitsSilent($set, [$u('WORK', 0, 1000), $u('OFF', 0, 1010), $u('OFF', 3, 5000)]), true);
check('satu masih mengirim → bukan server', allUnitsSilent($set, [$u('WORK', 0, 1000), $u('OFF', 0, 30)]), false);
check('semua tidur wajar → tidak ada peringatan', allUnitsSilent($set, [$u('OFF', 3, 5000), $u('OFF', 3, 6000)]), false);
check('satu unit saja tidak bisa dipastikan', allUnitsSilent($set, [$u('WORK', 0, 5000)]), false);

// Batas rentang laporan
check('rentang 92 hari boleh', reportRangeError('2026-01-01', '2026-04-02'), null);
check('rentang 93 hari ditolak', reportRangeError('2026-01-01', '2026-04-03') !== null, true);
check('melewati pergantian zona/DST tetap dihitung per hari', reportRangeError('2026-03-01', '2026-05-31'), null);

// Penipisan data log lama: lama WORK / IDLE / OFF / tanpa data harus tetap sama
require_once __DIR__ . '/../lib/log_archive.php';
$seq = function (array $spec): array {   // [[detik, status, speed], ...] → rows
    return array_map(fn($x) => ['ts' => 1000000 + $x[0], 'status' => $x[1], 'speed' => $x[2] ?? 0], $spec);
};
$thinCheck = function (string $name, array $rows, ?int $maxKept = null) {
    $flags = thinKeep($rows);
    $kept = array_values(array_filter($rows, fn($i) => $flags[$i], ARRAY_FILTER_USE_KEY));
    check("$name: lama status sama", statusCoverage($kept), statusCoverage($rows));
    if ($maxKept !== null) check("$name: tersisa <= $maxKept dari " . count($rows), count($kept) <= $maxKept, true);
};
$work = [];
for ($t = 0; $t < 8 * 3600; $t += 14) $work[] = [$t, 'WORK', 0];
$thinCheck('kerja 8 jam tiap 14 dtk', $seq($work), 130);
$mix = [];
for ($t = 0; $t < 3600; $t += 14) $mix[] = [$t, ['WORK', 'WORK', 'IDLE', 'WORK', 'OFF'][intdiv($t, 700) % 5], 0];
$thinCheck('status berganti-ganti', $seq($mix));
$thinCheck('jeda data 20 menit di tengah', $seq([[0, 'WORK'], [14, 'WORK'], [28, 'WORK'], [1228, 'WORK'], [1242, 'WORK'], [1256, 'WORK']]));
$thinCheck('jeda pas 600 dtk & 601 dtk', $seq([[0, 'OFF'], [60, 'OFF'], [660, 'OFF'], [720, 'OFF'], [1321, 'OFF'], [1380, 'OFF']]));
$move = [];
for ($t = 0; $t < 1800; $t += 10) $move[] = [$t, 'WORK', 40];
$flags = thinKeep($seq($move));
check('unit bergerak: tersisa sekitar 1 titik per menit', count(array_filter($flags)) >= 29 && count(array_filter($flags)) <= 32, true);
$rnd = [];
mt_srand(7);
for ($t = 0, $i = 0; $i < 3000; $i++, $t += mt_rand(1, 900)) $rnd[] = [$t, ['WORK', 'IDLE', 'OFF'][mt_rand(0, 20) === 0 ? mt_rand(0, 2) : 0], mt_rand(0, 1) ? 0 : 20];
$thinCheck('3000 record acak (jeda 1-900 dtk)', $seq($rnd));
// Jam check-in / check-out: Work/Idle yang dihitung ulang dari log harus sama
$sess = [];
for ($t = 0; $t < 7200; $t += 13) $sess[] = [$t, $t < 2000 ? 'OFF' : ($t % 600 < 300 ? 'WORK' : 'IDLE'), 0];
$rows = $seq($sess);
$pins = [1000000 + 2250, 1000000 + 6001];
$flags = thinKeep($rows, $pins);
$kept = array_values(array_filter($rows, fn($i) => $flags[$i], ARRAY_FILTER_USE_KEY));
check('work/idle sesi dari log tipis sama', windowStats($kept, $pins[0], $pins[1]), windowStats($rows, $pins[0], $pins[1]));
check('tanpa penanda sesi bisa berbeda (alasan penanda dibuat)', windowStats(array_values(array_filter($rows, fn($i) => thinKeep($rows)[$i], ARRAY_FILTER_USE_KEY)), $pins[0], $pins[1]) !== windowStats($rows, $pins[0], $pins[1]), true);
$hmRows = $seq([[0, 'WORK'], [14, 'WORK'], [28, 'WORK'], [42, 'WORK'], [56, 'WORK']]);
foreach ($hmRows as $i => &$r) $r['hmnull'] = $i >= 3;
unset($r);
check('record terakhir sebelum HM berhenti terbaca disimpan', thinKeep($hmRows)[2], true);
check('sidik arsip berbeda bila isi berbeda', archiveFingerprint([[1, 'ab']]) !== archiveFingerprint([[1, 'ac']]), true);

echo "\n$ok lulus, $bad gagal\n";
exit($bad ? 1 : 0);

<?php
/**
 * Test logika inti (tanpa database). Jalankan dari folder proyek:
 *   C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe tests\run.php
 * Exit code 0 = semua lulus, 1 = ada yang gagal.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
date_default_timezone_set('Asia/Jakarta');
require __DIR__ . '/../lib/ops.php';
require __DIR__ . '/../lib/xlsx.php';
require __DIR__ . '/../lib/timesheet_report.php';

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

echo "\n$ok lulus, $bad gagal\n";
exit($bad ? 1 : 0);

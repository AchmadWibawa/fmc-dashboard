<?php
/**
 * Export timesheet ke Excel (.xlsx). Filter sama dengan cetak PDF: from, to, device_id, operator_code, category.
 * Kolom jam ditulis sebagai angka desimal (jam) agar bisa langsung dijumlah / dipivot di Excel.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';
require_once __DIR__ . '/../lib/timesheet_report.php';
require_once __DIR__ . '/../lib/xlsx.php';

guardReportRange($_GET);
$rep = timesheetReport($pdo, $_GET);
$jam = fn($sec) => round(((int)$sec) / 3600, 2);
$km = fn($m) => $m === null ? null : round($m / 1000, 2);

$x = new SimpleXlsx();

// ── Sheet 1: Info & total ──
$x->addSheet('Info', [
    [['v' => 'LAPORAN TIMESHEET OPERASIONAL ALAT BERAT', 's' => SimpleXlsx::S_TITLE]],
    [],
    [['v' => 'Periode', 's' => SimpleXlsx::S_BOLD], "{$rep['from']} s/d {$rep['to']}"],
    [['v' => 'Unit', 's' => SimpleXlsx::S_BOLD], $rep['unitLabel']],
    [['v' => 'Operator', 's' => SimpleXlsx::S_BOLD], $rep['opLabel']],
    [['v' => 'Diekspor', 's' => SimpleXlsx::S_BOLD], date('Y-m-d H:i:s') . ' ' . tzLabel()],
    [],
    [['v' => 'Timesheet harian', 's' => SimpleXlsx::S_BOLD], count($rep['days'])],
    [['v' => 'Jumlah sesi', 's' => SimpleXlsx::S_BOLD], count($rep['rows'])],
    [['v' => 'Total Δ HM (jam)', 's' => SimpleXlsx::S_BOLD], $jam($rep['sum']['hm'])],
    [['v' => 'Total Work (jam)', 's' => SimpleXlsx::S_BOLD], $jam($rep['sum']['work'])],
    [['v' => 'Total Idle (jam)', 's' => SimpleXlsx::S_BOLD], $jam($rep['sum']['idle'])],
    [['v' => 'Total Off (jam)', 's' => SimpleXlsx::S_BOLD], $jam($rep['sum']['off'])],
    [['v' => 'Tanpa data (jam)', 's' => SimpleXlsx::S_BOLD], $jam($rep['sum']['nodata'])],
    [['v' => 'Jarak Luar Site (km)', 's' => SimpleXlsx::S_BOLD], $km($rep['sum']['distance'])],
    [],
    ['HM dari Ignition On Counter FMC920 (I/O 449) + offset kalibrasi. Work/Idle dari status telemetri.'],
    ['Off = mesin mati dari mulai sesi pertama s/d akhir sesi terakhir hari itu, termasuk jeda antar sesi; di luar pemakaian operator lain & waktu tanpa data device.'],
    ['Unit Luar Site: satu perjalanan = satu timesheet pada tanggal berangkat. Jarak dihitung dari titik GPS, bisa sedikit berbeda dari odometer.'],
    ['Timesheet yang digabung (lupa scan Check-In) sudah termasuk di baris operator tujuannya.'],
], ['widths' => [22, 60]]);

// ── Sheet 2: Timesheet harian (1 baris per operator + unit + tanggal) ──
$daily = [['Tanggal', 'Unit', 'IMEI', 'NIK Operator', 'Nama Operator', 'Mulai', 'Selesai', 'Jumlah Sesi', 'HM Awal (jam)', 'HM Akhir (jam)',
           'Δ HM (jam)', 'Work (jam)', 'Idle (jam)', 'Off (jam)', 'Tanpa Data (jam)', 'Sesi Belum Valid', 'Status ACC', 'Jenis', 'Jarak (km)']];
foreach ($rep['days'] as $d) {
    $daily[] = [$d['timesheet_date'], $d['device_name'], $d['imei'], $d['operator_code'], $d['operator_name'], $d['first_at'], $d['last_at'], $d['session_count'],
        $jam($d['hm_start_sec']), $jam($d['hm_end_sec']), $jam($d['hm_delta_sec']), $jam($d['work_sec']), $jam($d['idle_sec']), $jam($d['off_sec']), $jam($d['nodata_sec']),
        $d['blocked'], dayApprovalLabel($d), $d['is_trip'] ? 'Perjalanan' : 'Harian', $km($d['distance_m'])];
}
$x->addSheet('Timesheet Harian', $daily, ['header_row' => 1, 'widths' => [11, 18, 17, 13, 22, 19, 19, 11, 12, 12, 11, 10, 10, 10, 14, 14, 28, 12, 11]]);

// ── Rincian perjalanan per tanggal (hanya bila ada) ──
$trip = [['Unit', 'NIK Operator', 'Nama Operator', 'Berangkat', 'Kembali', 'Tanggal', 'Jam', 'Δ HM (jam)', 'Work (jam)', 'Idle (jam)',
          'Off (jam)', 'Tanpa Data (jam)', 'Jarak (km)', 'Perkiraan Jarak Tanpa Data (km)']];
foreach ($rep['days'] as $d) {
    if (!$d['is_trip']) continue;
    foreach ($d['sessions'][0]['parts'] as $p) {
        $trip[] = [$d['device_name'], $d['operator_code'], $d['operator_name'], $d['first_at'], $d['last_at'], $p['date'], partHours($p),
            $jam($p['hm_delta_sec']), $jam($p['work_sec']), $jam($p['idle_sec']), $jam($p['off_sec']), $jam($p['nodata_sec']), $km($p['distance_m']), $km($p['gap_distance_m'])];
    }
}
if (count($trip) > 1) $x->addSheet('Rincian Perjalanan', $trip, ['header_row' => 1, 'widths' => [18, 13, 22, 19, 19, 11, 14, 11, 10, 10, 10, 14, 11, 28]]);

// ── Sheet 3: Rincian sesi ──
$detail = [[
    'Tanggal', 'Unit', 'IMEI', 'NIK Operator', 'Nama Operator', 'Check-In', 'Check-Out', 'Scan Check-In Asli',
    'HM Awal (jam)', 'HM Akhir (jam)', 'Δ HM (jam)', 'Work (jam)', 'Idle (jam)', 'Off (jam)', 'Tanpa Data (jam)',
    'Validasi', 'Validasi Awal', 'Catatan Validasi', 'Status ACC', 'ACC Operator', 'ACC SPV Oleh', 'ACC SPV',
    'ACC Manager Oleh', 'ACC Manager', 'Dikoreksi Oleh', 'Alasan Koreksi',
]];
foreach ($rep['rows'] as $r) {
    $detail[] = [
        $r['timesheet_date'], $r['device_name'], $r['imei'], $r['operator_code'], $r['operator_name'],
        $r['check_in_at'], $r['check_out_at'] ?? 'Tidak Check-Out', $r['scan_check_in_at'],
        $jam($r['hm_start_sec']), $jam($r['hm_end_sec']), $jam($r['hm_delta_sec']), $jam($r['work_sec']), $jam($r['idle_sec']), $jam($r['off_sec']), $jam($r['nodata_sec']),
        $r['validation_status'], $r['original_validation_status'], $r['validation_note'], $r['approval_status'],
        $r['acc_operator_at'], $r['acc_spv_by'], $r['acc_spv_at'], $r['acc_manager_by'], $r['acc_manager_at'],
        $r['corrected_by'], $r['correction_reason'],
    ];
}
$x->addSheet('Rincian Sesi', $detail, [
    'header_row' => 1,
    'widths' => [11, 18, 17, 13, 22, 19, 19, 19, 12, 12, 11, 10, 10, 10, 14, 22, 22, 50, 14, 19, 18, 19, 18, 19, 16, 40],
]);

// ── Sheet 4: Rekap per operator ──
$op = [['NIK Operator', 'Nama Operator', 'Unit yang Dioperasikan', 'Jumlah Hari', 'Jumlah Sesi', 'Sesi Valid', 'Δ HM (jam)', 'Work (jam)', 'Idle (jam)', 'Off (jam)', 'Tanpa Data (jam)']];
foreach ($rep['byOp'] as $code => $o) {
    $op[] = [$code, $code === 'UNASSIGNED' ? operatorLabel($code, null) : $o['name'], implode(', ', array_keys($o['units'])),
             $o['days'], $o['n'], $o['valid'], $jam($o['hm']), $jam($o['work']), $jam($o['idle']), $jam($o['off']), $jam($o['nodata'])];
}
$x->addSheet('Rekap Operator', $op, ['header_row' => 1, 'widths' => [14, 24, 40, 12, 12, 11, 12, 12, 12, 12, 15]]);

// ── Sheet 5: Rekap per unit ──
$un = [['Unit', 'Operator', 'Jumlah Sesi', 'Δ HM (jam)', 'Work (jam)', 'Idle (jam)', 'Off (jam)', 'Tanpa Data (jam)', 'Jarak (km)']];
foreach ($rep['byUnit'] as $name => $u) {
    $un[] = [$name, implode(', ', array_keys($u['ops'])), $u['n'], $jam($u['hm']), $jam($u['work']), $jam($u['idle']), $jam($u['off']), $jam($u['nodata']), $u['distance'] > 0 ? $km($u['distance']) : null];
}
$x->addSheet('Rekap Unit', $un, ['header_row' => 1, 'widths' => [20, 50, 12, 12, 12, 12, 12, 15, 11]]);

$suffix = $rep['opCode'] !== '' ? '_' . preg_replace('/[^A-Za-z0-9_-]/', '', $rep['opCode']) : '';
$x->download("timesheet_{$rep['from']}_sd_{$rep['to']}{$suffix}.xlsx");

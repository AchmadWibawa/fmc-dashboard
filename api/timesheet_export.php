<?php
/**
 * Export timesheet ke Excel (.xlsx). Filter sama dengan cetak PDF: from, to, device_id, operator_code.
 * Kolom jam ditulis sebagai angka desimal (jam) agar bisa langsung dijumlah / dipivot di Excel.
 */
date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/timesheet_report.php';
require_once __DIR__ . '/../lib/xlsx.php';

$rep = timesheetReport($pdo, $_GET);
$jam = fn($sec) => round(((int)$sec) / 3600, 2);

$x = new SimpleXlsx();

// ── Sheet 1: Info & total ──
$x->addSheet('Info', [
    [['v' => 'LAPORAN TIMESHEET OPERASIONAL ALAT BERAT', 's' => SimpleXlsx::S_TITLE]],
    [],
    [['v' => 'Periode', 's' => SimpleXlsx::S_BOLD], "{$rep['from']} s/d {$rep['to']}"],
    [['v' => 'Unit', 's' => SimpleXlsx::S_BOLD], $rep['unitLabel']],
    [['v' => 'Operator', 's' => SimpleXlsx::S_BOLD], $rep['opLabel']],
    [['v' => 'Diekspor', 's' => SimpleXlsx::S_BOLD], date('Y-m-d H:i:s') . ' WIB'],
    [],
    [['v' => 'Jumlah timesheet', 's' => SimpleXlsx::S_BOLD], count($rep['rows'])],
    [['v' => 'Total Δ HM (jam)', 's' => SimpleXlsx::S_BOLD], $jam($rep['sum']['hm'])],
    [['v' => 'Total Work (jam)', 's' => SimpleXlsx::S_BOLD], $jam($rep['sum']['work'])],
    [['v' => 'Total Idle (jam)', 's' => SimpleXlsx::S_BOLD], $jam($rep['sum']['idle'])],
    [],
    ['HM dari Ignition On Counter FMC920 (I/O 449) + offset kalibrasi. Work/Idle dari status telemetri.'],
    ['Timesheet yang digabung (lupa scan Check-In) sudah termasuk di baris operator tujuannya.'],
], ['widths' => [22, 60]]);

// ── Sheet 2: Detail ──
$detail = [[
    'Tanggal', 'Unit', 'IMEI', 'NIK Operator', 'Nama Operator', 'Check-In', 'Check-Out', 'Scan Check-In Asli',
    'HM Awal (jam)', 'HM Akhir (jam)', 'Δ HM (jam)', 'Work (jam)', 'Idle (jam)',
    'Validasi', 'Validasi Awal', 'Catatan Validasi', 'Status ACC', 'ACC Operator', 'ACC SPV Oleh', 'ACC SPV',
    'ACC Manager Oleh', 'ACC Manager', 'Dikoreksi Oleh', 'Alasan Koreksi',
]];
foreach ($rep['rows'] as $r) {
    $detail[] = [
        $r['timesheet_date'], $r['device_name'], $r['imei'], $r['operator_code'], $r['operator_name'],
        $r['check_in_at'], $r['check_out_at'] ?? 'Tidak Check-Out', $r['scan_check_in_at'],
        $jam($r['hm_start_sec']), $jam($r['hm_end_sec']), $jam($r['hm_delta_sec']), $jam($r['work_sec']), $jam($r['idle_sec']),
        $r['validation_status'], $r['original_validation_status'], $r['validation_note'], $r['approval_status'],
        $r['acc_operator_at'], $r['acc_spv_by'], $r['acc_spv_at'], $r['acc_manager_by'], $r['acc_manager_at'],
        $r['corrected_by'], $r['correction_reason'],
    ];
}
$x->addSheet('Detail Timesheet', $detail, [
    'header_row' => 1,
    'widths' => [11, 18, 17, 13, 22, 19, 19, 19, 12, 12, 11, 10, 10, 22, 22, 50, 14, 19, 18, 19, 18, 19, 16, 40],
]);

// ── Sheet 3: Rekap per operator ──
$op = [['NIK Operator', 'Nama Operator', 'Unit yang Dioperasikan', 'Jumlah Sesi', 'Sesi Valid', 'Δ HM (jam)', 'Work (jam)', 'Idle (jam)']];
foreach ($rep['byOp'] as $code => $o) {
    $op[] = [$code, $code === 'UNASSIGNED' ? operatorLabel($code, null) : $o['name'], implode(', ', array_keys($o['units'])),
             $o['n'], $o['valid'], $jam($o['hm']), $jam($o['work']), $jam($o['idle'])];
}
$x->addSheet('Rekap Operator', $op, ['header_row' => 1, 'widths' => [14, 24, 40, 12, 11, 12, 12, 12]]);

// ── Sheet 4: Rekap per unit ──
$un = [['Unit', 'Operator', 'Jumlah Sesi', 'Δ HM (jam)', 'Work (jam)', 'Idle (jam)']];
foreach ($rep['byUnit'] as $name => $u) {
    $un[] = [$name, implode(', ', array_keys($u['ops'])), $u['n'], $jam($u['hm']), $jam($u['work']), $jam($u['idle'])];
}
$x->addSheet('Rekap Unit', $un, ['header_row' => 1, 'widths' => [20, 50, 12, 12, 12, 12]]);

$suffix = $rep['opCode'] !== '' ? '_' . preg_replace('/[^A-Za-z0-9_-]/', '', $rep['opCode']) : '';
$x->download("timesheet_{$rep['from']}_sd_{$rep['to']}{$suffix}.xlsx");

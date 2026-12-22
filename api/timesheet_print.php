<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ops.php';
require_once __DIR__ . '/../lib/timesheet_report.php';

guardReportRange($_GET);
$rep = timesheetReport($pdo, $_GET);
['from' => $from, 'to' => $to, 'opCode' => $opCode, 'days' => $days, 'rows' => $rows, 'unitLabel' => $unitLabel,
 'opLabel' => $opLabel, 'byOp' => $byOp, 'byUnit' => $byUnit] = $rep;
$sumHm = $rep['sum']['hm'];
$sumWork = $rep['sum']['work'];
$sumIdle = $rep['sum']['idle'];

function fmtJam(int $sec): string {
    return number_format($sec / 3600, 2) . ' jam (' . hms($sec) . ')';
}
function h(?string $s): string { return htmlspecialchars((string)$s); }
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Timesheet Alat Berat (<?= h("$from s/d $to") ?>)</title>
<style>
  body { font-family: Arial, sans-serif; font-size: 12px; color: #111; margin: 24px; }
  h2 { margin: 0 0 4px; }
  h3 { margin: 18px 0 4px; font-size: 13px; }
  .meta { color: #555; margin-bottom: 14px; font-size: 11px; line-height: 1.6; }
  .summary { display: flex; gap: 16px; margin-bottom: 14px; flex-wrap: wrap; }
  .box { border: 1px solid #ccc; padding: 8px 12px; border-radius: 4px; }
  table { width: 100%; border-collapse: collapse; margin-top: 6px; }
  th, td { border: 1px solid #999; padding: 6px 8px; text-align: left; vertical-align: top; }
  th { background: #f1f5f9; font-size: 11px; }
  small { color: #444; }
  .warn { color: #b45309; }
  .ttd { margin-top: 32px; display: grid; grid-template-columns: repeat(3, 1fr); gap: 24px; text-align: center; page-break-inside: avoid; }
  .ttd-line { margin-top: 56px; border-top: 1px solid #333; padding-top: 4px; }
  @media print { .no-print { display: none; } }
</style>
</head>
<body>
  <div class="no-print" style="margin-bottom:12px;">
    <button onclick="window.print()">Cetak / Simpan PDF</button>
    <button onclick="location.href = 'timesheet_export.php' + location.search">Export Excel</button>
  </div>
  <h2>LAPORAN TIMESHEET OPERASIONAL ALAT BERAT</h2>
  <div class="meta">
    Periode: <strong><?= h($from) ?></strong> s/d <strong><?= h($to) ?></strong><br>
    Unit: <strong><?= h($unitLabel) ?></strong> • Operator: <strong><?= h($opLabel) ?></strong><br>
    Dicetak: <?= date('Y-m-d H:i:s') . ' ' . tzLabel() ?>
  </div>

  <div class="summary">
    <div class="box">Timesheet harian: <strong><?= count($days) ?></strong> (<?= count($rows) ?> sesi)</div>
    <div class="box">Total HM: <strong><?= fmtJam($sumHm) ?></strong></div>
    <div class="box">Total Work: <strong><?= fmtJam($sumWork) ?></strong></div>
    <div class="box">Total Idle: <strong><?= fmtJam($sumIdle) ?></strong></div>
    <div class="box">Total Mesin Off: <strong><?= fmtJam($rep['sum']['off']) ?></strong></div>
    <?php if ($rep['sum']['distance'] > 0): ?><div class="box">Jarak Unit Luar Site: <strong><?= kmLabel($rep['sum']['distance']) ?></strong></div><?php endif; ?>
    <?php if ($rep['sum']['nodata'] >= 60): ?><div class="box">Tanpa data device: <strong><?= fmtJam($rep['sum']['nodata']) ?></strong></div><?php endif; ?>
  </div>

  <?php if ($rows): ?>
  <h3>Rekap per Operator</h3>
  <table>
    <thead><tr><th>Operator</th><th>Unit yang Dioperasikan</th><th>Hari</th><th>Sesi Valid</th><th>Δ HM</th><th>Work</th><th>Idle</th><th>Off</th><th>Tanpa Data</th></tr></thead>
    <tbody>
      <?php foreach ($byOp as $code => $o): ?>
        <tr>
          <td><?= $code === 'UNASSIGNED' ? '<span class="warn">' . h(operatorLabel($code, null)) . '</span>' : h(operatorLabel($code, $o['name'])) ?></td>
          <td><?= h(implode(', ', array_keys($o['units']))) ?></td>
          <td><?= $o['days'] ?></td>
          <td><?= $o['valid'] ?>/<?= $o['n'] ?></td>
          <td><strong><?= number_format($o['hm'] / 3600, 2) ?> j</strong></td>
          <td><?= hms($o['work']) ?></td>
          <td><?= hms($o['idle']) ?></td>
          <td><?= hms($o['off']) ?></td>
          <td><?= hms($o['nodata']) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>

  <h3>Rekap per Unit</h3>
  <table>
    <thead><tr><th>Unit</th><th>Operator</th><th>Jml Sesi</th><th>Δ HM</th><th>Work</th><th>Idle</th><th>Off</th><th>Tanpa Data</th><th>Jarak</th></tr></thead>
    <tbody>
      <?php foreach ($byUnit as $name => $u): ?>
        <tr>
          <td><?= h($name) ?></td>
          <td><?= h(implode(', ', array_keys($u['ops']))) ?></td>
          <td><?= $u['n'] ?></td>
          <td><strong><?= number_format($u['hm'] / 3600, 2) ?> j</strong></td>
          <td><?= hms($u['work']) ?></td>
          <td><?= hms($u['idle']) ?></td>
          <td><?= hms($u['off']) ?></td>
          <td><?= hms($u['nodata']) ?></td>
          <td><?= $u['distance'] > 0 ? kmLabel($u['distance']) : '-' ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <h3>Timesheet Harian & Perjalanan</h3>
  <table>
    <thead><tr><th>Tanggal</th><th>Unit</th><th>Operator</th><th>Mulai → Selesai</th><th>Sesi</th><th>Δ HM</th><th>Work</th><th>Idle</th><th>Off</th><th>Tanpa Data</th><th>Status ACC</th></tr></thead>
    <tbody>
      <?php if (!$days): ?>
        <tr><td colspan="11" style="text-align:center;">Tidak ada data timesheet pada periode / filter ini.</td></tr>
      <?php else: foreach ($days as $d): ?>
        <tr>
          <td><?= h($d['timesheet_date']) ?></td>
          <td><?= h($d['device_name']) ?></td>
          <td><?= h(operatorLabel($d['operator_code'], $d['operator_name'])) ?></td>
          <td><?= h($d['first_at']) ?><br><small><?= h($d['last_at']) ?></small></td>
          <td><?= $d['is_trip'] ? 'Perjalanan' : $d['session_count'] ?><?php if ($d['distance_m'] !== null): ?><br><small><?= kmLabel($d['distance_m']) ?></small><?php endif; ?></td>
          <td><strong><?= number_format($d['hm_delta_sec'] / 3600, 2) ?> j</strong></td>
          <td><?= hms($d['work_sec']) ?></td>
          <td><?= hms($d['idle_sec']) ?></td>
          <td><?= hms($d['off_sec']) ?></td>
          <td><?= hms($d['nodata_sec']) ?></td>
          <td><?= h(dayApprovalLabel($d)) ?><?php if ($d['blocked']): ?><br><small class="warn"><?= $d['blocked'] ?> sesi belum valid</small><?php endif; ?></td>
        </tr>
      <?php endforeach; endif; ?>
    </tbody>
  </table>
  <p class="meta">Durasi dalam jam:menit. Off = mesin mati dari mulai sesi pertama s/d akhir sesi terakhir hari itu, termasuk jeda antar sesi.
    Waktu unit dipakai operator lain tidak dihitung, dan waktu tanpa data device dipisahkan.</p>

  <?php $trips = array_filter($days, fn($d) => $d['is_trip']); if ($trips): ?>
  <h3>Rincian Perjalanan per Tanggal (Unit Luar Site)</h3>
  <table>
    <thead><tr><th>Unit</th><th>Operator</th><th>Tanggal</th><th>Jam</th><th>Δ HM</th><th>Work</th><th>Idle</th><th>Off</th><th>Tanpa Data</th><th>Jarak</th></tr></thead>
    <tbody>
      <?php foreach ($trips as $d): foreach ($d['sessions'][0]['parts'] as $p): ?>
        <tr>
          <td><?= h($d['device_name']) ?></td>
          <td><?= h(operatorLabel($d['operator_code'], $d['operator_name'])) ?></td>
          <td><?= h($p['date']) ?></td>
          <td><?= h(partHours($p)) ?></td>
          <td><?= number_format($p['hm_delta_sec'] / 3600, 2) ?> j</td>
          <td><?= hms($p['work_sec']) ?></td>
          <td><?= hms($p['idle_sec']) ?></td>
          <td><?= hms($p['off_sec']) ?></td>
          <td><?= hms($p['nodata_sec']) ?></td>
          <td><?= kmLabel($p['distance_m']) ?><?php if ($p['gap_distance_m'] >= 100): ?><br><small>+<?= kmLabel($p['gap_distance_m']) ?> perkiraan saat tanpa data</small><?php endif; ?></td>
        </tr>
      <?php endforeach; endforeach; ?>
    </tbody>
  </table>
  <p class="meta">Jarak dihitung dari titik GPS, jadi bisa sedikit berbeda dari odometer.</p>
  <?php endif; ?>

  <?php if ($rows): ?>
  <h3>Rincian Sesi</h3>
  <table>
    <thead>
      <tr>
        <th>Tanggal</th>
        <th>Unit</th>
        <th>Operator</th>
        <th>Check-In / Out</th>
        <th>HM Awal → Akhir (Δ HM)</th>
        <th>Work / Idle / Off</th>
        <th>Validasi</th>
        <th>Status ACC</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><?= h($r['timesheet_date']) ?></td>
          <td><?= h($r['device_name']) ?></td>
          <td><?= h($r['operator_code'] . ' - ' . $r['operator_name']) ?></td>
          <td><?= h($r['check_in_at']) ?><br><small><?= h($r['check_out_at'] ?? '-') ?></small>
            <?php if (!empty($r['scan_check_in_at'])): ?><br><small class="warn">Scan Check-In: <?= h($r['scan_check_in_at']) ?></small><?php endif; ?>
            <?php if (($r['original_validation_status'] ?? '') === 'BLOCKED_NO_CHECKOUT'): ?><br><small class="warn">Check-Out tidak di-scan (koreksi SPV)</small><?php endif; ?></td>
          <td><?= number_format($r['hm_start_sec']/3600, 2) ?> → <?= number_format($r['hm_end_sec']/3600, 2) ?> (<strong>+<?= number_format($r['hm_delta_sec']/3600, 2) ?>j</strong>)</td>
          <td>W: <?= hms((int)$r['work_sec']) ?> / I: <?= hms((int)$r['idle_sec']) ?> / O: <?= hms($r['off_sec']) ?><?php if ($r['nodata_sec'] >= 60): ?><br><small>Tanpa data: <?= hms($r['nodata_sec']) ?></small><?php endif; ?></td>
          <td><?= h($r['validation_status']) ?><?php if (!empty($r['validation_note'])): ?><br><small><?= h($r['validation_note']) ?></small><?php endif; ?></td>
          <td><?= h($r['approval_status']) ?>
            <?php if (!empty($r['acc_spv_by'])): ?><br><small>SPV: <?= h($r['acc_spv_by']) ?></small><?php endif; ?>
            <?php if (!empty($r['acc_manager_by'])): ?><br><small>Mgr: <?= h($r['acc_manager_by']) ?></small><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <div class="ttd">
    <div><div>Operator</div><div class="ttd-line"><?= $opCode !== '' && $opCode !== 'UNASSIGNED' ? h($opLabel) : 'Tanda Tangan & Nama' ?></div></div>
    <div><div>Pihak / Pengawas Terkait</div><div class="ttd-line">Tanda Tangan & Nama</div></div>
    <div><div>Atasan Terkait</div><div class="ttd-line">Tanda Tangan & Nama</div></div>
  </div>
</body>
</html>

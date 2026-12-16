-- Penggabungan timesheet "lupa check-in" ke sesi operator (Koreksi SPV).
-- Kompatibel MySQL 8.x. Jalankan SATU KALI setelah migrate_hm.sql.
USE fmc_telemetry;

ALTER TABLE timesheets
  -- Jam scan Check-In asli operator bila awal timesheet dimundurkan karena digabung dengan pemakaian sebelum scan
  ADD COLUMN scan_check_in_at DATETIME NULL AFTER check_out_at,
  -- Timesheet pelanggaran yang sudah digabung menunjuk ke timesheet operator tujuannya
  ADD COLUMN merged_into_id BIGINT UNSIGNED NULL AFTER correction_reason,
  MODIFY COLUMN approval_status ENUM('DRAFT','ACC_OPERATOR','ACC_SPV','ACC_MANAGER','REJECTED','MERGED') NOT NULL DEFAULT 'DRAFT';

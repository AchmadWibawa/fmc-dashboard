-- Migrasi tabel timesheets dari skema lama (migrate_operation.sql versi awal) ke skema
-- yang dipakai api/operations.php. Kompatibel MySQL 8.x (tanpa "ADD COLUMN IF NOT EXISTS",
-- sintaks itu hanya ada di MariaDB). Jalankan SATU KALI. Jangan dijalankan bila
-- timesheets dibuat dari migrate_operation.sql versi terbaru (kolom sudah ada).
USE fmc_telemetry;

ALTER TABLE timesheets
  DROP COLUMN hm_start,
  DROP COLUMN hm_end,
  DROP COLUMN hm_total,
  DROP COLUMN work_duration_sec,
  DROP COLUMN idle_duration_sec,
  DROP COLUMN approved_by_operator_at,
  DROP COLUMN approved_by_spv,
  DROP COLUMN approved_by_spv_at,
  DROP COLUMN approved_by_manager,
  DROP COLUMN approved_by_manager_at,
  ADD COLUMN check_in_at DATETIME NULL AFTER operator_name,
  ADD COLUMN check_out_at DATETIME NULL AFTER check_in_at,
  ADD COLUMN hm_start_sec BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER check_out_at,
  ADD COLUMN hm_end_sec BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER hm_start_sec,
  ADD COLUMN hm_delta_sec BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER hm_end_sec,
  ADD COLUMN work_sec INT UNSIGNED NOT NULL DEFAULT 0 AFTER hm_delta_sec,
  ADD COLUMN idle_sec INT UNSIGNED NOT NULL DEFAULT 0 AFTER work_sec,
  MODIFY COLUMN validation_status ENUM('VALID','BLOCKED_NO_CHECKIN','BLOCKED_NO_CHECKOUT','BLOCKED_HM') NOT NULL DEFAULT 'VALID',
  ADD COLUMN validation_note VARCHAR(255) NULL AFTER validation_status,
  MODIFY COLUMN approval_status ENUM('DRAFT','ACC_OPERATOR','ACC_SPV','ACC_MANAGER','REJECTED') NOT NULL DEFAULT 'DRAFT',
  ADD COLUMN acc_operator_at DATETIME NULL AFTER approval_status,
  ADD COLUMN acc_spv_by VARCHAR(100) NULL AFTER acc_operator_at,
  ADD COLUMN acc_spv_at DATETIME NULL AFTER acc_spv_by,
  ADD COLUMN acc_manager_by VARCHAR(100) NULL AFTER acc_spv_at,
  ADD COLUMN acc_manager_at DATETIME NULL AFTER acc_manager_by,
  ADD UNIQUE KEY uq_ts_session (session_id);

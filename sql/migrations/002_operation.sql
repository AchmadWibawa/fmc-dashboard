-- 1. Simpan raw Ignition On Counter (I/O 449) & HM terhitung di telemetry_logs
ALTER TABLE telemetry_logs
  ADD COLUMN ignition_counter_sec BIGINT UNSIGNED NULL AFTER engine_hours_sec,
  ADD INDEX idx_device_gps_time (device_id, gps_time);

-- 2. Sesi kerja operator per unit (hasil scan barcode Check-In & Check-Out)
CREATE TABLE operator_sessions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id INT NOT NULL,
  operator_code VARCHAR(50) NOT NULL,      -- NIK / ID Operator (siap link ke EDS)
  operator_name VARCHAR(100) NOT NULL,
  check_in_at DATETIME NOT NULL,
  check_out_at DATETIME NULL,
  hm_start_sec BIGINT UNSIGNED NULL,       -- Nilai Ignition On Counter saat Check-In
  hm_end_sec BIGINT UNSIGNED NULL,         -- Nilai Ignition On Counter saat Check-Out
  work_sec INT UNSIGNED NOT NULL DEFAULT 0,
  idle_sec INT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('ACTIVE', 'COMPLETED', 'INVALID_NO_CHECKOUT', 'UNASSIGNED_VIOLATION') NOT NULL DEFAULT 'ACTIVE',
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_session_device_date (device_id, check_in_at),
  INDEX idx_session_operator (operator_code, check_in_at),
  CONSTRAINT fk_session_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
);

-- 3. Rekap Timesheet Harian & Status Approval
CREATE TABLE timesheets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  session_id BIGINT UNSIGNED NULL,
  timesheet_date DATE NOT NULL,
  device_id INT NOT NULL,
  operator_code VARCHAR(50) NOT NULL,
  operator_name VARCHAR(100) NOT NULL,
  check_in_at DATETIME NULL,
  check_out_at DATETIME NULL,
  hm_start_sec BIGINT UNSIGNED NOT NULL DEFAULT 0,  -- Ignition On Counter (I/O 449) saat Check-In
  hm_end_sec BIGINT UNSIGNED NOT NULL DEFAULT 0,
  hm_delta_sec BIGINT UNSIGNED NOT NULL DEFAULT 0,
  work_sec INT UNSIGNED NOT NULL DEFAULT 0,
  idle_sec INT UNSIGNED NOT NULL DEFAULT 0,
  validation_status ENUM('VALID', 'BLOCKED_NO_CHECKIN', 'BLOCKED_NO_CHECKOUT', 'BLOCKED_HM') NOT NULL DEFAULT 'VALID',
  validation_note VARCHAR(255) NULL,
  approval_status ENUM('DRAFT', 'ACC_OPERATOR', 'ACC_SPV', 'ACC_MANAGER', 'REJECTED') NOT NULL DEFAULT 'DRAFT',
  acc_operator_at DATETIME NULL,
  acc_spv_by VARCHAR(100) NULL,
  acc_spv_at DATETIME NULL,
  acc_manager_by VARCHAR(100) NULL,
  acc_manager_at DATETIME NULL,
  reject_reason VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ts_session (session_id),
  INDEX idx_ts_date (timesheet_date),
  INDEX idx_ts_device_date (device_id, timesheet_date),
  CONSTRAINT fk_ts_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
);
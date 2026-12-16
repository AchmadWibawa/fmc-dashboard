-- HM master per unit, riwayat kalibrasi, & kontrol pemblokiran timesheet.
-- Kompatibel MySQL 8.x. Jalankan SATU KALI setelah migrate_operation.sql (+ timesheet_update.sql bila perlu),
-- lalu jalankan:  php server/backfill_hm.php   untuk menghitung HM dari telemetri yang sudah ada.
USE fmc_telemetry;

-- HM kumulatif unit (detik). = kalibrasi meter fisik + akumulasi mesin hidup dari FMC920
ALTER TABLE devices
  ADD COLUMN hm_total_sec BIGINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN hm_last_counter_sec BIGINT UNSIGNED NULL,   -- nilai I/O 449 terakhir (untuk hitung kenaikan)
  ADD COLUMN hm_last_gps_time DATETIME NULL,             -- waktu record terakhir yang sudah diakumulasi
  ADD COLUMN hm_last_ignition TINYINT(1) NULL;

-- Snapshot HM kumulatif di setiap record telemetri → riwayat HM bisa dibaca per jam/hari
ALTER TABLE telemetry_logs
  ADD COLUMN hm_total_sec BIGINT UNSIGNED NULL AFTER ignition_counter_sec;

-- Riwayat kalibrasi / koreksi HM (audit trail)
CREATE TABLE hm_adjustments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id INT NOT NULL,
  hm_before_sec BIGINT UNSIGNED NOT NULL,
  hm_after_sec BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(255) NOT NULL,
  adjusted_by VARCHAR(100) NOT NULL,
  adjusted_at DATETIME NOT NULL,
  INDEX idx_hmadj_device (device_id, adjusted_at),
  CONSTRAINT fk_hmadj_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
);

-- Koreksi SPV atas timesheet yang diblokir sistem
ALTER TABLE timesheets
  ADD COLUMN original_validation_status VARCHAR(30) NULL AFTER validation_note,
  ADD COLUMN corrected_by VARCHAR(100) NULL AFTER original_validation_status,
  ADD COLUMN corrected_at DATETIME NULL AFTER corrected_by,
  ADD COLUMN correction_reason VARCHAR(255) NULL AFTER corrected_at;

-- Toleransi (menit) setelah jam kerja selesai sebelum sesi tanpa check-out ditutup otomatis
INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('checkout_grace_min', '60');

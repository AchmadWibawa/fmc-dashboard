-- Upgrade database lama (sebelum 2026-12-18):
--  * deteksi kerja dipilih per unit (nilai awal = pengaturan global yang lama)
--  * penanda hitung ulang untuk data terlambat
--  * status timesheet WAITING_DATA (check-out saat device offline)
--  * pilihan zona waktu (WIB / WITA / WIT)
USE fmc_telemetry;

ALTER TABLE devices
  ADD COLUMN work_source ENUM('MOVEMENT','DIN2') NOT NULL DEFAULT 'MOVEMENT' COMMENT 'Sumber deteksi kerja unit ini',
  ADD COLUMN recalc_from DATETIME NULL COMMENT 'Ada data terlambat: hitung ulang mulai waktu ini',
  ADD COLUMN recalc_marked_at DATETIME NULL COMMENT 'Terakhir kali data terlambat diterima';

UPDATE devices SET work_source = 'DIN2'
  WHERE EXISTS (SELECT 1 FROM app_settings WHERE setting_key = 'work_source' AND setting_value = 'DIN2');
DELETE FROM app_settings WHERE setting_key = 'work_source';
INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('timezone', 'Asia/Jakarta');

ALTER TABLE timesheets MODIFY COLUMN validation_status
  ENUM('VALID','BLOCKED_NO_CHECKIN','BLOCKED_NO_CHECKOUT','BLOCKED_HM','WAITING_DATA') NOT NULL DEFAULT 'VALID';

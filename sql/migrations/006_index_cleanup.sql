-- Upgrade database lama (sebelum 2026-12-15):
--  * index idx_device_gps_time sama persis dengan idx_device_time → dobel, dihapus (hemat ruang & insert lebih ringan)
--  * index baru untuk filter timesheet per operator
USE fmc_telemetry;

ALTER TABLE telemetry_logs DROP INDEX idx_device_gps_time;
ALTER TABLE timesheets ADD INDEX idx_ts_operator_date (operator_code, timesheet_date);

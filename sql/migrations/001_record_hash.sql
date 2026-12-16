-- Jalankan SATU KALI pada database yang sudah ada (data lama tetap aman)
USE fmc_telemetry;
ALTER TABLE telemetry_logs
    ADD COLUMN record_hash CHAR(40) NULL,
    ADD UNIQUE KEY uq_device_record (device_id, record_hash);

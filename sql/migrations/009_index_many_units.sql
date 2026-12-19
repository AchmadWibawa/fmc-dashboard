-- Upgrade database lama (sebelum 2026-12-19): indeks untuk belasan unit. Tidak mengubah data.
--  * idx_device_time_status menggantikan idx_device_time: durasi Work/Idle/Off cukup dibaca dari indeks
--  * idx_imei_time dihapus: tidak dipakai query mana pun
--  * idx_session_open: mencari sesi yang masih terbuka per unit
USE fmc_telemetry;

ALTER TABLE telemetry_logs
  ADD KEY idx_device_time_status (device_id, gps_time, id, status_label),
  DROP KEY idx_device_time,
  DROP KEY idx_imei_time;

ALTER TABLE operator_sessions
  ADD KEY idx_session_open (device_id, check_out_at);

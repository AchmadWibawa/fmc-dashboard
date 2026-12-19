-- Upgrade database lama (sebelum 2026-12-20): kode anti-duplikat disimpan sebagai biner 20 byte, bukan teks 40 huruf.
-- Isinya sama (HEX(record_hash) = kode lama). HENTIKAN LISTENER DULU, lalu jalankan lagi dengan kode terbaru.
-- Nilai lama diperiksa sebelum kolomnya dihapus: bila ada yang tidak bisa dikonversi, migrasi berhenti tanpa menghapus apa pun.
USE fmc_telemetry;

ALTER TABLE telemetry_logs
  ADD COLUMN record_hash_bin BINARY(20) NULL COMMENT 'Anti duplikat saat device mengirim ulang (SHA-1 biner; tampilkan dengan HEX())',
  ADD CONSTRAINT chk_record_hash_bin CHECK ((record_hash IS NULL) = (record_hash_bin IS NULL) AND (record_hash IS NULL OR HEX(record_hash_bin) = UPPER(record_hash))) NOT ENFORCED;

UPDATE telemetry_logs SET record_hash_bin = UNHEX(record_hash);

ALTER TABLE telemetry_logs ALTER CHECK chk_record_hash_bin ENFORCED;

ALTER TABLE telemetry_logs
  DROP CHECK chk_record_hash_bin,
  DROP KEY uq_device_record,
  DROP COLUMN record_hash,
  RENAME COLUMN record_hash_bin TO record_hash,
  ADD UNIQUE KEY uq_device_record (device_id, record_hash);

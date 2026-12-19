-- Upgrade database lama (sebelum 2026-12-19):
--  * kategori unit: Unit Site (sesi per shift) / Unit Luar Site (sesi per perjalanan, boleh lebih dari 24 jam)
--  * batas lama perjalanan per unit
--  * deteksi kerja "bergerak ATAU DIN2" (truk: pompa / PTO menyala saat diam)
-- Semua unit & timesheet lama menjadi Unit Site, jadi aturannya tidak berubah.
USE fmc_telemetry;

ALTER TABLE devices
  MODIFY COLUMN work_source ENUM('MOVEMENT','DIN2','MOVE_OR_DIN2') NOT NULL DEFAULT 'MOVEMENT' COMMENT 'Sumber deteksi kerja unit ini',
  ADD COLUMN category ENUM('SITE','LUAR_SITE') NOT NULL DEFAULT 'SITE' COMMENT 'SITE = sesi per shift, LUAR_SITE = sesi per perjalanan',
  ADD COLUMN trip_max_hours SMALLINT UNSIGNED NOT NULL DEFAULT 72 COMMENT 'LUAR_SITE: sesi ditutup otomatis setelah sekian jam';

ALTER TABLE timesheets
  ADD COLUMN category ENUM('SITE','LUAR_SITE') NOT NULL DEFAULT 'SITE' COMMENT 'Kategori unit saat timesheet terbit',
  ADD COLUMN is_trip TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = satu perjalanan, berdiri sendiri (tidak digabung per tanggal)',
  ADD COLUMN daily_detail JSON NULL COMMENT 'LUAR_SITE: rincian per tanggal & jarak; NULL = dihitung saat ditampilkan';

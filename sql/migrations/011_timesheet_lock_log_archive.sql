-- Upgrade database lama (sebelum 2026-12-23):
--  * timesheet yang sudah ACC Manager dikunci: lama OFF, tanpa data, rincian harian & jarak disimpan tetap,
--    tidak lagi dihitung ulang dari data log (supaya laporan lama tidak berubah setelah log ditipiskan).
--    Timesheet ACC Manager yang sudah ada dikunci oleh server/archive_logs.php sebelum bulannya ditipiskan.
--  * riwayat arsip & penipisan data log per bulan (server/archive_logs.php).
-- Aman dijalankan saat listener menyala.
USE fmc_telemetry;

ALTER TABLE timesheets
  ADD COLUMN locked_at     DATETIME NULL COMMENT 'Waktu angka timesheet dikunci (saat ACC Manager)',
  ADD COLUMN locked_detail JSON NULL COMMENT 'Angka terkunci: off_sec, nodata_sec, rincian harian & jarak, angka harian';

CREATE TABLE IF NOT EXISTS log_archives (
  id             INT NOT NULL AUTO_INCREMENT,
  month          CHAR(7) NOT NULL COMMENT 'YYYY-MM',
  file_name      VARCHAR(255) NOT NULL,
  file_sha256    CHAR(64) NULL,
  rows_archived  INT UNSIGNED NOT NULL DEFAULT 0,
  rows_kept      INT UNSIGNED NULL COMMENT 'Sisa di database setelah ditipiskan',
  days_total     INT UNSIGNED NOT NULL DEFAULT 0,
  days_skipped   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Hari unit yang batal ditipiskan (data berubah / pemeriksaan gagal)',
  status         ENUM('ARCHIVED','DONE','RESTORED') NOT NULL DEFAULT 'ARCHIVED',
  note           VARCHAR(500) NULL,
  created_at     TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at    DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_archive_month (month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

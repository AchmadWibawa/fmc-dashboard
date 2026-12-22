-- =====================================================================
-- FMC Dashboard — skema lengkap untuk INSTALASI BARU (MySQL 8.x)
-- Cukup jalankan file ini saja; tidak perlu menjalankan sql/migrations/*.
-- (Folder migrations hanya untuk meng-upgrade database lama.)
--
--   mysql --user=root --host=127.0.0.1 < sql/install.sql
-- =====================================================================

CREATE DATABASE IF NOT EXISTS fmc_telemetry CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE fmc_telemetry;

-- ── Master unit / device FMC920 ──
CREATE TABLE IF NOT EXISTS devices (
  id                  INT NOT NULL AUTO_INCREMENT,
  name                VARCHAR(100) NOT NULL,
  imei                VARCHAR(20)  NOT NULL,
  last_seen_at        DATETIME NULL,
  last_ip             VARCHAR(45) NULL,
  created_at          TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  hm_total_sec        BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'HM unit = I/O 449 terakhir + offset kalibrasi',
  hm_last_counter_sec BIGINT UNSIGNED NULL COMMENT 'Nilai I/O 449 (Ignition On Counter) terakhir',
  hm_last_gps_time    DATETIME NULL,
  hm_last_ignition    TINYINT(1) NULL,
  work_source         ENUM('MOVEMENT','DIN2','MOVE_OR_DIN2') NOT NULL DEFAULT 'MOVEMENT' COMMENT 'Sumber deteksi kerja unit ini',
  recalc_from         DATETIME NULL COMMENT 'Ada data terlambat: hitung ulang mulai waktu ini',
  recalc_marked_at    DATETIME NULL COMMENT 'Terakhir kali data terlambat diterima',
  category            ENUM('SITE','LUAR_SITE') NOT NULL DEFAULT 'SITE' COMMENT 'SITE = sesi per shift, LUAR_SITE = sesi per perjalanan',
  trip_max_hours      SMALLINT UNSIGNED NOT NULL DEFAULT 72 COMMENT 'LUAR_SITE: sesi ditutup otomatis setelah sekian jam',
  PRIMARY KEY (id),
  UNIQUE KEY imei (imei)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Data mentah dari listener (Codec 8 / 8E) ──
CREATE TABLE IF NOT EXISTS telemetry_logs (
  id                   BIGINT NOT NULL AUTO_INCREMENT,
  device_id            INT NOT NULL,
  imei                 VARCHAR(20) NOT NULL,
  gps_time             DATETIME NOT NULL,
  latitude             DECIMAL(10,7) NOT NULL,
  longitude            DECIMAL(10,7) NOT NULL,
  altitude             INT DEFAULT 0,
  angle                INT DEFAULT 0,
  satellites           TINYINT DEFAULT 0,
  speed                INT DEFAULT 0,
  ignition             TINYINT(1) DEFAULT 0,
  movement             TINYINT(1) DEFAULT 0,
  engine_hours_sec     BIGINT DEFAULT 0 COMMENT 'Akumulasi WORK + IDLE hari itu (sejak 00:00) s/d record ini',
  ignition_counter_sec BIGINT UNSIGNED NULL COMMENT 'I/O 449 mentah',
  hm_total_sec         BIGINT UNSIGNED NULL COMMENT 'HM unit pada record ini (449 + offset)',
  status_label         ENUM('OFF','IDLE','WORK') NOT NULL DEFAULT 'OFF',
  raw_io               JSON NULL,
  created_at           TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  record_hash          BINARY(20) NULL COMMENT 'Anti duplikat saat device mengirim ulang (SHA-1 biner; tampilkan dengan HEX())',
  PRIMARY KEY (id),
  UNIQUE KEY uq_device_record (device_id, record_hash),
  KEY idx_device_time_status (device_id, gps_time, id, status_label),
  CONSTRAINT fk_device FOREIGN KEY (device_id) REFERENCES devices (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Sesi operator (check-in / check-out, dan pelanggaran tanpa check-in) ──
CREATE TABLE IF NOT EXISTS operator_sessions (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_id     INT NOT NULL,
  operator_code VARCHAR(50)  NOT NULL,
  operator_name VARCHAR(100) NOT NULL,
  check_in_at   DATETIME NOT NULL,
  check_out_at  DATETIME NULL,
  hm_start_sec  BIGINT UNSIGNED NULL,
  hm_end_sec    BIGINT UNSIGNED NULL,
  work_sec      INT UNSIGNED NOT NULL DEFAULT 0,
  idle_sec      INT UNSIGNED NOT NULL DEFAULT 0,
  status        ENUM('ACTIVE','COMPLETED','INVALID_NO_CHECKOUT','UNASSIGNED_VIOLATION') NOT NULL DEFAULT 'ACTIVE',
  notes         VARCHAR(255) NULL,
  created_at    TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_session_device_date (device_id, check_in_at),
  KEY idx_session_open (device_id, check_out_at),
  KEY idx_session_operator (operator_code, check_in_at),
  CONSTRAINT fk_session_device FOREIGN KEY (device_id) REFERENCES devices (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Timesheet harian (1 per sesi) + validasi + ACC berjenjang ──
CREATE TABLE IF NOT EXISTS timesheets (
  id                         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id                 BIGINT UNSIGNED NULL,
  timesheet_date             DATE NOT NULL,
  device_id                  INT NOT NULL,
  operator_code              VARCHAR(50)  NOT NULL,
  operator_name              VARCHAR(100) NOT NULL,
  check_in_at                DATETIME NULL,
  check_out_at               DATETIME NULL,
  scan_check_in_at           DATETIME NULL COMMENT 'Jam scan asli bila digabung dengan pemakaian pra-scan',
  hm_start_sec               BIGINT UNSIGNED NOT NULL DEFAULT 0,
  hm_end_sec                 BIGINT UNSIGNED NOT NULL DEFAULT 0,
  hm_delta_sec               BIGINT UNSIGNED NOT NULL DEFAULT 0,
  work_sec                   INT UNSIGNED NOT NULL DEFAULT 0,
  idle_sec                   INT UNSIGNED NOT NULL DEFAULT 0,
  validation_status          ENUM('VALID','BLOCKED_NO_CHECKIN','BLOCKED_NO_CHECKOUT','BLOCKED_HM','WAITING_DATA') NOT NULL DEFAULT 'VALID',
  validation_note            VARCHAR(255) NULL,
  original_validation_status VARCHAR(30) NULL,
  corrected_by               VARCHAR(100) NULL,
  corrected_at               DATETIME NULL,
  correction_reason          VARCHAR(255) NULL,
  merged_into_id             BIGINT UNSIGNED NULL,
  approval_status            ENUM('DRAFT','ACC_OPERATOR','ACC_SPV','ACC_MANAGER','REJECTED','MERGED') NOT NULL DEFAULT 'DRAFT',
  acc_operator_at            DATETIME NULL,
  acc_spv_by                 VARCHAR(100) NULL,
  acc_spv_at                 DATETIME NULL,
  acc_manager_by             VARCHAR(100) NULL,
  acc_manager_at             DATETIME NULL,
  reject_reason              VARCHAR(255) NULL,
  created_at                 TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  category                   ENUM('SITE','LUAR_SITE') NOT NULL DEFAULT 'SITE' COMMENT 'Kategori unit saat timesheet terbit',
  is_trip                    TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = satu perjalanan, berdiri sendiri (tidak digabung per tanggal)',
  daily_detail               JSON NULL COMMENT 'LUAR_SITE: rincian per tanggal & jarak; NULL = dihitung saat ditampilkan',
  locked_at                  DATETIME NULL COMMENT 'Waktu angka timesheet dikunci (saat ACC Manager)',
  locked_detail              JSON NULL COMMENT 'Angka terkunci: off_sec, nodata_sec, rincian harian & jarak, angka harian',
  PRIMARY KEY (id),
  UNIQUE KEY uq_ts_session (session_id),
  KEY idx_ts_date (timesheet_date),
  KEY idx_ts_device_date (device_id, timesheet_date),
  KEY idx_ts_operator_date (operator_code, timesheet_date),
  CONSTRAINT fk_ts_device FOREIGN KEY (device_id) REFERENCES devices (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Riwayat arsip & penipisan data log per bulan (server/archive_logs.php) ──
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

-- ── Riwayat kalibrasi HM (manual) & event HM otomatis (adjusted_by = 'SISTEM') ──
CREATE TABLE IF NOT EXISTS hm_adjustments (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_id     INT NOT NULL,
  hm_before_sec BIGINT UNSIGNED NOT NULL,
  hm_after_sec  BIGINT UNSIGNED NOT NULL,
  reason        VARCHAR(255) NOT NULL,
  adjusted_by   VARCHAR(100) NOT NULL,
  adjusted_at   DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_hmadj_device (device_id, adjusted_at),
  CONSTRAINT fk_hmadj_device FOREIGN KEY (device_id) REFERENCES devices (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Pengaturan aplikasi ──
CREATE TABLE IF NOT EXISTS app_settings (
  setting_key   VARCHAR(50)  NOT NULL,
  setting_value VARCHAR(100) NOT NULL,
  updated_at    TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES
  ('work_start', '08:00'),
  ('work_end', '16:00'),
  ('checkout_grace_min', '60'),
  ('timezone', 'Asia/Jakarta');

-- ── Cache alamat dari koordinat (reverse geocode) ──
CREATE TABLE IF NOT EXISTS geocode_cache (
  coord_key  VARCHAR(40) NOT NULL,
  address    TEXT NOT NULL,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (coord_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

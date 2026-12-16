CREATE DATABASE IF NOT EXISTS fmc_telemetry CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE fmc_telemetry;

-- Tabel Master Device
CREATE TABLE IF NOT EXISTS devices (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    imei VARCHAR(20) NOT NULL UNIQUE,
    last_seen_at DATETIME NULL,
    last_ip VARCHAR(45) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Tabel Data Telemetri GPS & AVL IO
CREATE TABLE IF NOT EXISTS telemetry_logs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    device_id INT NOT NULL,
    imei VARCHAR(20) NOT NULL,
    gps_time DATETIME NOT NULL,
    latitude DECIMAL(10, 7) NOT NULL,
    longitude DECIMAL(10, 7) NOT NULL,
    altitude INT DEFAULT 0,
    angle INT DEFAULT 0,
    satellites TINYINT DEFAULT 0,
    speed INT DEFAULT 0,
    ignition TINYINT(1) DEFAULT 0,          -- AVL ID 239 (0 = OFF, 1 = ON)
    movement TINYINT(1) DEFAULT 0,          -- AVL ID 240 (0 = Diam, 1 = Bergerak)
    engine_hours_sec BIGINT DEFAULT 0,      -- Akumulasi WORK + IDLE hari itu (sejak 00:00) s/d record ini
    status_label ENUM('OFF','IDLE','WORK') NOT NULL DEFAULT 'OFF',
    raw_io JSON NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_device_time (device_id, gps_time),
    INDEX idx_imei_time (imei, gps_time),
    CONSTRAINT fk_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
);

-- Cache Reverse Geocoding Alamat
CREATE TABLE IF NOT EXISTS geocode_cache (
    coord_key VARCHAR(40) PRIMARY KEY,
    address TEXT NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- Tabel Pengaturan Aplikasi (Jam Kerja Tersimpan Permanen)
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(50) PRIMARY KEY,
    setting_value VARCHAR(100) NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES
('work_start', '08:00'),
('work_end', '16:00');
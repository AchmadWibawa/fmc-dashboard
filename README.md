# FMC Dashboard — Telemetri & Timesheet Alat Berat

Dashboard lokal (Laragon: PHP 8.3 + MySQL 8.4) untuk memantau unit alat berat dengan tracker
**Teltonika FMC920**. Alurnya: operator scan barcode unit untuk check-in → unit dipakai → check-out →
timesheet harian terbit → ACC berurutan Operator → SPV → Manager → rekap per periode (PDF / Excel).

## Struktur folder

```
index.php                 Halaman dashboard (HTML saja)
assets/js/
  common.js               Helper umum (format jam, modal, request API)
  dashboard.js            Peta, daftar unit, panel detail, rekap harian, pengaturan
  timesheet.js            Tabel timesheet, filter, pagination, ACC, koreksi SPV, PDF/Excel
  hm.js                   Kalibrasi / reset / riwayat HM
  devices.js              QR barcode, scan check-in/out, tambah/edit/hapus unit
  main.js                 Event listener & inisialisasi (dimuat terakhir)
api/
  dashboard.php           Data unit + ringkasan per sesi & per hari
  operations.php          Check-in/out, timesheet, ACC, koreksi SPV, HM, daftar operator
  devices.php             CRUD unit
  settings.php            Jam kerja, toleransi check-out, sumber deteksi kerja
  timesheet_print.php     Laporan cetak / PDF
  timesheet_export.php    Laporan Excel (.xlsx)
  geocode.php             Alamat dari koordinat (dengan cache)
lib/
  ops.php                 Logika inti: HM, engine hours, status kerja, sesi, timesheet, session guard
  timesheet_report.php    Data laporan (dipakai bersama oleh PDF & Excel)
  xlsx.php                Penulis file .xlsx tanpa library tambahan
server/
  listener.php            Penerima data FMC920 (TCP port 5027) — harus berjalan terus
  session_guard.php       Tutup otomatis sesi lupa check-out (sudah dijalankan listener tiap 60 detik)
  backfill_hm.php         Hitung ulang HM & engine hours dari data mentah
config/db.php             Koneksi database
sql/
  install.sql             Skema lengkap untuk instalasi baru
  migrations/             Upgrade database lama, jalankan berurutan yang belum pernah dijalankan
tests/run.php             Test logika inti
```

## Instalasi baru

```powershell
Get-Content sql\install.sql -Raw | & C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin\mysql.exe --user=root --host=127.0.0.1
```

Lalu buka `http://localhost/fmc-dashboard/` dan tambahkan unit (nama + IMEI FMC920).

**Kredensial database:** default memakai Laragon (`root` tanpa password). Untuk server lain, salin
`config/db.local.example.php` menjadi `config/db.local.php` lalu isi user/password-nya. File itu
tidak ikut ke git, jadi password tidak pernah ter-upload.

**Upgrade database lama:** jalankan file di `sql/migrations/` yang belum pernah dijalankan, berurutan
sesuai nomornya. Database lokal saat ini sudah sampai `006`.

## Menjalankan listener

```powershell
C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe server\listener.php
```

Biarkan jendela terminalnya tetap terbuka. Setelah mengubah `lib/ops.php` atau `server/listener.php`,
listener harus di-restart (Ctrl+C lalu jalankan lagi).

## Menjalankan test

```powershell
C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe tests\run.php
```

## Istilah penting

| Istilah | Arti |
|---|---|
| **HM unit** | Nilai I/O 449 (Ignition On Counter) + offset kalibrasi. Reset kalibrasi = offset 0. |
| **Engine hours** | Work + Idle yang terkumpul pada hari itu (sejak 00:00). |
| **WORK / IDLE / OFF** | Ignition 0 = OFF. Hidup + bergerak (accelerometer I/O 240, atau DIN2 bila dipilih) atau speed > 3 = WORK. Selain itu IDLE. |
| **BLOCKED_NO_CHECKIN** | Unit dipakai tanpa check-in. Harus dikoreksi SPV sebelum bisa di-ACC. |
| **BLOCKED_NO_CHECKOUT** | Operator lupa check-out (ditutup otomatis setelah jam kerja + toleransi). |
| **BLOCKED_HM** | Selisih HM vs mesin hidup terlalu jauh (> 15 menit dan > 20%). |
| **MERGED** | Pemakaian sebelum scan yang sudah digabung ke timesheet operator (jam scan asli tetap tercatat). |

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
  track.js                Riwayat rute unit di peta
  timesheet.js            Tabel timesheet, filter, pagination, ACC, koreksi SPV, PDF/Excel
  hm.js                   Kalibrasi / reset / riwayat HM
  devices.js              QR barcode, scan check-in/out, tambah/edit/hapus unit
  main.js                 Event listener & inisialisasi (dimuat terakhir)
api/
  dashboard.php           Data unit + ringkasan per sesi & per hari
  operations.php          Check-in/out, timesheet, ACC, koreksi SPV, HM, daftar operator
  devices.php             CRUD unit (termasuk sumber deteksi kerja per unit)
  settings.php            Jam kerja, toleransi check-out, zona waktu
  timesheet_print.php     Laporan cetak / PDF
  timesheet_export.php    Laporan Excel (.xlsx)
  track.php               Riwayat rute unit (posisi, titik berhenti, jarak)
  geocode.php             Alamat dari koordinat (dengan cache)
lib/
  ops.php                 Logika inti: HM, engine hours, status kerja, sesi, timesheet, hitung ulang data terlambat, session guard
  ingest.php              Parsing paket FMC920 & penyimpanan record
  track.php               Penyusunan rute: saring GPS, titik berhenti, jarak tempuh
  timezone.php            Zona waktu WIB / WITA / WIT
  trip.php                Rincian per tanggal & jarak tempuh Unit Luar Site
  timesheet_days.php      Gabungan sesi jadi timesheet harian, lama mesin OFF, tahap ACC
  timesheet_report.php    Data laporan (dipakai bersama oleh PDF & Excel)
  xlsx.php                Penulis file .xlsx tanpa library tambahan
server/
  listener.php            Penerima data FMC920 (TCP port 5027) — harus berjalan terus
  session_guard.php       Tutup otomatis sesi lupa check-out (sudah dijalankan listener tiap 60 detik)
  backfill_hm.php         Hitung ulang HM & timesheet DRAFT dari seluruh data mentah (jarang diperlukan)
config/db.php             Koneksi database
sql/
  install.sql             Skema lengkap untuk instalasi baru
  migrations/             Upgrade database lama, jalankan berurutan yang belum pernah dijalankan
tests/run.php             Test logika inti (tanpa database)
tests/integration.php     Test data terlambat & zona waktu (database sementara, otomatis dihapus)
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
sesuai nomornya. Database lokal saat ini sudah sampai `010`.

## Menjalankan listener

```powershell
C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe server\listener.php
```

Biarkan jendela terminalnya tetap terbuka. Setelah mengubah `lib/ops.php`, `lib/ingest.php`, atau `server/listener.php`,
listener harus di-restart (Ctrl+C lalu jalankan lagi).

## Menjalankan test

```powershell
C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe tests\run.php
C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe tests\integration.php
```

## Data terlambat (device sempat offline)

FMC920 menyimpan record saat tidak ada sinyal / server mati, lalu mengirimnya belakangan (urutannya bisa terbalik).
Dashboard memakai **jam kejadian**, bukan jam data diterima:

- Check-out saat data belum masuk → timesheet berstatus `WAITING_DATA`, ACC ditahan. Setelah data masuk,
  HM / Work / Idle dihitung ulang dan statusnya menjadi `VALID` (atau `BLOCKED_HM`) otomatis.
- Data lama yang jatuh di dalam sesi check-in tidak dianggap "hidup tanpa check-in".
- Hitung ulang berjalan sekitar 1-2 menit setelah kiriman selesai. Hanya timesheet `DRAFT` yang berubah;
  yang sudah di-ACC atau pelanggaran yang sudah dikoreksi SPV tidak disentuh.

## Timesheet harian

Sesi dengan **tanggal, unit, dan NIK yang sama** tampil sebagai satu timesheet dan di-ACC sekali per tahap. Tiap sesi tetap
tersimpan dan bisa dibuka sebagai rincian. Tanggalnya mengikuti jam mulai sesi.

- ACC baru bisa dilakukan bila semua sesi hari itu valid. Sesi yang muncul setelah hari itu di-ACC menjadi tambahan dengan ACC sendiri.
- Beberapa pemakaian tanpa check-in bisa dikoreksi SPV sekaligus.
- Off dihitung dari mulai sesi pertama s/d akhir sesi terakhir, termasuk jeda antar sesi, di luar pemakaian operator lain.
  Waktu tanpa data device ditampilkan terpisah.

## Kategori unit

Dipilih di form tambah/edit unit. Unit lama otomatis menjadi Unit Site.

| | Unit Site | Unit Luar Site |
|---|---|---|
| Sesi | Per shift, ditutup otomatis setelah jam kerja + toleransi | Per perjalanan, boleh lebih dari 24 jam |
| Batas otomatis | Jam Kerja di bagian atas dashboard | Batas lama perjalanan per unit (awalnya 72 jam, 1 sampai 336) |
| Timesheet | Satu per operator per hari | Satu per perjalanan pada tanggal berangkat, dirinci per tanggal + jarak (km) |

- Batas perjalanan bisa diubah kapan saja dan langsung berlaku untuk perjalanan yang sedang berlangsung.
- Kategori tidak bisa diganti selama operator masih check-in. Timesheet yang sudah terbit tetap memakai kategori lamanya.

## Zona waktu & deteksi kerja

- **Zona waktu** (WIB / WITA / WIT) dipilih di bagian atas dashboard. Jam yang sudah tersimpan ikut dikonversi;
  angka HM / Work / Idle tidak berubah. Jam Kerja tidak ikut bergeser.
- **Deteksi kerja** dipilih per unit lewat tombol Edit: akselerometer atau pressure switch (DIN2),
  atau "bergerak atau pompa/PTO menyala" untuk truk.
  Berlaku untuk data yang masuk setelah disimpan. Jangan pilih DIN2 bila switch belum terpasang: unit akan selalu terbaca IDLE.

## Beban server

- Dashboard hanya refresh otomatis (10 detik) saat tab-nya sedang dilihat; tab yang ditinggal tidak membebani server.
- Hasil `api/dashboard.php` dipakai bersama semua pengguna selama 10 detik (`lib/dash_cache.php`, folder temp sistem).
  Perubahan lewat aplikasi langsung tampil; data baru dari listener paling lambat 10 detik.
- Tabel timesheet ikut refresh otomatis tiap 60 detik, dan langsung saat filter diganti atau setelah check-in/ACC.
- Daftar timesheet, cetak PDF, dan export Excel maksimal 92 hari sekali tarik (`OPS_REPORT_MAX_DAYS` di `lib/ops.php`).

## Kunci timesheet, arsip & penipisan data log

- Saat ACC Manager, angka timesheet (lama OFF, tanpa data, rincian harian & jarak) **dikunci** di `timesheets.locked_detail`.
  Timesheet ACC Manager yang lebih lama dikunci oleh `archive_logs.php` sebelum bulannya ditipiskan.
- Data log lengkap disimpan **6 bulan** (setelan `log_keep_months`, 3-24). Sesudah itu bisa diarsipkan lalu ditipiskan:
  ```
  php server/archive_logs.php              # uji coba: hanya laporan, tidak mengubah apa pun
  php server/archive_logs.php --execute    # arsipkan & tipiskan bulan yang memenuhi syarat
  php server/archive_logs.php --restore=FILE.jsonl.gz   # kembalikan isi arsip
  ```
- Sebuah bulan hanya diproses bila semua timesheet-nya ACC Manager, tidak ada sesi terbuka, dan tidak ada data terlambat.
  Arsip lengkap (`.jsonl.gz`) ditulis dan dicek dulu sebelum ada yang dihapus. Folder arsip bawaan:
  `<induk folder web>/data/fmc_archive` (Laragon: `C:\laragon\data\fmc_archive`), bisa diganti `--dir` atau env `FMC_ARCHIVE_DIR`.
  **Folder arsip wajib ikut backup.**
- Yang disisakan: perubahan status, record pertama & terakhir tiap hari, minimal satu record tiap 4 menit, dan tiap menit saat bergerak.
  Lama WORK/IDLE/OFF/tanpa data dan HM tidak berubah (dibuktikan per hari sebelum dihapus); rute lama jadi lebih kasar.
- Jalankan di luar jam sibuk. Di server, jadwalkan misalnya sebulan sekali.

## Istilah penting

| Istilah | Arti |
|---|---|
| **HM unit** | Nilai I/O 449 (Ignition On Counter) + offset kalibrasi. Reset kalibrasi = offset 0. |
| **Engine hours** | Work + Idle yang terkumpul pada hari itu (sejak 00:00). |
| **WORK / IDLE / OFF** | Ignition 0 = OFF. Hidup + bergerak (accelerometer I/O 240, atau DIN2 bila dipilih) atau speed > 3 = WORK. Selain itu IDLE. |
| **BLOCKED_NO_CHECKIN** | Unit dipakai tanpa check-in. Harus dikoreksi SPV sebelum bisa di-ACC. |
| **BLOCKED_NO_CHECKOUT** | Operator lupa check-out (ditutup otomatis setelah jam kerja + toleransi). |
| **BLOCKED_HM** | Selisih HM vs mesin hidup terlalu jauh (> 15 menit dan > 20%). |
| **WAITING_DATA** | Sudah check-out, tetapi data device belum sampai jam check-out. Selesai sendiri setelah data masuk. |
| **MERGED** | Pemakaian sebelum scan yang sudah digabung ke timesheet operator (jam scan asli tetap tercatat). |

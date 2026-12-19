<?php require_once __DIR__ . '/config/db.php'; ?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fleet Telemetry & Timesheet Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="https://unpkg.com/html5-qrcode"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <style>
        #map { height: 430px; z-index: 1; }
    </style>
</head>
<body class="bg-slate-900 text-slate-100 min-h-screen">

    <!-- Navbar -->
    <header class="bg-slate-800 border-b border-slate-700 px-6 py-4 flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-xl font-bold text-emerald-400">Fleet Monitor</h1>
            <p class="text-xs text-slate-400">Real-Time Telemetry, Barcode Check-In/Out & Timesheet</p>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            <div class="flex items-center gap-2 bg-slate-900 px-3 py-1.5 rounded-lg border border-slate-700 text-xs">
                <span class="text-slate-400">Jam Kerja:</span>
                <input type="time" id="workStart" value="08:00" class="bg-transparent text-white focus:outline-none">
                <span>-</span>
                <input type="time" id="workEnd" value="16:00" class="bg-transparent text-white focus:outline-none">
                <span id="saveStatus" class="text-emerald-400 hidden">Tersimpan</span>
            </div>
            <div class="flex items-center gap-2 bg-slate-900 px-3 py-1.5 rounded-lg border border-slate-700 text-xs">
                <span class="text-slate-400">Zona Waktu:</span>
                <select id="timezone" class="bg-slate-900 text-white focus:outline-none">
                    <?php foreach (APP_TIMEZONES as $tz => $z): ?>
                    <option value="<?= $tz ?>"<?= $tz === date_default_timezone_get() ? ' selected' : '' ?>><?= "{$z['label']} (UTC+{$z['hours']})" ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="text-slate-400 ml-2">Toleransi Out:</span>
                <input type="number" id="graceMin" min="0" max="720" class="w-14 bg-transparent text-white focus:outline-none">
                <span class="text-slate-400">mnt</span>
            </div>
            <input type="date" id="filterDate" value="<?= date('Y-m-d') ?>" class="bg-slate-900 border border-slate-700 rounded-lg px-3 py-1.5 text-sm">
            <button type="button" onclick="openScanModal()" class="bg-sky-600 hover:bg-sky-500 text-white font-medium px-4 py-1.5 rounded-lg text-sm transition">
                Scan Check-In / Out
            </button>
            <button type="button" onclick="openAlertModal()" title="Batas waktu peringatan unit berhenti mengirim data" class="bg-slate-700 hover:bg-slate-600 text-white font-medium px-4 py-1.5 rounded-lg text-sm transition">
                Atur Peringatan
            </button>
            <button type="button" onclick="openAddModal()" class="bg-emerald-600 hover:bg-emerald-500 text-white font-medium px-4 py-1.5 rounded-lg text-sm transition">
                + Tambah Device
            </button>
        </div>
    </header>

    <main class="p-6 max-w-7xl mx-auto space-y-6">

        <!-- Peringatan unit berhenti mengirim data (diisi renderSilenceAlert) -->
        <div id="silenceAlert" class="hidden rounded-xl border p-4"></div>

        <!-- Grid Utama: Daftar Device + Peta & Detail Unit -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">

            <!-- Sidebar Daftar Device -->
            <div class="lg:col-span-4 bg-slate-800 rounded-xl border border-slate-700 p-4 flex flex-col">
                <div class="flex items-center justify-between mb-2">
                    <h2 class="font-semibold text-slate-200">Daftar Unit / Device</h2>
                    <span id="liveIndicator" class="text-xs text-emerald-400">● Live (10s)</span>
                </div>

                <!-- Ringkasan Koneksi -->
                <div class="grid grid-cols-3 gap-2 mb-3 text-center text-xs">
                    <div class="bg-slate-900/90 border border-slate-700 rounded-lg p-2">
                        <span class="text-slate-400 block">Terdaftar</span>
                        <strong id="countTotal" class="text-white text-sm">0</strong>
                    </div>
                    <div class="bg-emerald-950/40 border border-emerald-700/50 rounded-lg p-2">
                        <span class="text-emerald-300 block">Online</span>
                        <strong id="countOnline" class="text-emerald-400 text-sm">0</strong>
                    </div>
                    <div class="bg-sky-950/40 border border-sky-700/50 rounded-lg p-2">
                        <span class="text-sky-300 block">Terhubung</span>
                        <strong id="countConnected" class="text-sky-400 text-sm">0</strong>
                    </div>
                </div>

                <!-- Filter Tab Koneksi -->
                <div class="flex gap-1.5 mb-3 text-xs">
                    <button type="button" onclick="setConnFilter('ALL')" id="tabALL" class="flex-1 py-1.5 rounded-lg bg-emerald-600 text-white font-medium">Semua</button>
                    <button type="button" onclick="setConnFilter('ONLINE')" id="tabONLINE" class="flex-1 py-1.5 rounded-lg bg-slate-900 text-slate-300 border border-slate-700">Online</button>
                    <button type="button" onclick="setConnFilter('CONNECTED')" id="tabCONNECTED" class="flex-1 py-1.5 rounded-lg bg-slate-900 text-slate-300 border border-slate-700">Pernah Konek</button>
                </div>

                <!-- Cari & urutkan unit -->
                <div class="flex gap-1.5 mb-1.5 text-xs">
                    <input type="search" id="deviceSearch" placeholder="Cari nama / IMEI / operator..." autocomplete="off"
                        class="flex-1 min-w-0 bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5 placeholder-slate-500 focus:border-emerald-500 focus:outline-none">
                    <select id="deviceSort" title="Urutkan unit" class="bg-slate-900 border border-slate-700 rounded-lg px-2 py-1.5">
                        <option value="PRIORITY">Prioritas</option>
                        <option value="NAME">Nama A–Z</option>
                        <option value="HM">HM tertinggi</option>
                        <option value="LAST_SEEN">Terakhir kirim</option>
                    </select>
                </div>
                <select id="deviceCategory" title="Kategori unit" class="w-full mb-1.5 text-xs bg-slate-900 border border-slate-700 rounded-lg px-2 py-1.5">
                    <option value="">Semua kategori</option>
                    <option value="SITE">Unit Site</option>
                    <option value="LUAR_SITE">Unit Luar Site</option>
                </select>
                <p id="deviceListInfo" class="text-[11px] text-slate-500 mb-2"></p>

                <div id="deviceList" class="space-y-2.5 overflow-y-auto max-h-[460px]">
                    <p class="text-sm text-slate-400">Memuat data device...</p>
                </div>
            </div>

            <!-- Panel Peta & Detail Telemetri -->
            <div class="lg:col-span-8 space-y-4">
                <div class="bg-slate-800 rounded-xl border border-slate-700 overflow-hidden">
                    <div id="map"></div>
                    <!-- Riwayat rute unit terpilih -->
                    <div class="p-3 border-t border-slate-700 space-y-2">
                        <div class="flex flex-wrap items-center gap-2 text-xs">
                            <span class="font-semibold text-slate-200">Riwayat Rute</span>
                            <input type="date" id="trackDate" value="<?= date('Y-m-d') ?>" class="bg-slate-900 border border-slate-700 rounded-lg px-2 py-1">
                            <input type="time" id="trackFrom" value="00:00" class="bg-slate-900 border border-slate-700 rounded-lg px-2 py-1">
                            <span class="text-slate-400">s/d</span>
                            <input type="time" id="trackTo" value="23:59" class="bg-slate-900 border border-slate-700 rounded-lg px-2 py-1">
                            <select id="trackColorBy" title="Warna garis" class="bg-slate-900 border border-slate-700 rounded-lg px-2 py-1">
                                <option value="STATUS">Warna: Status</option>
                                <option value="SPEED">Warna: Kecepatan</option>
                            </select>
                            <button type="button" onclick="showTrack()" class="bg-sky-600 hover:bg-sky-500 text-white font-medium px-3 py-1 rounded-lg">Tampilkan Rute</button>
                            <button type="button" id="trackClear" onclick="clearTrack()" class="hidden bg-slate-700 hover:bg-slate-600 px-3 py-1 rounded-lg">Hapus</button>
                        </div>
                        <div id="trackInfo" class="text-xs text-slate-300">Pilih unit, tanggal, dan jam, lalu klik Tampilkan Rute.</div>
                        <div id="trackLegend" class="flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-slate-400"></div>
                    </div>
                </div>

                <!-- Kartu Status & Durasi Jam Kerja Unit Terpilih -->
                <div id="detailPanel" class="bg-slate-800 rounded-xl border border-slate-700 p-5 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-700 pb-3">
                        <div>
                            <h3 id="detName" class="text-lg font-bold text-white">Pilih Unit pada Daftar</h3>
                            <p id="detImei" class="text-xs text-slate-400">IMEI: -</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <span id="detConnBadge" class="px-3 py-1 rounded-full text-xs font-bold bg-slate-700 text-slate-300">OFFLINE</span>
                            <span id="detBadge" class="px-3 py-1 rounded-full text-xs font-bold bg-slate-700 text-slate-300">-</span>
                        </div>
                    </div>

                    <!-- Status Sesi Operator -->
                    <div id="detSession" class="text-xs rounded-lg p-3 border bg-slate-900/80 border-slate-700/70 text-slate-300">-</div>

                    <!-- Baris Info Realtime -->
                    <div class="grid grid-cols-2 md:grid-cols-5 gap-3 text-sm">
                        <div class="bg-sky-950/40 p-3 rounded-lg border border-sky-700/50 md:col-span-1 col-span-2">
                            <p class="text-xs text-sky-300">HM Unit (Hour Meter)</p>
                            <p id="detHm" class="font-bold text-sky-400 text-lg mt-0.5">-</p>
                            <div class="flex gap-1.5 mt-1.5">
                                <button type="button" onclick="openHmCalibrate()" class="px-2 py-0.5 rounded bg-slate-800 hover:bg-slate-700 border border-slate-600 text-[10px] text-sky-300">Kalibrasi</button>
                                <button type="button" onclick="openHmHistory()" class="px-2 py-0.5 rounded bg-slate-800 hover:bg-slate-700 border border-slate-600 text-[10px] text-sky-300">Riwayat</button>
                            </div>
                        </div>
                        <div class="bg-slate-900/80 p-3 rounded-lg border border-slate-700/70">
                            <p class="text-xs text-slate-400">Ignition</p>
                            <p id="detIgnition" class="font-semibold mt-0.5">-</p>
                            <p id="detSignals" class="text-[10px] text-slate-500 mt-0.5">-</p>
                        </div>
                        <div class="bg-slate-900/80 p-3 rounded-lg border border-slate-700/70">
                            <p class="text-xs text-slate-400">Engine Hours (Work+Idle)</p>
                            <p id="detEngineDay" class="font-semibold text-sky-400 mt-0.5">-</p>
                            <p class="text-[10px] text-slate-500 mt-0.5">HM terpakai: <span id="detHmDayUsed">-</span></p>
                        </div>
                        <div class="bg-slate-900/80 p-3 rounded-lg border border-slate-700/70">
                            <p class="text-xs text-slate-400">Kecepatan</p>
                            <p id="detSpeed" class="font-semibold mt-0.5">-</p>
                        </div>
                        <div class="bg-slate-900/80 p-3 rounded-lg border border-slate-700/70">
                            <p class="text-xs text-slate-400">Last Update (GPS Time)</p>
                            <p id="detTime" class="font-semibold mt-0.5 text-xs">-</p>
                        </div>
                    </div>

                    <!-- Alamat -->
                    <div class="bg-slate-900/80 p-3 rounded-lg border border-slate-700/70 text-sm">
                        <p class="text-xs text-slate-400">Lokasi / Address</p>
                        <p id="detAddress" class="text-slate-200 mt-0.5">-</p>
                    </div>

                    <!-- Aktivitas per Sesi Operator -->
                    <div>
                        <p class="text-xs text-slate-400 mb-2"><span class="text-slate-200 font-semibold">Per Sesi</span> - <span id="sessLabel">-</span></p>
                        <div id="sessRow" class="grid grid-cols-2 md:grid-cols-4 gap-3"></div>
                    </div>

                    <!-- Aktivitas per Hari -->
                    <div>
                        <p class="text-xs text-slate-400 mb-2"><span class="text-slate-200 font-semibold">Per Hari</span> - <span id="dayLabel">-</span></p>
                        <div id="dayRow" class="grid grid-cols-2 md:grid-cols-4 gap-3"></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Rekap Harian per Unit -->
        <div class="bg-slate-800 rounded-xl border border-slate-700 p-5 space-y-3">
            <div>
                <h2 class="text-base font-bold text-white">Rekap Harian per Unit - <span id="dailyRecapDate">-</span></h2>
                <p class="text-xs text-slate-400">00:00 - 24:00 tanggal terpilih (filter tanggal di atas). Engine Hours = Work + Idle dari telemetri; HM dari FMC920.</p>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm border-collapse">
                    <thead>
                        <tr class="border-b border-slate-700 text-slate-400 text-xs uppercase">
                            <th class="py-2.5 px-3">Unit</th>
                            <th class="py-2.5 px-3">Engine Hours</th>
                            <th class="py-2.5 px-3">Work</th>
                            <th class="py-2.5 px-3">Idle</th>
                            <th class="py-2.5 px-3">Off</th>
                            <th class="py-2.5 px-3">Tanpa Data</th>
                            <th class="py-2.5 px-3">HM Awal → Akhir</th>
                            <th class="py-2.5 px-3">HM Terpakai</th>
                        </tr>
                    </thead>
                    <tbody id="dailyRecapBody" class="divide-y divide-slate-700/60">
                        <tr><td colspan="8" class="py-3 text-center text-slate-400">Memuat...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Panel Timesheet Harian & Periodik + Cetak PDF -->
        <div class="bg-slate-800 rounded-xl border border-slate-700 p-5 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-bold text-white">Timesheet Operasional Alat Berat (Harian & Periodik)</h2>
                    <p class="text-xs text-slate-400">HM dari Ignition On Counter FMC920 - Satu baris = satu operator, satu unit, satu hari (Unit Luar Site: satu perjalanan). ACC terkunci sampai semua sesinya valid</p>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <label class="text-xs text-slate-400">Dari:</label>
                    <input type="date" id="tsFromDate" value="<?= date('Y-m-d') ?>" class="bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5">
                    <label class="text-xs text-slate-400">s/d</label>
                    <input type="date" id="tsToDate" value="<?= date('Y-m-d') ?>" class="bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5">
                    <select id="tsCategoryFilter" class="bg-slate-900 border border-slate-700 rounded-lg px-3 py-1.5">
                        <option value="">Semua Kategori</option>
                        <option value="SITE">Unit Site</option>
                        <option value="LUAR_SITE">Unit Luar Site</option>
                    </select>
                    <select id="tsDeviceFilter" class="bg-slate-900 border border-slate-700 rounded-lg px-3 py-1.5">
                        <option value="">Semua Unit</option>
                    </select>
                    <select id="tsOperatorFilter" class="bg-slate-900 border border-slate-700 rounded-lg px-3 py-1.5">
                        <option value="">Semua Operator</option>
                    </select>
                    <button type="button" onclick="resetTsPageAndFetch()" class="bg-slate-700 hover:bg-slate-600 px-3 py-1.5 rounded-lg">Tampilkan</button>
                    <button type="button" onclick="printTimesheetPdf()" class="bg-emerald-600 hover:bg-emerald-500 text-white font-medium px-3 py-1.5 rounded-lg">Cetak PDF</button>
                    <button type="button" onclick="exportTimesheetExcel()" class="bg-green-700 hover:bg-green-600 text-white font-medium px-3 py-1.5 rounded-lg">Export Excel</button>
                </div>
            </div>

            <div id="violationAlert" class="hidden bg-rose-950/50 border border-rose-700/60 text-rose-200 text-xs rounded-lg p-3"></div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm border-collapse">
                    <thead>
                        <tr class="border-b border-slate-700 text-slate-400 text-xs uppercase">
                            <th class="py-2.5 px-3">Tanggal</th>
                            <th class="py-2.5 px-3">Unit</th>
                            <th class="py-2.5 px-3">Operator</th>
                            <th class="py-2.5 px-3">Check-In / Out</th>
                            <th class="py-2.5 px-3">HM</th>
                            <th class="py-2.5 px-3" title="Off dihitung dari mulai sesi pertama s/d akhir sesi terakhir, termasuk jeda antar sesi">Work / Idle / Off</th>
                            <th class="py-2.5 px-3">Validasi</th>
                            <th class="py-2.5 px-3">Status & ACC</th>
                        </tr>
                    </thead>
                    <tbody id="timesheetBody" class="divide-y divide-slate-700/60">
                        <tr><td colspan="8" class="py-4 text-center text-slate-400">Memuat timesheet...</td></tr>
                    </tbody>
                </table>
            </div>

            <!-- Pagination -->
            <div class="flex flex-wrap items-center justify-between gap-3 text-xs text-slate-400">
                <div class="flex items-center gap-2">
                    <span id="tsPageInfo">-</span>
                    <select id="tsPerPage" class="bg-slate-900 border border-slate-700 rounded-lg px-2 py-1">
                        <option value="20">20 / halaman</option>
                        <option value="50">50 / halaman</option>
                        <option value="100">100 / halaman</option>
                    </select>
                </div>
                <div class="flex items-center gap-1">
                    <button type="button" onclick="gotoTsPage(1)" id="tsFirst" class="px-2 py-1 rounded bg-slate-700 hover:bg-slate-600 disabled:opacity-40 disabled:cursor-not-allowed">«</button>
                    <button type="button" onclick="gotoTsPage(tsPage - 1)" id="tsPrev" class="px-3 py-1 rounded bg-slate-700 hover:bg-slate-600 disabled:opacity-40 disabled:cursor-not-allowed">Sebelumnya</button>
                    <span class="px-2">Hal. <strong id="tsPageNum" class="text-white">1</strong> / <span id="tsPageTotal">1</span></span>
                    <button type="button" onclick="gotoTsPage(tsPage + 1)" id="tsNext" class="px-3 py-1 rounded bg-slate-700 hover:bg-slate-600 disabled:opacity-40 disabled:cursor-not-allowed">Berikutnya</button>
                    <button type="button" onclick="gotoTsPage(tsPages)" id="tsLast" class="px-2 py-1 rounded bg-slate-700 hover:bg-slate-600 disabled:opacity-40 disabled:cursor-not-allowed">»</button>
                </div>
            </div>
        </div>

    </main>

    <!-- Modal Scan Barcode & Cadangan Input Manual -->
    <div id="alertModal" class="fixed inset-0 bg-black/75 hidden items-center justify-center z-50 p-4">
        <form onsubmit="saveAlertLimits(event)" class="bg-slate-800 border border-slate-700 rounded-xl p-5 w-full max-w-md space-y-3">
            <h3 class="font-semibold text-white">Peringatan Data Berhenti</h3>
            <p class="text-xs text-slate-400">Unit ditandai bila tidak mengirim data lebih lama dari batas ini. Hanya tampilan, tidak mengubah HM atau timesheet.</p>
            <?php foreach ([
                ['alertOnMin', 'Mesin terakhir hidup (WORK / IDLE)', 'menit', 5, 1440],
                ['alertOffHours', 'Mesin OFF, alat tidak tidur', 'jam', 1, 720],
                ['alertSleepHours', 'Mesin OFF, alat sedang tidur (deep sleep)', 'jam', 1, 720],
            ] as [$id, $label, $unit, $min, $max]): ?>
            <label class="flex items-center justify-between gap-3 text-sm">
                <span class="text-slate-300"><?= $label ?></span>
                <span class="flex items-center gap-2 shrink-0">
                    <input type="number" id="<?= $id ?>" min="<?= $min ?>" max="<?= $max ?>" step="1" required class="w-20 bg-slate-900 border border-slate-700 rounded-lg px-2 py-1 text-right">
                    <span class="text-xs text-slate-400 w-10"><?= $unit ?></span>
                </span>
            </label>
            <?php endforeach; ?>
            <p id="alertModalError" class="text-xs text-rose-400 hidden"></p>
            <div class="flex justify-end gap-2 pt-1">
                <button type="button" onclick="closeModal('alertModal')" class="px-4 py-1.5 rounded-lg text-sm bg-slate-700 hover:bg-slate-600">Batal</button>
                <button type="submit" class="px-4 py-1.5 rounded-lg text-sm bg-emerald-600 hover:bg-emerald-500 text-white font-medium">Simpan</button>
            </div>
        </form>
    </div>

    <div id="scanModal" class="fixed inset-0 bg-black/75 hidden items-center justify-center z-50 p-4">
        <div class="bg-slate-800 border border-slate-700 rounded-xl p-6 w-full max-w-lg space-y-4">
            <div class="flex items-center justify-between">
                <h3 class="text-lg font-bold text-white">Check-In / Check-Out Unit</h3>
                <button type="button" onclick="closeScanModal()" class="text-slate-400 hover:text-white text-sm">X</button>
            </div>

            <div id="qrReader" class="w-full rounded-lg overflow-hidden bg-slate-900 border border-slate-700"></div>

            <div class="space-y-3 bg-slate-900/70 p-3.5 rounded-lg border border-slate-700">
                <p class="text-xs text-sky-400 font-medium">Scan Barcode / Cadangan Input Manual</p>
                <div>
                    <label class="block text-xs text-slate-400 mb-1">Hasil Scan / Kode / IMEI Unit</label>
                    <input type="text" id="scanBarcodeInput" placeholder="Contoh: UNIT|IMEI:352093081234567 atau IMEI" class="w-full bg-slate-950 border border-slate-700 rounded-lg px-3 py-1.5 text-sm">
                </div>
                <div>
                    <label class="block text-xs text-slate-400 mb-1">Pilih Manual Unit (Cadangan Bila Barcode Rusak)</label>
                    <select id="manualDeviceSelect" class="w-full bg-slate-950 border border-slate-700 rounded-lg px-3 py-1.5 text-sm">
                        <option value="">-- Otomatis dari Scan / Pilih Unit --</option>
                    </select>
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-xs text-slate-400 mb-1">NIK / ID Operator</label>
                        <input type="text" id="opCodeInput" placeholder="OP-001" class="w-full bg-slate-950 border border-slate-700 rounded-lg px-3 py-1.5 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs text-slate-400 mb-1">Nama Operator</label>
                        <input type="text" id="opNameInput" placeholder="Budi Santoso" class="w-full bg-slate-950 border border-slate-700 rounded-lg px-3 py-1.5 text-sm">
                    </div>
                </div>
            </div>

            <p id="scanMsg" class="text-xs hidden"></p>

            <div class="flex justify-end gap-2">
                <button type="button" onclick="submitSession('checkin')" class="bg-emerald-600 hover:bg-emerald-500 px-4 py-2 rounded-lg text-sm font-medium">Check-In</button>
                <button type="button" onclick="submitSession('checkout')" class="bg-amber-600 hover:bg-amber-500 px-4 py-2 rounded-lg text-sm font-medium">Check-Out</button>
            </div>
        </div>
    </div>

    <!-- Modal Kalibrasi HM -->
    <div id="hmCalModal" class="fixed inset-0 bg-black/75 hidden items-center justify-center z-50 p-4">
        <div class="bg-slate-800 border border-slate-700 rounded-xl p-6 w-full max-w-md space-y-3">
            <h3 class="text-lg font-bold text-white">Kalibrasi HM Unit</h3>
            <p class="text-xs text-slate-400">Samakan HM sistem dengan angka hour meter fisik di unit. Setiap kalibrasi tercatat di riwayat. Hanya bisa saat unit tidak punya sesi terbuka.</p>
            <p id="hmCalCurrent" class="text-sm text-sky-300"></p>
            <div>
                <label class="block text-xs text-slate-400 mb-1">HM meter fisik (jam, contoh 1234.5)</label>
                <input type="number" step="0.1" min="0" id="hmCalHours" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 mb-1">Alasan</label>
                <input type="text" id="hmCalReason" maxlength="255" placeholder="Kalibrasi awal pemasangan FMC920 / ganti meter" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 mb-1">Petugas</label>
                <input type="text" id="hmCalBy" maxlength="100" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
            </div>
            <p id="hmCalMsg" class="text-xs hidden"></p>
            <div class="flex justify-end gap-2 pt-1">
                <button type="button" onclick="submitHmReset()" class="mr-auto px-3 py-2 rounded-lg bg-rose-700 hover:bg-rose-600 text-xs font-medium" title="Offset kembali 0: HM = nilai I/O 449 dari FMC920">Reset ke I/O 449</button>
                <button type="button" onclick="closeModal('hmCalModal')" class="px-4 py-2 rounded-lg bg-slate-700 text-sm">Batal</button>
                <button type="button" onclick="submitHmCalibrate()" class="px-4 py-2 rounded-lg bg-sky-600 hover:bg-sky-500 text-sm font-medium">Simpan Kalibrasi</button>
            </div>
        </div>
    </div>

    <!-- Modal Riwayat HM -->
    <div id="hmHistModal" class="fixed inset-0 bg-black/75 hidden items-center justify-center z-50 p-4">
        <div class="bg-slate-800 border border-slate-700 rounded-xl p-6 w-full max-w-3xl space-y-3 max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between">
                <h3 id="hmHistTitle" class="text-lg font-bold text-white">Riwayat HM</h3>
                <button type="button" onclick="closeModal('hmHistModal')" class="text-slate-400 hover:text-white text-sm">X</button>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-sm">
                <input type="date" id="hmHistFrom" class="bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5">
                <span class="text-xs text-slate-400">s/d</span>
                <input type="date" id="hmHistTo" class="bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5">
                <button type="button" onclick="loadHmHistory()" class="bg-slate-700 hover:bg-slate-600 px-3 py-1.5 rounded-lg">Tampilkan</button>
            </div>
            <div id="hmHistBody" class="text-sm space-y-4"></div>
        </div>
    </div>

    <!-- Modal Koreksi SPV -->
    <div id="corrModal" class="fixed inset-0 bg-black/75 hidden items-center justify-center z-50 p-4">
        <div class="bg-slate-800 border border-slate-700 rounded-xl p-6 w-full max-w-md space-y-3">
            <h3 class="text-lg font-bold text-white">Koreksi SPV - Timesheet Terblokir</h3>
            <p id="corrInfo" class="text-xs text-rose-300 whitespace-pre-line"></p>
            <div id="corrList" class="hidden max-h-40 overflow-y-auto bg-slate-900 border border-slate-700 rounded-lg p-2 space-y-1 text-xs"></div>
            <div id="corrOpFields" class="grid grid-cols-2 gap-2 hidden">
                <div>
                    <label class="block text-xs text-slate-400 mb-1">NIK operator sebenarnya</label>
                    <input type="text" id="corrOpCode" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs text-slate-400 mb-1">Nama operator</label>
                    <input type="text" id="corrOpName" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
                </div>
            </div>
            <div id="corrOutField" class="hidden">
                <label class="block text-xs text-slate-400 mb-1">Jam Check-Out aktual (kosongkan = jam tutup otomatis)</label>
                <input type="datetime-local" id="corrOutAt" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
                <p class="text-[11px] text-slate-500 mt-1">HM & durasi dihitung ulang otomatis oleh sistem dari telemetri.</p>
            </div>
            <div>
                <label class="block text-xs text-slate-400 mb-1">Alasan koreksi (min. 10 karakter)</label>
                <textarea id="corrReason" rows="2" maxlength="255" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm"></textarea>
            </div>
            <div>
                <label class="block text-xs text-slate-400 mb-1">Nama SPV</label>
                <input type="text" id="corrBy" maxlength="100" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
            </div>
            <p id="corrMsg" class="text-xs text-rose-400 hidden"></p>
            <div class="flex justify-end gap-2 pt-1">
                <button type="button" onclick="closeModal('corrModal')" class="px-4 py-2 rounded-lg bg-slate-700 text-sm">Batal</button>
                <button type="button" onclick="submitCorrection()" class="px-4 py-2 rounded-lg bg-amber-600 hover:bg-amber-500 text-sm font-medium">Simpan Koreksi</button>
            </div>
        </div>
    </div>

    <!-- Modal QR Barcode Unit -->
    <div id="qrModal" class="fixed inset-0 bg-black/75 hidden items-center justify-center z-50 p-4">
        <div class="bg-slate-800 border border-slate-700 rounded-xl p-6 w-full max-w-sm space-y-4 text-center">
            <h3 id="qrTitle" class="text-lg font-bold text-white">QR Barcode Unit</h3>
            <p id="qrSubtitle" class="text-xs text-slate-400"></p>
            <div id="qrBox" class="flex justify-center bg-white p-4 rounded-lg mx-auto w-fit"></div>
            <div class="flex justify-center gap-2">
                <button type="button" onclick="window.print()" class="bg-emerald-600 hover:bg-emerald-500 px-4 py-1.5 rounded-lg text-sm font-medium">Cetak</button>
                <button type="button" onclick="closeQrModal()" class="bg-slate-700 px-4 py-1.5 rounded-lg text-sm">Tutup</button>
            </div>
        </div>
    </div>

    <!-- Modal Tambah Device -->
    <div id="addModal" class="fixed inset-0 bg-black/70 hidden items-center justify-center z-50">
        <div class="bg-slate-800 border border-slate-700 rounded-xl p-6 w-full max-w-md space-y-4">
            <h3 class="text-lg font-bold text-white">Tambah Perangkat Teltonika FMC920</h3>
            <div>
                <label class="block text-xs text-slate-400 mb-1">Nama Unit / Device</label>
                <input type="text" id="newDeviceName" maxlength="100" placeholder="Contoh: Excavator 01 / Dump Truck A" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 mb-1">Nomor IMEI (15 Digit)</label>
                <input type="text" id="newDeviceImei" maxlength="20" placeholder="Contoh: 352093081234567" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 mb-1">Kategori Unit</label>
                <select id="newDeviceCategory" onchange="onCategoryChange('new')" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
                    <option value="SITE">Unit Site (sesi per shift)</option>
                    <option value="LUAR_SITE">Unit Luar Site (sesi per perjalanan)</option>
                </select>
            </div>
            <div id="newTripBox" class="hidden">
                <label class="block text-xs text-slate-400 mb-1">Batas lama perjalanan (jam)</label>
                <input type="number" id="newDeviceTripHours" min="1" max="336" value="72" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
                <p class="text-[11px] text-slate-500 mt-1">Bila belum Check-Out setelah sekian jam, sesi ditutup otomatis. Bisa diubah kapan saja, termasuk untuk perjalanan yang sedang berlangsung.</p>
            </div>
            <div>
                <label class="block text-xs text-slate-400 mb-1">Deteksi Kerja (WORK)</label>
                <select id="newDeviceWorkSource" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
                    <option value="MOVEMENT">Akselerometer (Movement)</option>
                    <option value="DIN2">Pressure Switch hidrolik (DIN2)</option>
                    <option value="MOVE_OR_DIN2">Bergerak atau pompa/PTO menyala (DIN2)</option>
                </select>
                <p class="text-[11px] text-slate-500 mt-1">Pilih pressure switch hanya bila sudah terpasang di unit ini. Berlaku untuk data yang masuk setelah disimpan.</p>
            </div>
            <p id="modalError" class="text-xs text-rose-400 hidden"></p>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="closeAddModal()" class="px-4 py-2 rounded-lg bg-slate-700 text-sm">Batal</button>
                <button type="button" onclick="saveDevice()" class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-sm font-medium">Simpan Device</button>
            </div>
        </div>
    </div>

    <!-- Modal Edit Device -->
    <div id="editModal" class="fixed inset-0 bg-black/70 hidden items-center justify-center z-50">
        <div class="bg-slate-800 border border-slate-700 rounded-xl p-6 w-full max-w-md space-y-4">
            <h3 class="text-lg font-bold text-white">Edit Perangkat Teltonika FMC920</h3>
            <input type="hidden" id="editDeviceId">
            <div>
                <label class="block text-xs text-slate-400 mb-1">Nama Unit / Device</label>
                <input type="text" id="editDeviceName" maxlength="100" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 mb-1">Nomor IMEI (15 Digit)</label>
                <input type="text" id="editDeviceImei" maxlength="20" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 mb-1">Kategori Unit</label>
                <select id="editDeviceCategory" onchange="onCategoryChange('edit')" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
                    <option value="SITE">Unit Site (sesi per shift)</option>
                    <option value="LUAR_SITE">Unit Luar Site (sesi per perjalanan)</option>
                </select>
            </div>
            <div id="editTripBox" class="hidden">
                <label class="block text-xs text-slate-400 mb-1">Batas lama perjalanan (jam)</label>
                <input type="number" id="editDeviceTripHours" min="1" max="336" value="72" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
                <p class="text-[11px] text-slate-500 mt-1">Bila belum Check-Out setelah sekian jam, sesi ditutup otomatis. Bisa diubah kapan saja, termasuk untuk perjalanan yang sedang berlangsung.</p>
            </div>
            <div>
                <label class="block text-xs text-slate-400 mb-1">Deteksi Kerja (WORK)</label>
                <select id="editDeviceWorkSource" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
                    <option value="MOVEMENT">Akselerometer (Movement)</option>
                    <option value="DIN2">Pressure Switch hidrolik (DIN2)</option>
                    <option value="MOVE_OR_DIN2">Bergerak atau pompa/PTO menyala (DIN2)</option>
                </select>
                <p class="text-[11px] text-slate-500 mt-1">Pilih pressure switch hanya bila sudah terpasang di unit ini. Berlaku untuk data yang masuk setelah disimpan.</p>
            </div>
            <p id="editModalError" class="text-xs text-rose-400 hidden"></p>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="closeEditModal()" class="px-4 py-2 rounded-lg bg-slate-700 text-sm">Batal</button>
                <button type="button" onclick="updateDevice()" class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-sm font-medium">Simpan Perubahan</button>
            </div>
        </div>
    </div>

    <?php foreach (['common', 'dashboard', 'track', 'timesheet', 'hm', 'devices', 'main'] as $js): ?>
    <script src="assets/js/<?= $js ?>.js?v=<?= filemtime(__DIR__ . "/assets/js/$js.js") ?>"></script>
    <?php endforeach; ?>
</body>
</html>

// Peta, daftar unit, panel detail unit, rekap harian per unit, pengaturan jam kerja

var map = null;
try {
    if (window.L) {
        map = L.map("map").setView([-7.4478, 112.7183], 12);
        var streetTiles = L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
            attribution: "OpenStreetMap contributors", maxZoom: 19
        }).addTo(map);
        // Foto satelit: berguna di site tambang yang jalannya tidak ada di peta biasa
        var satelliteTiles = L.tileLayer("https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}", {
            attribution: "Tiles &copy; Esri", maxZoom: 19, maxNativeZoom: 17
        });
        L.control.layers({ "Peta": streetTiles, "Satelit": satelliteTiles }, null, { collapsed: false }).addTo(map);
    }
} catch (err) {
    console.error("Map init error:", err);
}

var markers = {};
var selectedDeviceId = null;
var cachedDevices = [];
var connectionFilter = "ALL";
var lastGeocodedKey = "";
var qrScanner = null;

var workStartEl = document.getElementById("workStart");
var workEndEl = document.getElementById("workEnd");
var saveStatusEl = document.getElementById("saveStatus");
var timezoneEl = document.getElementById("timezone");
var savedTimezone = timezoneEl.value;

function setConnFilter(mode) {
    connectionFilter = mode;
    ["ALL", "ONLINE", "CONNECTED"].forEach(function(m) {
        var btn = document.getElementById("tab" + m);
        if (!btn) return;
        btn.className = (m === mode)
            ? "flex-1 py-1.5 rounded-lg bg-emerald-600 text-white font-medium"
            : "flex-1 py-1.5 rounded-lg bg-slate-900 text-slate-300 border border-slate-700";
    });
    renderDeviceList(cachedDevices);
}

async function loadSavedSettings() {
    try {
        var res = await fetch("api/settings.php");
        var data = await res.json();
        if (data.status === "ok" && data.settings) {
            if (data.settings.work_start) workStartEl.value = data.settings.work_start;
            if (data.settings.work_end) workEndEl.value = data.settings.work_end;
            timezoneEl.value = savedTimezone = data.settings.timezone || "Asia/Jakarta";
            document.getElementById("graceMin").value = data.settings.checkout_grace_min || "60";
        }
    } catch (e) {
        console.error("Gagal memuat jam kerja:", e);
    }
}

async function saveWorkHours() {
    try {
        var res = await fetch("api/settings.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
                work_start: workStartEl.value,
                work_end: workEndEl.value,
                checkout_grace_min: String(document.getElementById("graceMin").value || "0")
            })
        });
        var data = await res.json();
        if (data.status === "ok") {
            saveStatusEl.classList.remove("hidden");
            setTimeout(function() { saveStatusEl.classList.add("hidden"); }, 1800);
        }
    } catch (e) {
        console.error("Gagal menyimpan jam kerja:", e);
    }
    fetchDashboard();
}

// ── Peringatan unit berhenti mengirim data ──

async function openAlertModal() {
    document.getElementById("alertModalError").classList.add("hidden");
    try {
        var data = await (await fetch("api/settings.php")).json();
        document.getElementById("alertOnMin").value = data.settings.alert_on_min;
        document.getElementById("alertOffHours").value = data.settings.alert_off_hours;
        document.getElementById("alertSleepHours").value = data.settings.alert_sleep_hours;
        openModal("alertModal");
    } catch (e) {
        alert("Gagal memuat pengaturan peringatan.");
    }
}

async function saveAlertLimits(ev) {
    ev.preventDefault();
    var err = document.getElementById("alertModalError");
    try {
        var res = await fetch("api/settings.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
                alert_on_min: document.getElementById("alertOnMin").value,
                alert_off_hours: document.getElementById("alertOffHours").value,
                alert_sleep_hours: document.getElementById("alertSleepHours").value
            })
        });
        var data = await res.json();
        if (data.status !== "ok") throw new Error(data.message);
        closeModal("alertModal");
        fetchDashboard();
    } catch (e) {
        err.innerText = "Gagal menyimpan. Periksa lagi angkanya.";
        err.classList.remove("hidden");
    }
}

function renderSilenceAlert(devices, allSilent) {
    var box = document.getElementById("silenceAlert");
    var list = devices.filter(function(d) { return d.silence_alert; }).sort(function(a, b) {
        return (a.silence_alert.mode === "ON" ? 0 : 1) - (b.silence_alert.mode === "ON" ? 0 : 1) || a.silence_alert.silent_sec - b.silence_alert.silent_sec;
    });
    if (!list.length) {
        box.classList.add("hidden");
        box.innerHTML = "";
        return;
    }
    var urgent = allSilent || list.some(function(d) { return d.silence_alert.mode === "ON"; });
    box.className = "rounded-xl border p-4 " + (urgent ? "bg-rose-950/60 border-rose-600/60" : "bg-amber-950/50 border-amber-600/60");
    var title = allSilent ? "Semua unit berhenti mengirim data. Periksa listener, server, atau jaringannya."
        : list.length + " unit berhenti mengirim data";
    var modes = { ON: "mesin hidup", OFF: "mesin OFF", SLEEP: "alat tidur" };
    box.innerHTML = "<p class=\"font-semibold text-sm " + (urgent ? "text-rose-300" : "text-amber-300") + "\">" + title + "</p>" +
        "<div class=\"flex flex-wrap gap-2 mt-2\">" + list.map(function(d) {
            var a = d.silence_alert;
            return "<button type=\"button\" data-id=\"" + d.id + "\" class=\"text-left text-xs px-3 py-1.5 rounded-lg bg-slate-900/80 hover:bg-slate-800 border " +
                (a.mode === "ON" ? "border-rose-500/50" : "border-amber-500/50") + "\"><strong class=\"text-white\">" + esc(d.name) + "</strong> " +
                "<span class=\"text-slate-300\">" + fmtAge(a.silent_sec) + " (" + modes[a.mode] + ", sejak " + esc(a.since.substr(0, 16)) + ")</span></button>";
        }).join("") + "</div>" +
        (devices.length === 1 ? "<p class=\"text-xs text-slate-400 mt-2\">Baru ada satu unit, jadi periksa juga listener dan jaringannya.</p>" : "");
    box.querySelectorAll("button[data-id]").forEach(function(btn) {
        btn.onclick = function() {
            var dev = cachedDevices.find(function(d) { return d.id === Number(btn.dataset.id); });
            if (dev) selectDevice(dev);
        };
    });
}

function selectDevice(dev) {
    if (trackDeviceId !== null && trackDeviceId !== dev.id) clearTrack();   // rute milik unit lain
    selectedDeviceId = dev.id;
    renderDeviceList(cachedDevices);
    updateDetailPanel(dev, true);
}

async function saveTimezone() {
    var label = timezoneEl.options[timezoneEl.selectedIndex].text;
    if (!confirm("Ganti zona waktu ke " + label + "?\n\nSemua jam yang sudah tersimpan ikut dikonversi (contoh: 08:00 WIB menjadi 09:00 WITA), " +
        "termasuk timesheet yang sudah di-ACC. Angka HM, Work, dan Idle tidak berubah.\nJam Kerja tidak ikut bergeser, periksa lagi setelah ini.")) {
        timezoneEl.value = savedTimezone;
        return;
    }
    try {
        var res = await fetch("api/settings.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ timezone: timezoneEl.value })
        });
        var data = await res.json();
        if (data.status !== "ok") throw new Error(data.message);
        location.reload(); // tanggal hari ini & semua jam mengikuti zona baru
    } catch (e) {
        timezoneEl.value = savedTimezone;
        alert("Gagal mengganti zona waktu.");
    }
}

function renderDailyRecap(devices) {
    var body = document.getElementById("dailyRecapBody");
    document.getElementById("dailyRecapDate").innerText = document.getElementById("filterDate").value;
    if (!devices.length) {
        body.innerHTML = "<tr><td colspan=\"8\" class=\"py-3 text-center text-slate-400\">Belum ada unit.</td></tr>";
        return;
    }
    var td = "py-2 px-3";
    body.innerHTML = devices.map(function(d) {
        var w = d.day || {};
        var hm = w.hm_start_sec === null || w.hm_start_sec === undefined ? "-" :
            fmtHm(w.hm_start_sec) + " → " + fmtHm(w.hm_end_sec);
        return "<tr class=\"hover:bg-slate-700/30\">" +
            "<td class=\"" + td + " font-medium\">" + esc(d.name) + "</td>" +
            "<td class=\"" + td + " text-sky-400 font-semibold\">" + fmtDur(w.engine_sec) + "</td>" +
            "<td class=\"" + td + " text-emerald-400\">" + fmtDur(w.work_sec) + "</td>" +
            "<td class=\"" + td + " text-amber-400\">" + fmtDur(w.idle_sec) + "</td>" +
            "<td class=\"" + td + " text-slate-300\">" + fmtDur(w.off_sec) + "</td>" +
            "<td class=\"" + td + " text-slate-500\">" + fmtDur(w.nodata_sec) + "</td>" +
            "<td class=\"" + td + " text-xs\">" + hm + "</td>" +
            "<td class=\"" + td + " text-sky-400\">+" + fmtHm(w.hm_used_sec) + "</td>" +
        "</tr>";
    }).join("");
}

// poll = true untuk refresh otomatis: tabel timesheet cukup ikut diperbarui tiap TS_POLL_MS.
// Panggilan lain (ganti tanggal, setelah check-in/ACC/edit) selalu memperbarui semuanya.
var TS_POLL_MS = 60000, tsPolledAt = 0;
async function fetchDashboard(poll) {
    var params = new URLSearchParams({
        date: document.getElementById("filterDate").value
    });
    var live = document.getElementById("liveIndicator");

    var data;
    try {
        var res = await fetch("api/dashboard.php?" + params.toString());
        data = await res.json();
        if (data.status !== "ok") throw new Error("Respons API tidak valid");
    } catch (e) {
        console.error("Gagal memuat dashboard:", e);
        live.className = "text-xs text-rose-400";
        live.innerText = "Gagal memuat";
        return;
    }
    live.className = "text-xs text-emerald-400";
    live.innerText = "Live (10s)";

    cachedDevices = Array.isArray(data.devices) ? data.devices : [];
    if (!cachedDevices.some(function(d) { return d.id === selectedDeviceId; })) {
        selectedDeviceId = cachedDevices.length ? cachedDevices[0].id : null;
    }
    syncTsDeviceFilterDropdown(cachedDevices);
    syncMarkers(cachedDevices);
    renderSilenceAlert(cachedDevices, data.all_silent);
    renderDeviceList(cachedDevices);
    renderDailyRecap(cachedDevices);

    var activeDev = cachedDevices.find(function(d) { return d.id === selectedDeviceId; });
    if (activeDev) updateDetailPanel(activeDev, false);

    if (poll !== true || Date.now() - tsPolledAt >= TS_POLL_MS) {
        tsPolledAt = Date.now();
        fetchTimesheets();
    }
}

var deviceOptionsKey = "";
function syncTsDeviceFilterDropdown(devices) {
    var sel = document.getElementById("tsDeviceFilter");
    if (!sel) return;
    // Bangun ulang hanya bila daftar unit berubah (unit baru / diedit / dihapus),
    // agar dropdown yang sedang dibuka tidak tertutup oleh refresh 10 detik
    var key = JSON.stringify(devices.map(function(d) { return [d.id, d.name, d.imei]; }).sort());
    if (key === deviceOptionsKey) return;
    deviceOptionsKey = key;
    var currentVal = sel.value;
    sel.innerHTML = "<option value=\"\">Semua Unit</option>";
    devices.forEach(function(d) {
        var opt = document.createElement("option");
        opt.value = d.id;
        opt.textContent = d.name + " (" + d.imei + ")";
        sel.appendChild(opt);
    });
    sel.value = currentVal;
}

function syncMarkers(devices) {
    if (!map || !window.L) return;
    var active = new Set();
    devices.forEach(function(dev) {
        if (!dev.position) return;
        active.add(String(dev.id));
        var latLng = [parseFloat(dev.position.latitude), parseFloat(dev.position.longitude)];
        var st = dev.latest ? dev.latest.status_label : "OFF";
        var popup = "<b>" + esc(dev.name) + "</b><br>Koneksi: " + (dev.is_online ? "ONLINE" : "OFFLINE") + "<br>Aktivitas: " + esc(st);
        if (markers[dev.id]) {
            markers[dev.id].setLatLng(latLng).setPopupContent(popup);
        } else {
            markers[dev.id] = L.marker(latLng).addTo(map).bindPopup(popup);
        }
    });
    Object.keys(markers).forEach(function(id) {
        if (!active.has(id)) {
            map.removeLayer(markers[id]);
            delete markers[id];
        }
    });
}

// Prioritas: hidup tanpa check-in → WORK → IDLE → online → lainnya; tiap kelompok urut nama
function devicePriority(d) {
    if (d.open_session && d.open_session.status === "UNASSIGNED_VIOLATION") return 0;
    var st = d.latest ? d.latest.status_label : "OFF";
    if (d.is_online && st === "WORK") return 1;
    if (d.is_online && st === "IDLE") return 2;
    if (d.is_online) return 3;
    return 4;
}

function sortDevices(list, mode) {
    var byName = function(a, b) { return String(a.name).localeCompare(String(b.name), "id", { numeric: true }); };
    return list.slice().sort(function(a, b) {
        if (mode === "HM") return (Number(b.hm_total_sec) || 0) - (Number(a.hm_total_sec) || 0) || byName(a, b);
        if (mode === "LAST_SEEN") return String(b.last_seen_at || "").localeCompare(String(a.last_seen_at || "")) || byName(a, b);
        if (mode === "NAME") return byName(a, b);
        return devicePriority(a) - devicePriority(b) || byName(a, b);
    });
}

function renderDeviceList(devices) {
    var container = document.getElementById("deviceList");

    document.getElementById("countTotal").innerText = devices.length;
    document.getElementById("countOnline").innerText = devices.filter(function(d) { return d.is_online; }).length;
    document.getElementById("countConnected").innerText = devices.filter(function(d) { return d.has_connected; }).length;

    var filtered = devices;
    if (connectionFilter === "ONLINE") filtered = devices.filter(function(d) { return d.is_online; });
    else if (connectionFilter === "CONNECTED") filtered = devices.filter(function(d) { return d.has_connected; });

    var category = document.getElementById("deviceCategory").value;
    if (category) filtered = filtered.filter(function(d) { return d.category === category; });

    // Cari: nama unit, IMEI, atau operator yang sedang check-in
    var keyword = document.getElementById("deviceSearch").value.trim().toLowerCase();
    if (keyword) {
        filtered = filtered.filter(function(d) {
            var s = d.open_session;
            var text = [d.name, d.imei, s ? s.operator_code : "", s ? s.operator_name : ""].join(" ").toLowerCase();
            return text.indexOf(keyword) !== -1;
        });
    }
    filtered = sortDevices(filtered, document.getElementById("deviceSort").value);

    document.getElementById("deviceListInfo").innerText = (keyword || category || connectionFilter !== "ALL")
        ? "Menampilkan " + filtered.length + " dari " + devices.length + " unit"
        : devices.length + " unit";

    if (filtered.length === 0) {
        container.innerHTML = "<p class=\"text-sm text-slate-400\">" +
            (keyword ? "Tidak ada unit yang cocok dengan \"" + esc(keyword) + "\"." : "Tidak ada device pada kategori ini.") + "</p>";
        return;
    }

    container.innerHTML = "";
    filtered.forEach(function(dev) {
        var st = dev.latest ? dev.latest.status_label : "OFF";
        var isSelected = dev.id === selectedDeviceId;

        var connBadge = dev.is_online
            ? "<span class=\"inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-500/20 text-emerald-400 border border-emerald-500/40\">ONLINE</span>"
            : "<span class=\"inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-bold bg-rose-500/20 text-rose-400 border border-rose-500/40\">OFFLINE</span>";

        var card = document.createElement("div");
        card.className = "p-3 rounded-lg border cursor-pointer transition " + (isSelected ? "bg-slate-700/80 border-emerald-500" : "bg-slate-900/70 border-slate-700 hover:border-slate-500");
        card.onclick = function() { selectDevice(dev); };

        card.innerHTML =
            "<div class=\"flex items-center justify-between gap-2\">" +
                "<span class=\"font-semibold text-sm text-white truncate\">" + esc(dev.name) + "</span>" +
                "<div class=\"flex items-center gap-1 shrink-0\">" +
                    (dev.category === "LUAR_SITE" ? "<span class=\"px-2 py-0.5 rounded text-[10px] font-bold bg-violet-500/20 text-violet-300 border border-violet-500/40\">LUAR SITE</span>" : "") +
                    connBadge +
                    "<span class=\"px-2 py-0.5 rounded text-[10px] font-bold " + statusBadgeClass(st) + "\">" + esc(st) + "</span>" +
                "</div>" +
            "</div>" +
            "<div class=\"text-xs text-slate-400 mt-1.5 flex justify-between\">" +
                "<span>IMEI: " + esc(dev.imei) + "</span>" +
                "<span class=\"text-sky-400\">HM " + fmtHm(dev.hm_total_sec) + "</span>" +
            "</div>" +
            "<div class=\"text-[11px] mt-1 truncate\">" + sessionLineHtml(dev.open_session) + "</div>" +
            lateDataHtml(dev) +
            "<div class=\"text-[11px] text-slate-500 mt-1 flex items-center justify-between gap-2\">" +
                "<span>Last seen: " + esc(dev.last_seen_at) + "</span>" +
                "<div class=\"flex items-center gap-1.5\">" +
                    "<button type=\"button\" data-action=\"qr\" class=\"px-2 py-0.5 rounded bg-slate-800 hover:bg-slate-700 text-emerald-400 border border-slate-600 text-[10px] font-medium\">QR</button>" +
                    "<button type=\"button\" data-action=\"edit\" class=\"px-2 py-0.5 rounded bg-slate-800 hover:bg-slate-700 text-sky-400 border border-slate-600 text-[10px] font-medium\">Edit</button>" +
                    "<button type=\"button\" data-action=\"delete\" class=\"px-2 py-0.5 rounded bg-slate-800 hover:bg-slate-700 text-rose-400 border border-slate-600 text-[10px] font-medium\">Hapus</button>" +
                "</div>" +
            "</div>";

        card.querySelector("[data-action=\"qr\"]").onclick = function(e) {
            e.stopPropagation();
            openQrModal(dev.name, dev.imei);
        };
        card.querySelector("[data-action=\"edit\"]").onclick = function(e) {
            e.stopPropagation();
            openEditModal(dev);
        };
        card.querySelector("[data-action=\"delete\"]").onclick = function(e) {
            e.stopPropagation();
            deleteDevice(dev.id, dev.name);
        };
        container.appendChild(card);
    });
}

async function updateDetailPanel(dev, panMap) {
    document.getElementById("detName").innerText = dev.name;
    document.getElementById("detImei").innerText = "IMEI: " + dev.imei + " - Last Seen: " + dev.last_seen_at;
    var selDate = document.getElementById("filterDate").value;
    document.getElementById("detHm").innerText = fmtHm(dev.hm_total_sec);
    document.getElementById("detEngineDay").innerText = fmtDur(dev.day.engine_sec) + " (" + selDate + ")";
    document.getElementById("detHmDayUsed").innerText = fmtHm(dev.day.hm_used_sec);

    var sessEl = document.getElementById("detSession");
    var s = dev.open_session;
    if (s && s.status === "UNASSIGNED_VIOLATION") {
        sessEl.className = "text-xs rounded-lg p-3 border bg-rose-950/50 border-rose-700/60 text-rose-200";
        sessEl.innerHTML = "<strong>PELANGGARAN:</strong> unit hidup tanpa Check-In sejak " + esc(s.check_in_at) +
            " (HM saat itu " + fmtHm(s.hm_start_sec) + "). Timesheet akan terbit sebagai BLOCKED_NO_CHECKIN dan tidak bisa di-ACC tanpa koreksi SPV.";
    } else if (s) {
        sessEl.className = "text-xs rounded-lg p-3 border bg-emerald-950/40 border-emerald-700/50 text-emerald-200";
        sessEl.innerHTML = "Sesi aktif: <strong>" + esc(s.operator_code) + " - " + esc(s.operator_name) + "</strong> sejak " + esc(s.check_in_at) +
            " | HM awal " + fmtHm(s.hm_start_sec) + " | berjalan +" + fmtHm(Math.max(0, dev.hm_total_sec - s.hm_start_sec)) +
            (dev.category === "LUAR_SITE" ? "<br>Perjalanan ditutup otomatis pada " + esc(s.auto_close_at) + " (batas " + Number(dev.trip_max_hours) + " jam) bila belum Check-Out." : "");
    } else {
        sessEl.className = "text-xs rounded-lg p-3 border bg-slate-900/80 border-slate-700/70 text-slate-400";
        sessEl.innerText = "Tidak ada operator Check-In pada unit ini.";
    }

    sessEl.insertAdjacentHTML("beforeend", lateDataHtml(dev));

    var ws = dev.session;
    var sessLabel = document.getElementById("sessLabel");
    var sessRow = document.getElementById("sessRow");
    if (ws) {
        var who = ws.status === "UNASSIGNED_VIOLATION" ? "<span class=\"text-rose-400\">TANPA CHECK-IN</span>" : esc(ws.operator_code) + " - " + esc(ws.operator_name);
        sessLabel.innerHTML = who + " | " + esc(ws.start) + " s/d " + (ws.is_open ? "sekarang (belum Check-Out)" : esc(ws.end)) +
            " | HM " + fmtHm(ws.hm_start_sec) + " → " + fmtHm(ws.hm_end_sec);
        sessRow.innerHTML = activityCardsHtml(ws);
    } else {
        sessLabel.innerText = "tidak ada sesi Check-In pada " + selDate;
        sessRow.innerHTML = "";
    }
    var dw = dev.day;
    document.getElementById("dayLabel").innerText = selDate + " (00:00 s/d " + (dw.end.substr(0, 10) !== selDate ? "24:00" : dw.end.substr(11, 5)) + ")" +
        (dw.hm_start_sec !== null ? " | HM " + fmtHm(dw.hm_start_sec) + " → " + fmtHm(dw.hm_end_sec) : "");
    document.getElementById("dayRow").innerHTML = activityCardsHtml(dw);

    var connBadge = document.getElementById("detConnBadge");
    connBadge.className = "px-3 py-1 rounded-full text-xs font-bold border " + (dev.is_online
        ? "bg-emerald-500/20 text-emerald-400 border-emerald-500/40"
        : "bg-rose-500/20 text-rose-400 border-rose-500/40");
    connBadge.innerText = dev.is_online ? "ONLINE" : "OFFLINE";

    var badge = document.getElementById("detBadge");
    if (!dev.latest) {
        badge.className = "px-3 py-1 rounded-full text-xs font-bold " + statusBadgeClass("OFF");
        badge.innerText = "BELUM ADA DATA";
        document.getElementById("detIgnition").innerText = "-";
        document.getElementById("detSpeed").innerText = "-";
        document.getElementById("detTime").innerText = "-";
        document.getElementById("detAddress").innerText = "Menunggu paket TCP dari FMC920...";
        lastGeocodedKey = "";
        return;
    }

    var st = dev.latest.status_label;
    badge.className = "px-3 py-1 rounded-full text-xs font-bold " + statusBadgeClass(st);
    badge.innerText = st === "WORK" ? "WORK / ACTIVITY" : st;

    document.getElementById("detIgnition").innerHTML = parseInt(dev.latest.ignition) === 1
        ? "<span class=\"text-emerald-400\">ON (Menyala)</span>"
        : "<span class=\"text-slate-400\">OFF (Mati)</span>";
    var io = {};
    try { io = typeof dev.latest.raw_io === "string" ? JSON.parse(dev.latest.raw_io) : (dev.latest.raw_io || {}); } catch (_) {}
    var sig = function(id) { return io[id] === undefined ? "-" : String(io[id]); };
    document.getElementById("detSignals").innerText =
        "Deteksi kerja: " + ({ DIN2: "Pressure Switch (DIN2)", MOVE_OR_DIN2: "Bergerak / pompa (DIN2)" }[dev.work_source] || "Akselerometer") + " | DIN1 (alternator): " + sig(1) + " | Movement: " + sig(240) + " | DIN2 (hidrolik): " + sig(2) + " | 449: " + sig(449);
    document.getElementById("detSpeed").innerText = dev.latest.speed + " km/h";
    document.getElementById("detTime").innerText = dev.latest.gps_time;

    if (!dev.position) {
        document.getElementById("detAddress").innerText = "Menunggu GPS fix...";
        lastGeocodedKey = "";
        return;
    }

    var lat = parseFloat(dev.position.latitude);
    var lng = parseFloat(dev.position.longitude);
    if (panMap && map) {
        map.setView([lat, lng], 16);
        if (markers[dev.id]) markers[dev.id].openPopup();
    }

    var coordKey = lat.toFixed(4) + "_" + lng.toFixed(4);
    if (coordKey === lastGeocodedKey) return;
    lastGeocodedKey = coordKey;
    var addressEl = document.getElementById("detAddress");
    addressEl.innerText = "Mengambil alamat...";
    try {
        var res = await fetch("api/geocode.php?lat=" + lat + "&lng=" + lng);
        var geo = await res.json();
        if (lastGeocodedKey === coordKey) addressEl.innerText = geo.address;
    } catch (e) {
        console.error("Gagal mengambil alamat:", e);
        if (lastGeocodedKey === coordKey) {
            addressEl.innerText = lat + ", " + lng;
            lastGeocodedKey = "";
        }
    }
}

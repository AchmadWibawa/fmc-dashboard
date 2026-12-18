// Riwayat rute unit terpilih di peta: garis rute, titik berhenti, jarak tempuh

var trackLayer = null;      // grup garis & penanda yang sedang tampil
var trackData = null;
var trackDeviceId = null;
var trackRequest = 0;

var TRACK_STATUS_COLORS = { WORK: "#10b981", IDLE: "#f59e0b", OFF: "#94a3b8" };
var TRACK_SPEED_STEPS = [[10, "#38bdf8", "0–10"], [30, "#10b981", "10–30"], [60, "#f59e0b", "30–60"], [Infinity, "#ef4444", "> 60"]];

function trackColor(p) {
    if (document.getElementById("trackColorBy").value === "STATUS") return TRACK_STATUS_COLORS[p[4]] || "#94a3b8";
    return TRACK_SPEED_STEPS.find(function(s) { return p[3] <= s[0]; })[1];
}

function trackInfo(text, isError) {
    var el = document.getElementById("trackInfo");
    el.className = "text-xs " + (isError ? "text-rose-400" : "text-slate-300");
    el.innerHTML = text;
}

async function showTrack() {
    if (!map) return trackInfo("Peta tidak tersedia.", true);
    if (!selectedDeviceId) return trackInfo("Pilih unit pada daftar dulu.", true);
    var req = ++trackRequest;
    var devId = selectedDeviceId;
    trackInfo("Memuat rute...");
    try {
        var res = await fetch("api/track.php?" + new URLSearchParams({
            device_id: devId,
            date: document.getElementById("trackDate").value,
            from: document.getElementById("trackFrom").value || "00:00",
            to: (document.getElementById("trackTo").value || "23:59").replace("23:59", "24:00")   // 23:59 = sampai akhir hari
        }));
        var data = await res.json();
        if (req !== trackRequest) return;       // sudah ada permintaan lebih baru / rute dihapus
        if (data.status !== "ok") throw new Error(data.message);
        clearTrackLayer();
        trackData = data;
        trackDeviceId = devId;
        drawTrack(true);
    } catch (e) {
        if (req !== trackRequest) return;
        console.error("Gagal memuat rute:", e);
        clearTrack();
        trackInfo(esc(e.message || "Gagal memuat rute."), true);
    }
}

function drawTrack(fit) {
    clearTrackLayer();
    var pts = trackData.points;
    var dev = cachedDevices.find(function(d) { return d.id === trackDeviceId; });
    var name = dev ? dev.name : "Unit";
    document.getElementById("trackClear").classList.remove("hidden");
    if (!pts.length) {
        document.getElementById("trackLegend").innerHTML = "";
        return trackInfo("Tidak ada posisi GPS " + esc(name) + " pada rentang ini.");
    }

    trackLayer = L.layerGroup().addTo(map);
    var renderer = L.canvas({ tolerance: 6 });
    // Ruas berwarna sama digabung jadi satu garis supaya peta tetap ringan
    var run = null;
    var flush = function() {
        if (!run) return;
        L.polyline(run.latlngs, {
            renderer: renderer, color: run.gap ? "#64748b" : run.color, weight: run.gap ? 2 : 4, opacity: 0.9,
            dashArray: run.gap ? "6 8" : null
        }).on("click", run.gap ? gapPopup : pointPopup).addTo(trackLayer);
        run = null;
    };
    for (var i = 1; i < pts.length; i++) {
        var color = trackColor(pts[i]), gap = pts[i][5] === 1;
        if (!run || run.color !== color || run.gap !== gap) {
            flush();
            run = { color: color, gap: gap, latlngs: [[pts[i - 1][0], pts[i - 1][1]]] };
        }
        run.latlngs.push([pts[i][0], pts[i][1]]);
    }
    flush();

    trackData.stops.forEach(function(s) {
        L.circleMarker([s.lat, s.lng], { radius: 6, color: "#ffffff", weight: 2, fillColor: "#7c3aed", fillOpacity: 1 })
            .bindPopup("<b>Berhenti " + fmtDur(s.sec) + "</b><br>" + esc(s.from) + " s/d " + esc(s.to) + "<br>Mesin hidup: " + fmtDur(s.on_sec))
            .addTo(trackLayer);
    });
    var endMarker = function(p, color, title, at) {
        L.circleMarker([p[0], p[1]], { radius: 9, color: "#ffffff", weight: 3, fillColor: color, fillOpacity: 1 })
            .bindPopup("<b>" + title + "</b><br>" + esc(at)).addTo(trackLayer);
    };
    var sum = trackData.summary;
    endMarker(pts[0], "#16a34a", "Awal", sum.first_at);
    endMarker(pts[pts.length - 1], "#dc2626", "Akhir", sum.last_at);

    if (fit) map.fitBounds(L.latLngBounds(pts.map(function(p) { return [p[0], p[1]]; })), { padding: [30, 30], maxZoom: 17 });

    var km = function(m) { return (m / 1000).toFixed(2) + " km"; };
    trackInfo("<strong>" + esc(name) + "</strong> " + esc(sum.first_at) + " s/d " + esc(sum.last_at) +
        " | Jarak <strong>" + km(sum.distance_m) + "</strong>" +
        (sum.gap_distance_m > 0 ? " (+ ±" + km(sum.gap_distance_m) + " garis lurus saat tanpa data)" : "") +
        " | Kecepatan tertinggi " + esc(sum.max_kmh) + " km/j | Berhenti " + trackData.stops.length + "x");

    var dot = function(c, label) { return "<span class=\"inline-flex items-center gap-1\"><span class=\"inline-block w-3 h-1.5 rounded\" style=\"background:" + c + "\"></span>" + label + "</span>"; };
    var items = document.getElementById("trackColorBy").value === "STATUS"
        ? [dot(TRACK_STATUS_COLORS.WORK, "WORK"), dot(TRACK_STATUS_COLORS.IDLE, "IDLE"), dot(TRACK_STATUS_COLORS.OFF, "OFF")]
        : TRACK_SPEED_STEPS.map(function(s) { return dot(s[1], s[2] + " km/j"); });
    items.push(dot("#16a34a", "Awal"), dot("#dc2626", "Akhir"), dot("#7c3aed", "Berhenti ≥ 3 menit"));
    document.getElementById("trackLegend").innerHTML = items.join("");
}

// Klik garis → jam & kecepatan di titik rute terdekat
function pointPopup(e) {
    var best = null, bestD = Infinity;
    trackData.points.forEach(function(p) {
        var d = map.distance(e.latlng, [p[0], p[1]]);
        if (d < bestD) { bestD = d; best = p; }
    });
    L.popup().setLatLng([best[0], best[1]]).setContent("<b>" + esc(best[2]) + "</b><br>±" + esc(best[3]) + " km/j | " + esc(best[4])).openOn(map);
}

function gapPopup(e) {
    L.popup().setLatLng(e.latlng).setContent("Tidak ada data di ruas ini, garis lurus hanya perkiraan.").openOn(map);
}

function clearTrackLayer() {
    if (trackLayer) {
        map.removeLayer(trackLayer);
        map.closePopup();      // popup milik rute sebelumnya
    }
    trackLayer = null;
}

function clearTrack() {
    trackRequest++;
    if (map) {
        clearTrackLayer();
    }
    trackData = null;
    trackDeviceId = null;
    document.getElementById("trackLegend").innerHTML = "";
    document.getElementById("trackClear").classList.add("hidden");
    trackInfo("Pilih unit, tanggal, dan jam, lalu klik Tampilkan Rute.");
}

document.getElementById("trackColorBy").addEventListener("change", function() { if (trackData) drawTrack(false); });

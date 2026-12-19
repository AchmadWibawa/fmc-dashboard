// Helper umum: escape HTML, format jam/durasi, modal, request ke api/operations.php

function esc(value) {
    var s = value === null || value === undefined ? "" : String(value);
    return s
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/\x22/g, "&quot;")
        .replace(/\x27/g, "&#39;");
}

function fmtHm(sec) {
    return (Number(sec || 0) / 3600).toFixed(2) + " jam";
}

function openModal(id) {
    document.getElementById(id).classList.remove("hidden");
    document.getElementById(id).classList.add("flex");
}

function closeModal(id) {
    document.getElementById(id).classList.add("hidden");
    document.getElementById(id).classList.remove("flex");
}

async function postOps(payload) {
    var res = await fetch("api/operations.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload)
    });
    return res.json();
}

function sessionLineHtml(s) {
    if (!s) return "<span class=\"text-slate-500\">Tidak ada operator Check-In</span>";
    if (s.status === "UNASSIGNED_VIOLATION") {
        return "<span class=\"text-rose-400 font-semibold\">HIDUP TANPA CHECK-IN sejak " + esc(s.check_in_at) + "</span>";
    }
    return "<span class=\"text-emerald-400\">Operator: " + esc(s.operator_code) + " - " + esc(s.operator_name) + " (sejak " + esc(s.check_in_at) + ")</span>";
}

// Device offline saat mesin hidup / data terlambat sedang diproses → angka di layar belum lengkap
function lateDataHtml(dev) {
    var msg = dev.recalc_pending ? "Data terlambat masuk, sedang dihitung ulang..."
        : dev.stalled_since ? "Data terhenti sejak " + dev.stalled_since + " (device offline, angka belum lengkap)"
        : dev.silence_alert ? "Tidak mengirim data sejak " + dev.silence_alert.since : "";
    return msg ? "<div class=\"text-[11px] text-amber-400 mt-1\">" + esc(msg) + "</div>" : "";
}

function statusBadgeClass(status) {
    if (status === "WORK") return "bg-emerald-500/20 text-emerald-400 border border-emerald-500/40";
    if (status === "IDLE") return "bg-amber-500/20 text-amber-400 border border-amber-500/40";
    return "bg-slate-700 text-slate-300 border border-slate-600";
}

function fmtDur(sec) {
    sec = Math.max(0, Math.round(Number(sec || 0)));
    var h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60);
    return (h > 0 ? h + "j " : "") + m + "m";
}

// Lama sejak suatu kejadian: "25m", "3j 10m", "2 hari 4j"
function fmtAge(sec) {
    var days = Math.floor(sec / 86400);
    return days > 0 ? days + " hari " + Math.floor((sec % 86400) / 3600) + "j" : fmtDur(sec);
}

function activityCardsHtml(w) {
    var card = function(label, sec, cls, sub) {
        return "<div class=\"p-3 rounded-lg border " + cls[0] + "\"><p class=\"text-xs " + cls[1] + "\">" + label + "</p>" +
            "<p class=\"text-lg font-bold mt-0.5 " + cls[2] + "\">" + fmtDur(sec) + "</p>" +
            (sub ? "<p class=\"text-[10px] text-slate-500\">" + sub + "</p>" : "") + "</div>";
    };
    return card("Engine Hours", w.engine_sec, ["bg-sky-950/40 border-sky-700/50", "text-sky-300", "text-sky-400"], "HM terpakai " + fmtDur(w.hm_used_sec)) +
        card("Work / Activity", w.work_sec, ["bg-emerald-950/50 border-emerald-700/50", "text-emerald-300", "text-emerald-400"], "") +
        card("Idle (Mesin Hidup)", w.idle_sec, ["bg-amber-950/50 border-amber-700/50", "text-amber-300", "text-amber-400"], "") +
        card("Off (Mesin Mati)", w.off_sec, ["bg-slate-900 border-slate-700", "text-slate-400", "text-slate-300"], w.nodata_sec > 0 ? "Tanpa data " + fmtDur(w.nodata_sec) : "");
}

function selectedDevice() {
    return cachedDevices.find(function(d) { return d.id === selectedDeviceId; }) || null;
}

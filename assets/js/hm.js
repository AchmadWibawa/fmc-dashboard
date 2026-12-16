// HM unit: kalibrasi, reset kalibrasi, riwayat HM

function openHmCalibrate() {
    var dev = selectedDevice();
    if (!dev) return alert("Pilih unit dulu.");
    document.getElementById("hmCalCurrent").innerText = dev.name + " - HM sistem: " + fmtHm(dev.hm_total_sec) +
        " = I/O 449 " + (dev.hm_counter_sec === null ? "(belum ada)" : fmtHm(dev.hm_counter_sec)) + " + offset " + fmtHm(dev.hm_offset_sec);
    document.getElementById("hmCalHours").value = (Number(dev.hm_total_sec || 0) / 3600).toFixed(1);
    document.getElementById("hmCalReason").value = "";
    document.getElementById("hmCalMsg").classList.add("hidden");
    openModal("hmCalModal");
}

async function submitHmCalibrate() {
    var dev = selectedDevice();
    var msg = document.getElementById("hmCalMsg");
    if (!dev) return;
    try {
        var data = await postOps({
            action: "hm_calibrate",
            device_id: dev.id,
            hm_hours: document.getElementById("hmCalHours").value,
            reason: document.getElementById("hmCalReason").value.trim(),
            adjusted_by: document.getElementById("hmCalBy").value.trim()
        });
        msg.classList.remove("hidden");
        msg.className = "text-xs " + (data.status === "ok" ? "text-emerald-400" : "text-rose-400");
        msg.innerText = data.message || "Selesai";
        if (data.status === "ok") fetchDashboard();
    } catch (e) {
        msg.classList.remove("hidden");
        msg.className = "text-xs text-rose-400";
        msg.innerText = "Gagal menghubungi server.";
    }
}

async function submitHmReset() {
    var dev = selectedDevice();
    var msg = document.getElementById("hmCalMsg");
    if (!dev) return;
    if (dev.hm_counter_sec === null) {
        msg.classList.remove("hidden");
        msg.className = "text-xs text-rose-400";
        msg.innerText = "Unit belum pernah mengirim I/O 449.";
        return;
    }
    if (!confirm("Reset kalibrasi " + dev.name + "?\nHM " + fmtHm(dev.hm_total_sec) + " akan kembali ke nilai I/O 449: " + fmtHm(dev.hm_counter_sec) +
        ".\nReset tercatat di riwayat HM.")) return;
    try {
        var data = await postOps({
            action: "hm_reset",
            device_id: dev.id,
            reason: document.getElementById("hmCalReason").value.trim(),
            adjusted_by: document.getElementById("hmCalBy").value.trim()
        });
        msg.classList.remove("hidden");
        msg.className = "text-xs " + (data.status === "ok" ? "text-emerald-400" : "text-rose-400");
        msg.innerText = data.message || "Selesai";
        if (data.status === "ok") fetchDashboard();
    } catch (e) {
        msg.classList.remove("hidden");
        msg.className = "text-xs text-rose-400";
        msg.innerText = "Gagal menghubungi server.";
    }
}

function openHmHistory() {
    var dev = selectedDevice();
    if (!dev) return alert("Pilih unit dulu.");
    var to = new Date();
    var from = new Date(Date.now() - 6 * 86400000);
    var iso = function(d) { return d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0"); };
    document.getElementById("hmHistFrom").value = iso(from);
    document.getElementById("hmHistTo").value = iso(to);
    openModal("hmHistModal");
    loadHmHistory();
}

async function loadHmHistory() {
    var dev = selectedDevice();
    var body = document.getElementById("hmHistBody");
    if (!dev) return;
    body.innerHTML = "<p class=\"text-slate-400\">Memuat...</p>";
    var qs = new URLSearchParams({ action: "hm_history", device_id: dev.id,
        from: document.getElementById("hmHistFrom").value, to: document.getElementById("hmHistTo").value });
    try {
        var res = await fetch("api/operations.php?" + qs.toString());
        var d = await res.json();
        if (d.status !== "ok") { body.innerHTML = "<p class=\"text-rose-400\">" + esc(d.message) + "</p>"; return; }
        document.getElementById("hmHistTitle").innerText = "Riwayat HM - " + d.device.name + " (saat ini " + fmtHm(d.device.hm_total_sec) + ")";

        var th = "py-1.5 px-2 text-left";
        var td = "py-1.5 px-2";
        var daily = d.daily.length ? d.daily.map(function(r) {
            return "<tr class=\"border-t border-slate-700/60\"><td class=\"" + td + " font-mono\">" + esc(r.day) + "</td><td class=\"" + td + "\">" + fmtHm(r.hm_min_sec) +
                "</td><td class=\"" + td + "\">" + fmtHm(r.hm_max_sec) + "</td><td class=\"" + td + " text-sky-400 font-semibold\">+" + fmtHm(r.hm_max_sec - r.hm_min_sec) +
                "</td><td class=\"" + td + " text-slate-400\">" + esc(r.first_at.substr(11, 5)) + " - " + esc(r.last_at.substr(11, 5)) + "</td></tr>";
        }).join("") : "<tr><td colspan=\"5\" class=\"" + td + " text-slate-400\">Tidak ada data.</td></tr>";

        var sess = d.sessions.length ? d.sessions.map(function(r) {
            return "<tr class=\"border-t border-slate-700/60\"><td class=\"" + td + "\">" + esc(r.operator_code) + " - " + esc(r.operator_name) +
                "</td><td class=\"" + td + " text-xs\">" + esc(r.check_in_at) + "<br>" + esc(r.check_out_at || "-") +
                "</td><td class=\"" + td + "\">" + fmtHm(r.hm_start_sec) + " → " + fmtHm(r.hm_end_sec) +
                "</td><td class=\"" + td + " text-sky-400\">+" + fmtHm(r.hm_delta_sec) + "</td><td class=\"" + td + " text-xs\">" + esc(r.validation_status) + "</td></tr>";
        }).join("") : "<tr><td colspan=\"5\" class=\"" + td + " text-slate-400\">Belum ada sesi.</td></tr>";

        var adj = d.adjustments.length ? d.adjustments.map(function(r) {
            return "<tr class=\"border-t border-slate-700/60\"><td class=\"" + td + " text-xs\">" + esc(r.adjusted_at) + "</td><td class=\"" + td + "\">" +
                fmtHm(r.hm_before_sec) + " → " + fmtHm(r.hm_after_sec) + "</td><td class=\"" + td + "\">" + esc(r.adjusted_by) +
                "</td><td class=\"" + td + " text-xs\">" + esc(r.reason) + "</td></tr>";
        }).join("") : "<tr><td colspan=\"4\" class=\"" + td + " text-slate-400\">Belum pernah dikalibrasi.</td></tr>";

        var tbl = function(title, head, rows) {
            return "<div><p class=\"text-xs text-slate-400 mb-1\">" + title + "</p><table class=\"w-full text-xs\"><thead class=\"text-slate-400\"><tr>" +
                head.map(function(h) { return "<th class=\"" + th + "\">" + h + "</th>"; }).join("") + "</tr></thead><tbody>" + rows + "</tbody></table></div>";
        };
        body.innerHTML =
            tbl("HM harian (dari telemetri)", ["Tanggal", "HM Awal", "HM Akhir", "Pemakaian", "Jam Data"], daily) +
            tbl("Pemakaian per sesi / operator", ["Operator", "In / Out", "HM", "Δ HM", "Validasi"], sess) +
            tbl("Riwayat kalibrasi HM", ["Waktu", "HM", "Petugas", "Alasan"], adj);
    } catch (e) {
        body.innerHTML = "<p class=\"text-rose-400\">Gagal memuat riwayat HM.</p>";
    }
}

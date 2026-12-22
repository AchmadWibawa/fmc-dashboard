// Tabel timesheet harian (gabungan sesi per operator + unit + tanggal): filter, pagination, ACC, koreksi SPV, cetak PDF

var tsDays = {};        // key → timesheet harian di halaman ini
var tsExpanded = {};    // key → rinciannya sedang dibuka (bertahan saat refresh 10 detik)

function tsButton(label, onclick, cls, disabled) {
    return "<button type=\"button\"" + (disabled ? " disabled" : "") + " onclick=\"" + esc(onclick) + "\" class=\"px-2 py-0.5 rounded text-[11px] " +
        (disabled ? "bg-slate-700 text-slate-500 cursor-not-allowed" : cls) + "\">" + esc(label) + "</button>";
}

function tsBadge(status) {
    var waiting = status === "WAITING_DATA";
    var cls = status === "VALID" ? "bg-emerald-500/20 text-emerald-400" : waiting ? "bg-amber-500/20 text-amber-400" : "bg-rose-500/20 text-rose-400";
    return "<span class=\"px-2 py-0.5 rounded " + cls + "\">" + (waiting ? "MENUNGGU DATA DEVICE" : esc(status)) + "</span>";
}

function durationsHtml(t) {
    return "W " + fmtDur(t.work_sec) + " / I " + fmtDur(t.idle_sec) + "<br><span class=\"text-slate-400\">Off " + fmtDur(t.off_sec) + "</span>" +
        (t.nodata_sec >= 60 ? "<div class=\"text-[10px] text-slate-500\">Tanpa data " + fmtDur(t.nodata_sec) + "</div>" : "");
}

function dayRowsHtml(d) {
    var open = Boolean(tsExpanded[d.key]);
    var key = JSON.stringify(d.key);
    var unassigned = d.operator_code === "UNASSIGNED";
    var blocked = d.sessions.filter(function(t) { return t.validation_status !== "VALID"; });
    var statuses = blocked.map(function(t) { return t.validation_status; }).filter(function(v, i, a) { return a.indexOf(v) === i; });

    var btn = "";
    if (d.next_stage && !unassigned) {
        var part = d.acc_ids.length < d.session_count ? " (" + d.acc_ids.length + " sesi tambahan)" : "";
        btn = tsButton("ACC " + d.next_stage + part, "accTimesheetDay(" + key + ")", "bg-sky-600 hover:bg-sky-500 text-white", !d.can_acc);
    }
    var fixable = blocked.filter(function(t) { return t.approval_status === "DRAFT"; });
    if (fixable.length) btn += " " + tsButton("Koreksi SPV" + (fixable.length > 1 ? " (" + fixable.length + ")" : ""), "openDayCorrection(" + key + ")", "bg-amber-600 hover:bg-amber-500 text-white");

    var counts = Object.keys(d.approval_counts);
    var status = counts.length === 1 ? esc(counts[0]) : counts.map(function(s) { return esc(s) + " (" + d.approval_counts[s] + ")"; }).join("<br>");
    var one = d.sessions.length === 1 ? d.sessions[0] : null;
    var td = "py-2 px-3 text-xs";

    var html = "<tr class=\"hover:bg-slate-700/30\">" +
        "<td class=\"" + td + " font-mono whitespace-nowrap\"><button type=\"button\" title=\"Rincian sesi\" onclick=\"" + esc("toggleTsDay(" + key + ")") + "\" class=\"mr-1 text-slate-400 hover:text-white\">" +
            (open ? "▾" : "▸") + "</button>" + esc(d.timesheet_date) + "</td>" +
        "<td class=\"py-2 px-3 font-medium\">" + esc(d.device_name) + "</td>" +
        "<td class=\"" + td + "\">" + (unassigned ? "<span class=\"text-rose-400\">Tanpa Check-In</span>" : esc(d.operator_code) + " - " + esc(d.operator_name)) + "</td>" +
        "<td class=\"" + td + "\">" + esc(d.first_at) + "<br><span class=\"text-slate-400\">" + (one && !one.check_out_at ? "Belum Check-Out" : esc(d.last_at)) + "</span>" +
            "<div class=\"text-[10px] text-slate-400\">" + (d.is_trip ? "<span class=\"text-violet-300\">Perjalanan " + tripLength(d) + "</span>" : d.session_count + " sesi") +
            (d.distance_m !== null ? " • " + fmtKm(d.distance_m) : "") + "</div></td>" +
        "<td class=\"" + td + "\">" + (d.hm_start_sec / 3600).toFixed(2) + " -> " + (d.hm_end_sec / 3600).toFixed(2) + "j<br><strong class=\"text-sky-400\">+" + (d.hm_delta_sec / 3600).toFixed(2) + "j</strong></td>" +
        "<td class=\"" + td + "\">" + durationsHtml(d) + "</td>" +
        "<td class=\"" + td + " space-y-1\">" + (blocked.length ? statuses.map(tsBadge).join(" ") +
            (one ? "" : "<div class=\"text-[10px] text-slate-400\">" + blocked.length + " dari " + d.session_count + " sesi belum valid</div>") : tsBadge("VALID")) +
            (one && one.validation_note ? "<div class=\"text-[10px] text-slate-400 max-w-[220px]\">" + esc(one.validation_note) + "</div>" : "") + "</td>" +
        "<td class=\"" + td + " space-y-1\"><div class=\"font-semibold\">" + status + "</div>" + btn + "</td>" +
    "</tr>";
    if (!open) return html;
    return html + (d.is_trip ? d.sessions[0].parts.map(partRowHtml).join("") : "") + d.sessions.map(sessionRowHtml).join("");
}

function fmtKm(m) {
    return (Number(m || 0) / 1000).toFixed(1).replace(".", ",") + " km";
}

function tripLength(d) {
    var h = Math.round((new Date(d.last_at.replace(" ", "T")) - new Date(d.first_at.replace(" ", "T"))) / 3600000);
    return h >= 24 ? Math.floor(h / 24) + " hari " + (h % 24) + " jam" : h + " jam";
}

// Satu tanggal dalam perjalanan Unit Luar Site
function partRowHtml(p) {
    var td = "py-1.5 px-3 text-[11px] text-slate-300";
    var end = p.to.substr(0, 10) !== p.date ? "24:00" : p.to.substr(11, 5);
    return "<tr class=\"bg-violet-950/20\">" +
        "<td class=\"" + td + " pl-8 font-mono\" colspan=\"3\">" + esc(p.date) + "</td>" +
        "<td class=\"" + td + "\">" + esc(p.from.substr(11, 5)) + " - " + esc(end) + "</td>" +
        "<td class=\"" + td + "\">" + (p.hm_start_sec / 3600).toFixed(2) + " -> " + (p.hm_end_sec / 3600).toFixed(2) + "j (+" + (p.hm_delta_sec / 3600).toFixed(2) + "j)</td>" +
        "<td class=\"" + td + "\">" + durationsHtml(p) + "</td>" +
        "<td class=\"" + td + "\" colspan=\"2\">" + fmtKm(p.distance_m) +
            (p.gap_distance_m >= 100 ? "<div class=\"text-[10px] text-slate-500\">+" + fmtKm(p.gap_distance_m) + " perkiraan saat tanpa data</div>" : "") + "</td>" +
    "</tr>";
}

function sessionRowHtml(t) {
    var td = "py-1.5 px-3 text-[11px] text-slate-300";
    var note = (t.validation_note ? "<div class=\"text-[10px] text-slate-400 mt-1 max-w-[220px]\">" + esc(t.validation_note) + "</div>" : "") +
        (t.original_validation_status ? "<div class=\"text-[10px] text-amber-400\">Awal: " + esc(t.original_validation_status) + "</div>" : "");
    var fix = t.validation_status !== "VALID" && t.approval_status === "DRAFT"
        ? " " + tsButton("Koreksi SPV", "openCorrection([" + Number(t.id) + "])", "bg-amber-600 hover:bg-amber-500 text-white") : "";
    return "<tr class=\"bg-slate-900/50\">" +
        "<td class=\"" + td + " pl-8 text-slate-500\" colspan=\"3\">Sesi #" + Number(t.id) + "</td>" +
        "<td class=\"" + td + "\">" + esc(t.check_in_at) + "<br><span class=\"text-slate-400\">" + esc(t.check_out_at || "Belum Check-Out") + "</span>" +
            (t.scan_check_in_at ? "<div class=\"text-[10px] text-amber-400\">Scan Check-In: " + esc(t.scan_check_in_at) + "</div>" : "") +
            (t.original_validation_status === "BLOCKED_NO_CHECKOUT" ? "<div class=\"text-[10px] text-amber-400\">Check-Out tidak di-scan (koreksi SPV)</div>" : "") + "</td>" +
        "<td class=\"" + td + "\">" + (t.hm_start_sec / 3600).toFixed(2) + " -> " + (t.hm_end_sec / 3600).toFixed(2) + "j (+" + (t.hm_delta_sec / 3600).toFixed(2) + "j)</td>" +
        "<td class=\"" + td + "\">" + durationsHtml(t) + "</td>" +
        "<td class=\"" + td + "\">" + tsBadge(t.validation_status) + note + "</td>" +
        "<td class=\"" + td + "\">" + esc(t.approval_status) + fix + "</td>" +
    "</tr>";
}

function toggleTsDay(key) {
    tsExpanded[key] = !tsExpanded[key];
    document.getElementById("timesheetBody").innerHTML = Object.keys(tsDays).map(function(k) { return dayRowsHtml(tsDays[k]); }).join("");
}

async function fetchTimesheets() {
    var tbody = document.getElementById("timesheetBody");
    var alertBox = document.getElementById("violationAlert");
    try {
        var from = document.getElementById("tsFromDate").value;
        var to = document.getElementById("tsToDate").value;
        var devId = document.getElementById("tsDeviceFilter").value;
        var qs = new URLSearchParams({ action: "timesheet", from: from, to: to, device_id: devId, category: document.getElementById("tsCategoryFilter").value,
            operator_code: document.getElementById("tsOperatorFilter").value,
            page: tsPage, per_page: document.getElementById("tsPerPage").value });
        loadOperatorOptions();
        var res = await fetch("api/operations.php?" + qs.toString());
        var data = await res.json();
        if (data.status !== "ok") {
            tbody.innerHTML = "<tr><td colspan=\"8\" class=\"py-4 text-center text-rose-400\">" + esc(data.message || "Gagal memuat timesheet.") + "</td></tr>";
            return;
        }

        var viols = (data.open_sessions || []).filter(function(s) { return s.status === "UNASSIGNED_VIOLATION"; });
        if (viols.length > 0) {
            alertBox.classList.remove("hidden");
            alertBox.innerHTML = "<strong>Perhatian Kontrol Sistem:</strong> " + viols.length + " unit sedang hidup TANPA Check-In: " +
                viols.map(function(v) { return esc(v.device_name) + " (sejak " + esc(v.check_in_at) + ")"; }).join(", ") +
                ". Timesheet-nya akan terbit sebagai BLOCKED_NO_CHECKIN.";
        } else {
            alertBox.classList.add("hidden");
        }

        renderTsPagination(data.pagination);
        var days = Array.isArray(data.days) ? data.days : [];
        tsDays = {};
        days.forEach(function(d) { tsDays[d.key] = d; });
        tbody.innerHTML = days.length ? days.map(dayRowsHtml).join("")
            : "<tr><td colspan=\"8\" class=\"py-4 text-center text-slate-400\">Belum ada timesheet pada rentang tanggal ini.</td></tr>";
    } catch (e) {
        console.error("Gagal memuat timesheet:", e);
        tbody.innerHTML = "<tr><td colspan=\"8\" class=\"py-4 text-center text-slate-400\">Tabel timesheet belum siap atau sedang dimuat.</td></tr>";
    }
}

async function accTimesheetDay(key) {
    var d = tsDays[key];
    if (!d) return;
    try {
        var data = await postOps({ action: "approve", ids: d.acc_ids, stage: d.next_stage });
        if (data.status !== "ok") alert(data.message || "ACC ditolak sistem.");
        fetchTimesheets();
    } catch (e) {
        alert("Gagal memproses ACC timesheet.");
    }
}

var corrIds = [];

// Dari baris harian: satu sesi / semua tanpa check-in → langsung form koreksi; campuran → buka rinciannya
function openDayCorrection(key) {
    var d = tsDays[key];
    if (!d) return;
    var list = d.sessions.filter(function(t) { return t.validation_status !== "VALID" && t.approval_status === "DRAFT"; });
    var sameKind = list.every(function(t) { return t.validation_status === "BLOCKED_NO_CHECKIN"; });
    if (list.length === 1 || sameKind) return openCorrection(list.map(function(t) { return Number(t.id); }));
    if (!tsExpanded[key]) toggleTsDay(key);
}

function openCorrection(ids) {
    var list = [];
    Object.keys(tsDays).forEach(function(k) {
        tsDays[k].sessions.forEach(function(t) { if (ids.indexOf(Number(t.id)) !== -1) list.push(t); });
    });
    if (!list.length) return;
    var t = list[0], many = list.length > 1;
    corrIds = list.map(function(x) { return Number(x.id); });
    document.getElementById("corrInfo").innerText =
        (many ? list.length + " pemakaian tanpa Check-In pada " + t.device_name + ". Centang yang dijalankan operator yang sama."
              : t.validation_status + ": " + (t.validation_note || "")) +
        (t.validation_status === "BLOCKED_NO_CHECKIN"
            ? "\nSetelah dikoreksi, sesinya masuk ke timesheet harian operator tersebut pada tanggal yang sama."
            : t.validation_status === "WAITING_DATA"
            ? "\nTimesheet ini menjadi valid sendiri setelah data device masuk. Koreksi hanya bila datanya dipastikan tidak akan pernah masuk (misalnya device rusak)."
            : "");
    var box = document.getElementById("corrList");
    box.classList.toggle("hidden", !many);
    box.innerHTML = many ? list.map(function(x) {
        return "<label class=\"flex items-center gap-2\"><input type=\"checkbox\" checked value=\"" + Number(x.id) + "\">" +
            esc(x.check_in_at) + " s/d " + esc(String(x.check_out_at || "").substr(11)) + " <span class=\"text-slate-500\">(+" + fmtDur(x.hm_delta_sec) + ")</span></label>";
    }).join("") : "";
    document.getElementById("corrOpFields").classList.toggle("hidden", t.validation_status !== "BLOCKED_NO_CHECKIN");
    document.getElementById("corrOutField").classList.toggle("hidden", t.validation_status !== "BLOCKED_NO_CHECKOUT");
    ["corrOpCode", "corrOpName", "corrOutAt", "corrReason"].forEach(function(f) { document.getElementById(f).value = ""; });
    document.getElementById("corrMsg").classList.add("hidden");
    openModal("corrModal");
}

async function submitCorrection() {
    var msg = document.getElementById("corrMsg");
    var boxes = document.querySelectorAll("#corrList input");
    var ids = boxes.length ? Array.from(boxes).filter(function(b) { return b.checked; }).map(function(b) { return Number(b.value); }) : corrIds;
    try {
        var data = await postOps({
            action: "correct",
            ids: ids,
            reason: document.getElementById("corrReason").value.trim(),
            corrected_by: document.getElementById("corrBy").value.trim(),
            operator_code: document.getElementById("corrOpCode").value.trim(),
            operator_name: document.getElementById("corrOpName").value.trim(),
            check_out_at: document.getElementById("corrOutAt").value
        });
        if (data.status !== "ok") {
            msg.innerText = data.message || "Koreksi ditolak.";
            msg.classList.remove("hidden");
            return;
        }
        closeModal("corrModal");
        fetchTimesheets();
    } catch (e) {
        msg.innerText = "Gagal menghubungi server.";
        msg.classList.remove("hidden");
    }
}

var tsPage = 1;
var tsPages = 1;

function renderTsPagination(p) {
    p = p || { page: 1, pages: 1, total: 0, per_page: 20 };
    tsPage = p.page;
    tsPages = p.pages;
    var first = p.total === 0 ? 0 : (p.page - 1) * p.per_page + 1;
    var last = Math.min(p.page * p.per_page, p.total);
    document.getElementById("tsPageInfo").innerText = "Menampilkan " + first + "–" + last + " dari " + p.total + " timesheet";
    document.getElementById("tsPageNum").innerText = p.page;
    document.getElementById("tsPageTotal").innerText = p.pages;
    document.getElementById("tsFirst").disabled = document.getElementById("tsPrev").disabled = p.page <= 1;
    document.getElementById("tsNext").disabled = document.getElementById("tsLast").disabled = p.page >= p.pages;
}

function gotoTsPage(n) {
    tsPage = Math.min(Math.max(1, n), tsPages);
    fetchTimesheets();
}

// Filter berubah → kembali ke halaman 1
function resetTsPageAndFetch() {
    tsPage = 1;
    fetchTimesheets();
}

var operatorOptionsKey = "";
async function loadOperatorOptions() {
    try {
        var res = await fetch("api/operations.php?action=operators");
        var data = await res.json();
        if (data.status !== "ok") return;
        var key = JSON.stringify(data.operators);
        if (key === operatorOptionsKey) return; // tidak berubah, jangan reset pilihan
        operatorOptionsKey = key;
        var sel = document.getElementById("tsOperatorFilter");
        var cur = sel.value;
        sel.innerHTML = "<option value=\"\">Semua Operator</option>";
        data.operators.forEach(function(o) {
            var opt = document.createElement("option");
            opt.value = o.operator_code;
            opt.textContent = o.operator_code === "UNASSIGNED" ? "Tanpa Check-In (belum dikoreksi)" : o.operator_code + " - " + o.operator_name;
            sel.appendChild(opt);
        });
        sel.value = cur;
    } catch (e) {
        console.error("Gagal memuat daftar operator:", e);
    }
}

// Filter yang sama untuk cetak PDF & export Excel
function reportQuery() {
    return new URLSearchParams({
        from: document.getElementById("tsFromDate").value,
        to: document.getElementById("tsToDate").value,
        device_id: document.getElementById("tsDeviceFilter").value,
        operator_code: document.getElementById("tsOperatorFilter").value,
        category: document.getElementById("tsCategoryFilter").value
    }).toString();
}

// Sama dengan OPS_REPORT_MAX_DAYS di lib/ops.php (server tetap memeriksa)
var REPORT_MAX_DAYS = 92;
function reportRangeOk() {
    var from = document.getElementById("tsFromDate").value, to = document.getElementById("tsToDate").value;
    if (!from || !to) return true;
    var days = Math.abs(Date.parse(to) - Date.parse(from)) / 86400000 + 1;
    if (days <= REPORT_MAX_DAYS) return true;
    alert("Rentang tanggal maksimal " + REPORT_MAX_DAYS + " hari (dipilih " + Math.round(days) + " hari). Untuk periode lebih panjang, tarik per 3 bulan.");
    return false;
}

function printTimesheetPdf() {
    if (!reportRangeOk()) return;
    window.open("api/timesheet_print.php?" + reportQuery(), "_blank");
}

function exportTimesheetExcel() {
    if (!reportRangeOk()) return;
    window.location.href = "api/timesheet_export.php?" + reportQuery();
}

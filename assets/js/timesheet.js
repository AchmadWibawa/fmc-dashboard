// Tabel timesheet: filter, pagination, ACC berjenjang, koreksi SPV, cetak PDF

async function fetchTimesheets() {
    var tbody = document.getElementById("timesheetBody");
    var alertBox = document.getElementById("violationAlert");
    try {
        var from = document.getElementById("tsFromDate").value;
        var to = document.getElementById("tsToDate").value;
        var devId = document.getElementById("tsDeviceFilter").value;
        var qs = new URLSearchParams({ action: "timesheet", from: from, to: to, device_id: devId,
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
        var list = Array.isArray(data.timesheets) ? data.timesheets : [];
        if (!list.length) {
            tbody.innerHTML = "<tr><td colspan=\"8\" class=\"py-4 text-center text-slate-400\">Belum ada timesheet pada rentang tanggal ini.</td></tr>";
            return;
        }

        tbody.innerHTML = list.map(function(t) {
            var isValid = t.validation_status === "VALID" && Boolean(t.check_out_at);
            var hmStart = (Number(t.hm_start_sec || 0) / 3600).toFixed(2);
            var hmEnd = (Number(t.hm_end_sec || 0) / 3600).toFixed(2);
            var hmDelta = (Number(t.hm_delta_sec || 0) / 3600).toFixed(2);
            var nextStage = null;
            if (t.approval_status === "DRAFT") nextStage = "OPERATOR";
            else if (t.approval_status === "ACC_OPERATOR") nextStage = "SPV";
            else if (t.approval_status === "ACC_SPV") nextStage = "MANAGER";

            var btnHtml = "";
            if (nextStage) {
                var disAttr = isValid ? "" : " disabled";
                var btnCls = isValid ? "bg-sky-600 hover:bg-sky-500 text-white" : "bg-slate-700 text-slate-500 cursor-not-allowed";
                btnHtml = "<button type=\"button\"" + disAttr + " onclick=\"accTimesheet(" + Number(t.id) + ", '" + nextStage + "')\" class=\"px-2 py-0.5 rounded text-[11px] " + btnCls + "\">ACC " + nextStage + "</button>";
            }
            if (t.validation_status !== "VALID" && t.approval_status === "DRAFT") {
                tsCache[t.id] = t;
                btnHtml += " <button type=\"button\" onclick=\"openCorrection(" + Number(t.id) + ")\" class=\"px-2 py-0.5 rounded text-[11px] bg-amber-600 hover:bg-amber-500 text-white\">Koreksi SPV</button>";
            }

            var waiting = t.validation_status === "WAITING_DATA";
            var valCls = isValid ? "bg-emerald-500/20 text-emerald-400" : waiting ? "bg-amber-500/20 text-amber-400" : "bg-rose-500/20 text-rose-400";
            var noteHtml = t.validation_note ? "<div class=\"text-[10px] text-slate-400 mt-1 max-w-[220px]\">" + esc(t.validation_note) + "</div>" : "";
            if (t.original_validation_status) noteHtml += "<div class=\"text-[10px] text-amber-400\">Awal: " + esc(t.original_validation_status) + "</div>";

            return (
                "<tr class=\"hover:bg-slate-700/30\">" +
                    "<td class=\"py-2 px-3 text-xs font-mono\">" + esc(t.timesheet_date) + "</td>" +
                    "<td class=\"py-2 px-3 font-medium\">" + esc(t.device_name) + "</td>" +
                    "<td class=\"py-2 px-3 text-xs\">" + esc(t.operator_code) + " - " + esc(t.operator_name) + "</td>" +
                    "<td class=\"py-2 px-3 text-xs\">" + esc(t.check_in_at) + "<br><span class=\"text-slate-400\">" + esc(t.check_out_at || "Belum Check-Out") + "</span>" +
                        (t.scan_check_in_at ? "<div class=\"text-[10px] text-amber-400 mt-0.5\">Scan Check-In: " + esc(t.scan_check_in_at) + "</div>" : "") +
                        (t.original_validation_status === "BLOCKED_NO_CHECKOUT" ? "<div class=\"text-[10px] text-amber-400 mt-0.5\">Check-Out tidak di-scan (koreksi SPV)</div>" : "") +
                    "</td>" +
                    "<td class=\"py-2 px-3 text-xs\">" + hmStart + " -> " + hmEnd + "j<br><strong class=\"text-sky-400\">+" + hmDelta + "j</strong></td>" +
                    "<td class=\"py-2 px-3 text-xs\">" + Math.round((t.work_sec || 0) / 60) + "m / " + Math.round((t.idle_sec || 0) / 60) + "m</td>" +
                    "<td class=\"py-2 px-3 text-xs\"><span class=\"px-2 py-0.5 rounded " + valCls + "\">" + (waiting ? "MENUNGGU DATA DEVICE" : esc(t.validation_status)) + "</span>" + noteHtml + "</td>" +
                    "<td class=\"py-2 px-3 text-xs space-y-1\"><div class=\"font-semibold\">" + esc(t.approval_status) + "</div>" + btnHtml + "</td>" +
                "</tr>"
            );
        }).join("");
    } catch (e) {
        console.error("Gagal memuat timesheet:", e);
        tbody.innerHTML = "<tr><td colspan=\"8\" class=\"py-4 text-center text-slate-400\">Tabel timesheet belum siap atau sedang dimuat.</td></tr>";
    }
}

async function accTimesheet(id, stage) {
    try {
        var res = await fetch("api/operations.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ action: "approve", id: id, stage: stage })
        });
        var data = await res.json();
        if (data.status !== "ok") alert(data.message || "ACC ditolak sistem.");
        fetchTimesheets();
    } catch (e) {
        alert("Gagal memproses ACC timesheet.");
    }
}

var tsCache = {};

function openCorrection(id) {
    var t = tsCache[id];
    if (!t) return;
    document.getElementById("corrId").value = id;
    document.getElementById("corrInfo").innerText = t.validation_status + ": " + (t.validation_note || "") +
        (t.validation_status === "BLOCKED_NO_CHECKIN"
            ? "\nBila operator yang diisi melakukan Check-In tepat setelah periode ini, pemakaian ini otomatis digabung ke timesheet-nya (jam scan asli tetap tercatat)."
            : t.validation_status === "WAITING_DATA"
            ? "\nTimesheet ini menjadi valid sendiri setelah data device masuk. Koreksi hanya bila datanya dipastikan tidak akan pernah masuk (misalnya device rusak)."
            : "");
    document.getElementById("corrOpFields").classList.toggle("hidden", t.validation_status !== "BLOCKED_NO_CHECKIN");
    document.getElementById("corrOutField").classList.toggle("hidden", t.validation_status !== "BLOCKED_NO_CHECKOUT");
    ["corrOpCode", "corrOpName", "corrOutAt", "corrReason"].forEach(function(f) { document.getElementById(f).value = ""; });
    document.getElementById("corrMsg").classList.add("hidden");
    openModal("corrModal");
}

async function submitCorrection() {
    var msg = document.getElementById("corrMsg");
    try {
        var data = await postOps({
            action: "correct",
            id: Number(document.getElementById("corrId").value),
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
        operator_code: document.getElementById("tsOperatorFilter").value
    }).toString();
}

function printTimesheetPdf() {
    window.open("api/timesheet_print.php?" + reportQuery(), "_blank");
}

function exportTimesheetExcel() {
    window.location.href = "api/timesheet_export.php?" + reportQuery();
}

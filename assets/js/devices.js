// Unit/device: QR barcode, scan Check-In/Out, tambah/edit/hapus device

function openQrModal(name, imei) {
    document.getElementById("qrTitle").innerText = name;
    document.getElementById("qrSubtitle").innerText = "Payload: UNIT|IMEI:" + imei;
    var box = document.getElementById("qrBox");
    box.innerHTML = "";
    try {
        if (window.QRCode) {
            new QRCode(box, { text: "UNIT|IMEI:" + imei, width: 180, height: 180 });
        } else {
            box.innerText = "UNIT|IMEI:" + imei;
        }
    } catch (e) {
        box.innerText = "UNIT|IMEI:" + imei;
    }
    document.getElementById("qrModal").classList.remove("hidden");
    document.getElementById("qrModal").classList.add("flex");
}

function closeQrModal() {
    document.getElementById("qrModal").classList.add("hidden");
    document.getElementById("qrModal").classList.remove("flex");
}

function openScanModal() {
    var sel = document.getElementById("manualDeviceSelect");
    sel.innerHTML = "<option value=\"\">-- Otomatis dari Scan / Pilih Unit --</option>";
    cachedDevices.forEach(function(d) {
        var opt = document.createElement("option");
        opt.value = d.id;
        opt.textContent = d.name + " (" + d.imei + ")";
        sel.appendChild(opt);
    });
    document.getElementById("scanMsg").classList.add("hidden");
    document.getElementById("scanModal").classList.remove("hidden");
    document.getElementById("scanModal").classList.add("flex");

    try {
        if (window.Html5Qrcode && !qrScanner) {
            qrScanner = new Html5Qrcode("qrReader");
            qrScanner.start({ facingMode: "environment" }, { fps: 10, qrbox: 200 }, function(decodedText) {
                document.getElementById("scanBarcodeInput").value = decodedText;
            }).catch(function() {});
        }
    } catch (e) {
        console.warn("Kamera scanner tidak aktif, gunakan input manual:", e);
    }
}

function closeScanModal() {
    if (qrScanner) {
        var inst = qrScanner;
        qrScanner = null;
        Promise.resolve().then(function() { return inst.stop(); }).catch(function() {}).finally(function() {
            try { inst.clear(); } catch (_) {}
        });
    }
    document.getElementById("scanModal").classList.add("hidden");
    document.getElementById("scanModal").classList.remove("flex");
}

async function submitSession(action) {
    var msgEl = document.getElementById("scanMsg");
    var payload = {
        action: action,
        barcode: document.getElementById("scanBarcodeInput").value.trim(),
        device_id: document.getElementById("manualDeviceSelect").value,
        operator_code: document.getElementById("opCodeInput").value.trim(),
        operator_name: document.getElementById("opNameInput").value.trim()
    };
    try {
        var res = await fetch("api/operations.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(payload)
        });
        var data = await res.json();
        msgEl.classList.remove("hidden");
        msgEl.className = "text-xs " + (data.status === "ok" ? "text-emerald-400" : "text-rose-400");
        msgEl.innerText = data.message || "Selesai";
        if (data.status === "ok") {
            fetchTimesheets();
            fetchDashboard();
        }
    } catch (e) {
        msgEl.classList.remove("hidden");
        msgEl.className = "text-xs text-rose-400";
        msgEl.innerText = "Gagal menghubungi server operasi.";
    }
}

function openAddModal() {
    document.getElementById("addModal").classList.remove("hidden");
    document.getElementById("addModal").classList.add("flex");
}

function closeAddModal() {
    document.getElementById("addModal").classList.add("hidden");
    document.getElementById("addModal").classList.remove("flex");
    document.getElementById("modalError").classList.add("hidden");
}

async function saveDevice() {
    var name = document.getElementById("newDeviceName").value.trim();
    var imei = document.getElementById("newDeviceImei").value.trim();
    var errEl = document.getElementById("modalError");

    var res = await fetch("api/devices.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ name: name, imei: imei, work_source: document.getElementById("newDeviceWorkSource").value })
    });
    var data = await res.json();

    if (data.status !== "ok") {
        errEl.innerText = data.message;
        errEl.classList.remove("hidden");
        return;
    }

    document.getElementById("newDeviceName").value = "";
    document.getElementById("newDeviceImei").value = "";
    document.getElementById("newDeviceWorkSource").value = "MOVEMENT";
    closeAddModal();
    fetchDashboard();
}

function openEditModal(id, name, imei, workSource) {
    document.getElementById("editDeviceId").value = id;
    document.getElementById("editDeviceName").value = name;
    document.getElementById("editDeviceImei").value = imei;
    document.getElementById("editDeviceWorkSource").value = workSource || "MOVEMENT";
    document.getElementById("editModalError").classList.add("hidden");
    document.getElementById("editModal").classList.remove("hidden");
    document.getElementById("editModal").classList.add("flex");
}

function closeEditModal() {
    document.getElementById("editModal").classList.add("hidden");
    document.getElementById("editModal").classList.remove("flex");
    document.getElementById("editModalError").classList.add("hidden");
}

async function updateDevice() {
    var id = Number(document.getElementById("editDeviceId").value);
    var name = document.getElementById("editDeviceName").value.trim();
    var imei = document.getElementById("editDeviceImei").value.trim();
    var errEl = document.getElementById("editModalError");

    var res = await fetch("api/devices.php", {
        method: "PUT",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ id: id, name: name, imei: imei, work_source: document.getElementById("editDeviceWorkSource").value })
    });
    var data = await res.json();

    if (data.status !== "ok") {
        errEl.innerText = data.message || "Gagal memperbarui device.";
        errEl.classList.remove("hidden");
        return;
    }

    closeEditModal();
    fetchDashboard();
}

async function deleteDevice(id, name) {
    if (!confirm("Yakin ingin menghapus device \"" + name + "\"?\nSEMUA riwayat log unit ini ikut terhapus.")) return;

    var res = await fetch("api/devices.php?id=" + encodeURIComponent(id), { method: "DELETE" });
    var data = await res.json();

    if (data.status !== "ok") {
        alert(data.message || "Gagal menghapus device.");
        return;
    }

    if (selectedDeviceId === id) selectedDeviceId = null;
    fetchDashboard();
}

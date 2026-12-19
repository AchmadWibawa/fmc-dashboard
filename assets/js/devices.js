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

// Unit Luar Site: tampilkan batas perjalanan; truk yang diam dengan pompa/PTO menyala tetap WORK
function onCategoryChange(prefix) {
    var trip = document.getElementById(prefix + "DeviceCategory").value === "LUAR_SITE";
    var source = document.getElementById(prefix + "DeviceWorkSource");
    document.getElementById(prefix + "TripBox").classList.toggle("hidden", !trip);
    if (trip && source.value === "MOVEMENT") source.value = "MOVE_OR_DIN2";
    if (!trip && source.value === "MOVE_OR_DIN2") source.value = "MOVEMENT";
}

function unitSettingsFrom(prefix) {
    var out = {
        category: document.getElementById(prefix + "DeviceCategory").value,
        work_source: document.getElementById(prefix + "DeviceWorkSource").value
    };
    if (out.category === "LUAR_SITE") out.trip_max_hours = document.getElementById(prefix + "DeviceTripHours").value;
    return out;
}

async function saveDevice() {
    var name = document.getElementById("newDeviceName").value.trim();
    var imei = document.getElementById("newDeviceImei").value.trim();
    var errEl = document.getElementById("modalError");

    var res = await fetch("api/devices.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(Object.assign({ name: name, imei: imei }, unitSettingsFrom("new")))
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
    document.getElementById("newDeviceCategory").value = "SITE";
    document.getElementById("newDeviceTripHours").value = 72;
    onCategoryChange("new");
    closeAddModal();
    fetchDashboard();
}

function openEditModal(dev) {
    document.getElementById("editDeviceId").value = dev.id;
    document.getElementById("editDeviceName").value = dev.name;
    document.getElementById("editDeviceImei").value = dev.imei;
    document.getElementById("editDeviceCategory").value = dev.category || "SITE";
    document.getElementById("editDeviceTripHours").value = dev.trip_max_hours || 72;
    document.getElementById("editDeviceWorkSource").value = dev.work_source || "MOVEMENT";
    document.getElementById("editTripBox").classList.toggle("hidden", dev.category !== "LUAR_SITE");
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
        body: JSON.stringify(Object.assign({ id: id, name: name, imei: imei }, unitSettingsFrom("edit")))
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

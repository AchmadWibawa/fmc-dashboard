// Event listener & inisialisasi (dimuat paling akhir)

document.getElementById("filterDate").addEventListener("change", fetchDashboard);
document.getElementById("deviceSearch").addEventListener("input", function() { renderDeviceList(cachedDevices); });
document.getElementById("deviceCategory").addEventListener("change", function() { renderDeviceList(cachedDevices); });
document.getElementById("deviceSort").addEventListener("change", function() {
    localStorage.setItem("deviceSort", this.value);
    renderDeviceList(cachedDevices);
});
document.getElementById("deviceSort").value = localStorage.getItem("deviceSort") || "PRIORITY";
if (!document.getElementById("deviceSort").value) document.getElementById("deviceSort").value = "PRIORITY";
document.getElementById("tsFromDate").addEventListener("change", resetTsPageAndFetch);
document.getElementById("tsToDate").addEventListener("change", resetTsPageAndFetch);
document.getElementById("tsCategoryFilter").addEventListener("change", resetTsPageAndFetch);
document.getElementById("tsDeviceFilter").addEventListener("change", resetTsPageAndFetch);
document.getElementById("tsOperatorFilter").addEventListener("change", resetTsPageAndFetch);
document.getElementById("tsPerPage").addEventListener("change", resetTsPageAndFetch);
workStartEl.addEventListener("change", saveWorkHours);
workEndEl.addEventListener("change", saveWorkHours);
timezoneEl.addEventListener("change", saveTimezone);
document.getElementById("graceMin").addEventListener("change", saveWorkHours);

(async function init() {
    try {
        await loadSavedSettings();
        await fetchDashboard();
    } catch (e) {
        console.error("Init error:", e);
    }
    setInterval(fetchDashboard, 10000);
})();

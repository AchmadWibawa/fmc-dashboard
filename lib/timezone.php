<?php
/**
 * Zona waktu aplikasi (WIB / WITA / WIT), diatur dari dashboard & disimpan di app_settings.
 * PHP (date) dan MySQL (NOW) selalu disamakan. Kolom DATETIME menyimpan jam lokal zona aktif.
 */
const APP_TIMEZONES = [
    'Asia/Jakarta'  => ['label' => 'WIB',  'offset' => '+07:00', 'hours' => 7],
    'Asia/Makassar' => ['label' => 'WITA', 'offset' => '+08:00', 'hours' => 8],
    'Asia/Jayapura' => ['label' => 'WIT',  'offset' => '+09:00', 'hours' => 9],
];
const APP_TIMEZONE_DEFAULT = 'Asia/Jakarta';

function savedTimezone(PDO $pdo, string $lock = ''): string
{
    $tz = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'timezone' $lock")->fetchColumn();
    return isset(APP_TIMEZONES[$tz]) ? $tz : APP_TIMEZONE_DEFAULT;
}

/** Pakai zona waktu tersimpan untuk PHP & koneksi MySQL ini. Return nama zona. */
function applyTimezone(PDO $pdo, string $lock = ''): string
{
    $tz = savedTimezone($pdo, $lock);
    date_default_timezone_set($tz);
    $pdo->exec("SET time_zone = '" . APP_TIMEZONES[$tz]['offset'] . "'");
    return $tz;
}

/** Singkatan zona aktif: WIB / WITA / WIT */
function tzLabel(): string
{
    return APP_TIMEZONES[date_default_timezone_get()]['label'] ?? date('T');
}

/**
 * Ganti zona waktu. Semua jam yang sudah tersimpan ikut dikonversi (08:00 WIB → 09:00 WITA)
 * supaya data lama & baru tetap satu garis waktu; angka HM / Work / Idle tidak berubah.
 * Return false bila zona sama dengan yang sekarang.
 */
function changeTimezone(PDO $pdo, string $new): bool
{
    if (!isset(APP_TIMEZONES[$new])) throw new InvalidArgumentException('Zona waktu tidak dikenal');
    $pdo->beginTransaction();
    try {
        // Semua unit dikunci: listener menunggu, lalu membaca zona baru sebelum menyimpan record
        $pdo->query("SELECT id FROM devices ORDER BY id FOR UPDATE")->fetchAll();
        $old = savedTimezone($pdo, 'FOR UPDATE');
        if ($old === $new) {
            $pdo->rollBack();
            return false;
        }
        $shift = APP_TIMEZONES[$new]['hours'] - APP_TIMEZONES[$old]['hours'];

        // Kolom TIMESTAMP dikonversi MySQL sendiri; hanya DATETIME yang perlu digeser
        $cols = [];
        foreach ($pdo->query("
            SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'datetime'
              AND TABLE_NAME IN ('devices','telemetry_logs','operator_sessions','timesheets','hm_adjustments')
        ")->fetchAll() as $r) {
            $cols[$r['t']][] = "`{$r['c']}` = DATE_ADD(`{$r['c']}`, INTERVAL $shift HOUR)";
        }
        foreach ($cols as $table => $sets) $pdo->exec("UPDATE `$table` SET " . implode(', ', $sets));
        $pdo->exec("UPDATE timesheets SET timesheet_date = DATE(COALESCE(scan_check_in_at, check_in_at)) WHERE check_in_at IS NOT NULL");

        $pdo->exec("UPDATE timesheets SET daily_detail = NULL"); // tengah malamnya bergeser, dihitung ulang saat dibaca

        // Jam yang tertulis di dalam catatan sistem ikut dikonversi agar tidak berbeda dengan kolomnya
        $upd = $pdo->prepare("UPDATE timesheets SET validation_note = ? WHERE id = ?");
        foreach ($pdo->query("SELECT id, validation_note FROM timesheets WHERE validation_note REGEXP '[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}'")->fetchAll() as $r) {
            $upd->execute([preg_replace_callback('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/',
                fn($m) => (new DateTimeImmutable($m[0], new DateTimeZone('UTC')))->modify(sprintf('%+d hours', $shift))->format('Y-m-d H:i:s'),
                $r['validation_note']), $r['id']]);
        }

        // Angka terkunci tetap; jam di dalamnya ikut digeser (pembagian per tanggal tetap mengikuti zona lama)
        $upd = $pdo->prepare("UPDATE timesheets SET locked_detail = ? WHERE id = ?");
        foreach ($pdo->query("SELECT id, locked_detail FROM timesheets WHERE locked_detail IS NOT NULL")->fetchAll() as $r) {
            $upd->execute([preg_replace_callback('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/',
                fn($m) => (new DateTimeImmutable($m[0], new DateTimeZone('UTC')))->modify(sprintf('%+d hours', $shift))->format('Y-m-d H:i:s'),
                $r['locked_detail']), $r['id']]);
        }

        $pdo->prepare("REPLACE INTO app_settings (setting_key, setting_value) VALUES ('timezone', ?)")->execute([$new]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    applyTimezone($pdo);
    return true;
}

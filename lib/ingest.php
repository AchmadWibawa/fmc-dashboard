<?php
/**
 * Penerimaan data FMC920: parsing paket Codec 8 / 8E dan penyimpanan record.
 * Dipakai server/listener.php (dan tests/integration.php). Butuh lib/ops.php & lib/timezone.php.
 */

function crc16ibm(string $data): int
{
    $crc = 0;
    $len = strlen($data);
    for ($i = 0; $i < $len; $i++) {
        $crc ^= ord($data[$i]);
        for ($b = 0; $b < 8; $b++) {
            $crc = ($crc & 1) ? (($crc >> 1) ^ 0xA001) : ($crc >> 1);
        }
    }
    return $crc;
}

function readBytes(string $buf, int &$offset, int $len): string
{
    if ($offset + $len > strlen($buf)) {
        throw new RuntimeException('Paket AVL terpotong');
    }
    $slice = substr($buf, $offset, $len);
    $offset += $len;
    return $slice;
}

function readUnsigned(string $buf, int &$offset, int $len): int
{
    $slice = readBytes($buf, $offset, $len);
    return match ($len) {
        1 => ord($slice),
        2 => unpack('n', $slice)[1],
        4 => unpack('N', $slice)[1],
        8 => unpack('J', $slice)[1],
    };
}

function readSigned32(string $buf, int &$offset): int
{
    $v = readUnsigned($buf, $offset, 4);
    return $v >= 0x80000000 ? $v - 0x100000000 : $v;
}

function parseTeltonikaPacket(string $payload): array
{
    $offset = 0;
    $codecId = readUnsigned($payload, $offset, 1);
    if ($codecId !== 0x08 && $codecId !== 0x8E) {
        throw new RuntimeException(sprintf('Codec 0x%02X tidak didukung', $codecId));
    }
    $isExt = ($codecId === 0x8E);
    $size = $isExt ? 2 : 1;
    $numRecords = readUnsigned($payload, $offset, 1);
    $records = [];

    for ($i = 0; $i < $numRecords; $i++) {
        $start = $offset;
        $timestampMs = readUnsigned($payload, $offset, 8);
        readUnsigned($payload, $offset, 1); // priority
        $longitude = readSigned32($payload, $offset) / 10000000.0;
        $latitude  = readSigned32($payload, $offset) / 10000000.0;
        $altitude  = readUnsigned($payload, $offset, 2);
        if ($altitude >= 0x8000) $altitude -= 0x10000;
        $angle      = readUnsigned($payload, $offset, 2);
        $satellites = readUnsigned($payload, $offset, 1);
        $speed      = readUnsigned($payload, $offset, 2);

        readUnsigned($payload, $offset, $size); // event IO id
        readUnsigned($payload, $offset, $size); // total IO

        $io = [];
        foreach ([1, 2, 4, 8] as $valLen) {
            $count = readUnsigned($payload, $offset, $size);
            for ($g = 0; $g < $count; $g++) {
                $ioId = readUnsigned($payload, $offset, $size);
                $io[$ioId] = readUnsigned($payload, $offset, $valLen);
            }
        }
        if ($isExt) {
            $count = readUnsigned($payload, $offset, 2);
            for ($g = 0; $g < $count; $g++) {
                $ioId = readUnsigned($payload, $offset, 2);
                $len = readUnsigned($payload, $offset, 2);
                $io[$ioId] = bin2hex(readBytes($payload, $offset, $len));
            }
        }

        // 449 = Ignition On Counter (detik) → sumber HM unit (lihat hmStep di lib/ops.php)
        $ignitionCounterSec = isset($io[449]) ? (int)$io[449] : null;

        $records[] = [
            'ts' => intdiv($timestampMs, 1000),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'altitude' => $altitude,
            'angle' => $angle,
            'satellites' => $satellites,
            'speed' => $speed,
            'ignition_counter_sec' => $ignitionCounterSec,
            'io' => $io,
            'hash' => sha1(substr($payload, $start, $offset - $start)),
        ];
    }

    if (readUnsigned($payload, $offset, 1) !== $numRecords) {
        throw new RuntimeException('Jumlah record tidak cocok');
    }
    return $records;
}

/**
 * Simpan record satu paket. Status kerja memakai sumber deteksi unit itu (devices.work_source).
 * Record yang datang terlambat / menyentuh sesi yang sudah ditutup tidak langsung disimpulkan:
 * unit ditandai (markRecalc) lalu dihitung ulang menurut jam kejadian oleh runSessionGuard.
 */
function saveRecords(array $records, int $deviceId, string $imei, PDO $pdo): void
{
    if (!$records) return;
    $insert = $pdo->prepare("
        INSERT INTO telemetry_logs
        (device_id, imei, gps_time, latitude, longitude, altitude, angle, satellites, speed, ignition, movement, engine_hours_sec, ignition_counter_sec, hm_total_sec, status_label, raw_io, record_hash)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UNHEX(?))
        ON DUPLICATE KEY UPDATE id = id
    ");
    // Detik yang sama diurutkan menurut counter agar tidak terbaca sebagai "449 turun"
    usort($records, fn($a, $b) => [$a['ts'], $a['ignition_counter_sec'] ?? -1] <=> [$b['ts'], $b['ignition_counter_sec'] ?? -1]);

    $pdo->beginTransaction();
    try {
        // State HM unit dikunci agar 2 koneksi dari IMEI sama tidak menghitung ganda
        $st = $pdo->prepare("SELECT hm_total_sec, hm_last_counter_sec, hm_last_gps_time, hm_last_ignition, work_source, recalc_from FROM devices WHERE id = ? FOR UPDATE");
        $st->execute([$deviceId]);
        $dev = $st->fetch();
        applyTimezone($pdo, 'FOR SHARE');   // zona bisa diganti dari dashboard selagi listener berjalan

        $hmTotal = (int)$dev['hm_total_sec'];
        $lastCounter = $dev['hm_last_counter_sec'] !== null ? (int)$dev['hm_last_counter_sec'] : null;
        $lastTs = $dev['hm_last_gps_time'] !== null ? strtotime($dev['hm_last_gps_time']) : null;
        $lastIgn = $dev['hm_last_ignition'] !== null ? (int)$dev['hm_last_ignition'] : null;
        $recalcPending = $dev['recalc_from'] !== null;
        $recalcTs = null;

        // Sampai waktu ini hasil sudah pernah disimpulkan (sesi ditutup / HM dikalibrasi)
        $st = $pdo->prepare("
            SELECT MAX(at) FROM (
                SELECT MAX(check_out_at) AS at FROM operator_sessions WHERE device_id = ?
                UNION ALL
                SELECT MAX(adjusted_at) FROM hm_adjustments WHERE device_id = ? AND adjusted_by <> 'SISTEM'
            ) x
        ");
        $st->execute([$deviceId, $deviceId]);
        $settledAt = $st->fetchColumn();
        $settledTs = $settledAt ? strtotime($settledAt) : 0;

        $covers = operatorCovers($pdo, $deviceId, date('Y-m-d H:i:s', $records[0]['ts']));
        // Dipanggil untuk setiap record: tanpa FORCE INDEX, MySQL lebih lama memilih indeks daripada membacanya (3,6 vs 0,2 ms)
        $prevRowStmt = $pdo->prepare("
            SELECT gps_time, status_label, engine_hours_sec FROM telemetry_logs FORCE INDEX (idx_device_time_status)
            WHERE device_id = ? AND gps_time < ? ORDER BY gps_time DESC, id DESC LIMIT 1
        ");
        $cutStmt = $pdo->prepare("SELECT 1 FROM operator_sessions WHERE device_id = ? AND status = 'UNASSIGNED_VIOLATION' AND check_out_at = ? LIMIT 1");

        foreach ($records as $r) {
            $ts = $r['ts'];
            $at = date('Y-m-d H:i:s', $ts);
            $counter = $r['ignition_counter_sec'];
            $cls = classifyStatus($r['io'], $r['speed'], $dev['work_source']);
            $inOrder = $lastTs === null || $ts > $lastTs
                || ($ts === $lastTs && ($counter === null || $lastCounter === null || $counter >= $lastCounter));
            $step = $inOrder ? hmStep($lastCounter, $lastTs, $counter, $ts) : ['delta' => 0, 'event' => null];
            $newTotal = $inOrder ? $hmTotal + $step['delta'] : null;

            // Engine hours = akumulasi WORK + IDLE hari itu sampai record ini
            $prevRowStmt->execute([$deviceId, $at]);
            $prevRow = $prevRowStmt->fetch() ?: null;

            $insert->execute([
                $deviceId, $imei, $at, $r['latitude'], $r['longitude'], $r['altitude'],
                $r['angle'], $r['satellites'], $r['speed'], $cls['ignition'], $cls['movement'],
                engineDayStep($prevRow, $ts), $counter, $newTotal, $cls['status'], json_encode($r['io']), $r['hash'],
            ]);
            if ($insert->rowCount() === 0) continue;   // kiriman ulang (duplikat)
            if (!$inOrder || $ts <= $settledTs) $recalcTs = min($recalcTs ?? $ts, $ts);
            if (!$inOrder) continue;

            $hmTotal = $newTotal;
            if ($step['event']) {
                logHmEvent($pdo, $deviceId, $hmTotal, $step['event'], $at);
                logLine("HM unit #$deviceId: {$step['event']}");
            }
            if ($counter !== null) $lastCounter = $counter;
            $lastTs = $ts;
            $lastIgn = $cls['ignition'];

            // Kontrol sistem: unit hidup di luar sesi Check-In → interval pelanggaran
            if ($recalcPending || $recalcTs !== null) continue;   // disusun ulang oleh guard
            $viol = openViolation($pdo, $deviceId, true);
            if ($viol && ($c = firstCoverStart($covers, strtotime($viol['check_in_at']), $ts)) !== null) {
                closeViolation($pdo, $viol, date('Y-m-d H:i:s', $c));
                $viol = null;
            }
            if ($cls['status'] === 'OFF') {
                if ($viol) {
                    closeViolation($pdo, $viol, $at);
                    logLine("Pelanggaran unit #$deviceId ditutup ($at), timesheet BLOCKED_NO_CHECKIN terbit");
                }
            } elseif (!$viol && !isCovered($covers, $ts)) {
                // Lanjutan pelanggaran yang terlanjur ditutup karena device offline → disambung, bukan dibuat baru
                if ($prevRow && $prevRow['status_label'] !== 'OFF' && $ts - strtotime($prevRow['gps_time']) <= OPS_VIOLATION_STALE) {
                    $cutStmt->execute([$deviceId, $prevRow['gps_time']]);
                    if ($cutStmt->fetchColumn()) {
                        $recalcTs = $ts;
                        continue;
                    }
                }
                startViolation($pdo, $deviceId, $at, $hmTotal);
                logLine("PELANGGARAN: unit #$deviceId hidup tanpa Check-In ($at)");
            }
        }

        $pdo->prepare("UPDATE devices SET hm_total_sec = ?, hm_last_counter_sec = ?, hm_last_gps_time = ?, hm_last_ignition = ? WHERE id = ?")
            ->execute([$hmTotal, $lastCounter, $lastTs !== null ? date('Y-m-d H:i:s', $lastTs) : null, $lastIgn, $deviceId]);
        if ($recalcTs !== null) {
            markRecalc($pdo, $deviceId, date('Y-m-d H:i:s', $recalcTs));
            if (!$recalcPending) logLine("Data terlambat unit #$deviceId (" . date('Y-m-d H:i:s', $recalcTs) . '), dihitung ulang otomatis setelah kiriman selesai');
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

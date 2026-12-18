<?php
/**
 * Riwayat rute unit dari posisi GPS di telemetry_logs. Dipakai api/track.php.
 */
const TRACK_MIN_SAT       = 4;      // kurang dari ini = GPS belum fix (device mengulang posisi lama)
const TRACK_MAX_KMH       = 160;    // perpindahan lebih cepat dari ini = titik melompat, dibuang
const TRACK_STOP_SEC      = 180;    // diam minimal selama ini dihitung sebagai titik berhenti
const TRACK_GAP_SEC       = 600;    // jeda tanpa data lebih lama dari ini → garis putus-putus
// Jarak minimal agar dianggap pindah (meter). Saat diam, posisi GPS wajar bergeser beberapa meter.
const TRACK_MIN_MOVE_M    = ['WORK' => 10, 'IDLE' => 25, 'OFF' => 50];

/** Jarak dua koordinat dalam meter (haversine) */
function distanceM(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return 12742000 * asin(min(1, sqrt($a)));
}

/**
 * Susun rute dari record urut waktu: [['ts','lat','lng','speed','sat','status'], ...]
 * Return:
 *  points  : titik rute; 'kmh' = kecepatan rata-rata dari titik sebelumnya, 'gap' = ada jeda data sebelum titik ini
 *  stops   : titik berhenti (mulai, selesai, durasi, lama mesin hidup)
 *  summary : jarak, jarak perkiraan saat tanpa data, kecepatan tertinggi, jumlah record dipakai / dibuang
 */
function buildTrack(array $rows): array
{
    $points = [];
    $stays = [];        // per titik: waktu tiba, waktu terakhir terlihat di situ, lama mesin hidup
    $cur = -1;
    $used = 0;
    $dropped = 0;
    $suspect = [];      // titik yang tampak melompat; diterima bila titik-titik berikutnya membenarkannya
    $maxKmh = 0;
    $prev = null;
    $distance = 0.0;
    $gapDistance = 0.0;

    $accept = function (array $r) use (&$points, &$stays, &$cur, &$prev, &$used, &$maxKmh, &$distance, &$gapDistance) {
        $used++;
        $maxKmh = max($maxKmh, $r['speed']);
        if ($cur >= 0) {
            $on = $prev['status'] !== 'OFF' ? min($r['ts'] - $prev['ts'], TRACK_GAP_SEC) : 0;
            $d = distanceM($points[$cur]['lat'], $points[$cur]['lng'], $r['lat'], $r['lng']);
            $gap = $r['ts'] - $prev['ts'] > TRACK_GAP_SEC || !empty($r['relocated']);
            if ($d < TRACK_MIN_MOVE_M[$r['status']]) {   // masih di tempat yang sama
                $stays[$cur]['to'] = $r['ts'];
                $stays[$cur]['on'] += $on;
                $prev = $r;
                return;
            }
            if ($gap) $gapDistance += $d; else $distance += $d;
            $sec = max(1, $r['ts'] - $prev['ts']);
            $kmh = $d / $sec * 3.6;
        }
        $points[] = [
            'ts' => $r['ts'], 'lat' => $r['lat'], 'lng' => $r['lng'],
            'kmh' => $cur >= 0 ? (int)round($kmh) : 0,
            // Garis menuju titik ini ditempuh dengan status sebelumnya bila mesin baru saja dimatikan di sini
            'status' => ($r['status'] === 'OFF' && $prev) ? $prev['status'] : $r['status'],
            'gap' => $cur >= 0 && $gap,
        ];
        $stays[] = ['from' => $r['ts'], 'to' => $r['ts'], 'on' => 0];
        $cur++;
        $prev = $r;
    };
    $jumps = fn(array $a, array $b) => distanceM($a['lat'], $a['lng'], $b['lat'], $b['lng']) > 200
        && distanceM($a['lat'], $a['lng'], $b['lat'], $b['lng']) / max(1, $b['ts'] - $a['ts']) * 3.6 > TRACK_MAX_KMH;

    foreach ($rows as $r) {
        if (($r['lat'] == 0 && $r['lng'] == 0) || $r['sat'] < TRACK_MIN_SAT) { $dropped++; continue; }
        if ($prev && $jumps($prev, $r)) {
            if ($suspect && $jumps(end($suspect), $r)) { $dropped += count($suspect); $suspect = []; }
            $suspect[] = $r;
            if (count($suspect) < 3) continue;
            // 3 titik berturut-turut saling cocok: justru titik lama yang salah, lanjut dari posisi baru
            $suspect[0]['relocated'] = true;   // lompatannya sendiri bukan jarak tempuh
            foreach ($suspect as $s) $accept($s);
            $suspect = [];
            continue;
        }
        $dropped += count($suspect);
        $suspect = [];
        $accept($r);
    }
    $dropped += count($suspect);

    // Titik berhenti; dua berhenti berdekatan (posisi bergeser sedikit) digabung
    $stops = [];
    foreach ($stays as $i => $s) {
        if ($s['to'] - $s['from'] < TRACK_STOP_SEC) continue;
        $stop = ['lat' => $points[$i]['lat'], 'lng' => $points[$i]['lng'], 'from' => $s['from'], 'to' => $s['to'], 'on' => $s['on']];
        $k = count($stops) - 1;
        if ($k >= 0 && $stop['from'] - $stops[$k]['to'] <= 120
            && distanceM($stops[$k]['lat'], $stops[$k]['lng'], $stop['lat'], $stop['lng']) < 50) {
            $stops[$k]['to'] = $stop['to'];
            $stops[$k]['on'] += $stop['on'];
            continue;
        }
        $stops[] = $stop;
    }

    return ['points' => $points, 'stops' => $stops, 'summary' => [
        'distance_m' => (int)round($distance),
        'gap_distance_m' => (int)round($gapDistance),
        'max_kmh' => $maxKmh,
        'records' => $used,
        'dropped' => $dropped,
        'first_ts' => $points ? $stays[0]['from'] : null,
        'last_ts' => $points ? $stays[$cur]['to'] : null,
    ]];
}

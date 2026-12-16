<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';

$lat = isset($_GET['lat']) ? (float)$_GET['lat'] : 0;
$lng = isset($_GET['lng']) ? (float)$_GET['lng'] : 0;

if ($lat == 0 && $lng == 0) {
    echo json_encode(['address' => 'Koordinat belum tersedia']);
    exit;
}

$key = round($lat, 4) . '_' . round($lng, 4);
$stmt = $pdo->prepare("SELECT address FROM geocode_cache WHERE coord_key = ?");
$stmt->execute([$key]);
$cached = $stmt->fetch();

if ($cached) {
    echo json_encode(['address' => $cached['address']]);
    exit;
}

$url = "https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat={$lat}&lon={$lng}";
$opts = [
    "http" => [
        "method" => "GET",
        "header" => "User-Agent: FleetTelemetryPHP/1.0\r\n"
    ]
];
$context = stream_context_create($opts);
$resp = @file_get_contents($url, false, $context);
$address = "{$lat}, {$lng}";

if ($resp) {
    $json = json_decode($resp, true);
    if (!empty($json['display_name'])) {
        $address = $json['display_name'];
        $ins = $pdo->prepare("REPLACE INTO geocode_cache (coord_key, address) VALUES (?, ?)");
        $ins->execute([$key, $address]);
    }
}

echo json_encode(['address' => $address]);
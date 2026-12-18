<?php
// get_weather.php — Returns weather for a given lat/lng
header('Content-Type: application/json');
session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
session_start();
require_once 'db.php';

if (!isset($_SESSION['user']) && !isset($_SESSION['user_id'])) {
    echo json_encode(['error' => 'not_logged_in']);
    exit;
}

$lat = isset($_GET['lat']) ? floatval($_GET['lat']) : null;
$lng = isset($_GET['lng']) ? floatval($_GET['lng']) : null;
$county = trim($_GET['county'] ?? '');

if ($lat === null || $lng === null) {
    echo json_encode(['error' => 'missing_coords']);
    exit;
}

// Cache key based on rounded coords (~1km precision) to avoid hammering the API
$roundedLat = round($lat, 2);
$roundedLng = round($lng, 2);
$cacheKey = 'weather_geo_' . md5("{$roundedLat},{$roundedLng}");

try {
    $cached = db_get_row("SELECT setting_value, updated_at FROM system_settings WHERE setting_key = ?", [$cacheKey]);
    if ($cached && (time() - strtotime($cached['updated_at']) < 1800)) {
        echo $cached['setting_value'];
        exit;
    }

    // Use Open-Meteo (free, no API key, generous limits)
    $url = "https://api.open-meteo.com/v1/forecast?latitude={$roundedLat}&longitude={$roundedLng}"
         . "&current=temperature_2m,relative_humidity_2m,wind_speed_10m,weather_code"
         . "&timezone=Africa%2FNairobi";

    $ctx = stream_context_create(['http' => ['timeout' => 4, 'user_agent' => 'SmartFarm/1.0']]);
    $raw = @file_get_contents($url, false, $ctx);

    if (!$raw) {
        echo json_encode(['error' => 'api_unreachable']);
        exit;
    }

    $json = json_decode($raw, true);
    if (!isset($json['current'])) {
        echo json_encode(['error' => 'bad_response']);
        exit;
    }

    $c = $json['current'];
    $weatherCodes = [
        0 => 'Clear sky', 1 => 'Mainly clear', 2 => 'Partly cloudy', 3 => 'Overcast',
        45 => 'Fog', 48 => 'Depositing rime fog',
        51 => 'Light drizzle', 53 => 'Moderate drizzle', 55 => 'Dense drizzle',
        61 => 'Slight rain', 63 => 'Moderate rain', 65 => 'Heavy rain',
        71 => 'Slight snow', 73 => 'Moderate snow', 75 => 'Heavy snow',
        80 => 'Rain showers', 81 => 'Moderate showers', 82 => 'Violent showers',
        95 => 'Thunderstorm', 96 => 'Thunderstorm + hail', 99 => 'Severe thunderstorm'
    ];
    $desc = $weatherCodes[$c['weather_code']] ?? 'Unknown';

    $payload = [
        'temp'     => round($c['temperature_2m'] ?? 0, 1),
        'desc'     => $desc,
        'humidity' => $c['relative_humidity_2m'] ?? '--',
        'wind'     => round($c['wind_speed_10m'] ?? 0, 1),
        'county'   => $county ?: '',
        'lat'      => $roundedLat,
        'lng'      => $roundedLng,
        'updated'  => date('Y-m-d H:i:s')
    ];

    // Cache it
    $existing = db_get_row("SELECT id FROM system_settings WHERE setting_key = ?", [$cacheKey]);
    if ($existing) {
        db_update('system_settings', ['setting_value' => json_encode($payload), 'updated_at' => date('Y-m-d H:i:s')], 'setting_key = ?', [$cacheKey]);
    } else {
        db_insert('system_settings', [
            'setting_key' => $cacheKey,
            'setting_value' => json_encode($payload),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s')
        ]);
    }

    echo json_encode($payload);
} catch (Exception $e) {
    echo json_encode(['error' => 'server_error', 'message' => $e->getMessage()]);
}
<?php
// geo_api.php — Serves Counties, Constituencies, and Wards
session_name('SMARTFARMER_SESSION');
session_start();
require_once 'db.php';

header('Content-Type: application/json');

$action = $_GET['action'] ?? '';

if ($action === 'get_counties') {
    // Assumes a 'counties' table exists, or we derive from the wards table
    try {
        $rows = db_get_rows("SELECT DISTINCT county FROM wards ORDER BY county ASC");
        echo json_encode(['ok' => true, 'data' => array_column($rows, 'county')]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'get_constituencies' && !empty($_GET['county'])) {
    try {
        $rows = db_get_rows("SELECT DISTINCT constituency FROM wards WHERE county = ? ORDER BY constituency ASC", [$_GET['county']]);
        echo json_encode(['ok' => true, 'data' => array_column($rows, 'constituency')]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'get_wards' && !empty($_GET['county']) && !empty($_GET['constituency'])) {
    try {
        $rows = db_get_rows("SELECT id, ward, center_lat, center_lng FROM wards WHERE county = ? AND constituency = ? ORDER BY ward ASC", [$_GET['county'], $_GET['constituency']]);
        echo json_encode(['ok' => true, 'data' => $rows]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

echo json_encode(['ok' => false, 'error' => 'Invalid request']);
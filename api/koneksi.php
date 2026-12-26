<?php
// ===== SimISFAL — Koneksi Database =====
// Host/user/password database diatur di api/config.php (satu tempat untuk semua file).
require_once __DIR__ . '/config.php';

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);

if ($conn->connect_error) {
    die(json_encode(['error' => 'Koneksi gagal: ' . $conn->connect_error]));
}

$conn->set_charset('utf8mb4');

// Tambah kolom baru (jaminan, workshop, nama laboran, dst.) otomatis kalau belum ada
require_once __DIR__ . '/migrasi_kolom.php';
pastikanKolomBaru($conn);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE');
header('Access-Control-Allow-Headers: Content-Type');
?>

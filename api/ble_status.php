<?php
/**
 * SiMISFAL - Endpoint penerima status BLE dari ESP32 Scanner
 * -------------------------------------------------------------
 * ESP32 mengirim POST dengan parameter:
 *   - status_ble   : "terdeteksi" atau "tidak_terdeteksi"
 *   - id_komponen  : ID baris komponen yang mau diupdate (OPSIONAL,
 *                    sesuaikan kalau nama kolom id di tabel kamu beda)
 *
 * CATATAN: Sesuaikan nama tabel/kolom di bawah ini dengan struktur
 * tabel `komponen` yang sudah kamu buat di simisfal_db.
 */

header('Content-Type: application/json');

// ---------- KONFIGURASI DATABASE ----------
// Diatur di api/config.php (satu tempat untuk semua file).
require_once __DIR__ . '/config.php';
$db_host = DB_HOST;
$db_user = DB_USER;
$db_pass = DB_PASS;
$db_name = DB_NAME;

// ---------- KONFIGURASI TABEL ----------
$table_name       = "komponen";
$column_status    = "status_ble";
$column_id        = "id";           // primary key tabel komponen (dikonfirmasi dari struktur DB)
$column_updated   = "updated_ble";  // kolom timestamp khusus BLE (dikonfirmasi dari struktur DB)
$default_id       = 6;              // id baris "MiTag Lab Mekatronika" di tabel komponen

// ---------- VALIDASI METHOD ----------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Method tidak diizinkan, gunakan POST."]);
    exit;
}

// ---------- VALIDASI INPUT ----------
$status_ble = isset($_POST['status_ble']) ? trim($_POST['status_ble']) : null;
// Kalau ESP32 tidak mengirim id_komponen, pakai $default_id (baris "MiTag Lab Mekatronika")
$id_komponen = isset($_POST['id_komponen']) ? intval($_POST['id_komponen']) : $default_id;

$allowed_status = ["terdeteksi", "tidak_terdeteksi"];
if (!in_array($status_ble, $allowed_status)) {
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "Parameter status_ble tidak valid. Gunakan 'terdeteksi' atau 'tidak_terdeteksi'."
    ]);
    exit;
}

// ---------- KONEKSI DATABASE ----------
$conn = new mysqli($db_host, $db_user, $db_pass, $db_name);

if ($conn->connect_error) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Koneksi database gagal: " . $conn->connect_error]);
    exit;
}

// ---------- UPDATE STATUS ----------
// Gunakan prepared statement untuk mencegah SQL Injection
if ($id_komponen) {
    // Update baris spesifik berdasarkan id_komponen (kalau ESP32 kirim ID-nya)
    $sql = "UPDATE {$table_name} SET {$column_status} = ?" .
           ($column_updated ? ", {$column_updated} = NOW()" : "") .
           " WHERE {$column_id} = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("si", $status_ble, $id_komponen);
} else {
    // Kalau tidak ada id_komponen, update semua baris yang relevan (SESUAIKAN kondisi WHERE
    // sesuai kebutuhan, misal WHERE jenis_komponen = 'BLE' atau sejenisnya)
    $sql = "UPDATE {$table_name} SET {$column_status} = ?" .
           ($column_updated ? ", {$column_updated} = NOW()" : "");
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("s", $status_ble);
}

if ($stmt->execute()) {
    echo json_encode([
        "success" => true,
        "message" => "Status BLE berhasil diupdate.",
        "status_ble" => $status_ble,
        "rows_affected" => $stmt->affected_rows
    ]);
} else {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Gagal update status: " . $stmt->error]);
}

$stmt->close();
$conn->close();
?>

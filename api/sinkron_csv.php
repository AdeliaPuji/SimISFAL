<?php
/**
 * Menyambungkan database -> CSV utama.
 * Semua data di database yang belum ada di CSV (misalnya data lama sebelum fitur CSV utama dipasang)
 * ditambahkan ke CSV dengan Event = IMPOR. Aman dipanggil berulang kali (tidak membuat duplikat).
 * Dipanggil otomatis saat halaman Laboran (Inventaris / Ruangan) dibuka.
 */
require_once 'koneksi.php';
require_once __DIR__ . '/log_csv.php';

$inv = sinkronLogInventaris($conn);
$rg  = sinkronLogRuangan($conn);
echo json_encode(['sukses' => true, 'inventaris_diimpor' => $inv, 'ruangan_diimpor' => $rg]);
$conn->close();

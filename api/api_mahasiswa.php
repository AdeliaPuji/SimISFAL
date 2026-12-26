<?php
require_once 'koneksi.php';
$action = $_GET['action'] ?? '';

switch ($action) {

  case 'semua':
    $hasil = $conn->query("SELECT * FROM mahasiswa_rfid ORDER BY nama ASC");
    $data = [];
    while ($row = $hasil->fetch_assoc()) $data[] = $row;
    echo json_encode($data);
    break;

  case 'tambah':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['sukses' => false]); exit; }
    $nim      = $conn->real_escape_string($_POST['nim']      ?? '');
    $nama     = $conn->real_escape_string($_POST['nama']     ?? '');
    $kelas    = $conn->real_escape_string($_POST['kelas']    ?? '');
    $semester = $conn->real_escape_string($_POST['semester'] ?? '');
    $email    = $conn->real_escape_string($_POST['email']    ?? '');
    $uid_rfid = $conn->real_escape_string($_POST['uid_rfid'] ?? '');
    if (!$nim || !$nama) { echo json_encode(['sukses' => false, 'pesan' => 'NIM dan nama wajib diisi']); exit; }
    $cek = $conn->query("SELECT id FROM mahasiswa_rfid WHERE nim='$nim'");
    if ($cek->num_rows > 0) { echo json_encode(['sukses' => false, 'pesan' => 'NIM sudah terdaftar!']); exit; }
    $sql = "INSERT INTO mahasiswa_rfid (nim,nama,kelas,semester,email,uid_rfid) VALUES ('$nim','$nama','$kelas','$semester','$email','$uid_rfid')";
    echo $conn->query($sql)
      ? json_encode(['sukses' => true, 'id' => $conn->insert_id])
      : json_encode(['sukses' => false, 'pesan' => $conn->error]);
    break;

  case 'edit':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['sukses' => false]); exit; }
    $id       = intval($_POST['id'] ?? 0);
    $nama     = $conn->real_escape_string($_POST['nama']     ?? '');
    $kelas    = $conn->real_escape_string($_POST['kelas']    ?? '');
    $semester = $conn->real_escape_string($_POST['semester'] ?? '');
    $email    = $conn->real_escape_string($_POST['email']    ?? '');
    $uid_rfid = $conn->real_escape_string($_POST['uid_rfid'] ?? '');
    $aktif    = intval($_POST['aktif'] ?? 1);
    $sql = "UPDATE mahasiswa_rfid SET nama='$nama',kelas='$kelas',semester='$semester',email='$email',uid_rfid='$uid_rfid',aktif=$aktif WHERE id=$id";
    echo json_encode(['sukses' => (bool)$conn->query($sql), 'pesan' => $conn->error]);
    break;

  case 'hapus':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['sukses' => false]); exit; }
    $id = intval($_POST['id'] ?? 0);
    echo json_encode(['sukses' => (bool)$conn->query("DELETE FROM mahasiswa_rfid WHERE id=$id")]);
    break;

  // ===== CEK DATA DIRI (dipakai halaman mahasiswa untuk mengisi form otomatis) =====
  // Sumber data: tabel mahasiswa_rfid (data mahasiswa terdaftar yang dikelola laboran di menu Pengaturan).
  // Data hanya DIBACA di sini -> mahasiswa tidak bisa mengubah data mahasiswa lain lewat form publik.
  case 'cek_data_diri':
    $nim = $conn->real_escape_string($_GET['nim'] ?? '');
    if (!$nim) { echo json_encode(['ditemukan' => false]); exit; }
    $hasil = $conn->query("SELECT nim, nama, kelas, semester, email FROM mahasiswa_rfid WHERE nim='$nim' LIMIT 1");
    echo $hasil && $hasil->num_rows > 0
      ? json_encode(['ditemukan' => true, 'data' => $hasil->fetch_assoc()])
      : json_encode(['ditemukan' => false]);
    break;

  default:
    echo json_encode(['error' => 'Action tidak dikenal']);
}

$conn->close();
?>

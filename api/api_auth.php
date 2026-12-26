<?php
require_once 'koneksi.php';
$action = $_GET['action'] ?? '';

// File simpan password (di luar webroot idealnya, ini untuk kemudahan)
$passFile = __DIR__ . '/laboran_pass.txt';
$defaultPass = '12345678';

function getPassword($passFile, $default) {
  return file_exists($passFile) ? trim(file_get_contents($passFile)) : $default;
}

switch ($action) {

  case 'login':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['sukses' => false]); exit; }
    $password = $_POST['password'] ?? '';
    $savedPass = getPassword($passFile, $defaultPass);
    echo $password === $savedPass
      ? json_encode(['sukses' => true])
      : json_encode(['sukses' => false, 'pesan' => 'Password salah']);
    break;

  case 'ganti_password':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['sukses' => false]); exit; }
    $passwordLama = $_POST['password_lama'] ?? '';
    $passwordBaru = $_POST['password_baru'] ?? '';
    $savedPass = getPassword($passFile, $defaultPass);
    if ($passwordLama !== $savedPass) {
      echo json_encode(['sukses' => false, 'pesan' => 'Password lama salah!']);
    } elseif (strlen($passwordBaru) < 6) {
      echo json_encode(['sukses' => false, 'pesan' => 'Password baru minimal 6 karakter!']);
    } else {
      file_put_contents($passFile, $passwordBaru);
      echo json_encode(['sukses' => true]);
    }
    break;

  default:
    echo json_encode(['error' => 'Action tidak dikenal']);
}

$conn->close();
?>

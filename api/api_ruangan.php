<?php
require_once 'koneksi.php';
require_once __DIR__ . '/log_csv.php';

$action = $_GET['action'] ?? '';

switch ($action) {

  // ===== CEK STATUS (untuk mahasiswa input NIM) =====
  case 'cek_status':
    $nim = $conn->real_escape_string($_GET['nim'] ?? '');
    if (!$nim) { echo json_encode(['ditemukan' => false]); exit; }

    // Ambil permintaan terbaru dari NIM ini hari ini
    $sql = "SELECT ar.*, m.nama, m.kelas, m.semester, m.email
            FROM akses_ruangan ar
            LEFT JOIN mahasiswa_rfid m ON ar.nim = m.nim
            WHERE ar.nim = '$nim'
            AND DATE(ar.waktu_scan) = CURDATE()
            ORDER BY ar.waktu_scan DESC LIMIT 1";
    // (dibiarkan tanpa filter ruangan — mahasiswa mengecek status dirinya sendiri lintas ruangan)
    $hasil = $conn->query($sql);

    if ($hasil && $hasil->num_rows > 0) {
      $data = $hasil->fetch_assoc();
      echo json_encode([
        'ditemukan'   => true,
        'id'          => $data['id'],
        'nim'         => $data['nim'],
        'nama'        => $data['nama'] ?? 'Mahasiswa',
        'kelas'       => $data['kelas'] ?? '-',
        'semester'    => $data['semester'] ?? '-',
        'ruangan'     => $data['ruangan'] ?? 'Lab Mekatronika',
        'arah'        => $data['arah'] ?? 'masuk',
        'waktu_scan'  => $data['waktu_scan'],
        'status'      => $data['status'],        // menunggu / diizinkan / ditolak
        'status_pintu'=> $data['status_pintu'],  // null / terbuka / gagal
        'laboran_verifikator'=> $data['laboran_verifikator'] ?? null, // nama laboran yang mengizinkan (tampil di halaman mahasiswa)
      ]);
    } else {
      echo json_encode(['ditemukan' => false]);
    }
    break;

  // ===== ADA YANG MENUNGGU (untuk badge di menu laboran — hanya arah MASUK) =====
  // Cek di SEMUA ruangan (badge global) supaya laboran tidak melewatkan permintaan di ruangan manapun.
  case 'ada_menunggu':
    $sql = "SELECT COUNT(*) as total FROM akses_ruangan WHERE status = 'menunggu' AND arah = 'masuk' AND DATE(waktu_scan) = CURDATE()";
    $hasil = $conn->query($sql);
    $row = $hasil->fetch_assoc();
    echo json_encode(['ada' => $row['total'] > 0]);
    break;

  // ===== PERMINTAAN MENUNGGU (untuk dashboard laboran — hanya arah MASUK) =====
  case 'permintaan_menunggu':
    $ruangan = $conn->real_escape_string($_GET['ruangan'] ?? '');
    $filterRuangan = $ruangan !== '' ? "AND ar.ruangan = '$ruangan'" : '';
    $sql = "SELECT ar.*, m.nama, m.kelas, m.semester, m.foto_wajah
            FROM akses_ruangan ar
            LEFT JOIN mahasiswa_rfid m ON ar.nim = m.nim
            WHERE ar.status = 'menunggu' AND ar.arah = 'masuk'
            AND DATE(ar.waktu_scan) = CURDATE() $filterRuangan
            ORDER BY ar.waktu_scan ASC LIMIT 1";
    $hasil = $conn->query($sql);
    if ($hasil && $hasil->num_rows > 0) {
      $data = $hasil->fetch_assoc();
      echo json_encode([
        'id'          => $data['id'],
        'nim'         => $data['nim'],
        'nama'        => $data['nama'] ?? 'Mahasiswa',
        'kelas'       => $data['kelas'] ?? '-',
        'semester'    => $data['semester'] ?? '-',
        'waktu_scan'  => $data['waktu_scan'],
        'confidence'  => $data['confidence'] ?? 97,
        'ruangan'     => $data['ruangan'] ?? 'Lab Mekatronika',
        // Foto hasil SCAN barusan (dari webhook Hikvision) - untuk laboran cocokkan visual
        'foto_akses'  => $data['foto_akses'] ?? null,
        // Foto TERDAFTAR mahasiswa ini di sistem (kalau ada) - pembanding
        'foto_wajah'  => $data['foto_wajah'] ?? null,
      ]);
    } else {
      echo json_encode(null);
    }
    break;

  // ===== UPDATE STATUS (laboran approve/tolak) =====
  // Nama laboran yang memverifikasi WAJIB diisi, baik untuk 'diizinkan' maupun 'ditolak' (tampil ke mahasiswa & dicatat di log).
  case 'update_status':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['sukses' => false]); exit; }
    $id     = intval($_POST['id'] ?? 0);
    $status = $conn->real_escape_string($_POST['status'] ?? '');
    $laboranMentah = trim((string)($_POST['laboran'] ?? ''));
    $laboranMentah = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $laboranMentah);

    if (!$id || !in_array($status, ['diizinkan', 'ditolak'])) {
      echo json_encode(['sukses' => false, 'pesan' => 'Parameter tidak valid']);
      exit;
    }
    // Nama laboran WAJIB untuk keputusan apa pun (izinkan maupun tolak)
    if ($laboranMentah === '' || mb_strlen($laboranMentah) > 100) {
      echo json_encode(['sukses' => false, 'pesan' => 'Nama laboran yang memverifikasi wajib diisi']);
      exit;
    }
    $laboranSql = "'" . $conn->real_escape_string($laboranMentah) . "'";

    // Syarat status masih 'menunggu' mencegah dua orang menimpa keputusan satu sama lain (web vs Telegram)
    $sql = "UPDATE akses_ruangan SET status='$status', laboran_verifikator=$laboranSql, waktu_respons=NOW() WHERE id=$id AND status='menunggu'";
    if ($conn->query($sql)) {
      if ($conn->affected_rows < 1) {
        echo json_encode(['sukses' => false, 'pesan' => 'Permintaan ini sudah diproses (mungkin lewat Telegram)']);
        break;
      }
      catatLogRuangan($conn, $id, 'RESPONS'); // masuk ke CSV utama
      echo json_encode(['sukses' => true]);
    } else {
      echo json_encode(['sukses' => false, 'pesan' => $conn->error]);
    }
    break;

  // ===== UPDATE STATUS PINTU (setelah ESP32 merespons) =====
  case 'update_pintu':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['sukses' => false]); exit; }
    $id    = intval($_POST['id'] ?? 0);
    $pintu = $conn->real_escape_string($_POST['status_pintu'] ?? '');

    if (!$id || !in_array($pintu, ['terbuka', 'gagal', 'terkunci'])) {
      echo json_encode(['sukses' => false]);
      exit;
    }

    $sql = "UPDATE akses_ruangan SET status_pintu='$pintu' WHERE id=$id";
    $ok = $conn->query($sql);

    // Kalau pintu berhasil terbuka, update posisi mahasiswa (dalam/luar)
    // supaya scan berikutnya dari NIM yang sama ditentukan arahnya dengan benar.
    if ($ok && $pintu === 'terbuka') {
      $row = $conn->query("SELECT nim, arah FROM akses_ruangan WHERE id=$id")->fetch_assoc();
      if ($row) {
        $posisiBaru = ($row['arah'] === 'masuk') ? 'dalam' : 'luar';
        $nimEsc = $conn->real_escape_string($row['nim']);
        $conn->query("UPDATE mahasiswa_rfid SET status_ruangan='$posisiBaru' WHERE nim='$nimEsc'");
      }
    }

    if ($ok) catatLogRuangan($conn, $id, 'PINTU'); // masuk ke CSV utama
    echo json_encode(['sukses' => $ok]);
    break;

  // ===== LOG PER TANGGAL (default: hari ini; ?tanggal=YYYY-MM-DD untuk hari lain) =====
  case 'log_hari_ini':
    $tglReq  = $_GET['tanggal'] ?? '';
    $tglSql  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglReq) ? "'" . $conn->real_escape_string($tglReq) . "'" : 'CURDATE()';
    // ?tanggal=semua -> seluruh log (tanpa filter tanggal)
    $kondisiTgl = ($tglReq === 'semua') ? '1=1' : "DATE(ar.waktu_scan) = $tglSql";
    $ruangan = $conn->real_escape_string($_GET['ruangan'] ?? '');
    $filterRuangan = $ruangan !== '' ? "AND ar.ruangan = '$ruangan'" : '';
    // Diurutkan dari yang paling lama supaya scan KELUAR bisa dipasangkan dengan scan MASUK sebelumnya
    $sql = "SELECT ar.id, ar.nim, ar.arah, ar.status, ar.status_pintu, ar.waktu_scan, ar.waktu_respons, ar.ruangan, ar.laboran_verifikator,
                   m.nama, m.kelas, m.semester
            FROM akses_ruangan ar
            LEFT JOIN mahasiswa_rfid m ON ar.nim = m.nim
            WHERE $kondisiTgl $filterRuangan
            ORDER BY ar.waktu_scan ASC, ar.id ASC";
    $hasil = $conn->query($sql);

    // Satu baris = satu kunjungan: scan KELUAR digabung ke scan MASUK (yang diizinkan)
    // milik NIM & ruangan yang sama, lalu hasilnya ditampilkan di kolom waktu_keluar.
    $baris = [];
    $masukBelumKeluar = [];
    while ($row = $hasil->fetch_assoc()) {
      $row['waktu_keluar'] = null;
      $kunci = $row['nim'] . '|' . $row['ruangan'];

      if (($row['arah'] ?? 'masuk') === 'keluar') {
        if (!empty($masukBelumKeluar[$kunci])) {
          $idx = array_pop($masukBelumKeluar[$kunci]);   // scan masuk terakhir yang belum punya keluar
          $baris[$idx]['waktu_keluar'] = $row['waktu_scan'];
          continue;
        }
        // keluar tanpa pasangan masuk hari ini -> tetap ditampilkan sebagai baris sendiri
        $row['waktu_keluar'] = $row['waktu_scan'];
        $baris[] = $row;
        continue;
      }

      $baris[] = $row;
      if ($row['status'] === 'diizinkan') {
        $masukBelumKeluar[$kunci][] = count($baris) - 1;
      }
    }
    echo json_encode(array_reverse($baris));
    break;

  // ===== TAMBAH PERMINTAAN (dipanggil oleh hardware/ESP32 setelah RFID+face ok) =====
  case 'tambah':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['sukses' => false]); exit; }
    $nim        = $conn->real_escape_string($_POST['nim'] ?? '');
    $ruangan    = $conn->real_escape_string($_POST['ruangan'] ?? 'Lab Mekatronika');
    $confidence = intval($_POST['confidence'] ?? 97);

    if (!$nim) { echo json_encode(['sukses' => false, 'pesan' => 'NIM wajib diisi']); exit; }

    $sql = "INSERT INTO akses_ruangan (nim, ruangan, confidence, status, status_pintu, waktu_scan)
            VALUES ('$nim', '$ruangan', $confidence, 'menunggu', NULL, NOW())";
    if ($conn->query($sql)) {
      $idBaru = $conn->insert_id;
      catatLogRuangan($conn, $idBaru, 'SCAN'); // masuk ke CSV utama
      echo json_encode(['sukses' => true, 'id' => $idBaru]);
    } else {
      echo json_encode(['sukses' => false, 'pesan' => $conn->error]);
    }
    break;

  // ===== DAFTAR RUANGAN (untuk dropdown pilih ruangan & kelola ruangan) =====
  case 'daftar_ruangan':
    $sql = "SELECT r.*,
              (SELECT COUNT(*) FROM akses_ruangan ar WHERE ar.ruangan = r.nama AND ar.status='menunggu' AND ar.arah='masuk' AND DATE(ar.waktu_scan) = CURDATE()) AS jumlah_menunggu
            FROM ruangan r ORDER BY r.nama ASC";
    $hasil = $conn->query($sql);
    $data = [];
    while ($row = $hasil->fetch_assoc()) $data[] = $row;
    echo json_encode($data);
    break;

  // ===== TAMBAH RUANGAN =====
  case 'tambah_ruangan':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['sukses' => false]); exit; }
    $nama      = $conn->real_escape_string(trim($_POST['nama'] ?? ''));
    $lantai    = $conn->real_escape_string(trim($_POST['lantai'] ?? ''));
    $kapasitas = intval($_POST['kapasitas'] ?? 0);
    $esp32_ip  = $conn->real_escape_string(trim($_POST['esp32_ip'] ?? ''));

    if (!$nama) { echo json_encode(['sukses' => false, 'pesan' => 'Nama ruangan wajib diisi']); exit; }
    $cek = $conn->query("SELECT id FROM ruangan WHERE nama='$nama'");
    if ($cek->num_rows > 0) { echo json_encode(['sukses' => false, 'pesan' => 'Ruangan dengan nama ini sudah ada!']); exit; }

    $sql = "INSERT INTO ruangan (nama, lantai, kapasitas, esp32_ip) VALUES ('$nama','$lantai',$kapasitas,'$esp32_ip')";
    echo $conn->query($sql)
      ? json_encode(['sukses' => true, 'id' => $conn->insert_id])
      : json_encode(['sukses' => false, 'pesan' => $conn->error]);
    break;

  // ===== EDIT RUANGAN =====
  case 'edit_ruangan':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['sukses' => false]); exit; }
    $id        = intval($_POST['id'] ?? 0);
    $nama      = $conn->real_escape_string(trim($_POST['nama'] ?? ''));
    $lantai    = $conn->real_escape_string(trim($_POST['lantai'] ?? ''));
    $kapasitas = intval($_POST['kapasitas'] ?? 0);
    $esp32_ip  = $conn->real_escape_string(trim($_POST['esp32_ip'] ?? ''));
    $status    = $conn->real_escape_string($_POST['status'] ?? 'buka');

    if (!$id || !$nama) { echo json_encode(['sukses' => false, 'pesan' => 'Data tidak lengkap']); exit; }
    $sql = "UPDATE ruangan SET nama='$nama', lantai='$lantai', kapasitas=$kapasitas, esp32_ip='$esp32_ip', status='$status' WHERE id=$id";
    echo $conn->query($sql)
      ? json_encode(['sukses' => true])
      : json_encode(['sukses' => false, 'pesan' => $conn->error]);
    break;

  // ===== HAPUS RUANGAN =====
  case 'hapus_ruangan':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['sukses' => false]); exit; }
    $id = intval($_POST['id'] ?? 0);
    echo json_encode(['sukses' => (bool)$conn->query("DELETE FROM ruangan WHERE id=$id")]);
    break;

  // ===== HAPUS SEMUA LOG AKSES (untuk ruangan yang dipilih, atau semua kalau parameter ruangan kosong) =====
  case 'hapus_semua':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['sukses' => false]); exit; }
    $ruangan = $conn->real_escape_string($_POST['ruangan'] ?? '');
    $where = $ruangan !== '' ? "WHERE ruangan = '$ruangan'" : '';
    catatHapusRuangan($conn, $ruangan); // arsipkan ke CSV utama sebelum dihapus
    if ($conn->query("DELETE FROM akses_ruangan $where")) {
      if ($where === '') $conn->query("ALTER TABLE akses_ruangan AUTO_INCREMENT = 1");
      echo json_encode(['sukses' => true]);
    } else {
      echo json_encode(['sukses' => false, 'pesan' => $conn->error]);
    }
    break;

  default:
    echo json_encode(['error' => 'Action tidak dikenal']);
}

$conn->close();
?>

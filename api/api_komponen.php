<?php
require_once 'koneksi.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

switch ($method) {
    case 'GET':
               if ($action === 'semua') {
            // Ambil semua komponen
            $result = $conn->query("SELECT * FROM komponen ORDER BY id ASC");
            $data = [];
            while ($row = $result->fetch_assoc()) {
                $data[] = $row;
            }
            echo json_encode($data);

        } elseif ($action === 'tersedia') {
            // Ambil komponen yang masih tersedia (belum semua dipinjam)
            $sql = "SELECT k.*, 
                    k.jumlah - COALESCE((SELECT COUNT(*) FROM peminjaman p WHERE p.komponen = k.nama AND p.status = 'Dipinjam'), 0) AS sisa
                    FROM komponen k
                    HAVING sisa > 0
                    ORDER BY k.nama ASC";
            $result = $conn->query($sql);
            $data = [];
            while ($row = $result->fetch_assoc()) {
                $data[] = $row;
            }
            echo json_encode($data);

        } elseif ($action === 'dipinjam') {
            // Ambil komponen yang sedang dipinjam oleh NIM tertentu (untuk form pengembalian),
            // lengkap dengan JUMLAH unit yang sedang dipegang (satu baris peminjaman = satu unit)
            $nim = $conn->real_escape_string(trim($_GET['nim'] ?? ''));
            $sql = "SELECT komponen AS nama, COUNT(*) AS jumlah FROM peminjaman
                    WHERE status = 'Dipinjam' AND TRIM(nim) = '$nim'
                    GROUP BY komponen
                    ORDER BY komponen ASC";
            $result = $conn->query($sql);
            $data = [];
            while ($row = $result->fetch_assoc()) {
                $data[] = $row;
            }
            echo json_encode($data);
        }
        break;

    case 'POST':
        if ($action === 'tambah') {
            // Tambah komponen baru
            $nama = $conn->real_escape_string($_POST['nama'] ?? '');
            $jumlah = (int)($_POST['jumlah'] ?? 1);
            $ble_link = $conn->real_escape_string($_POST['ble_link'] ?? '');
            $keterangan = $conn->real_escape_string($_POST['keterangan'] ?? '');

            // Cek duplikat
            $cek = $conn->query("SELECT id FROM komponen WHERE nama='$nama'");
            if ($cek->num_rows > 0) {
                echo json_encode(['sukses' => false, 'pesan' => 'Komponen dengan nama ini sudah ada!']);
                break;
            }

            $sql = "INSERT INTO komponen (nama, jumlah, ble_link, keterangan) VALUES ('$nama', $jumlah, '$ble_link', '$keterangan')";
            if ($conn->query($sql)) {
                echo json_encode(['sukses' => true, 'pesan' => 'Komponen berhasil ditambahkan', 'id' => $conn->insert_id]);
            } else {
                echo json_encode(['sukses' => false, 'pesan' => 'Gagal: ' . $conn->error]);
            }

        } elseif ($action === 'edit') {
            // Edit komponen
            $id = (int)($_POST['id'] ?? 0);
            $nama = $conn->real_escape_string($_POST['nama'] ?? '');
            $jumlah = (int)($_POST['jumlah'] ?? 1);
            $ble_link = $conn->real_escape_string($_POST['ble_link'] ?? '');
            $keterangan = $conn->real_escape_string($_POST['keterangan'] ?? '');

            $sql = "UPDATE komponen SET nama='$nama', jumlah=$jumlah, ble_link='$ble_link', keterangan='$keterangan' WHERE id=$id";
            if ($conn->query($sql)) {
                echo json_encode(['sukses' => true, 'pesan' => 'Komponen berhasil diupdate']);
            } else {
                echo json_encode(['sukses' => false, 'pesan' => 'Gagal: ' . $conn->error]);
            }

        } elseif ($action === 'hapus') {
            // Hapus komponen
            $id = (int)($_POST['id'] ?? 0);

            // Cek apakah komponen sedang dipinjam
            $namaKomponen = $conn->query("SELECT nama FROM komponen WHERE id=$id")->fetch_assoc()['nama'] ?? '';
            $cekPinjam = $conn->query("SELECT COUNT(*) as total FROM peminjaman WHERE komponen='$namaKomponen' AND status='Dipinjam'")->fetch_assoc()['total'];

            if ($cekPinjam > 0) {
                echo json_encode(['sukses' => false, 'pesan' => 'Komponen sedang dipinjam, tidak bisa dihapus!']);
                break;
            }

            if ($conn->query("DELETE FROM komponen WHERE id=$id")) {
                echo json_encode(['sukses' => true, 'pesan' => 'Komponen berhasil dihapus']);
            } else {
                echo json_encode(['sukses' => false, 'pesan' => 'Gagal: ' . $conn->error]);
            }
        }
        break;
}

$conn->close();
?>

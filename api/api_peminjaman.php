<?php
require_once 'koneksi.php';
require_once __DIR__ . '/log_csv.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// Path folder uploads (relatif dari api/)
$uploadDir = __DIR__ . '/../uploads/';

// Batas ukuran foto upload: 1 MB
const MAKS_FOTO_BYTE = 1048576;

/** Validasi foto: wajib ada, gambar asli (JPG/PNG/WEBP), maksimal 1 MB. Mengembalikan pesan error atau '' kalau OK. */
function cekFoto($fileKey, $label) {
    if (!isset($_FILES[$fileKey]) || $_FILES[$fileKey]['error'] === UPLOAD_ERR_NO_FILE) {
        return "$label wajib diupload";
    }
    $f = $_FILES[$fileKey];
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
        return "$label terlalu besar. Maksimal 1 MB";
    }
    if ($f['error'] !== UPLOAD_ERR_OK) {
        return "$label gagal diupload (kode " . (int)$f['error'] . ")";
    }
    if ($f['size'] > MAKS_FOTO_BYTE) {
        return "$label terlalu besar (" . round($f['size'] / 1048576, 2) . " MB). Maksimal 1 MB";
    }
    $info = @getimagesize($f['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        return "$label harus berupa gambar JPG, PNG, atau WEBP";
    }
    return '';
}

function simpanFoto($fileKey, $uploadDir) {
    if (!isset($_FILES[$fileKey]) || $_FILES[$fileKey]['error'] !== 0) return '';
    $info = @getimagesize($_FILES[$fileKey]['tmp_name']);
    $ekstensi = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    $ext  = $info ? ($ekstensi[$info[2]] ?? 'jpg') : 'jpg';   // ekstensi ditentukan dari isi file, bukan nama file
    $name = uniqid('foto_') . '.' . $ext;
    $dest = $uploadDir . $name;
    if (move_uploaded_file($_FILES[$fileKey]['tmp_name'], $dest)) {
        return '../uploads/' . $name; // path relatif dari halaman HTML
    }
    return '';
}

// Pilihan jaminan yang diterima
const DAFTAR_JAMINAN = ['KTP', 'KTM', 'SIM'];

// Batas jumlah unit satu jenis komponen dalam SATU pengajuan (pengaman salah ketik)
const MAKS_UNIT_PINJAM = 20;

switch ($method) {
    case 'GET':
        if ($action === 'semua') {
            // Opsional ?tanggal=YYYY-MM-DD -> log pada tanggal itu (dipinjam ATAU dikembalikan di tanggal tsb)
            $tgl = $_GET['tanggal'] ?? '';
            $where = '';
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
                $t = $conn->real_escape_string($tgl);
                $where = "WHERE tanggal = '$t' OR DATE(waktu_kembali) = '$t'";
            }
            $result = $conn->query("SELECT * FROM peminjaman $where ORDER BY id DESC");
            $data = [];
            while ($row = $result->fetch_assoc()) { $data[] = $row; }
            echo json_encode($data);

        } elseif ($action === 'riwayat') {
            // Riwayat peminjaman satu mahasiswa (berdasarkan NIM), terbaru dulu
            $nim = $conn->real_escape_string(trim($_GET['nim'] ?? ''));
            $data = [];
            if ($nim !== '') {
                $result = $conn->query("SELECT id, komponen, tujuan, pembimbing, tanggal, hari, status, jaminan, workshop, kondisi_pinjam, keterangan_pinjam, laboran_pinjam, laboran_kembali, kondisi, keterangan_kondisi, waktu_pinjam, waktu_kembali FROM peminjaman WHERE nim = '$nim' ORDER BY id DESC");
                while ($row = $result->fetch_assoc()) { $data[] = $row; }
            }
            echo json_encode($data);

        }
        break;

    case 'POST':
        // Upload melebihi batas PHP (post_max_size) -> $_POST & $_FILES kosong sama sekali
        if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            echo json_encode(['sukses' => false, 'pesan' => 'Ukuran foto terlalu besar. Maksimal 1 MB']);
            break;
        }
        if ($action === 'pinjam') {
            $nama     = $conn->real_escape_string($_POST['nama']     ?? '');
            $nim      = $conn->real_escape_string($_POST['nim']      ?? '');
            $kelas    = $conn->real_escape_string($_POST['kelas']    ?? '');
            $semester = $conn->real_escape_string($_POST['semester'] ?? '');
            $email    = $conn->real_escape_string($_POST['email']    ?? '');
            $hari     = $conn->real_escape_string($_POST['hari']     ?? '');
            $tanggal  = $conn->real_escape_string($_POST['tanggal']  ?? '');
            // Komponen bisa 1 (string) atau banyak (komponen[])
            $komponenInput = $_POST['komponen'] ?? [];
            if (!is_array($komponenInput)) $komponenInput = [$komponenInput];
            $daftarKomponen = [];
            foreach ($komponenInput as $k) {
                $k = trim((string)$k);
                if ($k !== '' && !in_array($k, $daftarKomponen, true)) $daftarKomponen[] = $k;
            }
            // Jumlah unit per komponen: JSON {"ESP 32":3,"Kabel USB B":1}. Tidak dikirim -> 1 unit.
            // Di database tetap SATU BARIS PER UNIT, jadi stok, kondisi, dan pengembalian tiap unit tetap terpisah.
            $jumlahPerKomp = [];
            $decJ = json_decode((string)($_POST['jumlah_items'] ?? ''), true);
            foreach ($daftarKomponen as $k) {
                $jumlahPerKomp[$k] = is_array($decJ) ? (int)($decJ[$k] ?? 1) : 1;
            }
            $tujuan   = $conn->real_escape_string($_POST['tujuan']   ?? '');
            $pembimbing = $conn->real_escape_string($_POST['pembimbing'] ?? '');

            // ----- Field baru: jaminan, workshop, laboran bertugas, kondisi komponen -----
            $jaminanMentah  = trim((string)($_POST['jaminan'] ?? ''));
            $workshopMentah = trim((string)($_POST['workshop'] ?? ''));
            $laboranMentah  = trim((string)($_POST['laboran'] ?? ''));
            $jaminan  = $conn->real_escape_string($jaminanMentah);
            $workshop = $conn->real_escape_string($workshopMentah);
            $laboran  = $conn->real_escape_string($laboranMentah);

            // kondisi_items = JSON [{"komponen":"ESP 32","kondisi":"Oke|Tidak Oke","keterangan":"..."}]
            $kondisiPerKomp = [];
            $decK = json_decode((string)($_POST['kondisi_items'] ?? ''), true);
            if (is_array($decK)) {
                foreach ($decK as $it) {
                    $kn = trim((string)($it['komponen'] ?? ''));
                    if ($kn !== '') $kondisiPerKomp[$kn] = ['kondisi' => (string)($it['kondisi'] ?? ''), 'ket' => trim((string)($it['keterangan'] ?? ''))];
                }
            }

            if (!$nama || !$nim || empty($daftarKomponen)) {
                echo json_encode(['sukses' => false, 'pesan' => 'Data tidak lengkap']);
                break;
            }
            if (!in_array($jaminanMentah, DAFTAR_JAMINAN, true)) {
                echo json_encode(['sukses' => false, 'pesan' => 'Jaminan wajib dipilih (KTP, KTM, atau SIM)']);
                break;
            }
            if ($workshopMentah === '') {
                echo json_encode(['sukses' => false, 'pesan' => 'Workshop yang digunakan wajib diisi']);
                break;
            }
            if ($laboranMentah === '' || mb_strlen($laboranMentah) > 100) {
                echo json_encode(['sukses' => false, 'pesan' => 'Nama laboran yang bertugas wajib diisi']);
                break;
            }
            $kondisiBermasalah = '';
            foreach ($daftarKomponen as $k) {
                $kd = $kondisiPerKomp[$k]['kondisi'] ?? '';
                if (!in_array($kd, ['Oke', 'Tidak Oke'], true)) { $kondisiBermasalah = "Kondisi komponen \"$k\" wajib dipilih (Oke / Rusak)"; break; }
                if ($kd === 'Tidak Oke' && ($kondisiPerKomp[$k]['ket'] ?? '') === '') { $kondisiBermasalah = "Isi keterangan kerusakan untuk \"$k\""; break; }
            }
            if ($kondisiBermasalah !== '') {
                echo json_encode(['sukses' => false, 'pesan' => $kondisiBermasalah]);
                break;
            }
            foreach ($daftarKomponen as $k) {
                if ($jumlahPerKomp[$k] < 1 || $jumlahPerKomp[$k] > MAKS_UNIT_PINJAM) {
                    echo json_encode(['sukses' => false, 'pesan' => 'Jumlah "' . $k . '" harus antara 1 sampai ' . MAKS_UNIT_PINJAM . ' unit']);
                    break 2;
                }
            }
            $errFoto = cekFoto('foto', 'Foto komponen');
            if ($errFoto !== '') {
                echo json_encode(['sukses' => false, 'pesan' => $errFoto]);
                break;
            }

            // Cek stok SEMUA komponen dulu (kalau ada yang kurang, tidak ada yang disimpan)
            $pesanStok = '';
            foreach ($daftarKomponen as $k) {
                $namaKomp = $conn->real_escape_string($k);
                $jumlah   = (int)($conn->query("SELECT jumlah FROM komponen WHERE nama='$namaKomp'")->fetch_assoc()['jumlah'] ?? 0);
                $dipinjam = (int)($conn->query("SELECT COUNT(*) as c FROM peminjaman WHERE komponen='$namaKomp' AND status='Dipinjam'")->fetch_assoc()['c']);
                $sisa     = max(0, $jumlah - $dipinjam);
                if ($sisa <= 0) {
                    $pesanStok = 'Stok komponen "' . $k . '" habis / semua sedang dipinjam';
                    break;
                }
                if ($jumlahPerKomp[$k] > $sisa) {
                    $pesanStok = 'Stok komponen "' . $k . '" tidak cukup: sisa ' . $sisa . ' unit, kamu meminta ' . $jumlahPerKomp[$k] . ' unit';
                    break;
                }
            }
            if ($pesanStok !== '') {
                echo json_encode(['sukses' => false, 'pesan' => $pesanStok]);
                break;
            }

            // Foto disimpan sekali, dipakai untuk semua komponen dalam pengajuan ini
            $foto = simpanFoto('foto', $uploadDir);

            // Satu baris per UNIT (3 unit ESP 32 = 3 baris), supaya pengembalian & stok tetap akurat per unit
            $conn->begin_transaction();
            $ids = [];
            $errInsert = '';
            foreach ($daftarKomponen as $k) {
                $komponen = $conn->real_escape_string($k);
                $kondPinjam = $conn->real_escape_string($kondisiPerKomp[$k]['kondisi']);
                $ketPinjam  = $conn->real_escape_string($kondisiPerKomp[$k]['kondisi'] === 'Tidak Oke' ? $kondisiPerKomp[$k]['ket'] : '-');
                $sql = "INSERT INTO peminjaman (nama, nim, kelas, semester, email, hari, tanggal, komponen, tujuan, pembimbing, jaminan, workshop, kondisi_pinjam, keterangan_pinjam, laboran_pinjam, foto, status, waktu_pinjam)
                        VALUES ('$nama','$nim','$kelas','$semester','$email','$hari','$tanggal','$komponen','$tujuan','$pembimbing','$jaminan','$workshop','$kondPinjam','$ketPinjam','$laboran','$foto','Dipinjam',NOW())";
                for ($u = 0; $u < $jumlahPerKomp[$k]; $u++) {
                    if ($conn->query($sql)) {
                        $ids[] = $conn->insert_id;
                    } else {
                        $errInsert = $conn->error;
                        break 2;   // keluar dari kedua perulangan -> rollback
                    }
                }
            }
            if ($errInsert === '') {
                $conn->commit();
                catatLogInventaris($conn, $ids, 'PINJAM'); // masuk ke CSV utama
                echo json_encode(['sukses' => true, 'id' => $ids[0], 'ids' => $ids, 'jumlah_unit' => count($ids)]);
            } else {
                $conn->rollback();
                echo json_encode(['sukses' => false, 'pesan' => $errInsert]);
            }

        } elseif ($action === 'kembali') {
            $nim = $conn->real_escape_string(trim($_POST['nim'] ?? ''));

            // Bisa 1 atau BANYAK komponen sekaligus. Format baru: items = JSON
            // [{"komponen":"ESP 32","kondisi":"Oke","keterangan":"-"}, ...]
            // Format lama (komponen + kondisi + keterangan tunggal) tetap didukung.
            $items = [];
            if (!empty($_POST['items'])) {
                $dec = json_decode($_POST['items'], true);
                if (is_array($dec)) $items = $dec;
            } elseif (!empty($_POST['komponen'])) {
                $items[] = [
                    'komponen'   => $_POST['komponen'],
                    'kondisi'    => $_POST['kondisi'] ?? '',
                    'keterangan' => $_POST['keterangan'] ?? '-',
                ];
            }

            if (!$nim || empty($items)) {
                echo json_encode(['sukses' => false, 'pesan' => 'Pilih minimal 1 komponen yang dikembalikan']);
                break;
            }
            foreach ($items as $it) {
                $kd = $it['kondisi'] ?? '';
                if (!in_array($kd, ['Oke', 'Tidak Oke'], true)) {
                    echo json_encode(['sukses' => false, 'pesan' => 'Kondisi tiap komponen wajib dipilih']);
                    break 2;
                }
            }
            $laboranKembaliMentah = trim((string)($_POST['laboran'] ?? ''));
            if ($laboranKembaliMentah === '' || mb_strlen($laboranKembaliMentah) > 100) {
                echo json_encode(['sukses' => false, 'pesan' => 'Nama laboran yang bertugas wajib diisi']);
                break;
            }
            $laboranKembali = $conn->real_escape_string($laboranKembaliMentah);
            $errFotoK = cekFoto('foto', 'Foto barang dikembalikan');
            if ($errFotoK !== '') {
                echo json_encode(['sukses' => false, 'pesan' => $errFotoK]);
                break;
            }

            // Cek dulu SEMUA komponen memang sedang dipinjam NIM ini (kalau ada yang tidak, batalkan semuanya)
            $idTarget = [];
            $dipakai  = [];
            foreach ($items as $it) {
                $namaItem = trim((string)($it['komponen'] ?? ''));
                $k   = $conn->real_escape_string($namaItem);
                $qty = max(1, (int)($it['jumlah'] ?? 1));   // berapa unit komponen ini yang dikembalikan sekarang
                $cek = $conn->query("SELECT id FROM peminjaman WHERE nim='$nim' AND komponen='$k' AND status='Dipinjam' ORDER BY id ASC LIMIT $qty");
                $idUnit = [];
                while ($cek && ($row = $cek->fetch_assoc())) {
                    if (!in_array($row['id'], $dipakai)) $idUnit[] = (int)$row['id'];
                }
                if (count($idUnit) < $qty) {
                    echo json_encode(['sukses' => false, 'pesan' => 'Data peminjaman "' . $namaItem . '" tidak ditemukan atau jumlahnya kurang dari ' . $qty . ' unit. Pastikan NIM dan komponen benar.']);
                    break 2;
                }
                foreach ($idUnit as $idU) {
                    $dipakai[] = $idU;
                    $idTarget[] = ['id' => $idU, 'kondisi' => $it['kondisi'], 'ket' => trim((string)($it['keterangan'] ?? '')) ?: '-'];
                }
            }

            // Foto disimpan sekali, dipakai untuk semua komponen yang dikembalikan bersamaan
            $foto_kembali = $conn->real_escape_string(simpanFoto('foto', $uploadDir));

            $conn->begin_transaction();
            $gagal = '';
            foreach ($idTarget as $t) {
                $kd  = $conn->real_escape_string($t['kondisi']);
                $ket = $conn->real_escape_string($t['ket']);
                $sql = "UPDATE peminjaman SET status='Dikembalikan', kondisi='$kd',
                        keterangan_kondisi='$ket', foto_kembali='$foto_kembali', laboran_kembali='$laboranKembali', waktu_kembali=NOW()
                        WHERE id={$t['id']}";
                if (!$conn->query($sql)) { $gagal = $conn->error; break; }
            }
            if ($gagal === '') {
                $conn->commit();
                catatLogInventaris($conn, array_column($idTarget, 'id'), 'KEMBALI'); // masuk ke CSV utama
                echo json_encode(['sukses' => true, 'jumlah' => count($idTarget)]);
            } else {
                $conn->rollback();
                echo json_encode(['sukses' => false, 'pesan' => $gagal]);
            }

        } elseif ($action === 'hapus_semua') {
            catatHapusInventaris($conn); // arsipkan ke CSV utama sebelum dihapus
            if ($conn->query("DELETE FROM peminjaman")) {
                $conn->query("ALTER TABLE peminjaman AUTO_INCREMENT = 1");
                echo json_encode(['sukses' => true]);
            } else {
                echo json_encode(['sukses' => false, 'pesan' => $conn->error]);
            }
        }
        break;
}

$conn->close();
?>

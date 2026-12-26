<?php
/**
 * webhook.php - Versi 8 (validasi ketat: wajib Check In/Check Out eksplisit)
 *
 * Sistem ini pakai MULTIPLE AUTHENTICATION + konfirmasi arah eksplisit dari device.
 * Data HANYA disimpan ke database kalau MEMENUHI KEDUANYA:
 *   1. Wajah berhasil diverifikasi (mask bukan "unknown" - bukan "Waktu Habis"/timeout)
 *   2. Device secara eksplisit konfirmasi "Check In" atau "Check Out" (attendanceStatus)
 *
 * Kalau salah satu syarat di atas tidak terpenuhi, event DITOLAK sepenuhnya -
 * tidak masuk ke akses_ruangan, tidak memicu notifikasi apapun ke laboran.
 * Detail penolakan dicatat di gagal_verifikasi_wajah.txt untuk arsip/debugging.
 *
 * PRASYARAT DI DEVICE: fitur "Attendance Status" (Check In/Check Out) harus
 * sudah diaktifkan di Configuration -> Access Control -> Authentication Settings
 * (atau menu Time Attendance), supaya device benar-benar mengirim attendanceStatus
 * yang valid (bukan selalu "undefined").
 *
 * PENTING - Sebelum pakai file ini, pastikan sudah jalankan di HeidiSQL:
 *   ALTER TABLE akses_ruangan
 *     ADD COLUMN arah ENUM('masuk','keluar') NOT NULL DEFAULT 'masuk' AFTER ruangan;
 *   (dan tabel 'ruangan' sudah dibuat, lihat riwayat chat sebelumnya)
 */

// ================== KONFIGURASI DATABASE ==================
$dbHost = 'localhost';
$dbUser = 'root';
$dbPass = '';
$dbName = 'simisfal_db';

// ================== NOTIFIKASI TELEGRAM ==================
require_once __DIR__ . '/telegram.php';
require_once __DIR__ . '/api/log_csv.php';

// Balas device Hikvision DULUAN, baru lanjut kerja berat (kirim Telegram dsb).
// Kalau device menunggu terlalu lama, dia menganggap gagal lalu MENGIRIM ULANG event
// yang sama -> muncul permintaan dobel di dashboard & notifikasi Telegram dobel.
set_time_limit(60);
function balasDeviceDuluan($teks) {
    ignore_user_abort(true);
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Connection: close');
    header('Content-Length: ' . strlen($teks));
    echo $teks;
    flush();
    if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
}

// ================== KONFIGURASI FOLDER FOTO ==================
$fotoFolder = __DIR__ . '/foto_akses/';
if (!is_dir($fotoFolder)) {
    mkdir($fotoFolder, 0777, true);
}

// ================== LOG MENTAH (untuk debugging) ==================
$timestamp = date('Y-m-d H:i:s');
file_put_contents(
    __DIR__ . '/webhook_log.txt',
    "===== $timestamp =====\n" . print_r($_POST, true) . "\n\n",
    FILE_APPEND
);
file_put_contents(
    __DIR__ . '/debug_files.txt',
    "===== $timestamp =====\n" . print_r($_FILES, true) . "\n\n",
    FILE_APPEND
);

// ================== AMBIL & PARSE DATA EVENT ==================
if (!isset($_POST['event_log'])) {
    http_response_code(400);
    echo "No event_log field found";
    exit;
}

$eventData = json_decode($_POST['event_log'], true);
if ($eventData === null) {
    http_response_code(400);
    echo "Invalid JSON";
    exit;
}

if (($eventData['eventType'] ?? '') !== 'AccessControllerEvent') {
    http_response_code(200);
    echo "Event type diabaikan (bukan AccessControllerEvent)";
    exit;
}

$ace = $eventData['AccessControllerEvent'] ?? [];
$cardNo = $ace['cardNo'] ?? null;

if (empty($cardNo)) {
    http_response_code(200);
    echo "Tidak ada cardNo pada event ini (mungkin event invalid, bukan swipe berhasil)";
    exit;
}

// ================== VALIDASI: WAJAH WAJIB BERHASIL DIVERIFIKASI ==================
// Kalau mask masih "unknown", artinya analisis wajah tidak selesai (device
// biasanya nampilin "Waktu Habis" di layar). Kartu boleh saja sudah kebaca,
// tapi karena sistem ini pakai multiple authentication (kartu DAN wajah wajib
// berhasil), event seperti ini kita tolak - tidak disimpan ke akses_ruangan.
$maskStatus = $ace['mask'] ?? 'unknown';

if ($maskStatus === 'unknown') {
    file_put_contents(
        __DIR__ . '/gagal_verifikasi_wajah.txt',
        "===== $timestamp ===== cardNo: $cardNo | mask: $maskStatus | ditolak (verifikasi wajah gagal/timeout)\n",
        FILE_APPEND
    );
    http_response_code(200);
    echo "Ditolak: verifikasi wajah gagal/timeout (mask=unknown). Kartu terbaca ($cardNo) tapi wajah tidak terverifikasi - data tidak disimpan.";
    exit;
}

// Ambil status kehadiran mentah dari device
$attendanceStatusMentah = $ace['attendanceStatus'] ?? $eventData['attendanceStatus'] ?? 'undefined';

// ================== VALIDASI KETAT: WAJIB "CHECK IN BERHASIL" / "CHECK OUT BERHASIL" ==================
// Berbeda dari versi sebelumnya (yang masih fallback nebak arah dari status_ruangan),
// versi ini WAJIB device secara eksplisit konfirmasi Check In / Check Out.
// Kalau attendanceStatus bukan salah satu dari daftar di bawah (termasuk kalau
// masih "undefined" - misalnya karena mahasiswa tidak sempat pilih opsi di layar,
// atau "Waktu Habis"), event DITOLAK - tidak disimpan ke database sama sekali.
$petaMasuk  = ['checkin', 'check_in', 'checkinsuccess'];
$petaKeluar = ['checkout', 'check_out', 'checkoutsuccess'];

$attendanceLower = strtolower(str_replace([' ', '-'], '', (string) $attendanceStatusMentah));

if (in_array($attendanceLower, $petaMasuk, true)) {
    $arah = 'masuk';
} elseif (in_array($attendanceLower, $petaKeluar, true)) {
    $arah = 'keluar';
} else {
    // Tidak ada konfirmasi Check In/Check Out yang jelas dari device -> tolak
    file_put_contents(
        __DIR__ . '/gagal_verifikasi_wajah.txt',
        "===== $timestamp ===== cardNo: $cardNo | attendanceStatus: '$attendanceStatusMentah' | ditolak (bukan Check In/Check Out yang jelas)\n",
        FILE_APPEND
    );
    http_response_code(200);
    echo "Ditolak: attendanceStatus='$attendanceStatusMentah' bukan Check In/Check Out yang jelas. Kartu terbaca ($cardNo) tapi tidak ada konfirmasi arah - data tidak disimpan.";
    exit;
}

// ================== KONEKSI DATABASE ==================
$conn = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
if ($conn->connect_error) {
    http_response_code(500);
    echo "Koneksi database gagal: " . $conn->connect_error;
    exit;
}

// Pastikan nilai enum status_pintu 'terkunci' sudah ada di database lama (aman dipanggil berulang)
require_once __DIR__ . '/api/migrasi_kolom.php';
pastikanKolomBaru($conn);

// ================== CARI MAHASISWA BERDASARKAN cardNo (uid_rfid) ==================
$stmt = $conn->prepare("SELECT nim, nama, status_ruangan, foto_wajah FROM mahasiswa_rfid WHERE uid_rfid = ? AND aktif = 1 LIMIT 1");
$stmt->bind_param("s", $cardNo);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    http_response_code(200);
    echo "Kartu tidak dikenali: $cardNo";
    $stmt->close();
    $conn->close();
    exit;
}

$mhs = $result->fetch_assoc();
$nim = $mhs['nim'];
$stmt->close();

// Arah sudah ditentukan sebelumnya (dari attendanceStatus, wajib checkIn/checkOut)
$statusAwal      = ($arah === 'keluar') ? 'diizinkan' : 'menunggu';
$waktuResponsSql = ($arah === 'keluar') ? 'NOW()' : 'NULL';
$ruangan         = 'Lab 506'; // sesuaikan kalau device ini melayani ruangan lain
$confidence      = 100;

// ================== CEGAH DUPLIKAT ==================
// Kalau NIM yang sama masih punya permintaan MASUK berstatus 'menunggu' dalam 2 menit
// terakhir, event ini dianggap kiriman ulang dari device -> abaikan.
if ($arah === 'masuk') {
    $nimDup = $conn->real_escape_string($nim);
    $cekDup = $conn->query(
        "SELECT id FROM akses_ruangan
         WHERE nim = '$nimDup' AND arah = 'masuk' AND status = 'menunggu'
           AND waktu_scan >= (NOW() - INTERVAL 120 SECOND) LIMIT 1"
    );
    if ($cekDup && $cekDup->num_rows > 0) {
        http_response_code(200);
        echo "Duplikat diabaikan: NIM $nim masih punya permintaan masuk yang menunggu.";
        $conn->close();
        exit;
    }
}

// Scan KELUAR yang sama dari NIM yang sama dalam 30 detik terakhir = kiriman ulang device -> abaikan
// (supaya notifikasi keluar tidak terkirim dobel).
if ($arah === 'keluar') {
    $nimDupK = $conn->real_escape_string($nim);
    $cekDupK = $conn->query(
        "SELECT id FROM akses_ruangan
         WHERE nim = '$nimDupK' AND arah = 'keluar'
           AND waktu_scan >= (NOW() - INTERVAL 30 SECOND) LIMIT 1"
    );
    if ($cekDupK && $cekDupK->num_rows > 0) {
        http_response_code(200);
        echo "Duplikat diabaikan: scan keluar NIM $nim baru saja tercatat.";
        $conn->close();
        exit;
    }
}

// ================== SIMPAN FOTO (JIKA ADA) ==================
$fotoRelPath = null;
$safeTimestamp = date('Ymd_His');
$fileNameBase = $cardNo . '_' . $safeTimestamp;

if (!empty($_FILES)) {
    $firstFileKey = array_key_first($_FILES);
    $fileInfo = $_FILES[$firstFileKey];
    $tmpPath  = is_array($fileInfo['tmp_name']) ? $fileInfo['tmp_name'][0] : $fileInfo['tmp_name'];
    $errCode  = is_array($fileInfo['error'])    ? $fileInfo['error'][0]    : $fileInfo['error'];

    if ($errCode === UPLOAD_ERR_OK && is_uploaded_file($tmpPath)) {
        $fileName = $fileNameBase . '.jpg';
        $destPath = $fotoFolder . $fileName;
        if (move_uploaded_file($tmpPath, $destPath)) {
            $fotoRelPath = 'foto_akses/' . $fileName;
        }
    }
}

if ($fotoRelPath === null) {
    $possibleBase64Keys = ['pictureData', 'faceImage', 'PictureData', 'Base64Data'];
    $base64String = null;

    foreach ($possibleBase64Keys as $key) {
        if (!empty($ace[$key]))       { $base64String = $ace[$key]; break; }
        if (!empty($eventData[$key])) { $base64String = $eventData[$key]; break; }
    }

    if ($base64String !== null) {
        if (strpos($base64String, 'base64,') !== false) {
            $base64String = explode('base64,', $base64String)[1];
        }
        $binaryData = base64_decode($base64String, true);
        if ($binaryData !== false) {
            $fileName = $fileNameBase . '.jpg';
            $destPath = $fotoFolder . $fileName;
            if (file_put_contents($destPath, $binaryData) !== false) {
                $fotoRelPath = 'foto_akses/' . $fileName;
            }
        }
    }
}

// ================== INSERT KE TABEL akses_ruangan ==================
// Scan KELUAR hanya MENCATAT kepergian mahasiswa: pintu TIDAK dibuka dan tetap terkunci
// (keluar memakai tombol exit di dalam ruangan). Maka status_pintu langsung 'terkunci',
// sehingga dashboard laboran tidak pernah mengirim perintah /buka ke ESP32 untuk scan keluar.
$statusPintuSql = ($arah === 'keluar') ? "'terkunci'" : 'NULL';
$sql = "INSERT INTO akses_ruangan
            (nim, ruangan, arah, confidence, status, status_pintu, foto_akses, waktu_scan, waktu_respons)
        VALUES
            (?, ?, ?, ?, ?, $statusPintuSql, ?, NOW(), $waktuResponsSql)";

$stmtInsert = $conn->prepare($sql);
$stmtInsert->bind_param("sssiss", $nim, $ruangan, $arah, $confidence, $statusAwal, $fotoRelPath);

if ($stmtInsert->execute()) {
    $idAkses = $stmtInsert->insert_id;
    if ($arah === 'keluar') {
        // posisi mahasiswa langsung diperbarui di server (tidak bergantung pada dashboard yang terbuka)
        $nimPosisi = $conn->real_escape_string($nim);
        $conn->query("UPDATE mahasiswa_rfid SET status_ruangan='luar' WHERE nim='$nimPosisi'");
    }
    catatLogRuangan($conn, $idAkses, 'SCAN'); // masuk ke CSV utama
    $ket = $fotoRelPath ? "dengan foto ($fotoRelPath)" : "TANPA foto";
    http_response_code(200);
    balasDeviceDuluan("OK - NIM $nim | mask=$maskStatus (wajah terverifikasi) -> arah=$arah, status=$statusAwal, $ket");

    // ===== NOTIFIKASI TELEGRAM =====
    // (dijalankan SETELAH device dibalas, jadi tidak membuat device menunggu)
    $fotoScan = $fotoRelPath ? __DIR__ . '/' . $fotoRelPath : null;

    if ($arah === 'masuk') {
        // Permintaan masuk: foto kiri-kanan + tombol Izinkan/Tolak
        $fotoDaftar = !empty($mhs['foto_wajah']) ? __DIR__ . '/' . $mhs['foto_wajah'] : null;
        kirimPermintaanTelegram($idAkses, $mhs['nama'], $nim, $ruangan, $fotoScan, $fotoDaftar);

    } elseif ($arah === 'keluar') {
        // Mahasiswa keluar: informasi saja (waktu masuk, waktu keluar, durasi), tanpa tombol
        try {
            $nimEscK     = $conn->real_escape_string($nim);
            $ruanganEscK = $conn->real_escape_string($ruangan);
            $idKeluar    = (int)$idAkses;
            $pasangan    = null;
            // Pasangan = scan masuk terakhir yang diizinkan dan belum punya scan keluar sebelum ini
            $q = $conn->query(
                "SELECT DATE_FORMAT(m.waktu_scan, '%H:%i') AS jam_masuk,
                        DATE_FORMAT(m.waktu_scan, '%d/%m/%Y %H:%i') AS masuk_lengkap,
                        (DATE(m.waktu_scan) = CURDATE()) AS hari_ini,
                        TIMESTAMPDIFF(MINUTE, m.waktu_scan, NOW()) AS menit
                 FROM akses_ruangan m
                 WHERE m.nim = '$nimEscK' AND m.ruangan = '$ruanganEscK'
                   AND m.arah = 'masuk' AND m.status = 'diizinkan' AND m.id < $idKeluar
                   AND NOT EXISTS (
                       SELECT 1 FROM akses_ruangan k
                       WHERE k.nim = m.nim AND k.ruangan = m.ruangan AND k.arah = 'keluar'
                         AND k.id > m.id AND k.id < $idKeluar)
                 ORDER BY m.id DESC LIMIT 1"
            );
            if ($q) { $pasangan = $q->fetch_assoc() ?: null; }
            kirimNotifKeluarTelegram($mhs['nama'], $nim, $ruangan, $pasangan, $fotoScan);
        } catch (Throwable $e) {
            tgLog("ERROR notifikasi keluar: " . $e->getMessage());
        }
    }
} else {
    http_response_code(500);
    echo "Gagal insert: " . $stmtInsert->error;
}

$stmtInsert->close();

// ================== AUTO-FILL FOTO PROFIL (kalau mahasiswa belum punya foto terdaftar) ==================
// Supaya tidak perlu upload manual/tarik dari device Hikvision - foto hasil scan PERTAMA
// yang berhasil otomatis dipakai sebagai foto pembanding resmi mahasiswa ini.
// Laboran tetap bisa ganti nanti lewat tombol "Jadikan Foto Profil" di log akses kalau
// foto pertama ini kurang bagus (buram/gelap/dll).
if ($fotoRelPath !== null) {
    $cekFoto = $conn->query("SELECT foto_wajah FROM mahasiswa_rfid WHERE nim = '" . $conn->real_escape_string($nim) . "'");
    $rowFoto = $cekFoto ? $cekFoto->fetch_assoc() : null;
    if ($rowFoto && empty($rowFoto['foto_wajah'])) {
        $conn->query(
            "UPDATE mahasiswa_rfid SET foto_wajah = '" . $conn->real_escape_string($fotoRelPath) . "' WHERE nim = '" . $conn->real_escape_string($nim) . "'"
        );
    }
}

$conn->close();

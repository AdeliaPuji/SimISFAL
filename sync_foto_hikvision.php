<?php
/**
 * sync_foto_hikvision.php
 *
 * Script MANUAL (jalankan sendiri lewat browser tiap kali perlu sinkronisasi,
 * BUKAN dipanggil otomatis oleh device seperti webhook.php).
 *
 * Fungsinya: ambil daftar orang + foto wajah terdaftar dari device Hikvision
 * (lewat ISAPI), lalu simpan fotonya ke folder + update kolom foto_wajah di
 * tabel mahasiswa_rfid - dicocokkan berdasarkan employeeNo = nim.
 *
 * CARA PAKAI:
 * 1. Alamat alat ada di api/config.php (HIKVISION_PERANGKAT); akun admin ada di config_rahasia.php.
 * 2. File ini ada di folder root project (sejajar dengan webhook_v8.php).
 * 3. Buka lewat browser: http://localhost/SimISFAL/sync_foto_hikvision.php
 *    (atau lewat tombol Sinkron Foto di menu Pengaturan laboran)
 * 4. Baca ringkasan hasilnya di layar (berapa foto berhasil disinkron).
 *
 * CATATAN: employeeNo di device HARUS sama persis dengan NIM di database
 * supaya bisa dicocokkan (device "ADMIN 1" dengan employeeNo="1" otomatis
 * dilewati karena tidak ada NIM "1" di mahasiswa_rfid).
 */

// ================== KONFIGURASI ==================
// Semua diatur di file terpusat (tidak ditulis ulang di sini):
//   - api/config.php        : database + alamat alat Hikvision
//   - config_rahasia.php    : username & password admin alat
require_once __DIR__ . '/api/config.php';
if (!file_exists(__DIR__ . '/config_rahasia.php')) {
    die('config_rahasia.php belum ada. Salin dari config_rahasia.contoh.php lalu isi akun admin alat.');
}
require_once __DIR__ . '/config_rahasia.php';

$devices   = HIKVISION_PERANGKAT;
$adminUser = HIKVISION_USER;
$adminPass = HIKVISION_PASS;

$dbHost = DB_HOST;
$dbUser = DB_USER;
$dbPass = DB_PASS;
$dbName = DB_NAME;

// ================== KONFIGURASI FOLDER FOTO ==================
$fotoFolder = __DIR__ . '/foto_mahasiswa/';
if (!is_dir($fotoFolder)) {
    mkdir($fotoFolder, 0777, true);
}

// ================== HELPER: PANGGIL ISAPI PAKAI DIGEST AUTH ==================
function panggilISAPI($url, $method = 'GET', $bodyJson = null, $user = '', $pass = '', $binaryOutput = false) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_DIGEST);
    curl_setopt($ch, CURLOPT_USERPWD, "$user:$pass");
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $bodyJson);
    }

    $response  = curl_exec($ch);
    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
  

    if ($curlError) {
        return ['sukses' => false, 'error' => $curlError, 'data' => null];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        return ['sukses' => false, 'error' => "HTTP $httpCode", 'data' => $response];
    }

    return ['sukses' => true, 'error' => null, 'data' => $response];
}

// ================== KONEKSI DATABASE ==================
$conn = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
if ($conn->connect_error) {
    die("Koneksi database gagal: " . $conn->connect_error);
}

// ================== PROSES SETIAP DEVICE ==================
$ringkasan = [];

foreach ($devices as $device) {
    $ip    = $device['ip'];
    $label = $device['label'];
    $ringkasan[$ip] = ['label' => $label, 'ditemukan' => 0, 'disinkron' => 0, 'sudahAda' => 0, 'dilewati' => [], 'error' => null];

    // ---- Ambil daftar UserInfo (dengan pagination) ----
    $posisi = 0;
    $maxResults = 30;
    $semuaUser = [];

    do {
        $bodyJson = json_encode([
            'UserInfoSearchCond' => [
                'searchID'             => '1',
                'searchResultPosition' => $posisi,
                'maxResults'           => $maxResults,
            ]
        ]);

        $url = "http://$ip/ISAPI/AccessControl/UserInfo/Search?format=json";
        $hasil = panggilISAPI($url, 'POST', $bodyJson, $adminUser, $adminPass);

        if (!$hasil['sukses']) {
            $ringkasan[$ip]['error'] = $hasil['error'];
            break;
        }

        $json = json_decode($hasil['data'], true);
        $daftarUser = $json['UserInfoSearch']['UserInfo'] ?? [];
        $totalMatches = $json['UserInfoSearch']['totalMatches'] ?? 0;
        $numOfMatches = $json['UserInfoSearch']['numOfMatches'] ?? 0;

        $semuaUser = array_merge($semuaUser, $daftarUser);
        $posisi += $maxResults;

    } while ($numOfMatches > 0 && $posisi < $totalMatches);

    if ($ringkasan[$ip]['error']) {
        continue; // device ini gagal diakses, lanjut ke device berikutnya
    }

    $ringkasan[$ip]['ditemukan'] = count($semuaUser);

    // ---- Proses tiap orang: cocokkan employeeNo dengan NIM, download foto ----
    foreach ($semuaUser as $user) {
        $employeeNo = $user['employeeNo'] ?? null;
        $nama       = $user['name'] ?? '(tanpa nama)';
        $faceURL    = $user['faceURL'] ?? null;

        if (empty($employeeNo) || empty($faceURL)) {
            continue; // orang ini belum punya wajah terdaftar, atau tidak ada employeeNo
        }

        // Cek apakah employeeNo ini cocok dengan NIM yang ada di database,
        // DAN ambil foto_wajah yang sudah tersimpan (kalau ada) supaya bisa
        // dicek apakah mahasiswa ini sudah pernah disinkron sebelumnya.
        $nimEsc = $conn->real_escape_string($employeeNo);
        $cekNim = $conn->query("SELECT foto_wajah FROM mahasiswa_rfid WHERE nim = '$nimEsc' LIMIT 1");

        if (!$cekNim || $cekNim->num_rows === 0) {
            $ringkasan[$ip]['dilewati'][] = "$nama (employeeNo: $employeeNo - tidak ada NIM cocok di database)";
            continue;
        }

        $rowMs = $cekNim->fetch_assoc();
        if (!empty($rowMs['foto_wajah'])) {
            // Sudah punya foto tersinkron sebelumnya -> lewati, jangan download ulang
            $ringkasan[$ip]['sudahAda']++;
            continue;
        }

        // Download foto dari faceURL
        $hasilFoto = panggilISAPI($faceURL, 'GET', null, $adminUser, $adminPass);
        if (!$hasilFoto['sukses']) {
            $ringkasan[$ip]['dilewati'][] = "$nama (gagal download foto: " . $hasilFoto['error'] . ")";
            continue;
        }

        $namaFile = preg_replace('/[^A-Za-z0-9_-]/', '_', $employeeNo) . '_' . time() . '.jpg';
        $tujuan   = $fotoFolder . $namaFile;
        file_put_contents($tujuan, $hasilFoto['data']);

        $fotoRelPath = 'foto_mahasiswa/' . $namaFile;
        $conn->query("UPDATE mahasiswa_rfid SET foto_wajah = '" . $conn->real_escape_string($fotoRelPath) . "' WHERE nim = '$nimEsc'");

        $ringkasan[$ip]['disinkron']++;
    }
}

$conn->close();

// ================== TAMPILKAN RINGKASAN ==================
header('Content-Type: text/html; charset=utf-8');
echo "<h2>Hasil Sinkronisasi Foto dari Hikvision</h2>";
foreach ($ringkasan as $ip => $info) {
    echo "<h3>{$info['label']} ($ip)</h3>";
    if ($info['error']) {
        echo "<p style='color:red;'>Gagal akses device: " . htmlspecialchars($info['error']) . "</p>";
        continue;
    }
    echo "<p>Total orang ditemukan di device: {$info['ditemukan']}</p>";
    echo "<p style='color:green;font-weight:bold;'>Berhasil disinkron (mahasiswa baru): {$info['disinkron']}</p>";
    echo "<p style='color:#888;'>Sudah punya foto sebelumnya (dilewati): {$info['sudahAda']}</p>";
    if (!empty($info['dilewati'])) {
        echo "<p>Dilewati:</p><ul>";
        foreach ($info['dilewati'] as $item) {
            echo "<li>" . htmlspecialchars($item) . "</li>";
        }
        echo "</ul>";
    }
}

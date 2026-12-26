<?php
/**
 * SimISFAL — tools/bersih_foto.php
 * =============================================================================
 * Merapikan foto di uploads/, foto_akses/, dan foto_mahasiswa/ :
 *   1. FOTO YATIM  : file yang tidak dipakai baris database mana pun (dan tidak ada di CSV log)
 *                    -> dipindah ke tools/_yatim/ (TIDAK langsung dihapus; hapus sendiri setelah yakin).
 *   2. FOTO BESAR  : foto yang masih dipakai tapi lebih dari 1 MB -> dikompres sampai <= 1 MB.
 *                    Nama file & formatnya tetap, jadi path di database tidak berubah.
 *   3. LAPORAN     : foto kembar yang masih dipakai beberapa baris (hanya dilaporkan, tidak diubah).
 *
 * CARA PAKAI (Terminal Laragon, di folder SimISFAL):
 *   php tools/bersih_foto.php              -> HANYA MELIHAT hasil (tidak mengubah apa pun)
 *   php tools/bersih_foto.php --jalankan   -> benar-benar memindahkan yatim & mengompres
 *
 * SARAN: backup folder uploads/ dan foto_akses/ dulu, lalu jalankan tanpa --jalankan untuk melihat laporan.
 * ============================================================================= */

if (php_sapi_name() !== 'cli') { die("Jalankan lewat terminal: php tools/bersih_foto.php\n"); }
require_once __DIR__ . '/../api/config.php';
ini_set('memory_limit', '1536M');   // foto kamera 30+ MB perlu memori besar saat diproses

$jalankan = in_array('--jalankan', $argv, true);
$MAKS     = 1048576;                 // 1 MB
$SISI_MAX = 1600;                    // sisi terpanjang awal (piksel) saat mengompres
$root     = dirname(__DIR__);
$folder   = ['uploads', 'foto_akses', 'foto_mahasiswa'];
$ekstensi = ['jpg', 'jpeg', 'png', 'webp'];

function mb($b) { return number_format($b / 1048576, 1) . ' MB'; }

/* ───────────── 1. KUMPULKAN SEMUA FOTO YANG MASIH DIPAKAI ───────────── */
mysqli_report(MYSQLI_REPORT_OFF);
$conn = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) { die("Database tidak bisa dibuka (" . $conn->connect_error . "). Dibatalkan supaya tidak salah menandai foto.\n"); }

$dipakai = [];   // basename => true
$ambil = function ($sql, $kolom) use ($conn, &$dipakai) {
    $r = $conn->query($sql);
    if (!$r) { die("Query gagal: $sql -> " . $conn->error . "\n"); }
    while ($b = $r->fetch_assoc()) {
        foreach ($kolom as $k) { if (!empty($b[$k])) { $dipakai[basename(str_replace('\\', '/', $b[$k]))] = true; } }
    }
};
$ambil("SELECT foto, foto_kembali FROM peminjaman",      ['foto', 'foto_kembali']);
$ambil("SELECT foto_akses FROM akses_ruangan",           ['foto_akses']);
$ambil("SELECT foto_wajah FROM mahasiswa_rfid",          ['foto_wajah']);
$conn->close();

// Arsip CSV di logs/ juga menyebut nama foto peminjaman -> jangan dianggap yatim
foreach (glob(LOG_DIR . '*.csv') ?: [] as $csv) {
    if (preg_match_all('/[\w\-.]+\.(?:jpe?g|png|webp)/i', file_get_contents($csv), $m)) {
        foreach ($m[0] as $nama) { $dipakai[basename($nama)] = true; }
    }
}
if (count($dipakai) === 0) { die("Tidak ada satu pun foto yang terdaftar di database. Dibatalkan (tidak masuk akal).\n"); }
echo "Foto yang terdaftar di database/CSV: " . count($dipakai) . "\n\n";

/* ───────────── 2. FUNGSI KOMPRES ───────────── */
// Membaca tag orientasi EXIF dari JPEG (tanpa butuh ekstensi exif). 1 = normal.
function orientasiJpeg($path) {
    $f = @fopen($path, 'rb'); if (!$f) return 1;
    $d = fread($f, 65536); fclose($f);
    if (substr($d, 0, 2) !== "\xFF\xD8") return 1;
    $i = 2;
    while ($i + 4 < strlen($d)) {
        if ($d[$i] !== "\xFF") break;
        $tipe = ord($d[$i + 1]); $len = unpack('n', substr($d, $i + 2, 2))[1];
        if ($tipe === 0xE1 && substr($d, $i + 4, 6) === "Exif\0\0") {
            $t = $i + 10; $le = (substr($d, $t, 2) === 'II');
            $u16 = function ($o) use ($d, $t, $le) { return unpack($le ? 'v' : 'n', substr($d, $t + $o, 2))[1]; };
            $u32 = function ($o) use ($d, $t, $le) { return unpack($le ? 'V' : 'N', substr($d, $t + $o, 4))[1]; };
            $ifd = $u32(4); $n = $u16($ifd);
            for ($k = 0; $k < $n; $k++) {
                $e = $ifd + 2 + $k * 12;
                if ($u16($e) === 0x0112) return $u16($e + 8);
            }
            return 1;
        }
        $i += 2 + $len;
    }
    return 1;
}

// Mengecilkan file in-place sampai <= $maks. Return [ukuranLama, ukuranBaru] atau null bila gagal.
function kompres($path, $maks, $sisiMax) {
    $info = @getimagesize($path); if (!$info) return null;
    $tipe = $info[2];
    $img  = @imagecreatefromstring(file_get_contents($path)); if (!$img) return null;

    if ($tipe === IMAGETYPE_JPEG) {          // GD membuang EXIF -> putar dulu agar tidak miring
        $o = orientasiJpeg($path);
        if ($o === 3) $img = imagerotate($img, 180, 0);
        elseif ($o === 6) $img = imagerotate($img, -90, 0);
        elseif ($o === 8) $img = imagerotate($img, 90, 0);
    }
    $w = imagesx($img); $h = imagesy($img);
    $skala = min(1, $sisiMax / max($w, $h));
    $q = 85; $lama = filesize($path);

    for ($i = 0; $i < 10; $i++) {
        $baru = ($skala < 1) ? imagescale($img, max(1, (int)round($w * $skala)), -1) : $img;
        ob_start();
        if ($tipe === IMAGETYPE_PNG)       { imagesavealpha($baru, true); imagepng($baru, null, 9); }
        elseif ($tipe === IMAGETYPE_WEBP)  { imagewebp($baru, null, $q); }
        else                               { imagejpeg($baru, null, $q); }
        $out = ob_get_clean();
        if ($baru !== $img) imagedestroy($baru);
        if (strlen($out) <= $maks) {
            $tmp = $path . '.tmp';
            if (file_put_contents($tmp, $out) === false) return null;
            rename($tmp, $path);
            return [$lama, strlen($out)];
        }
        if ($tipe !== IMAGETYPE_PNG && $q > 65) { $q -= 10; } else { $skala *= 0.85; }
    }
    return null;
}

/* ───────────── 3. PROSES TIAP FOLDER ───────────── */
$tYatimByte = 0; $tYatim = 0; $tKecil = 0; $tKecilJml = 0; $gagal = 0; $hash = [];

foreach ($folder as $nama) {
    $dir = "$root/$nama";
    if (!is_dir($dir)) { echo "[$nama] folder tidak ada, dilewati\n"; continue; }
    $total = 0; $jml = 0; $yatim = 0; $yatimByte = 0; $besar = 0;
    foreach (scandir($dir) as $f) {
        $path = "$dir/$f";
        if (!is_file($path) || !in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), $ekstensi, true)) continue;
        $ukuran = filesize($path); $total += $ukuran; $jml++;

        if (!isset($dipakai[$f])) {                              // ---- yatim
            $yatim++; $yatimByte += $ukuran;
            if ($jalankan) {
                $tujuan = "$root/tools/_yatim/$nama";
                if (!is_dir($tujuan)) mkdir($tujuan, 0775, true);
                rename($path, "$tujuan/$f");
            }
            continue;
        }
        $hash[md5_file($path)][] = "$nama/$f";                    // untuk laporan kembar
        if ($ukuran > $MAKS) {                                    // ---- terlalu besar
            $besar++;
            if ($jalankan) {
                $hasil = kompres($path, $MAKS, $SISI_MAX);
                if ($hasil) { $tKecil += $hasil[0] - $hasil[1]; $tKecilJml++; }
                else { $gagal++; echo "   ! gagal dikompres: $nama/$f\n"; }
            } else { $tKecil += $ukuran - $MAKS; }                // perkiraan hemat minimal
        }
    }
    $tYatim += $yatim; $tYatimByte += $yatimByte;
    printf("[%s] %d foto (%s) | yatim: %d (%s) | di atas 1 MB: %d\n", $nama, $jml, mb($total), $yatim, mb($yatimByte), $besar);
}

/* ───────────── 4. LAPORAN ───────────── */
$kembar = 0; $kembarByte = 0;
foreach ($hash as $h => $daftar) {
    if (count($daftar) > 1) { $kembar += count($daftar) - 1; $kembarByte += filesize("$root/" . $daftar[0]) * (count($daftar) - 1); }
}
echo "\n";
if ($jalankan) {
    echo "SELESAI.\n";
    echo "  - Foto yatim dipindah ke tools/_yatim/ : $tYatim file (" . mb($tYatimByte) . ")\n";
    echo "  - Foto dikompres                       : $tKecilJml file, hemat " . mb($tKecil) . ($gagal ? " ($gagal gagal)" : "") . "\n";
    echo "  Cek aplikasi dulu. Kalau semua normal, hapus folder tools/_yatim/ untuk membebaskan ruang " . mb($tYatimByte) . ".\n";
} else {
    echo "HANYA LAPORAN (belum ada yang diubah). Kalau sudah setuju, jalankan lagi dengan --jalankan.\n";
    echo "  - Akan dipindah (yatim)    : $tYatim file (" . mb($tYatimByte) . ")\n";
    echo "  - Akan dikompres (>1 MB)   : perkiraan hemat minimal " . mb($tKecil) . "\n";
}
echo "  - Info: foto kembar yang MASIH dipakai baris berbeda: $kembar file (" . mb($kembarByte) . ") — tidak diubah.\n";

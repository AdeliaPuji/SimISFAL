<?php
/**
 * telegram.php - Notifikasi + tombol Izinkan/Tolak via Telegram untuk SimISFAL
 *
 * Ini PUSTAKA fungsi (dipanggil oleh webhook_v8.php dan telegram_bot.php), bukan file yang dibuka langsung.
 * Token bot TIDAK ditulis di sini: ada di config_rahasia.php (file itu jangan dibagikan).
 */

require_once __DIR__ . '/api/config.php';   // LOG_DIR, tulisLog()

// ================== TOKEN & CHAT ID ==================
// Diisi SEKALI di config_rahasia.php (lihat config_rahasia.contoh.php sebagai contoh).
if (file_exists(__DIR__ . '/config_rahasia.php')) {
    require_once __DIR__ . '/config_rahasia.php';
}
if (!defined('TG_TOKEN'))   define('TG_TOKEN',   'ISI_TOKEN_BOT');   // belum diisi -> notifikasi dilewati
if (!defined('TG_CHAT_ID')) define('TG_CHAT_ID', 'ISI_CHAT_ID');

// Matikan notifikasi tanpa menghapus kode: ubah jadi false
define('TG_AKTIF', true);

// Pakai zona waktu WIB supaya jam di pesan Telegram sama dengan jam di komputer
date_default_timezone_set('Asia/Jakarta');

// ------------------------------------------------------------------
// Fungsi dasar: panggil method Telegram API, kembalikan array hasilnya
// ------------------------------------------------------------------
function tgCurlJalankan($url, $params, $timeout, $resolve = null) {
    $ch = curl_init($url);
    $opsi = [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $params,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => false,   // supaya jalan di Laragon/XAMPP lokal
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,  // paksa IPv4 (IPv6 sering bikin timeout di Windows)
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER     => ['Expect:'],        // jangan tunggu '100-continue' (bikin unggah foto macet di sebagian jaringan)
    ];
    if ($resolve) $opsi[CURLOPT_RESOLVE] = $resolve;
    curl_setopt_array($ch, $opsi);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    $no  = curl_errno($ch);
    return [$res, $err, $no];
}

function tgRequest($method, $params = [], $timeout = 10) {
    $GLOBALS['TG_ERR_TERAKHIR'] = '';
    if (!TG_AKTIF) return null;
    if (strpos(TG_TOKEN, 'ISI_') === 0 || strpos(TG_CHAT_ID, 'ISI_') === 0) {
        $GLOBALS['TG_ERR_TERAKHIR'] = 'Token / Chat ID belum terbaca. Isi telegram_config.php (jangan pakai tulisan ISI_...)';
        tgLog("Token / Chat ID belum diisi (isi di telegram_config.php)");
        return null;
    }

    $url = 'https://api.telegram.org/bot' . TG_TOKEN . '/' . $method;
    list($res, $err, $no) = tgCurlJalankan($url, $params, $timeout);

    // PHP kadang gagal menerjemahkan nama "api.telegram.org" (error 6) padahal browser & nslookup normal.
    // Kalau begitu, hubungi langsung ke alamat IP Telegram (nama host tetap api.telegram.org).
    if ($no === 6) {
        foreach (['149.154.166.110', '149.154.167.220', '149.154.167.99'] as $ip) {
            list($res, $err, $no) = tgCurlJalankan($url, $params, $timeout, ["api.telegram.org:443:$ip"]);
            if ($no === 0) break;
        }
    }

    $hasil = json_decode((string)$res, true);
    if ($err || !$hasil || empty($hasil['ok'])) {
        $GLOBALS['TG_ERR_TERAKHIR'] = $err ?: ($hasil['description'] ?? 'respons tidak dikenali dari Telegram');
        // getUpdates yang timeout (long polling) tidak dianggap error
        if ($method !== 'getUpdates') {
            tgLog("GAGAL $method | curl: $err | respons: $res");
        }
        return $hasil ?: null;
    }
    return $hasil;
}

function tgLog($teks) {
    tulisLog('telegram_log.txt', date('Y-m-d H:i:s') . " | $teks\n");
}

// ------------------------------------------------------------------
// Penyimpanan sederhana: id permintaan -> id pesan Telegram.
// Dipakai supaya kalau permintaan diproses lewat WEB, pesan di Telegram
// ikut diubah (tombolnya hilang, tertulis sudah diizinkan/ditolak).
// ------------------------------------------------------------------
define('TG_PESAN_FILE', LOG_DIR . 'telegram_pesan.json');   // di logs/ (tidak bisa dibuka dari browser)

function tgPesanUbah($fungsi) {
    pastikanFolderLog();
    $fp = @fopen(TG_PESAN_FILE, 'c+');
    if (!$fp) return [];
    flock($fp, LOCK_EX);
    $data = json_decode(stream_get_contents($fp), true);
    if (!is_array($data)) $data = [];
    $data = $fungsi($data);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $data;
}

function tgSimpanPesan($idAkses, $msgId, $nama, $nim, $punyaFoto = false) {
    tgPesanUbah(function ($d) use ($idAkses, $msgId, $nama, $nim, $punyaFoto) {
        $d[$idAkses] = ['msg' => $msgId, 'nama' => $nama, 'nim' => $nim, 'foto' => (bool)$punyaFoto, 'waktu' => time()];
        foreach ($d as $k => $v) {                    // buang catatan yang lebih dari 2 hari
            if (time() - ($v['waktu'] ?? 0) > 172800) unset($d[$k]);
        }
        return $d;
    });
}

function tgHapusPesan($idAkses) {
    tgPesanUbah(function ($d) use ($idAkses) { unset($d[$idAkses]); return $d; });
}

function tgBacaPesan() {
    return tgPesanUbah(function ($d) { return $d; });
}


// ------------------------------------------------------------------
// Gabungkan foto scan (KIRI) + foto terdaftar (KANAN) menjadi SATU gambar,
// lengkap dengan label di bawahnya. Hasilnya selalu berdampingan dan
// hanya perlu satu kali unggah ke Telegram. Butuh ekstensi GD (biasanya aktif di Laragon).
// ------------------------------------------------------------------
function tgPanelFoto($src, $w, $h) {
    $sw = imagesx($src);
    $sh = imagesy($src);
    $skala = max($w / $sw, $h / $sh);
    $cw = max(1, (int)round($w / $skala));
    $ch = max(1, (int)round($h / $skala));
    $sx = (int)floor(($sw - $cw) / 2);
    $sy = (int)floor(($sh - $ch) * 0.25);   // condong ke atas supaya wajah tidak terpotong
    $dst = imagecreatetruecolor($w, $h);
    imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $w, $h, $cw, $ch);
    return $dst;
}

function tgGabungkanFoto($fotoScan, $fotoTerdaftar) {
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return null;

    $a = @imagecreatefromstring((string)@file_get_contents($fotoScan));
    $b = @imagecreatefromstring((string)@file_get_contents($fotoTerdaftar));
    if (!$a || !$b) return null;

    $w = 360; $h = 480; $jarak = 6; $tinggiLabel = 34;
    $lebarTotal = $w * 2 + $jarak;
    $kanvas = imagecreatetruecolor($lebarTotal, $h + $tinggiLabel);
    $putih  = imagecolorallocate($kanvas, 255, 255, 255);
    $maroon = imagecolorallocate($kanvas, 108, 0, 27);
    imagefilledrectangle($kanvas, 0, 0, $lebarTotal, $h + $tinggiLabel, $putih);

    $pa = tgPanelFoto($a, $w, $h);
    $pb = tgPanelFoto($b, $w, $h);
    imagecopy($kanvas, $pa, 0, 0, 0, 0, $w, $h);
    imagecopy($kanvas, $pb, $w + $jarak, 0, 0, 0, $w, $h);

    // label di bawah masing-masing foto
    imagefilledrectangle($kanvas, 0, $h, $w - 1, $h + $tinggiLabel - 1, $maroon);
    imagefilledrectangle($kanvas, $w + $jarak, $h, $lebarTotal - 1, $h + $tinggiLabel - 1, $maroon);
    $fw = imagefontwidth(5);
    $fh = imagefontheight(5);
    foreach ([['HASIL SCAN BARUSAN', 0], ['FOTO TERDAFTAR', $w + $jarak]] as $t) {
        $x = $t[1] + (int)(($w - $fw * strlen($t[0])) / 2);
        $y = $h + (int)(($tinggiLabel - $fh) / 2);
        imagestring($kanvas, 5, $x, $y, $t[0], imagecolorallocate($kanvas, 255, 255, 255));
    }

    $tmp = @tempnam(sys_get_temp_dir(), 'gab');
    if ($tmp === false) return null;
    $jpg = $tmp . '.jpg';
    @rename($tmp, $jpg);
    $ok = imagejpeg($kanvas, $jpg, 85);

    return ($ok && file_exists($jpg)) ? $jpg : null;
}

// ------------------------------------------------------------------
// Kirim PERMINTAAN MASUK.
// Utama: SATU pesan berisi foto kiri-kanan (scan | terdaftar) + data diri + tombol Izinkan/Tolak.
// Kalau unggah foto gagal (koneksi lambat), pesan teks + tombol tetap dikirim supaya laboran
// tidak menunggu, lalu foto dicoba dikirim menyusul.
// ------------------------------------------------------------------
function kirimPermintaanTelegram($idAkses, $nama, $nim, $ruangan, $fotoScan = null, $fotoTerdaftar = null) {
    @set_time_limit(240);

    $adaScan      = $fotoScan && file_exists($fotoScan);
    $adaTerdaftar = $fotoTerdaftar && file_exists($fotoTerdaftar);

    $dasar = "🔔 <b>Permintaan Akses Masuk</b>\n"
           . "Nama: <b>" . htmlspecialchars($nama) . "</b>\n"
           . "NIM: " . htmlspecialchars($nim) . "\n"
           . "Ruangan: " . htmlspecialchars($ruangan) . "\n"
           . "Waktu: " . date('d/m/Y H:i:s') . "\n\n";

    $tombol = json_encode(['inline_keyboard' => [
        [['text' => '✅Izinkan', 'callback_data' => 'izin:'  . $idAkses]],
        [['text' => '❌Tolak',    'callback_data' => 'tolak:' . $idAkses]],
    ]]);

    // ---- Siapkan foto utama: gabungan kiri-kanan (atau foto scan saja kalau tidak ada pembanding) ----
    $gabungan = null;
    if ($adaScan && $adaTerdaftar) {
        $gabungan = tgGabungkanFoto($fotoScan, $fotoTerdaftar);
    }
    $fotoUtama = $gabungan ?: (($adaScan && !$adaTerdaftar) ? $fotoScan : null);

    // ---- 1. Coba kirim SATU pesan: foto + info + tombol ----
    $terkirim = false;
    if ($fotoUtama) {
        if ($gabungan) {
            $caption = $dasar . "Cocokkan wajah di foto kiri (hasil scan) dengan foto kanan (foto terdaftar) sebelum memilih.";
        } else {
            $caption = $dasar . "<i>Belum ada foto terdaftar sebagai pembanding.</i>";
        }
        $r = tgRequest('sendPhoto', [
            'chat_id'      => TG_CHAT_ID,
            'photo'        => new CURLFile($fotoUtama, 'image/jpeg', 'perbandingan.jpg'),
            'caption'      => $caption,
            'parse_mode'   => 'HTML',
            'reply_markup' => $tombol,
        ], 15);

        if (!empty($r['ok'])) {
            $terkirim = true;
            if (!empty($r['result']['message_id'])) {
                tgSimpanPesan($idAkses, $r['result']['message_id'], $nama, $nim, true);
            }
        } else {
            tgLog("Unggah foto gagal, kirim pesan teks + tombol dulu (id=$idAkses)");
        }
    }

    // ---- 2. Cadangan: pesan teks + tombol (tanpa foto / unggah foto tadi gagal) ----
    if (!$terkirim) {
        if ($adaScan || $adaTerdaftar) {
            $teks = $dasar . "Cocokkan wajah foto scan dengan foto terdaftar (foto menyusul di bawah) sebelum memilih.";
        } else {
            $teks = $dasar . "<i>Foto scan tidak tersedia.</i>";
        }
        for ($i = 0; $i < 2 && !$terkirim; $i++) {
            $r = tgRequest('sendMessage', [
                'chat_id'      => TG_CHAT_ID,
                'text'         => $teks,
                'parse_mode'   => 'HTML',
                'reply_markup' => $tombol,
            ], 8);
            $terkirim = !empty($r['ok']);
        }
        if ($terkirim && !empty($r['result']['message_id'])) {
            tgSimpanPesan($idAkses, $r['result']['message_id'], $nama, $nim, false);
        }

        // Foto menyusul sebagai pesan terpisah
        if ($gabungan) {
            tgRequest('sendPhoto', [
                'chat_id' => TG_CHAT_ID,
                'photo'   => new CURLFile($gabungan, 'image/jpeg', 'perbandingan.jpg'),
                'caption' => 'Kiri: hasil scan • Kanan: foto terdaftar (NIM ' . $nim . ')',
            ], 25);
        } elseif ($adaScan && $adaTerdaftar) {
            // GD tidak tersedia -> pakai album (dua foto berdampingan) sebagai cadangan
            tgRequest('sendMediaGroup', [
                'chat_id' => TG_CHAT_ID,
                'media'   => json_encode([
                    ['type' => 'photo', 'media' => 'attach://foto1', 'caption' => 'HASIL SCAN BARUSAN'],
                    ['type' => 'photo', 'media' => 'attach://foto2', 'caption' => 'FOTO TERDAFTAR (NIM ' . $nim . ')'],
                ]),
                'foto1' => new CURLFile($fotoScan),
                'foto2' => new CURLFile($fotoTerdaftar),
            ], 25);
        } elseif ($adaScan) {
            tgRequest('sendPhoto', [
                'chat_id' => TG_CHAT_ID,
                'caption' => 'HASIL SCAN BARUSAN',
                'photo'   => new CURLFile($fotoScan),
            ], 25);
        }
    }

    if ($gabungan && file_exists($gabungan)) { @unlink($gabungan); }
    return $terkirim;
}

// ------------------------------------------------------------------
// Notifikasi INFORMASI: mahasiswa KELUAR ruangan (tanpa tombol, karena scan keluar
// otomatis diizinkan). $pasangan = data scan masuk yang berpasangan, atau null kalau tidak ada:
//   ['jam_masuk' => '17:08', 'masuk_lengkap' => '20/10/2026 17:08', 'hari_ini' => 1, 'menit' => 2]
// ------------------------------------------------------------------
function tgDurasiTeks($menit) {
    $menit = (int)$menit;
    if ($menit < 1) return 'kurang dari 1 menit';
    $jam  = intdiv($menit, 60);
    $sisa = $menit % 60;
    if ($jam > 0 && $sisa > 0) return "$jam jam $sisa menit";
    if ($jam > 0) return "$jam jam";
    return "$sisa menit";
}

function kirimNotifKeluarTelegram($nama, $nim, $ruangan, $pasangan = null, $fotoScan = null) {
    $pesan = "<b>Mahasiswa Keluar Ruangan</b>\n"
           . "Nama: <b>" . htmlspecialchars($nama) . "</b>\n"
           . "NIM: " . htmlspecialchars($nim) . "\n"
           . "Ruangan: " . htmlspecialchars($ruangan) . "\n";

    if ($pasangan) {
        $masuk = !empty($pasangan['hari_ini']) ? $pasangan['jam_masuk'] : $pasangan['masuk_lengkap'];
        $pesan .= "Masuk: " . $masuk . "\n"
               .  "Keluar: " . date('H:i') . "\n"
               .  " Durasi: " . tgDurasiTeks($pasangan['menit']);
    } else {
        $pesan .= "Keluar: " . date('H:i') . "\n"
               .  "<i>Waktu masuk tidak tercatat.</i>";
    }

    $terkirim = false;
    if ($fotoScan && file_exists($fotoScan)) {
        $r = tgRequest('sendPhoto', [
            'chat_id'    => TG_CHAT_ID,
            'photo'      => new CURLFile($fotoScan, 'image/jpeg', 'keluar.jpg'),
            'caption'    => $pesan,
            'parse_mode' => 'HTML',
        ], 15);
        $terkirim = !empty($r['ok']);
    }
    if (!$terkirim) {   // foto tidak ada / unggah gagal -> kirim teks saja
        $r = tgRequest('sendMessage', [
            'chat_id'    => TG_CHAT_ID,
            'text'       => $pesan,
            'parse_mode' => 'HTML',
        ], 8);
        $terkirim = !empty($r['ok']);
    }
    return $terkirim;
}

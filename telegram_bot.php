<?php
/**
 * telegram_bot.php - "Telinga" bot: menunggu tombol Izinkan/Tolak ditekan di Telegram.
 *
 * WAJIB DIJALANKAN TERUS-MENERUS (tidak lewat browser):
 *   buka Terminal Laragon, masuk ke folder SimISFAL, lalu ketik:
 *       php telegram_bot.php
 *   Biarkan jendelanya terbuka. Tutup jendela = tombol di Telegram tidak berfungsi.
 *
 * Cara kerja: long polling ke Telegram (tidak butuh alamat publik / HTTPS).
 */
if (php_sapi_name() !== 'cli') { die("Jalankan lewat terminal: php telegram_bot.php"); }

require_once __DIR__ . '/telegram.php';
require_once __DIR__ . '/api/log_csv.php';
require_once __DIR__ . '/api/migrasi_kolom.php';
set_time_limit(0);
date_default_timezone_set('Asia/Jakarta');

// ================== KONFIGURASI DATABASE (dari api/config.php, sama untuk semua file) ==================
$dbHost = DB_HOST; $dbUser = DB_USER; $dbPass = DB_PASS; $dbName = DB_NAME;

// Pastikan kolom baru (laboran_verifikator, dst.) sudah ada walau halaman web belum pernah dibuka
$connMigrasi = @new mysqli($dbHost, $dbUser, $dbPass, $dbName);
if (!$connMigrasi->connect_error) { pastikanKolomBaru($connMigrasi); $connMigrasi->close(); }

// Permintaan IZINKAN / TOLAK yang sedang menunggu laboran mengetik namanya (kunci: chat id).
// Disimpan di memori — kalau bot dimatikan, tombol di pesan lama tetap bisa ditekan lagi.
$GLOBALS['menungguNama'] = [];
const BATAS_MENUNGGU_NAMA = 600; // detik (10 menit)

echo "[" . date('H:i:s') . "] Bot SimISFAL aktif. Menunggu tombol dari Telegram... (Ctrl+C untuk berhenti)\n";

// Lewati update lama supaya klik tombol zaman dulu tidak diproses ulang
$offset = 0;
$r = tgRequest('getUpdates', ['offset' => -1, 'timeout' => 0]);
if (!empty($r['result'])) { $offset = end($r['result'])['update_id'] + 1; }

$errTerakhir = '';
while (true) {
    $r = tgRequest('getUpdates', [
        'offset'          => $offset,
        'timeout'         => 5,
        'allowed_updates' => json_encode(['callback_query', 'message']),
    ], 15);

    if (!$r || empty($r['ok'])) {
        // Tampilkan penyebab di jendela ini (hanya kalau berbeda dari error sebelumnya, biar tidak spam)
        $err = $r['description'] ?? 'tidak ada balasan dari Telegram (cek internet komputer ini)';
        if ($err !== $errTerakhir) {
            echo "[" . date('H:i:s') . "] Gagal mengambil data dari Telegram: $err\n";
            $errTerakhir = $err;
        }
        sleep(3);
        continue;
    }
    if ($errTerakhir !== '') { echo "[" . date('H:i:s') . "] Koneksi ke Telegram pulih.\n"; $errTerakhir = ''; }

    foreach ($r['result'] as $u) {
        $offset = $u['update_id'] + 1;
        if (isset($u['message']['text'])) {
            try {
                prosesPesanTeks($u['message'], $dbHost, $dbUser, $dbPass, $dbName);
            } catch (Throwable $e) {
                tgLog("ERROR prosesPesanTeks: " . $e->getMessage());
                echo "[" . date('H:i:s') . "] ERROR: " . $e->getMessage() . "\n";
            }
            continue;
        }
        if (isset($u['callback_query'])) {
            echo "[" . date('H:i:s') . "] Tombol diterima: " . ($u['callback_query']['data'] ?? '?') . "\n";
            try {
                prosesCallback($u['callback_query'], $dbHost, $dbUser, $dbPass, $dbName);
            } catch (Throwable $e) {
                tgLog("ERROR prosesCallback: " . $e->getMessage());
                echo "[" . date('H:i:s') . "] ERROR: " . $e->getMessage() . "\n";
            }
        }
    }

    // Cek apakah ada permintaan yang sudah diproses lewat WEB -> ubah pesannya di Telegram
    try {
        sinkronkanDariWeb($dbHost, $dbUser, $dbPass, $dbName);
    } catch (Throwable $e) {
        tgLog("ERROR sinkronkanDariWeb: " . $e->getMessage());
    }
}

// ================================================================
function prosesCallback($cb, $dbHost, $dbUser, $dbPass, $dbName) {
    $cbId   = $cb['id'];
    $chatId = (string)($cb['message']['chat']['id'] ?? '');
    $msgId  = $cb['message']['message_id'] ?? null;
    $punyaFoto = isset($cb['message']['photo']);
    $pengklik  = trim(($cb['from']['first_name'] ?? '') . ' ' . ($cb['from']['last_name'] ?? ''));

    // Keamanan: hanya chat yang terdaftar di TG_CHAT_ID yang boleh menekan tombol
    if ($chatId !== (string)TG_CHAT_ID) {
        tgRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => 'Tidak diizinkan.', 'show_alert' => true]);
        return;
    }

    if (!preg_match('/^(izin|tolak):(\d+)$/', $cb['data'] ?? '', $m)) {
        tgRequest('answerCallbackQuery', ['callback_query_id' => $cbId]);
        return;
    }
    $aksi = $m[1];
    $id   = (int)$m[2];

    $conn = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
    if ($conn->connect_error) {
        tgRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => 'Database tidak terhubung.', 'show_alert' => true]);
        return;
    }

    $row = $conn->query(
        "SELECT ar.id, ar.nim, ar.ruangan, ar.arah, ar.status, m.nama
         FROM akses_ruangan ar LEFT JOIN mahasiswa_rfid m ON ar.nim = m.nim
         WHERE ar.id = $id"
    )->fetch_assoc();

    if (!$row) {
        tgRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => 'Data tidak ditemukan.', 'show_alert' => true]);
        $conn->close(); return;
    }

    $nama = $row['nama'] ?? 'Mahasiswa';
    $jam  = date('H:i:s');

    // Sudah diproses sebelumnya (lewat web atau Telegram)?
    if ($row['status'] !== 'menunggu') {
        tgRequest('answerCallbackQuery', [
            'callback_query_id' => $cbId,
            'text'       => 'Sudah diproses: ' . strtoupper($row['status']),
            'show_alert' => true,
        ]);
        editHasil($punyaFoto, $msgId, "ℹ️ <b>" . htmlspecialchars($nama) . "</b> sudah diproses: <b>" . strtoupper($row['status']) . "</b>");
        tgHapusPesan($id);
        $conn->close(); return;
    }

    // ===== IZINKAN maupun TOLAK -> jangan langsung diproses: minta laboran mengetik namanya dulu =====
    $kataAksi = ($aksi === 'izin') ? 'mengizinkan' : 'menolak';
    $GLOBALS['menungguNama'][$chatId] = [
        'aksi' => $aksi,                       // 'izin' atau 'tolak'
        'id' => $id, 'msgId' => $msgId, 'punyaFoto' => $punyaFoto,
        'nama' => $nama, 'nim' => $row['nim'], 'waktu' => time(),
    ];
    tgRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => "Ketik nama laboran yang $kataAksi."]);
    tgRequest('sendMessage', [
        'chat_id'    => TG_CHAT_ID,
        'parse_mode' => 'HTML',
        'text'       => "<b>Ketik nama laboran yang $kataAksi</b> akses untuk:\n " . htmlspecialchars($nama)
                      . " (NIM " . htmlspecialchars($row['nim']) . ")\n\n"
                      . "Keputusan baru diproses setelah nama diketik.\nKetik <b>batal</b> untuk membatalkan.",
    ]);
    echo "[$jam] Menunggu nama laboran ($kataAksi) untuk $nama (id=$id)\n";
    $conn->close();
}

// ================================================================
// Pesan teks dari laboran: dipakai HANYA untuk membalas permintaan "ketik nama laboran".
function prosesPesanTeks($msg, $dbHost, $dbUser, $dbPass, $dbName) {
    $chatId = (string)($msg['chat']['id'] ?? '');
    if ($chatId !== (string)TG_CHAT_ID) return;               // hanya chat yang terdaftar
    if (empty($GLOBALS['menungguNama'][$chatId])) return;     // tidak ada yang menunggu nama -> abaikan

    $pending = $GLOBALS['menungguNama'][$chatId];
    $teks = trim((string)($msg['text'] ?? ''));

    if (time() - $pending['waktu'] > BATAS_MENUNGGU_NAMA) {
        unset($GLOBALS['menungguNama'][$chatId]);
        tgRequest('sendMessage', ['chat_id' => TG_CHAT_ID,
            'text' => '⌛ Waktu mengetik nama habis. Tekan lagi tombol pada pesan permintaan.']);
        return;
    }
    if (strcasecmp($teks, 'batal') === 0 || strcasecmp($teks, '/batal') === 0) {
        unset($GLOBALS['menungguNama'][$chatId]);
        tgRequest('sendMessage', ['chat_id' => TG_CHAT_ID,
            'text' => 'Dibatalkan. Tombol pada pesan permintaan masih bisa ditekan.']);
        return;
    }
    if ($teks === '' || $teks[0] === '/') return;             // perintah lain diabaikan

    $namaLaboran = trim(preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $teks));
    if (mb_strlen($namaLaboran) < 2 || mb_strlen($namaLaboran) > 100) {
        tgRequest('sendMessage', ['chat_id' => TG_CHAT_ID,
            'text' => '⚠️ Nama harus 2–100 karakter. Ketik nama laboran lagi (atau ketik "batal").']);
        return;
    }

    unset($GLOBALS['menungguNama'][$chatId]);                 // dipakai sekali
    prosesKeputusanDenganNama($pending, $namaLaboran, $dbHost, $dbUser, $dbPass, $dbName);
}

// Menjalankan keputusan (izin / tolak) SETELAH nama laboran diketik:
//   1) simpan status + nama laboran ke database   2) catat ke CSV   3) kalau izin -> buka pintu
function prosesKeputusanDenganNama($p, $namaLaboran, $dbHost, $dbUser, $dbPass, $dbName) {
    $id = (int)$p['id']; $msgId = $p['msgId']; $punyaFoto = $p['punyaFoto']; $nama = $p['nama'];
    $izin = ($p['aksi'] === 'izin');
    $statusBaru  = $izin ? 'diizinkan' : 'ditolak';
    $jam = date('H:i:s');
    $laboranHtml = htmlspecialchars($namaLaboran);

    $conn = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
    if ($conn->connect_error) {
        tgRequest('sendMessage', ['chat_id' => TG_CHAT_ID, 'text' => '⚠️ Database tidak terhubung. Coba tekan tombolnya lagi.']);
        return;
    }
    $row = $conn->query("SELECT ar.id, ar.nim, ar.ruangan, ar.arah, ar.status FROM akses_ruangan ar WHERE ar.id = $id")->fetch_assoc();
    if (!$row) {
        tgRequest('sendMessage', ['chat_id' => TG_CHAT_ID, 'text' => '⚠️ Data permintaan tidak ditemukan.']);
        $conn->close(); return;
    }
    if ($row['status'] !== 'menunggu') {
        tgRequest('sendMessage', ['chat_id' => TG_CHAT_ID,
            'text' => 'ℹ️ Permintaan ' . $nama . ' sudah diproses: ' . strtoupper($row['status'])]);
        editHasil($punyaFoto, $msgId, "ℹ️ <b>" . htmlspecialchars($nama) . "</b> sudah diproses: <b>" . strtoupper($row['status']) . "</b>");
        tgHapusPesan($id);
        $conn->close(); return;
    }

    // Syarat "status masih menunggu" mencegah klik ganda / bentrok dengan web
    $laboranEsc = $conn->real_escape_string($namaLaboran);
    $conn->query("UPDATE akses_ruangan SET status='$statusBaru', laboran_verifikator='$laboranEsc', waktu_respons=NOW() WHERE id=$id AND status='menunggu'");
    if ($conn->affected_rows < 1) {
        tgRequest('sendMessage', ['chat_id' => TG_CHAT_ID, 'text' => '⚠️ Sudah diproses oleh pihak lain.']);
        $conn->close(); return;
    }
    catatLogRuangan($conn, $id, 'RESPONS'); // masuk ke CSV utama
    echo "[$jam] $nama -> $statusBaru (laboran: $namaLaboran)\n";
    tgHapusPesan($id); // sudah ditangani dari Telegram, tidak perlu disinkronkan dari web

    $identitas = "👤 " . htmlspecialchars($nama) . " (NIM " . htmlspecialchars($row['nim']) . ")\n";

    // ----- DITOLAK: selesai di sini -----
    if (!$izin) {
        editHasil($punyaFoto, $msgId, "❌ <b>DITOLAK</b>\n$identitas" . "Laboran: <b>$laboranHtml</b> • $jam");
        $conn->close(); return;
    }

    // ----- DIIZINKAN: buka pintu lewat ESP32 -----
    editHasil($punyaFoto, $msgId, "✅ <b>DIIZINKAN</b>\n$identitas" . "Laboran: <b>$laboranHtml</b> • $jam\n⏳ Membuka pintu...");
    $alasan   = '';
    $berhasil = bukaPintuEsp32($conn, $row, $alasan);

    if ($berhasil) {
        $conn->query("UPDATE akses_ruangan SET status_pintu='terbuka' WHERE id=$id");
        catatLogRuangan($conn, $id, 'PINTU'); // masuk ke CSV utama
        echo "[$jam] Pintu terbuka\n";
        // Perbarui posisi mahasiswa (sama seperti update_pintu di api_ruangan.php)
        $posisi = ($row['arah'] === 'masuk') ? 'dalam' : 'luar';
        $nimEsc = $conn->real_escape_string($row['nim']);
        $conn->query("UPDATE mahasiswa_rfid SET status_ruangan='$posisi' WHERE nim='$nimEsc'");
        editHasil($punyaFoto, $msgId, "✅ <b>DIIZINKAN</b>\n$identitas" . "Laboran: <b>$laboranHtml</b> • $jam\n🚪 Pintu berhasil terbuka");
    } else {
        $conn->query("UPDATE akses_ruangan SET status_pintu='gagal' WHERE id=$id");
        catatLogRuangan($conn, $id, 'PINTU'); // masuk ke CSV utama
        editHasil($punyaFoto, $msgId,
            "✅ <b>DIIZINKAN</b>\n$identitas" . "Laboran: <b>$laboranHtml</b> • $jam\n⚠️ <b>Pintu GAGAL terbuka</b>\nAlasan: "
            . htmlspecialchars($alasan) . "\nBuka manual lewat dashboard.");
        echo "[$jam] PINTU GAGAL: $alasan\n";
        tgLog("PINTU GAGAL (id={$row['id']}): $alasan");
    }
    $conn->close();
}

// Mengirim perintah buka pintu ke ESP32 milik ruangan tersebut.
// Mengembalikan true kalau berhasil; kalau gagal, $alasan diisi penjelasannya.
function bukaPintuEsp32($conn, array $row, &$alasan) {
    $ruanganEsc = $conn->real_escape_string($row['ruangan']);
    $rr = $conn->query("SELECT esp32_ip FROM ruangan WHERE nama='$ruanganEsc' LIMIT 1")->fetch_assoc();
    $espIp = trim($rr['esp32_ip'] ?? '');
    if ($espIp === '') {
        $alasan = 'IP ESP32 untuk ruangan ini belum diisi di data ruangan';
        return false;
    }
    if (!preg_match('#^https?://#i', $espIp)) { $espIp = 'http://' . $espIp; }

    $ch = curl_init(rtrim($espIp, '/') . '/buka');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => '',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 6,
    ]);
    $res      = curl_exec($ch);
    $errCurl  = curl_error($ch);
    $kodeHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    

    $esp = json_decode((string)$res, true);
    if (is_array($esp) && (!empty($esp['sukses']) || ($esp['status'] ?? '') === 'ok')) return true;

    $alasan = $errCurl
        ? "ESP32 tidak terjangkau dari komputer ini ($errCurl)"
        : "balasan ESP32 tidak dikenali (HTTP $kodeHttp): " . substr(trim((string)$res), 0, 80);
    return false;
}

function editHasil($punyaFoto, $msgId, $teks) {
    if (!$msgId) return;
    $p = ['chat_id' => TG_CHAT_ID, 'message_id' => $msgId, 'parse_mode' => 'HTML'];
    if ($punyaFoto) { $p['caption'] = $teks; tgRequest('editMessageCaption', $p); }
    else            { $p['text']    = $teks; tgRequest('editMessageText',    $p); }
}


// ================================================================
// Kalau permintaan diproses lewat DASHBOARD WEB, pesan di Telegram ikut diubah:
// tombol hilang dan tertulis sudah diizinkan / ditolak.
function sinkronkanDariWeb($dbHost, $dbUser, $dbPass, $dbName) {
    $data = tgBacaPesan();
    if (!$data) return;

    $ids = array_map('intval', array_keys($data));
    $conn = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
    if ($conn->connect_error) return;

    $res = $conn->query("SELECT id, status, status_pintu, laboran_verifikator FROM akses_ruangan WHERE id IN (" . implode(',', $ids) . ")");
    $ditemukan = [];
    $selesai   = [];

    while ($row = $res->fetch_assoc()) {
        $id = (int)$row['id'];
        $ditemukan[] = $id;
        if ($row['status'] === 'menunggu') continue;

        $p = $data[$id] ?? null;
        if (!$p) continue;

        $judul = ($row['status'] === 'diizinkan') ? "✅ <b>DIIZINKAN</b>" : "❌ <b>DITOLAK</b>";
        $teks  = $judul . " (lewat dashboard web)\n"
               . "Nama: " . htmlspecialchars($p['nama']) . " (NIM " . htmlspecialchars($p['nim']) . ")\n"
               . "Waktu " . date('H:i:s');
        if (!empty($row['laboran_verifikator'])) $teks .= "\nLaboran: " . htmlspecialchars($row['laboran_verifikator']);
        if ($row['status_pintu'] === 'terbuka') $teks .= "\n Pintu berhasil terbuka ❌";
        if ($row['status_pintu'] === 'gagal')   $teks .= "\n Pintu gagal terbuka ✅";

        editHasil(!empty($p['foto']), $p['msg'], $teks);
        echo "[" . date('H:i:s') . "] Pesan Telegram disinkronkan dari web: " . $p['nama'] . " -> " . $row['status'] . "\n";
        $selesai[] = $id;
    }
    $conn->close();

    // Hapus juga catatan yang barisnya sudah tidak ada di database
    foreach ($ids as $id) {
        if (!in_array($id, $ditemukan, true)) $selesai[] = $id;
    }
    foreach ($selesai as $id) tgHapusPesan($id);
}

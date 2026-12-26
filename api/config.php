<?php
/**
 * SimISFAL — api/config.php
 * =============================================================================
 * SATU-SATUNYA tempat pengaturan umum. Dulu host/user/password database ditulis ulang di 5 file;
 * sekarang semua file cukup memanggil file ini. Ganti di sini -> berlaku di seluruh sistem.
 *
 * Dipakai oleh : api/koneksi.php, api/ble_status.php, webhook_v8.php, telegram_bot.php,
 *                sync_foto_hikvision.php, telegram.php, tools/bersih_foto.php
 * Isian rahasia (token, password alat) ada di config_rahasia.php, BUKAN di sini.
 *
 * Isi file:
 *   1. Database
 *   2. Ruangan
 *   3. Alat Hikvision (alamat saja; akun ada di config_rahasia.php)
 *   4. Log (lokasi, batas ukuran, tulisLog())
 * ============================================================================= */


/* ───────────── 1. DATABASE ───────────── */
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');            // default Laragon kosong
define('DB_NAME', 'simisfal_db');


/* ───────────── 2. RUANGAN ───────────── */
// Nama ruangan yang dipakai bila data tidak menyebutkannya. HARUS sama persis dengan kolom
// `nama` di tabel `ruangan`, karena dashboard laboran memfilter permintaan berdasarkan nama ini.
define('RUANGAN_DEFAULT', 'Lab 506');


/* ───────────── 3. ALAT HIKVISION ───────────── */
define('HIKVISION_PERANGKAT', [
    ['ip' => '192.168.33.150', 'label' => 'Device 1'],
]);


/* ───────────── 4. LOG ───────────── */
// Semua file log disimpan di folder logs/ (dilindungi logs/.htaccess, tidak bisa dibuka dari browser).
define('LOG_DIR', dirname(__DIR__) . '/logs/');
define('LOG_MAKS_BYTE', 1048576);   // 1 MB; kalau lebih, file diganti nama jadi *.lama (cadangan terakhir ditimpa)
define('DEBUG_WEBHOOK', false);     // true = catat SEMUA isi kiriman alat ke logs/webhook_log.txt (hanya untuk
                                    // mencari masalah; berisi NIM & nomor kartu, matikan lagi setelah selesai)

function pastikanFolderLog() {
    if (!is_dir(LOG_DIR)) { @mkdir(LOG_DIR, 0775, true); }
}

// Menambah satu baris ke logs/<namaFile> dengan batas ukuran (tidak tumbuh tanpa batas).
function tulisLog($namaFile, $teks) {
    pastikanFolderLog();
    $path = LOG_DIR . basename($namaFile);
    if (is_file($path) && filesize($path) > LOG_MAKS_BYTE) {
        @rename($path, $path . '.lama');
    }
    @file_put_contents($path, $teks, FILE_APPEND);
}

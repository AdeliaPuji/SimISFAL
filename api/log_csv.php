<?php
/**
 * SimISFAL — Pencatat CSV UTAMA (master log)
 * ------------------------------------------------------------------
 * Semua log dicatat ke file CSV di folder /logs/ :
 *
 *   logs/log_inventaris_utama.csv   -> semua log peminjaman & pengembalian
 *   logs/log_ruangan_utama.csv      -> semua log akses ruangan
 *
 * Kolom "Event" (hanya log inventaris; log ruangan sudah tanpa Event/ID Akses/Waktu Catat):
 *   PINJAM / KEMBALI        -> peminjaman & pengembalian inventaris
 *   SCAN / RESPONS / PINTU  -> scan RFID, respons laboran/Telegram, status pintu
 *   IMPOR                   -> data LAMA di database yang belum ada di CSV (diimpor otomatis)
 *   HAPUS                   -> data yang dihapus laboran lewat tombol "Hapus Semua" (arsip tetap disimpan)
 *
 * Tombol "Hapus Semua" di web hanya menghapus data di database/tampilan, CSV utama TIDAK ikut terhapus.
 * Kegagalan menulis CSV tidak pernah mengganggu proses utama (try/catch).
 */

const LOG_CSV_INVENTARIS = 'log_inventaris_utama.csv';
const LOG_CSV_RUANGAN    = 'log_ruangan_utama.csv';

/** Waktu sekarang di zona WIB (Asia/Jakarta) — tidak mengubah timezone global script lain. */
function logSekarang($format) {
    try { return (new DateTime('now', new DateTimeZone('Asia/Jakarta')))->format($format); }
    catch (Throwable $e) { return date($format); }
}

function logCsvAman($v) {
    $v = (string)($v ?? '');
    // Cegah CSV/Excel formula injection
    if ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false && !is_numeric($v)) $v = "'" . $v;
    return $v;
}

function logCsvPath($namaFile) {
    $dir = __DIR__ . '/../logs/';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir . $namaFile;
}

/**
 * Jika CSV sedang DIBUKA di Excel, Windows mengunci file itu dan PHP tidak bisa menulis.
 * Agar tidak ada log yang hilang, baris yang gagal ditulis disimpan di antrean (logs/.antrean_*.jsonl)
 * lalu otomatis dimasukkan ke CSV pada penulisan berikutnya (atau saat halaman Laboran dibuka) setelah file ditutup.
 */
function logAntreanPath($namaFile) { return logCsvPath('.antrean_' . $namaFile . '.jsonl'); }

/** Apakah CSV bisa ditulis sekarang (tidak sedang dikunci/dibuka program lain)? */
function logCsvBisaDitulis($namaFile) {
    $fh = @fopen(logCsvPath($namaFile), 'ab');
    if (!$fh) return false;
    fclose($fh);
    return true;
}

/** Baca baris header CSV; BOM UTF-8 dibuang dulu dari teks mentah supaya tanda kutip kolom pertama terbaca benar. */
function logCsvBacaHeader($fh) {
    $line = fgets($fh);
    if ($line === false) return null;
    $line = preg_replace('/^\xEF\xBB\xBF/', '', $line);
    return str_getcsv(rtrim($line, "\r\n"), ',', '"', '\\');
}

/** Format kolom CSV berubah (disamakan dengan tabel di web): ubah CSV lama ke susunan baru tanpa menghilangkan data. */
function logCsvMigrasi($namaFile, array $headerBaru, array $headerLama, $konversi, $hapusDuplikat = false) {
    try {
        $path = logCsvPath($namaFile);
        if (!is_file($path) || filesize($path) === 0) return true;
        $fh = @fopen($path, 'rb');
        if (!$fh) return false;
        $h = logCsvBacaHeader($fh);
        if (!$h) { fclose($fh); return true; }
        if ($h === $headerBaru || $h !== $headerLama) { fclose($fh); return true; } // sudah baru / format tak dikenal -> jangan disentuh
        $baris = [];
        while (($r = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
            if (count($r) === 1 && ($r[0] === null || $r[0] === '')) continue;
            $a = [];
            foreach ($headerLama as $i => $k) $a[$k] = $r[$i] ?? '';
            $baris[] = $konversi($a);
        }
        fclose($fh);
        if ($hapusDuplikat) { // kolom Event dihapus -> baris yang jadi identik digabung
            $unik = [];
            foreach ($baris as $b) $unik[implode("\x1f", $b)] = $b;
            $baris = array_values($unik);
        }

        $cadangan = preg_replace('/\.csv$/', '_format_lama.csv', $path);
        if (!file_exists($cadangan)) @copy($path, $cadangan);   // simpan salinan file lama

        $tmp = $path . '.baru';
        $out = @fopen($tmp, 'wb');
        if (!$out) return false;
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $headerBaru, ',', '"', '\\');
        foreach ($baris as $b) fputcsv($out, $b, ',', '"', '\\');
        fclose($out);
        if (!@rename($tmp, $path)) { @unlink($tmp); return false; } // gagal (mis. file sedang dibuka di Excel) -> coba lagi nanti
        return true;
    } catch (Throwable $e) { return false; }
}

function logCsvPastikanFormat($namaFile) {
    if ($namaFile === LOG_CSV_RUANGAN) {
        $a = logCsvMigrasi($namaFile, logHeaderRuangan(), logHeaderRuanganLama(),  'logKonversiRuanganLama');
        $b = logCsvMigrasi($namaFile, logHeaderRuangan(), logHeaderRuanganLama2(), 'logKonversiRuanganLama2', true);
        $c = logCsvMigrasi($namaFile, logHeaderRuangan(), logHeaderRuanganV1(),    'logKonversiRuanganV1');
        $d = logCsvMigrasi($namaFile, logHeaderRuangan(), logHeaderRuanganV2(),    'logKonversiRuanganV2');
        return $a && $b && $c && $d;
    }
    if ($namaFile === LOG_CSV_INVENTARIS) {
        $a = logCsvMigrasi($namaFile, logHeaderInventaris(), logHeaderInventarisLama(), 'logKonversiInventarisLama');
        $b = logCsvMigrasi($namaFile, logHeaderInventaris(), logHeaderInventarisV1(),   'logKonversiInventarisV1');
        return $a && $b;
    }
    return true;
}

/** Tulis satu atau banyak baris sekaligus (satu kali kunci file). Baris antrean ikut ditulis lebih dulu. */
function logCsvTulisBanyak($namaFile, array $header, array $kumpulanBaris) {
    try {
        $path = logCsvPath($namaFile);
        $antrean = logAntreanPath($namaFile);

        if (!logCsvPastikanFormat($namaFile)) { // file lama belum bisa diubah (terkunci) -> antrekan dulu
            foreach ($kumpulanBaris as $b) {
                @file_put_contents($antrean, json_encode($b, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
            }
            return false;
        }

        $tertunda = [];
        if (is_file($antrean)) {
            foreach ((array)@file($antrean, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
                $b = json_decode($l, true);
                if (is_array($b)) $tertunda[] = $b;
            }
        }
        $semua = array_merge($tertunda, $kumpulanBaris);
        if (!$semua) return true;

        $baru = !file_exists($path) || filesize($path) === 0;
        $fh = @fopen($path, 'ab');
        if (!$fh) { // file terkunci (mis. sedang dibuka di Excel) -> simpan ke antrean, jangan hilang
            foreach ($kumpulanBaris as $b) {
                @file_put_contents($antrean, json_encode($b, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
            }
            return false;
        }
        if (flock($fh, LOCK_EX)) {
            if ($baru) {
                fwrite($fh, "\xEF\xBB\xBF"); // BOM supaya Excel membaca UTF-8
                fputcsv($fh, $header, ',', '"', '\\');
            }
            foreach ($semua as $baris) {
                fputcsv($fh, array_map('logCsvAman', $baris), ',', '"', '\\');
            }
            fflush($fh);
            flock($fh, LOCK_UN);
            if ($tertunda) @unlink($antrean);
        }
        fclose($fh);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/** Baca CSV -> himpunan kunci unik (dari kolom-kolom bernama $kolomKunci), untuk deteksi data yang sudah tercatat. */
function logCsvBacaKunci($namaFile, array $kolomKunci) {
    $kunci = [];
    try {
        $path = logCsvPath($namaFile);
        if (!file_exists($path)) return $kunci;
        $fh = @fopen($path, 'rb');
        if (!$fh) return $kunci;
        $header = logCsvBacaHeader($fh);
        if ($header) {
            $idx = [];
            foreach ($kolomKunci as $k) { $p = array_search($k, $header, true); if ($p === false) { fclose($fh); return $kunci; } $idx[] = $p; }
            while (($r = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
                $bagian = [];
                foreach ($idx as $i) $bagian[] = $r[$i] ?? '';
                $kunci[implode('|', $bagian)] = true;
            }
        }
        fclose($fh);
    } catch (Throwable $e) { /* abaikan */ }
    return $kunci;
}

/* ===================== TAMPILAN SAMA DENGAN WEB ===================== */

/** 'YYYY-MM-DD HH:MM:SS' -> jam saja (HH:MM:SS); kalau beda hari dari $tglAcuan, tampilkan tanggal + jam. */
function logJam($w, $tglAcuan) {
    $w = (string)($w ?? '');
    if ($w === '') return '';
    return (substr($w, 0, 10) !== $tglAcuan) ? substr($w, 0, 16) : substr($w, 11, 8);
}
function logFotoNama($p) { $p = trim((string)($p ?? '')); return $p === '' ? '' : basename($p); }

/* ===================== INVENTARIS ===================== */

/* Susunan kolom = tabel di web (Data Peminjaman); kolom teknis di paling kanan. */
function logHeaderInventaris() {
    return ['Nama','NIM','Kelas','Smt','Hari','Tanggal','Komponen','Tujuan','Pembimbing','Workshop','Jaminan','Kondisi Pinjam','Laboran Pinjam',
            'Status','Kondisi Kembali','Laboran Kembali','Foto Pinjam','Foto Kembali','Waktu Kembali',
            'Keterangan Kondisi','Event','ID','Waktu Pinjam','Waktu Catat'];
}
/* Format sebelum ada Jaminan / Workshop / Laboran — hanya untuk migrasi CSV lama. */
function logHeaderInventarisV1() {
    return ['Nama','NIM','Kelas','Smt','Hari','Tanggal','Komponen','Tujuan','Pembimbing','Status','Kondisi','Foto Pinjam','Foto Kembali','Waktu Kembali',
            'Keterangan Kondisi','Event','ID','Waktu Pinjam','Waktu Catat'];
}
function logKonversiInventarisV1(array $a) {
    $r = ['id'=>$a['ID'],'nama'=>$a['Nama'],'nim'=>$a['NIM'],'kelas'=>$a['Kelas'],'semester'=>$a['Smt'],'hari'=>$a['Hari'],
          'tanggal'=>$a['Tanggal'],'komponen'=>$a['Komponen'],'tujuan'=>$a['Tujuan'],'pembimbing'=>$a['Pembimbing'],
          'status'=>$a['Status'],'kondisi'=>$a['Kondisi'],'keterangan_kondisi'=>$a['Keterangan Kondisi'],
          'foto'=>$a['Foto Pinjam'],'foto_kembali'=>$a['Foto Kembali'],'waktu_pinjam'=>$a['Waktu Pinjam'],'waktu_kembali'=>$a['Waktu Kembali']];
    return logBarisInventaris($r, $a['Event'], $a['Waktu Catat']);
}
function logHeaderInventarisLama() {
    return ['Waktu Catat','Tanggal Log','Event','ID','Nama','NIM','Kelas','Semester','Hari','Tanggal Pinjam','Komponen','Tujuan','Pembimbing','Status','Kondisi','Keterangan Kondisi','Foto Pinjam','Foto Kembali','Waktu Pinjam','Waktu Kembali'];
}
function logBarisInventaris(array $r, $event, $waktuCatat = null) {
    $k = $r['kondisi'] ?? '';
    if ($k === 'Tidak Oke') $k = 'Rusak';
    $kp = $r['kondisi_pinjam'] ?? '';
    if ($kp === 'Tidak Oke') $kp = 'Rusak';
    return [$r['nama'], $r['nim'], $r['kelas'] ?? '', $r['semester'], $r['hari'], $r['tanggal'], $r['komponen'], $r['tujuan'],
            ($r['pembimbing'] ?? '') !== '' ? $r['pembimbing'] : '-',
            $r['workshop'] ?? '', $r['jaminan'] ?? '', $kp, $r['laboran_pinjam'] ?? '',
            $r['status'], $k, $r['laboran_kembali'] ?? '',
            logFotoNama($r['foto'] ?? ''), logFotoNama($r['foto_kembali'] ?? ''), $r['waktu_kembali'] ?? '',
            $r['keterangan_kondisi'] ?? '', $event, $r['id'], $r['waktu_pinjam'] ?? '', $waktuCatat ?? logSekarang('Y-m-d H:i:s')];
}
function logKonversiInventarisLama(array $a) {
    $r = ['id'=>$a['ID'],'nama'=>$a['Nama'],'nim'=>$a['NIM'],'kelas'=>$a['Kelas'],'semester'=>$a['Semester'],'hari'=>$a['Hari'],
          'tanggal'=>$a['Tanggal Pinjam'],'komponen'=>$a['Komponen'],'tujuan'=>$a['Tujuan'],'pembimbing'=>$a['Pembimbing'],
          'status'=>$a['Status'],'kondisi'=>$a['Kondisi'],'keterangan_kondisi'=>$a['Keterangan Kondisi'],
          'foto'=>$a['Foto Pinjam'],'foto_kembali'=>$a['Foto Kembali'],'waktu_pinjam'=>$a['Waktu Pinjam'],'waktu_kembali'=>$a['Waktu Kembali']];
    return logBarisInventaris($r, $a['Event'], $a['Waktu Catat']);
}

/** Catat log INVENTARIS. $ids: array id peminjaman. $event: PINJAM | KEMBALI */
function catatLogInventaris($conn, array $ids, $event) {
    try {
        $ids = array_filter(array_map('intval', $ids));
        if (!$ids) return;
        // Pertama kali CSV dibuat: impor dulu data lama di database (kecuali yang sedang dicatat sekarang)
        if (!file_exists(logCsvPath(LOG_CSV_INVENTARIS))) sinkronLogInventaris($conn, $ids);
        $q = $conn->query("SELECT * FROM peminjaman WHERE id IN (" . implode(',', $ids) . ") ORDER BY id ASC");
        if (!$q) return;
        $baris = [];
        while ($r = $q->fetch_assoc()) $baris[] = logBarisInventaris($r, $event);
        logCsvTulisBanyak(LOG_CSV_INVENTARIS, logHeaderInventaris(), $baris);
    } catch (Throwable $e) { /* abaikan */ }
}

/** Impor data peminjaman di database yang BELUM ada di CSV (event IMPOR). Mengembalikan jumlah baris yang diimpor. */
function sinkronLogInventaris($conn, array $kecualiIds = []) {
    try {
        logCsvTulisBanyak(LOG_CSV_INVENTARIS, logHeaderInventaris(), []); // tulis antrean yang tertunda
        if (!logCsvBisaDitulis(LOG_CSV_INVENTARIS)) return 0;             // sedang dibuka program lain -> nanti saja
        $ada = logCsvBacaKunci(LOG_CSV_INVENTARIS, ['ID','NIM','Waktu Pinjam']);
        $q = $conn->query("SELECT * FROM peminjaman ORDER BY id ASC");
        if (!$q) return 0;
        $baris = [];
        while ($r = $q->fetch_assoc()) {
            if (in_array((int)$r['id'], $kecualiIds, true)) continue;
            $k = $r['id'] . '|' . $r['nim'] . '|' . ($r['waktu_pinjam'] ?? '');
            if (isset($ada[$k])) continue;
            $baris[] = logBarisInventaris($r, 'IMPOR');
        }
        logCsvTulisBanyak(LOG_CSV_INVENTARIS, logHeaderInventaris(), $baris);
        return count($baris);
    } catch (Throwable $e) { return 0; }
}

/** Dipanggil SEBELUM data peminjaman dihapus: pastikan semuanya sudah ada di CSV, lalu tandai HAPUS. */
function catatHapusInventaris($conn) {
    try {
        sinkronLogInventaris($conn);
        $q = $conn->query("SELECT * FROM peminjaman ORDER BY id ASC");
        if (!$q) return;
        $baris = [];
        while ($r = $q->fetch_assoc()) $baris[] = logBarisInventaris($r, 'HAPUS');
        logCsvTulisBanyak(LOG_CSV_INVENTARIS, logHeaderInventaris(), $baris);
    } catch (Throwable $e) { /* abaikan */ }
}

/* ===================== RUANGAN ===================== */

/* Susunan kolom = tabel Log Akses Ruangan di web. Kolom Event, ID Akses, Waktu Catat sudah dihapus. */
function logHeaderRuangan() {
    return ['Tanggal','Nama','NIM','Kelas','Ruangan','Jam Respons','Jam Scan Masuk','Jam Scan Keluar','Status','Pintu','Laboran Verifikator'];
}
/* Format sebelum ada kolom Laboran Verifikator — hanya untuk migrasi CSV lama. */
function logHeaderRuanganV1() {
    return ['Tanggal','Nama','NIM','Kelas','Ruangan','Jam Respons','Jam Scan Masuk','Jam Scan Keluar','Status','Pintu'];
}
/* Format versi sebelumnya (kolom terakhir bernama 'Laboran Pengizin'). */
function logHeaderRuanganV2() {
    return ['Tanggal','Nama','NIM','Kelas','Ruangan','Jam Respons','Jam Scan Masuk','Jam Scan Keluar','Status','Pintu','Laboran Pengizin'];
}
function logKonversiRuanganV2(array $a) {
    return [$a['Tanggal'],$a['Nama'],$a['NIM'],$a['Kelas'],$a['Ruangan'],$a['Jam Respons'],
            $a['Jam Scan Masuk'],$a['Jam Scan Keluar'],$a['Status'],$a['Pintu'],$a['Laboran Pengizin']];
}
function logKonversiRuanganV1(array $a) {
    return [$a['Tanggal'],$a['Nama'],$a['NIM'],$a['Kelas'],$a['Ruangan'],$a['Jam Respons'],
            $a['Jam Scan Masuk'],$a['Jam Scan Keluar'],$a['Status'],$a['Pintu'],''];
}
/* Format sebelumnya (dengan Event, ID Akses, Waktu Catat) — hanya untuk migrasi CSV lama. */
function logHeaderRuanganLama2() {
    return ['Tanggal','Nama','NIM','Kelas','Ruangan','Jam Scan Masuk','Jam Scan Keluar','Status','Pintu','Jam Respons','Event','ID Akses','Waktu Catat'];
}
function logKonversiRuanganLama2(array $a) {
    // Baris format PALING lama yang nyangkut di file berformat baru (kolom ke-4 berisi nama Event) -> petakan ulang per posisi
    if (in_array($a['Kelas'], ['SCAN','RESPONS','PINTU','IMPOR','HAPUS'], true)) {
        $lama = array_combine(logHeaderRuanganLama(), [$a['Tanggal'],$a['Nama'],$a['NIM'],$a['Kelas'],$a['Ruangan'],$a['Jam Scan Masuk'],
            $a['Jam Scan Keluar'],$a['Status'],$a['Pintu'],$a['Jam Respons'],$a['Event'],$a['ID Akses'],$a['Waktu Catat']]);
        return logKonversiRuanganLama($lama);
    }
    return [$a['Tanggal'],$a['Nama'],$a['NIM'],$a['Kelas'],$a['Ruangan'],$a['Jam Respons'],
            $a['Jam Scan Masuk'],$a['Jam Scan Keluar'],$a['Status'],$a['Pintu'],''];
}
function logHeaderRuanganLama() {
    return ['Waktu Catat','Tanggal','ID Akses','Event','Nama','NIM','Kelas','Ruangan','Arah','Status','Status Pintu','Waktu Scan','Waktu Respons'];
}
function logBarisRuangan(array $r, $event, $waktuCatat = null) {
    $tgl    = substr((string)$r['waktu_scan'], 0, 10);
    $jam    = logJam($r['waktu_scan'], $tgl);
    $keluar = (($r['arah'] ?? 'masuk') === 'keluar');
    return [$tgl, $r['nama'] ?? '', $r['nim'], $r['kelas'] ?? '', $r['ruangan'],
            logJam($r['waktu_respons'] ?? '', $tgl),
            $keluar ? '' : $jam, $keluar ? $jam : '',
            ucfirst((string)$r['status']), ucfirst((string)($r['status_pintu'] ?? '')),
            $r['laboran_verifikator'] ?? ''];
}
function logKonversiRuanganLama(array $a) {
    $r = ['id'=>$a['ID Akses'],'nim'=>$a['NIM'],'nama'=>$a['Nama'],'kelas'=>$a['Kelas'],'ruangan'=>$a['Ruangan'],'arah'=>$a['Arah'],
          'status'=>$a['Status'],'status_pintu'=>$a['Status Pintu'],'waktu_scan'=>$a['Waktu Scan'],'waktu_respons'=>$a['Waktu Respons']];
    return logBarisRuangan($r, $a['Event'], $a['Waktu Catat']);
}
/** Kolom pembentuk kunci unik baris ruangan (tanpa ID Akses, karena kolom itu sudah dihapus). */
function logKolomKunciRuangan() { return ['Tanggal','NIM','Jam Respons','Jam Scan Masuk','Jam Scan Keluar','Status','Pintu']; }
/** Kunci unik satu baris database ruangan, sama dengan yang terbaca dari CSV (untuk deteksi data yang belum tercatat). */
function logKunciRuangan(array $r) {
    $b = logBarisRuangan($r, '');
    return implode('|', [$b[0], $b[2], $b[5], $b[6], $b[7], $b[8], $b[9]]);
}
function logSqlRuangan($where = '') {
    return "SELECT ar.*, m.nama, m.kelas FROM akses_ruangan ar LEFT JOIN mahasiswa_rfid m ON ar.nim = m.nim $where ORDER BY ar.id ASC";
}

/** Catat log RUANGAN. $event: SCAN | RESPONS | PINTU */
function catatLogRuangan($conn, $idAkses, $event) {
    try {
        $id = (int)$idAkses;
        if ($id < 1) return;
        if (!file_exists(logCsvPath(LOG_CSV_RUANGAN))) sinkronLogRuangan($conn, [$id]);
        $q = $conn->query(logSqlRuangan("WHERE ar.id = $id"));
        $r = $q ? $q->fetch_assoc() : null;
        if (!$r) return;
        logCsvPastikanFormat(LOG_CSV_RUANGAN);
        $ada = logCsvBacaKunci(LOG_CSV_RUANGAN, logKolomKunciRuangan());
        if (isset($ada[logKunciRuangan($r)])) return; // tanpa kolom Event/ID, baris identik tidak perlu dicatat ulang
        logCsvTulisBanyak(LOG_CSV_RUANGAN, logHeaderRuangan(), [logBarisRuangan($r, $event)]);
    } catch (Throwable $e) { /* abaikan */ }
}

/** Impor data akses ruangan di database yang BELUM ada di CSV (event IMPOR). */
function sinkronLogRuangan($conn, array $kecualiIds = []) {
    try {
        logCsvTulisBanyak(LOG_CSV_RUANGAN, logHeaderRuangan(), []);   // tulis antrean yang tertunda
        if (!logCsvBisaDitulis(LOG_CSV_RUANGAN)) return 0;            // sedang dibuka program lain -> nanti saja
        $ada = logCsvBacaKunci(LOG_CSV_RUANGAN, logKolomKunciRuangan());
        $q = $conn->query(logSqlRuangan());
        if (!$q) return 0;
        $baris = [];
        while ($r = $q->fetch_assoc()) {
            if (in_array((int)$r['id'], $kecualiIds, true)) continue;
            $k = logKunciRuangan($r);
            if (isset($ada[$k])) continue;
            $baris[] = logBarisRuangan($r, 'IMPOR');
        }
        logCsvTulisBanyak(LOG_CSV_RUANGAN, logHeaderRuangan(), $baris);
        return count($baris);
    } catch (Throwable $e) { return 0; }
}

/** Dipanggil SEBELUM log ruangan dihapus. $ruangan kosong = semua ruangan. */
function catatHapusRuangan($conn, $ruanganEscaped = '') {
    try {
        // Tanpa kolom Event tidak ada lagi baris "HAPUS" — cukup pastikan semua data sudah diarsipkan di CSV.
        sinkronLogRuangan($conn);
    } catch (Throwable $e) { /* abaikan */ }
}

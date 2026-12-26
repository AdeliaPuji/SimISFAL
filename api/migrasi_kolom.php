<?php
/**
 * SimISFAL — Migrasi kolom otomatis
 * ------------------------------------------------------------------
 * Menambah kolom baru ke database lama TANPA import ulang (aman dipanggil berkali-kali:
 * hanya menambah kolom yang belum ada, data lama tidak disentuh).
 *
 *  peminjaman    : jaminan, workshop, kondisi_pinjam, keterangan_pinjam, laboran_pinjam, laboran_kembali
 *  akses_ruangan : laboran_verifikator  (nama laboran yang memutuskan: mengizinkan ATAU menolak akses)
 */
function pastikanKolomBaru($conn) {
    static $sudah = false;
    if ($sudah) return;
    $sudah = true;
    try {
        $perluTabel = [
            'peminjaman' => [
                'jaminan'           => "VARCHAR(50) DEFAULT NULL",
                'workshop'          => "VARCHAR(200) DEFAULT NULL",
                'kondisi_pinjam'    => "ENUM('Oke','Tidak Oke') DEFAULT NULL",
                'keterangan_pinjam' => "TEXT DEFAULT NULL",
                'laboran_pinjam'    => "VARCHAR(100) DEFAULT NULL",
                'laboran_kembali'   => "VARCHAR(100) DEFAULT NULL",
            ],
            'akses_ruangan' => [
                'laboran_verifikator'      => "VARCHAR(100) DEFAULT NULL",
            ],
        ];
        // Versi sebelumnya memakai nama kolom 'laboran_izin' -> ganti nama (data tidak hilang)
        $cek = $conn->query("SHOW COLUMNS FROM `akses_ruangan` LIKE 'laboran_izin'");
        if ($cek && $cek->num_rows > 0) {
            $conn->query("ALTER TABLE `akses_ruangan` CHANGE `laboran_izin` `laboran_verifikator` VARCHAR(100) DEFAULT NULL");
        }
        // status_pintu: tambah nilai 'terkunci' (scan KELUAR dicatat tanpa membuka pintu)
        $cekPintu = $conn->query("SHOW COLUMNS FROM `akses_ruangan` LIKE 'status_pintu'");
        if ($cekPintu && ($rp = $cekPintu->fetch_assoc()) && strpos($rp['Type'], 'terkunci') === false) {
            $conn->query("ALTER TABLE `akses_ruangan` MODIFY `status_pintu` ENUM('terbuka','gagal','terkunci') DEFAULT NULL");
        }
        foreach ($perluTabel as $tabel => $kolomBaru) {
            $ada = [];
            $q = $conn->query("SHOW COLUMNS FROM `$tabel`");
            if (!$q) continue;
            while ($r = $q->fetch_assoc()) $ada[$r['Field']] = true;
            foreach ($kolomBaru as $nama => $def) {
                if (!isset($ada[$nama])) $conn->query("ALTER TABLE `$tabel` ADD COLUMN `$nama` $def");
            }
        }
    } catch (Throwable $e) { /* jangan ganggu proses utama */ }
}

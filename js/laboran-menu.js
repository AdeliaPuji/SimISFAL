/* =============================================================================
   SimISFAL — js/laboran-menu.js
   Halaman : laboran/menu.html (Menu Utama Laboran)
   Fungsi  : Menu utama laboran + lencana notifikasi kalau ada permintaan akses ruangan yang menunggu.
   Butuh   : js/common.js (wajibLoginLaboran, logout), api/api_ruangan.php (ada_menunggu)

   Isi file (urut dari atas ke bawah):
     1. NOTIFIKASI PERMINTAAN AKSES (polling tiap 5 detik)
   ============================================================================= */

// Cek login
wajibLoginLaboran();

/* ───────────── 1. NOTIFIKASI PERMINTAAN AKSES (polling tiap 5 detik) ───────────── */
function cekPermintaanAktif() {
  const notif = document.getElementById('notifAkses');
  const badge = document.getElementById('badgeAkses');
  fetch('../api/api_ruangan.php?action=ada_menunggu')
    .then(r => r.json())
    .then(data => {
      if (data.ada) {
        notif.style.display = 'flex';
        badge.style.display = 'flex';
      } else {
        notif.style.display = 'none';
        badge.style.display = 'none';
      }
    })
    .catch(() => {
      // Gagal terhubung ke server/DB — sembunyikan notifikasi supaya tidak "nyangkut" tampil terus
      notif.style.display = 'none';
      badge.style.display = 'none';
    });
}

cekPermintaanAktif();
setInterval(cekPermintaanAktif, 5000);

/* =============================================================================
   SimISFAL — js/laboran-login.js
   Halaman : laboran/login.html (Login Laboran)
   Fungsi  : Login laboran, dan menampilkan peringatan kalau ada permintaan akses ruangan yang menunggu.
   Butuh   : js/common.js (togglePw), api/api_auth.php, api/api_ruangan.php

   Isi file (urut dari atas ke bawah):
     1. CEK STATUS LOGIN & NOTIFIKASI PERMINTAAN AKSES
     2. PROSES LOGIN
   ============================================================================= */

/* ───────────── 1. CEK STATUS LOGIN & NOTIFIKASI PERMINTAAN AKSES ───────────── */
if (sessionStorage.getItem('laboranLogin') === 'true') {
  window.location.href = 'menu.html';
}

// Cek apakah ada permintaan akses ruangan yang sedang menunggu
function cekNotifAkses() {
  fetch('../api/api_ruangan.php?action=ada_menunggu')
    .then(r => r.json())
    .then(data => {
      document.getElementById('notifAksesLogin').style.display = data.ada ? 'flex' : 'none';
    })
    .catch(() => {
      document.getElementById('notifAksesLogin').style.display = 'none';
    });
}
cekNotifAkses();
setInterval(cekNotifAkses, 6000); // cek ulang tiap 6 detik

/* ───────────── 2. PROSES LOGIN ───────────── */
function doLogin() {
  const pw  = document.getElementById('password').value;
  const btn = document.getElementById('btnLogin');
  const err = document.getElementById('errorMsg');

  if (!pw) { document.getElementById('password').focus(); return; }

  btn.textContent = 'Memverifikasi...';
  btn.disabled = true;
  err.style.display = 'none';

  const fd = new FormData();
  fd.append('password', pw);

  fetch('../api/api_auth.php?action=login', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(data => {
      if (data.sukses) {
        sessionStorage.setItem('laboranLogin', 'true');
        window.location.href = 'menu.html';
      } else {
        err.textContent = data.pesan || 'Password salah. Silakan coba lagi.';
        err.style.display = 'block';
        document.getElementById('password').value = '';
        document.getElementById('password').focus();
        btn.textContent = 'Login';
        btn.disabled = false;
      }
    })
    .catch(() => {
      // Fallback jika PHP belum jalan (Laragon belum start)
      if (pw === '12345678') {
        sessionStorage.setItem('laboranLogin', 'true');
        window.location.href = 'menu.html';
      } else {
        err.textContent = 'Gagal terhubung ke server. Pastikan Laragon aktif.';
        err.style.display = 'block';
        btn.textContent = 'Login';
        btn.disabled = false;
      }
    });
}

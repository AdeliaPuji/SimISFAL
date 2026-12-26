/* =============================================================================
   SimISFAL — js/common.js
   Fungsi bantu yang dipakai BERSAMA oleh banyak halaman.
   Dulu fungsi-fungsi ini ditulis ulang (copy-paste) di setiap halaman; sekarang cukup
   di sini. Halaman memuatnya lebih dulu:

       <script src="../js/common.js"></script>
       <script src="../js/<nama-halaman>.js"></script>

   Isi file:
     1. Keamanan tampilan ........ esc()
     2. Login laboran ............ wajibLoginLaboran(), logout()
     3. Komponen tampilan ........ showToast(), setLoading(), togglePw()
     4. Tanggal .................. hariIniLokal()
     5. Export CSV ............... csvSel(), buatCSV(), unduhCSV(), csvJam(), csvTgl()
     6. Pemasang event ........... menghubungkan atribut data-* di HTML ke fungsi JS (HTML tanpa onclick)
   ============================================================================= */


/* ───────────── 1. KEAMANAN TAMPILAN ───────────── */

// Mengubah karakter berbahaya (< > & " ') jadi aman sebelum dimasukkan ke innerHTML.
// Wajib dipakai untuk SEMUA teks yang berasal dari input pengguna / database (mencegah XSS).
function esc(v) {
  return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}


/* ───────────── 2. LOGIN LABORAN ───────────── */
// Status login disimpan di sessionStorage (hilang otomatis saat tab ditutup).

// Dipanggil di awal halaman laboran: kalau belum login, lempar ke halaman login.
function wajibLoginLaboran() {
  if (sessionStorage.getItem('laboranLogin') !== 'true') window.location.href = 'login.html';
}

function logout() {
  if (confirm('Yakin ingin keluar?')) {
    sessionStorage.removeItem('laboranLogin');
    window.location.href = '../index.html';
  }
}


/* ───────────── 3. KOMPONEN TAMPILAN ───────────── */

// Notifikasi kecil di pojok layar. Butuh elemen #toast, #toastIcon, #toastMsg di HTML.
// type: 'success' | 'danger' | 'warning'
function showToast(msg, type = 'success') {
  const t = document.getElementById('toast');
  const icons = { success: '✓', danger: '✕', warning: '!' };
  t.className = 'toast ' + type;
  document.getElementById('toastIcon').textContent = icons[type] || 'i';
  document.getElementById('toastMsg').textContent = msg;
  t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), 3500);
}

// Tombol berubah jadi "Mengirim..." + tanda bulat berputar dan tidak bisa diklik dua kali.
// setLoading(tombol, true, 'Mengirim...')  → mulai loading
// setLoading(tombol, false)                → kembalikan teks & fungsi tombol seperti semula
function setLoading(btn, aktif, teks) {
  if (!btn) return;
  if (aktif) {
    if (btn.dataset.teksAsal === undefined) btn.dataset.teksAsal = btn.innerHTML;
    btn.disabled = true; btn.classList.add('btn-loading');
    if (teks) btn.textContent = teks;
  } else {
    btn.disabled = false; btn.classList.remove('btn-loading');
    if (btn.dataset.teksAsal !== undefined) { btn.innerHTML = btn.dataset.teksAsal; delete btn.dataset.teksAsal; }
  }
}

// Tombol "mata" untuk melihat / menyembunyikan isi kolom password.
function togglePw(id, btn) {
  const el = document.getElementById(id);
  const tampil = el.type === 'password';
  el.type = tampil ? 'text' : 'password';
  btn.classList.toggle('tampil', tampil);
}


/* ───────────── 4. TANGGAL ───────────── */

// Tanggal hari ini menurut jam KOMPUTER pengguna, format YYYY-MM-DD
// (tidak memakai toISOString karena itu memakai zona waktu UTC dan bisa mundur sehari).
function hariIniLokal() {
  const d = new Date();
  return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}


/* ───────────── 5. EXPORT CSV ───────────── */

// Membungkus satu sel CSV dengan tanda kutip. Awalan = + - @ diberi ' agar Excel tidak
// menganggapnya rumus (celah keamanan "CSV injection").
function csvSel(v) {
  let t = String(v ?? '');
  if (/^[=+\-@]/.test(t) && t.length > 1 && isNaN(Number(t))) t = "'" + t;
  return '"' + t.replace(/"/g, '""') + '"';
}

// Menggabungkan header + baris-baris data menjadi satu teks CSV.
function buatCSV(header, baris) {
  return [header, ...baris].map(r => r.map(csvSel).join(',')).join('\r\n');
}

// Memicu unduhan file CSV di browser. "\ufeff" = penanda UTF-8 supaya Excel membaca huruf dengan benar.
function unduhCSV(teks, namaFile) {
  const blob = new Blob(['\ufeff' + teks], { type: 'text/csv;charset=utf-8;' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = namaFile;
  a.click();
}

// Mengambil bagian jam (HH:MM:SS) dari "YYYY-MM-DD HH:MM:SS".
// Kalau tanggalnya berbeda dari tanggal acuan, tampilkan tanggal + jam (YYYY-MM-DD HH:MM).
const csvJam = (w, tglAcuan) => !w ? '' : (tglAcuan && w.slice(0, 10) !== tglAcuan ? w.slice(0, 16) : w.slice(11, 19));

// Mengambil bagian tanggal (YYYY-MM-DD).
const csvTgl = w => (w || '').slice(0, 10);


/* ───────────── 6. PEMASANG EVENT (HTML tidak berisi JavaScript) ─────────────
   HTML cukup memberi atribut pada elemen; fungsinya tetap ditulis di js/<halaman>.js.

     data-klik="namaFungsi"        dipanggil saat elemen diklik
     data-arg="nilai"              argumen pertama untuk data-klik (teks; "true"/"false" jadi boolean)
     data-klik-latar="namaFungsi"  dipanggil hanya bila yang diklik LATAR elemen itu sendiri
                                   (mis. klik area gelap di luar kotak modal)
     data-ubah="namaFungsi"        saat nilai berubah (select, tanggal)  -> dipanggil dengan nilai elemen
     data-ketik="namaFungsi"       saat mengetik (kolom cari)            -> dipanggil dengan nilai elemen
     data-enter="namaFungsi"       saat tombol Enter ditekan di elemen itu

   Fungsi dipanggil sebagai namaFungsi(arg, elemen, event).
   Contoh:  <button data-klik="gantiTab" data-arg="komponen">  ->  gantiTab('komponen', tombolnya, event)
   Elemen <a> yang punya data-klik otomatis tidak berpindah halaman (seperti "return false" dulu).
   Pemasangan memakai delegasi pada document, jadi elemen yang dibuat belakangan oleh JS juga ikut berfungsi. */

function panggilFungsi(nama, arg, el, e) {
  const fn = window[nama];
  if (typeof fn === 'function') { return fn(arg, el, e); }
  console.warn('SimISFAL: fungsi "' + nama + '" tidak ditemukan (data-* di HTML salah ketik?)');
}

function bacaArg(el) {
  const a = el.dataset.arg;
  if (a === 'true') return true;
  if (a === 'false') return false;
  return a;
}

// Dipakai oleh data-klik="sembunyikan": menyembunyikan elemen itu sendiri (mis. penutup foto layar penuh).
function sembunyikan(arg, el) { el.style.display = 'none'; }

document.addEventListener('click', (e) => {
  // klik pada LATAR elemen itu sendiri (bukan anak-anaknya)
  const latar = e.target.closest('[data-klik-latar]');
  if (latar && e.target === latar) { panggilFungsi(latar.dataset.klikLatar, undefined, latar, e); }

  // data-klik: jalankan dari elemen terdalam ke luar (sama seperti onclick yang menggelembung)
  for (let el = e.target.closest('[data-klik]'); el; el = el.parentElement && el.parentElement.closest('[data-klik]')) {
    if (el.tagName === 'A') { e.preventDefault(); }
    panggilFungsi(el.dataset.klik, bacaArg(el), el, e);
  }
});

document.addEventListener('change', (e) => {
  const el = e.target.closest('[data-ubah]');
  if (el) { panggilFungsi(el.dataset.ubah, el.value, el, e); }
});

document.addEventListener('input', (e) => {
  const el = e.target.closest('[data-ketik]');
  if (el) { panggilFungsi(el.dataset.ketik, el.value, el, e); }
});

document.addEventListener('keydown', (e) => {
  if (e.key !== 'Enter') return;
  const el = e.target.closest('[data-enter]');
  if (el) { panggilFungsi(el.dataset.enter, el.value, el, e); }
});

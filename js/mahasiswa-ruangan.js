/* =============================================================================
   SimISFAL — js/mahasiswa-ruangan.js
   Halaman : mahasiswa/ruangan.html (Status Akses Ruangan)
   Fungsi  : Mahasiswa memasukkan NIM, halaman memantau status akses secara berkala:
             menunggu -> diizinkan / ditolak (tampil nama laboran yang memverifikasi) -> pintu terbuka.
   Butuh   : api/api_ruangan.php (cek_status)

   Isi file (urut dari atas ke bawah):
     1. VARIABEL GLOBAL
     2. JAM LIVE
     3. CEK NIM & POLLING STATUS
     4. TAMPILAN STATUS (masuk / keluar / kartu status)
     5. INDIKATOR LANGKAH (Step 1-3)
   ============================================================================= */

/* ───────────── 1. VARIABEL GLOBAL ───────────── */
let nimAktif = '';
let pollingInterval = null;
let modeKeluar = false;   // true kalau scan terakhir mahasiswa ini adalah CHECK OUT

// Isi otomatis NIM dari akun lokal (kalau mahasiswa sudah pernah isi data di perangkat ini)
// supaya tidak perlu ketik ulang — cukup tekan "Cek Status".
(function isiNIMDariAkunLokal() {
  try {
    const akun = JSON.parse(localStorage.getItem('simisfal_akun_mahasiswa') || 'null');
    if (akun && akun.nim) document.getElementById('inputNIM').value = akun.nim;
  } catch(e) {}
})();

/* ───────────── 2. JAM LIVE ───────────── */
function updateJam() {
  const now = new Date();
  document.getElementById('jamLive').textContent = now.toLocaleTimeString('id-ID', { hour:'2-digit', minute:'2-digit' });
  document.getElementById('tglLive').textContent = now.toLocaleDateString('id-ID', { day:'numeric', month:'short', year:'2-digit' });
}
setInterval(updateJam, 1000);

/* ───────────── 3. CEK NIM & POLLING STATUS ───────────── */
function cekStatusNIM() {
  const nim = document.getElementById('inputNIM').value.trim();
  if (!nim) { document.getElementById('inputNIM').focus(); return; }

  fetch('../api/api_ruangan.php?action=cek_status&nim=' + encodeURIComponent(nim))
    .then(r => r.json())
    .then(data => {
      if (!data.ditemukan) {
        document.getElementById('errorNIM').style.display = 'block';
        return;
      }
      document.getElementById('errorNIM').style.display = 'none';
      nimAktif = nim;
      tampilStatus(data);
      document.getElementById('halamanNIM').style.display = 'none';
      document.getElementById('halamanStatus').style.display = 'block';
      updateJam();
      // Polling tiap 3 detik
      pollingInterval = setInterval(() => pollingStatus(), 3000);
    })
    .catch(() => {
      document.getElementById('errorNIM').textContent = 'Gagal terhubung ke server. Pastikan Laragon aktif.';
      document.getElementById('errorNIM').style.display = 'block';
    });
}

// Polling status
function pollingStatus() {
  if (!nimAktif) return;
  fetch('../api/api_ruangan.php?action=cek_status&nim=' + encodeURIComponent(nimAktif))
    .then(r => r.json())
    .then(data => { if (data.ditemukan) tampilStatus(data); });
}

/* ───────────── 4. TAMPILAN STATUS (masuk / keluar / kartu status) ───────────── */
function tampilStatus(data) {
  document.getElementById('msNama').textContent = data.nama || '-';
  document.getElementById('msKelas').textContent = (data.kelas || '-') + ' — Semester ' + (data.semester || '-');
  document.getElementById('msNIM').textContent = 'NIM: ' + data.nim;
  document.getElementById('infoRuangan').textContent = data.ruangan || 'Lab 506';
  document.getElementById('infoWaktuScan').textContent = data.waktu_scan || '-';

  // Scan terakhir adalah CHECK OUT di Hikvision -> tampilkan bahwa mahasiswa sudah keluar
  if (data.arah === 'keluar') {
    tampilKeluar();
    return;
  }
  if (modeKeluar) kembaliModeMasuk();   // mahasiswa scan masuk lagi setelah keluar

  updateStatusCard(data.status, data.status_pintu, data.laboran_verifikator);
}

// Tampilan saat mahasiswa CHECK OUT
function tampilKeluar() {
  modeKeluar = true;
  document.getElementById('statusCard').className = 'status-card diizinkan';
  document.getElementById('statusIcon').textContent  = '👋';
  document.getElementById('statusLabel').textContent = 'Anda telah meninggalkan ruangan ini';
  document.getElementById('statusDesc').textContent  = 'Check out berhasil dicatat. Terima kasih telah menggunakan laboratorium.';
  document.getElementById('dotsAnim').classList.add('hidden');
  const infoStat = document.getElementById('infoStatusSaatIni');
  infoStat.textContent = 'Telah Keluar';
  infoStat.style.color = '#16a34a';
  // Tahapan akses & banner pintu hanya relevan untuk proses MASUK
  document.getElementById('stepsCard').style.display = 'none';
  document.getElementById('pintuBanner').classList.remove('show');
  document.getElementById('gajalBanner').classList.remove('show');
}

// Kembali ke tampilan MASUK (kalau setelah keluar mahasiswa scan masuk lagi)
function kembaliModeMasuk() {
  modeKeluar = false;
  document.getElementById('stepsCard').style.display = '';
  setStep(4, 'wait');
  setStep(5, 'wait');
}

function updateStatusCard(status, statusPintu, laboranVerifikator) {
  const card  = document.getElementById('statusCard');
  const icon  = document.getElementById('statusIcon');
  const label = document.getElementById('statusLabel');
  const desc  = document.getElementById('statusDesc');
  const dots  = document.getElementById('dotsAnim');
  const infoStat = document.getElementById('infoStatusSaatIni');
  const infoLab  = document.getElementById('infoLaboran');
  const s3sub    = document.getElementById('s3sub');
  const namaLab  = (laboranVerifikator || '').trim();
  // Nama laboran hanya ditampilkan kalau akses sudah diizinkan
  // Nama laboran tampil kalau sudah ada keputusan (diizinkan ATAU ditolak)
  infoLab.textContent = ((status === 'diizinkan' || status === 'ditolak') && namaLab) ? namaLab : '-';

  if (status === 'diizinkan') {
    card.className = 'status-card diizinkan';
    icon.textContent = '✅';
    label.textContent = 'Akses Diizinkan';
    desc.textContent = namaLab
      ? 'Akses diizinkan oleh laboran: ' + namaLab + '. Pintu sedang dibuka...'
      : 'Laboran telah menyetujui akses. Pintu sedang dibuka...';
    s3sub.textContent = namaLab ? 'Diizinkan oleh ' + namaLab : 'Laboran telah menyetujui';
    dots.classList.add('hidden');
    infoStat.textContent = 'Diizinkan';
    infoStat.style.color = '#16a34a';
    setStep(3, 'done');
    setStep(4, 'active');
  } else if (status === 'ditolak') {
    card.className = 'status-card ditolak';
    icon.textContent = '❌';
    label.textContent = 'Akses Ditolak';
    desc.textContent = namaLab
      ? 'Akses ditolak oleh laboran: ' + namaLab + '. Silakan hubungi laboran.'
      : 'Laboran tidak mengizinkan akses saat ini. Silakan hubungi laboran.';
    s3sub.textContent = namaLab ? 'Ditolak oleh ' + namaLab : 'Akses ditolak laboran';
    dots.classList.add('hidden');
    infoStat.textContent = 'Ditolak';
    infoStat.style.color = '#dc2626';
    setStep(3, 'fail');
    clearInterval(pollingInterval);
  } else {
    card.className = 'status-card menunggu';
    icon.textContent = '⏳';
    label.textContent = 'Menunggu Persetujuan';
    desc.innerHTML = 'Data kamu telah terkirim ke laboran.<br>Harap tunggu konfirmasi untuk membuka pintu.';
    s3sub.textContent = 'Menunggu konfirmasi dari laboran';
    dots.classList.remove('hidden');
    infoStat.textContent = 'Menunggu Persetujuan';
    infoStat.style.color = '#d97706';
    setStep(3, 'active');
  }

  if (statusPintu === 'terbuka') {
    setStep(4, 'done'); setStep(5, 'done');
    document.getElementById('pintuBanner').classList.add('show');
    // polling tetap berjalan supaya saat mahasiswa CHECK OUT, statusnya otomatis berubah
  } else if (statusPintu === 'gagal') {
    setStep(4, 'fail');
    document.getElementById('gajalBanner').classList.add('show');
    clearInterval(pollingInterval);
  }
}

/* ───────────── 5. INDIKATOR LANGKAH (Step 1-3) ───────────── */
function setStep(n, tipe) {
  const dot = document.getElementById('s' + n + 'dot');
  const txt = document.getElementById('s' + n + 'txt');
  const icons  = { done:'✓', active:'⏳', wait:n, fail:'✗' };
  const labels = { done:'Berhasil', active:'Proses...', wait:'Belum', fail:'Gagal' };
  dot.className = 'step-dot ' + tipe;
  dot.textContent = icons[tipe];
  txt.className = 'step-stat ' + tipe;
  txt.textContent = labels[tipe];
}

function kembaliKeNIM() {
  clearInterval(pollingInterval);
  nimAktif = '';
  modeKeluar = false;
  document.getElementById('stepsCard').style.display = '';
  document.getElementById('inputNIM').value = '';
  document.getElementById('halamanStatus').style.display = 'none';
  document.getElementById('halamanNIM').style.display = 'block';
  // Reset status
  document.getElementById('pintuBanner').classList.remove('show');
  document.getElementById('gajalBanner').classList.remove('show');
}

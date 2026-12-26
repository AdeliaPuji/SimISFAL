/* =============================================================================
   SimISFAL — js/laboran-ruangan.js
   Halaman : laboran/ruangan.html (Dashboard Ruangan Laboran)
   Fungsi  : Memantau permintaan akses ruangan dari mahasiswa, laboran memverifikasi (Izinkan / Tolak) dengan
             MENGETIK NAMANYA dulu, kontrol pintu ESP32, log akses, kelola ruangan, export CSV / PDF.
   Butuh   : js/common.js, api/api_ruangan.php, api/sinkron_csv.php; ESP32 dipanggil langsung lewat IP ruangan

   Isi file (urut dari atas ke bawah):
     1. KONFIGURASI & VARIABEL GLOBAL
     2. PILIH TANGGAL LOG
     3. INDIKATOR LED PINTU & SENSOR
     4. POLLING PERMINTAAN AKSES (cek ke server berkala)
     5. KARTU PERMINTAAN AKSES: tampil, Izinkan, Tolak
     6. KONTROL MANUAL PINTU (ESP32)
     7. LOG AKSES & STATISTIK
     8. KELOLA RUANGAN (muat, cari, tambah, edit, hapus)
     9. EXPORT CSV & CETAK PDF
     10. HAPUS SEMUA LOG
     11. INISIALISASI (dijalankan saat halaman dibuka)
   ============================================================================= */

wajibLoginLaboran();

/* ───────────── 1. KONFIGURASI & VARIABEL GLOBAL ───────────── */
// IP ESP32 sekarang diambil otomatis dari data ruangan yang aktif (lihat muatDaftarRuangan/gantiRuanganAktif).
// Nilai ini hanya fallback kalau ruangan belum punya IP ESP32 diisi.
let ESP32_URL = 'http://ESP32_IP_ADDRESS';

let requestAktifId = null;
const idSudahDiproses = new Set(); // id permintaan yang sudah diklik Izinkan/Tolak (cegah kartu muncul lagi)
let daftarRuanganData = [];   // cache seluruh ruangan (untuk fitur cari & render sidebar)
let ruanganAktif = '';        // nama ruangan yang sedang ditampilkan dashboard-nya
let logHariIniData = [];      // cache log hari ini (untuk fitur cari log)

/* ───────────── 2. PILIH TANGGAL LOG ───────────── */
// Default = hari ini (otomatis ikut berganti saat lewat tengah malam). Laboran bisa memilih tanggal
// sebelumnya untuk melihat log hari itu. Semua log tetap tersimpan otomatis di logs/log_ruangan_utama.csv.
let logModeHariIni = true;
let logModeSemua = false;   // true = tampilkan seluruh log (semua tanggal)
function tanggalLogAktif() {
  if (logModeSemua) return '';
  const el = document.getElementById('tglLogPilih');
  if (logModeHariIni || !el.value) { logModeHariIni = true; el.value = hariIniLokal(); }
  return el.value;
}
function gantiTanggalLog() {
  const v = document.getElementById('tglLogPilih').value;
  logModeSemua = false;
  logModeHariIni = !v || v === hariIniLokal();
  muatLogDanStat();
}
function keHariIniLog() { logModeSemua = false; logModeHariIni = true; muatLogDanStat(); }
function semuaTanggalLog() {
  logModeSemua = true;
  document.getElementById('tglLogPilih').value = '';
  muatLogDanStat();
}
function urlLogRuangan() {
  const qRuangan = ruanganAktif ? '&ruangan=' + encodeURIComponent(ruanganAktif) : '';
  return '../api/api_ruangan.php?action=log_hari_ini&tanggal=' + encodeURIComponent(tanggalLogAktif() || 'semua') + qRuangan;
}
tanggalLogAktif();

/* ───────────── 3. INDIKATOR LED PINTU & SENSOR ───────────── */
// Update LED pintu
function setLedPintu(state) {
  const led = document.getElementById('ledPintu');
  const txt = document.getElementById('txtPintu');
  if (state === 'buka')   { led.className='led hijau'; txt.textContent='Pintu Terbuka'; }
  else if (state === 'proses') { led.className='led kuning'; txt.textContent='Membuka...'; }
  else                    { led.className='led merah'; txt.textContent='Terkunci'; }
}
function setLedSensor(open) {
  const led = document.getElementById('ledSensor');
  const txt = document.getElementById('txtSensor');
  led.className = open ? 'led hijau' : 'led merah';
  txt.textContent = open ? 'Sensor: Terbuka ✓' : 'Sensor: Tertutup';
}

/* ───────────── 4. POLLING PERMINTAAN AKSES (cek ke server berkala) ───────────── */
function pollingPermintaan() {
  if (!ruanganAktif) return; // tunggu sampai daftar ruangan selesai dimuat

  const qRuangan = '&ruangan=' + encodeURIComponent(ruanganAktif);

  fetch('../api/api_ruangan.php?action=permintaan_menunggu' + qRuangan)
    .then(r => r.json())
    .then(data => {
      if (data && data.id && !idSudahDiproses.has(data.id)) {
        // Kartu yang sama jangan digambar ulang tiap polling, supaya nama laboran yang sedang diketik tidak terhapus
        if (requestAktifId !== data.id) tampilNotifikasiPermintaan(data);
      } else {
        tampilKosong();
      }
    })
    .catch(() => {}); // silent

  // Polling status pintu dari ESP32
  fetch(ESP32_URL + '/status', { signal: AbortSignal.timeout(2000) })
    .then(r => r.json())
    .then(d => {
      setLedPintu(d.pintu === 'open' ? 'buka' : 'kunci');
      setLedSensor(d.sensor === 'open');
    })
    .catch(() => {}); // ESP32 mungkin offline, silent

  // Muat log & statistik
  muatLogDanStat();

  // Refresh daftar ruangan (badge jumlah menunggu per ruangan) — tidak sesering polling utama
  muatDaftarRuangan(false);
}

// CATATAN: scan KELUAR tidak lagi membuka pintu. Server hanya mencatatnya (status pintu 'Terkunci'),
// pintu tetap terkunci, dan mahasiswa keluar lewat tombol exit di dalam ruangan.

/* ───────────── 5. KARTU PERMINTAAN AKSES: tampil, Izinkan, Tolak ───────────── */
function tampilNotifikasiPermintaan(data) {
  requestAktifId = data.id;
  const card = document.getElementById('notifCard');
  card.className = 'notif-card ada-request';

  const jam = data.waktu_scan ? new Date(data.waktu_scan).toLocaleTimeString('id-ID', { hour:'2-digit', minute:'2-digit' }) : '--:--';

  // Path foto disimpan relatif ke folder root (Sim_isfal/), sedangkan halaman ini
  // ada di dalam folder laboran/ - jadi perlu '../' di depan supaya path-nya benar.
  const fotoScanSrc  = data.foto_akses ? ('../' + data.foto_akses) : null;
  const fotoDaftarSrc = data.foto_wajah ? ('../' + data.foto_wajah) : null;

  const htmlFotoScan = fotoScanSrc
    ? `<img src="${fotoScanSrc}" alt="Foto hasil scan" style="width:100%;height:100%;object-fit:cover;border-radius:12px;">`
    : `<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="12" cy="9" r="4" fill="currentColor"/><path d="M4 20c0-4.4 3.6-7 8-7s8 2.6 8 7" fill="currentColor"/></svg>`;

  const htmlFotoDaftar = fotoDaftarSrc
    ? `<img src="${fotoDaftarSrc}" alt="Foto terdaftar" style="width:100%;height:100%;object-fit:cover;border-radius:12px;">`
    : `<div style="display:flex;align-items:center;justify-content:center;height:100%;color:#a98d92;font-size:15px;text-align:center;padding:4px;">Belum ada foto terdaftar</div>`;

  document.getElementById('notifBody').innerHTML = `
    <div style="background:#fef2f2;border:1.5px solid #fca5a5;border-radius:10px;padding:10px 14px;margin-bottom:16px;font-size:15px;color:#991b1b;font-weight:600;">
      ⚠️ Cocokkan wajah di foto kiri (hasil scan barusan) dengan foto kanan (data terdaftar) sebelum klik Izinkan.
    </div>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:18px;">
      <div>
        <div style="aspect-ratio:1;border-radius:12px;overflow:hidden;background:linear-gradient(135deg,#6C001B,#AA7272);display:flex;align-items:center;justify-content:center;color:#fff;border:2px solid #f59e0b;">
          ${htmlFotoScan}
        </div>
        <p style="text-align:center;font-size:15px;font-weight:700;color:#6C001B;margin-top:4px;">HASIL SCAN BARUSAN</p>
      </div>
      <div>
        <div style="aspect-ratio:1;border-radius:12px;overflow:hidden;background:#fdf4f5;display:flex;align-items:center;justify-content:center;border:2px solid #e3c3ca;">
          ${htmlFotoDaftar}
        </div>
        <p style="text-align:center;font-size:15px;font-weight:700;color:#6b5a5d;margin-top:4px;">FOTO TERDAFTAR (NIM ${data.nim})</p>
      </div>
    </div>
    <div class="pemohon-row">
      <div class="pemohon-info">
        <h3>${data.nama}</h3>
        <p>${data.kelas||''} — Semester ${data.semester||''}</p>
        <span class="pemohon-nim">NIM: ${data.nim}</span>
      </div>
      <div class="waktu-req">
        <div class="jam">${jam}</div>
        <div style="font-size:15px;color:#a98d92;margin-top:2px;">Scan RFID</div>
      </div>
    </div>
    <div class="verifikator-box">
          <label for="inputLaboranIzin" class="verifikator-label">Nama laboran yang memverifikasi <span class="wajib">*</span></label>
          <input type="text" id="inputLaboranIzin" class="verifikator-input" maxlength="100" autocomplete="off"
                 placeholder="Ketik nama Anda sebelum menekan Izinkan / Tolak">
          <p id="errLaboranIzin" class="verifikator-error">Nama laboran wajib diisi sebelum mengizinkan atau menolak akses.</p>
          <p class="verifikator-hint">Nama ini tampil di halaman mahasiswa dan tercatat di log, baik untuk izin maupun tolak.</p>
        </div>
        <div class="aksi-row">
      <button class="btn-approve" onclick="klikIzinkan(event, ${data.id}, ${JSON.stringify(data.nama).replace(/"/g, '&quot;')}, ${JSON.stringify(data.nim).replace(/"/g, '&quot;')})">✓ Wajah Cocok — Izinkan</button>
      <button class="btn-tolak"   onclick="klikTolak(event, ${data.id}, ${JSON.stringify(data.nama).replace(/"/g, '&quot;')})">✕ Wajah Beda — Tolak</button>
    </div>
  `;
}

function tampilKosong() {
  requestAktifId = null;
  document.getElementById('notifCard').className = 'notif-card';
  document.getElementById('notifBody').innerHTML = `
    <div style="text-align:center; padding:32px; color:#a98d92;">
      <div style="width:40px;height:40px;margin:0 auto 12px;">
        <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M12 3a5 5 0 00-5 5v3.2c0 .5-.2 1-.5 1.4L5 15h14l-1.5-2.4c-.3-.4-.5-.9-.5-1.4V8c0-.7-.1-1.4-.3-2M10 18a2 2 0 004 0M3 3l18 18" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
      </div>
      <p style="font-size:16px; font-weight:600;">Tidak ada permintaan saat ini</p>
      <p style="font-size:15px; margin-top:6px;">Sistem akan otomatis menampilkan notifikasi jika ada mahasiswa yang scan RFID.</p>
    </div>
  `;
}

// Tombol Izinkan/Tolak: tampilkan loading di tombol yang diklik, kunci keduanya
function kunciTombolAksi(event, teks) {
  document.querySelectorAll('.btn-approve, .btn-tolak').forEach(b => { b.disabled = true; });
  const btn = event && event.currentTarget ? event.currentTarget : null;
  if (btn) setLoading(btn, true, teks);
}
function bukaKunciTombolAksi() {
  document.querySelectorAll('.btn-approve, .btn-tolak').forEach(b => setLoading(b, false));
}

// Mengambil nama laboran dari kotak input. Mengembalikan '' (dan menandai merah) kalau belum diisi.
function ambilNamaLaboran() {
  const input = document.getElementById('inputLaboranIzin');
  const err   = document.getElementById('errLaboranIzin');
  const laboran = input ? input.value.trim().replace(/\s+/g, ' ') : '';
  if (laboran.length < 2) {
    if (err) err.classList.add('tampil');          // tampilkan pesan error (gaya ada di css/laboran-ruangan.css)
    if (input) { input.classList.add('salah'); input.focus(); }
    return '';
  }
  if (err) err.classList.remove('tampil');
  if (input) input.classList.remove('salah');
  return laboran;
}

// Tombol Izinkan: nama laboran WAJIB diketik dulu
function klikIzinkan(event, id, nama, nim) {
  const laboran = ambilNamaLaboran();
  if (!laboran) return;                       // belum diketik -> tidak dikirim
  kunciTombolAksi(event, 'Memproses...');
  aksiBeri(id, nama, nim, laboran);
}

// Tombol Tolak: nama laboran juga WAJIB diketik dulu
function klikTolak(event, id, nama) {
  const laboran = ambilNamaLaboran();
  if (!laboran) return;
  kunciTombolAksi(event, 'Memproses...');
  aksiTolak(id, nama, laboran);
}

// APPROVE
function aksiBeri(id, nama, nim, laboran) {
  idSudahDiproses.add(id);
  const fd = new FormData();
  fd.append('id', id); fd.append('status', 'diizinkan'); fd.append('laboran', laboran);
  fetch('../api/api_ruangan.php?action=update_status', { method:'POST', body:fd })
    .then(r => r.json())
    .then(h => {
      if (!h.sukses) { alert(h.pesan || 'Gagal update status'); idSudahDiproses.delete(id); bukaKunciTombolAksi(); return; }
      showToast('Akses diizinkan oleh ' + laboran + ' untuk ' + nama + '! Membuka pintu...', 'success');
      setLedPintu('proses');

      // Kirim perintah ke ESP32
      fetch(ESP32_URL + '/buka', { method:'POST', signal: AbortSignal.timeout(5000) })
        .then(r => r.json())
        .then(esp => {
          if (esp.sukses || esp.status === 'ok') {
            setLedPintu('buka');
            setLedSensor(true);
            showToast('Pintu berhasil terbuka! ✓', 'success');
            updateStatusPintuDB(id, 'terbuka');
          } else {
            gagalBukaPintu(id, nama);
          }
        })
        .catch(() => {
          // ESP32 tidak merespons
          gagalBukaPintu(id, nama);
        });

      tampilKosong();
      setTimeout(muatLogDanStat, 1000);
    })
    .catch(() => { alert('Gagal terhubung ke server.'); idSudahDiproses.delete(id); bukaKunciTombolAksi(); });
}

// TOLAK
function aksiTolak(id, nama, laboran) {
  idSudahDiproses.add(id);
  const fd = new FormData();
  fd.append('id', id); fd.append('status', 'ditolak'); fd.append('laboran', laboran);
  fetch('../api/api_ruangan.php?action=update_status', { method:'POST', body:fd })
    .then(r => r.json())
    .then(h => {
      if (h.sukses) {
        showToast('Akses ditolak oleh ' + laboran + ' untuk ' + nama, 'danger');
        setLedPintu('kunci');
        tampilKosong();
        setTimeout(muatLogDanStat, 1000);
      } else { alert(h.pesan || 'Gagal update status'); idSudahDiproses.delete(id); bukaKunciTombolAksi(); }
    })
    .catch(() => { alert('Gagal terhubung ke server.'); idSudahDiproses.delete(id); bukaKunciTombolAksi(); });
}

function gagalBukaPintu(id, nama) {
  setLedPintu('kunci');
  showToast('Pintu gagal terbuka! Cek hardware.', 'warning');
  updateStatusPintuDB(id, 'gagal');
  document.getElementById('alertGagalCard').style.display = 'block';
  document.getElementById('alertGagalTeks').textContent = `${nama} — Pintu tidak terbuka setelah diizinkan`;
}

function updateStatusPintuDB(id, statusPintu) {
  const fd = new FormData();
  fd.append('id', id); fd.append('status_pintu', statusPintu);
  fetch('../api/api_ruangan.php?action=update_pintu', { method:'POST', body:fd }).catch(()=>{});
}

/* ───────────── 6. KONTROL MANUAL PINTU (ESP32) ───────────── */
// KONTROL MANUAL ESP32
function kontrolPintu(aksi) {
  setLedPintu('proses');
  fetch(ESP32_URL + '/' + aksi, { method:'POST', signal: AbortSignal.timeout(5000) })
    .then(r => r.json())
    .then(d => {
      if (aksi === 'buka') { setLedPintu('buka'); setLedSensor(true); showToast('Pintu dibuka manual ✓', 'success'); setTimeout(() => { setLedPintu('kunci'); setLedSensor(false); }, 5000); }
      else { setLedPintu('kunci'); setLedSensor(false); showToast('Pintu dikunci manual', 'warning'); }
    })
    .catch(() => {
      setLedPintu('kunci');
      showToast('ESP32 tidak merespons. Cek koneksi.', 'danger');
    });
}

function testSensor() {
  fetch(ESP32_URL + '/sensor', { signal: AbortSignal.timeout(3000) })
    .then(r => r.json())
    .then(d => { showToast('Sensor: ' + (d.sensor === 'open' ? 'Terbuka ✓' : 'Tertutup ✓'), 'success'); setLedSensor(d.sensor === 'open'); })
    .catch(() => showToast('Gagal test sensor. ESP32 offline?', 'danger'));
}

/* ───────────── 7. LOG AKSES & STATISTIK ───────────── */
// MUAT LOG & STATISTIK
function muatLogDanStat() {
  fetch(urlLogRuangan())
    .then(r => r.json())
    .then(data => {
      logHariIniData = data; // simpan untuk fitur cari
      renderLogTerfilter();
    })
    .catch(() => {});
}

// RENDER TABEL LOG — dipakai ulang oleh muatLogDanStat() & kotak pencarian
function renderLogTerfilter() {
  const cari = (document.getElementById('cariLog')?.value || '').toLowerCase().trim();
  const data = cari
    ? logHariIniData.filter(item => (item.nama||'').toLowerCase().includes(cari) || (item.nim||'').toLowerCase().includes(cari))
    : logHariIniData;

  const tbody = document.getElementById('logBody');

  if (!logHariIniData.length) {
    tbody.innerHTML = '<tr><td colspan="8" style="text-align:center;color:#a98d92;padding:32px;">Tidak ada log pada tanggal ini</td></tr>';
    return;
  }
  if (!data.length) {
    tbody.innerHTML = '<tr><td colspan="8" style="text-align:center;color:#a98d92;padding:32px;">Tidak ada log yang cocok dengan pencarian</td></tr>';
    return;
  }

  tbody.innerHTML = data.map(item => {
    const badgeSt = item.status === 'diizinkan'
      ? '<span class="badge badge-diizinkan">Diizinkan</span>'
      : item.status === 'ditolak'
      ? '<span class="badge badge-ditolak">Ditolak</span>'
      : '<span class="badge badge-menunggu">Menunggu</span>';

    const badgePintu = item.status_pintu === 'terkunci'
      ? '<span class="badge badge-menunggu">🔒 Terkunci</span>'
      : item.status_pintu === 'terbuka'
      ? '<span class="badge badge-oke">✓ Terbuka</span>'
      : item.status_pintu === 'gagal'
      ? '<span class="badge badge-rusak">⚠ Gagal</span>'
      : '<span style="color:#a98d92;font-size:15px;">—</span>';

    const fmtJam = w => !w ? '-' : (logModeSemua
      ? new Date(w).toLocaleString('id-ID', { day:'2-digit', month:'2-digit', year:'2-digit', hour:'2-digit', minute:'2-digit' })
      : new Date(w).toLocaleTimeString('id-ID', { hour:'2-digit', minute:'2-digit' }));
    // Baris "keluar" tanpa pasangan scan masuk hari ini: waktu masuk dikosongkan
    const jam       = item.arah === 'keluar' ? '-' : fmtJam(item.waktu_scan);
    const jamKeluar = fmtJam(item.waktu_keluar);
    const respons = fmtJam(item.waktu_respons);

    return `<tr>
      <td><strong>${item.nama}</strong></td>
      <td style="color:#6b5a5d;">${item.nim}</td>
      <td>${jam}</td>
      <td>${jamKeluar}</td>
      <td>${badgeSt}</td>
      <td>${badgePintu}</td>
      <td style="color:#6b5a5d;font-size:15px;">${respons}</td>
      <td style="font-size:15px;">${item.laboran_verifikator ? esc(item.laboran_verifikator) : '<span style="color:#a98d92;">—</span>'}</td>
    </tr>`;
  }).join('');
}

/* ───────────── 8. KELOLA RUANGAN (muat, cari, tambah, edit, hapus) ───────────── */
function muatDaftarRuangan(pilihOtomatis = true) {
  fetch('../api/api_ruangan.php?action=daftar_ruangan')
    .then(r => r.json())
    .then(data => {
      daftarRuanganData = data || [];

      // Isi dropdown pilih ruangan
      const sel = document.getElementById('pilihRuangan');
      const nilaiSebelumnya = ruanganAktif;
      sel.innerHTML = daftarRuanganData.map(r => `<option value="${r.nama}">${r.nama}</option>`).join('')
        || '<option value="">Belum ada ruangan</option>';

      if (pilihOtomatis || !ruanganAktif) {
        // Pertahankan pilihan sebelumnya kalau masih ada, kalau tidak pilih yang pertama
        const masihAda = daftarRuanganData.some(r => r.nama === nilaiSebelumnya);
        ruanganAktif = masihAda ? nilaiSebelumnya : (daftarRuanganData[0]?.nama || '');
      }
      sel.value = ruanganAktif;

      perbaruiInfoRuanganAktif();
      renderDaftarRuangan();

      // Badge global kalau ADA ruangan manapun yang punya permintaan menunggu
      const totalMenunggu = daftarRuanganData.reduce((a,r) => a + parseInt(r.jumlah_menunggu||0), 0);
      document.getElementById('badgeMenungguRuangan').style.display = totalMenunggu > 0 ? 'inline-block' : 'none';

      if (pilihOtomatis) pollingPermintaan();
    })
    .catch(() => {});
}

function perbaruiInfoRuanganAktif() {
  const r = daftarRuanganData.find(x => x.nama === ruanganAktif);
  document.getElementById('infoNamaRuangan').textContent      = r ? r.nama : '-';
  document.getElementById('infoLantaiRuangan').textContent    = r && r.lantai ? r.lantai : '-';

  // Set ESP32_URL sesuai IP yang didaftarkan untuk ruangan ini
  ESP32_URL = (r && r.esp32_ip) ? r.esp32_ip : 'http://ESP32_IP_ADDRESS';
  document.getElementById('esp32Url').textContent = ESP32_URL + '/';
}

function gantiRuanganAktif(nama) {
  ruanganAktif = nama;
  perbaruiInfoRuanganAktif();
  renderDaftarRuangan();
  tampilKosong();
  pollingPermintaan();
}

function renderDaftarRuangan() {
  const cari = (document.getElementById('cariRuangan')?.value || '').toLowerCase().trim();
  const list = document.getElementById('listRuangan');
  const filtered = cari
    ? daftarRuanganData.filter(r => r.nama.toLowerCase().includes(cari) || (r.lantai||'').toLowerCase().includes(cari))
    : daftarRuanganData;

  if (!daftarRuanganData.length) {
    list.innerHTML = '<p style="font-size:15px; color:#a98d92; text-align:center; padding:10px 0;">Belum ada ruangan. Klik "+ Tambah" untuk membuat.</p>';
    return;
  }
  if (!filtered.length) {
    list.innerHTML = '<p style="font-size:15px; color:#a98d92; text-align:center; padding:10px 0;">Ruangan tidak ditemukan.</p>';
    return;
  }

  list.innerHTML = filtered.map(r => {
    const menunggu = parseInt(r.jumlah_menunggu || 0);
    const aktifClass = r.nama === ruanganAktif ? 'aktif' : '';
    const badge = menunggu > 0 ? `<span class="badge-menunggu-mini">${menunggu}</span>` : '';
    return `<div class="list-ruangan-item ${aktifClass}">
      <div style="cursor:pointer; flex:1;" onclick="gantiRuanganAktif('${r.nama.replace(/'/g,"\\'")}'); document.getElementById('pilihRuangan').value='${r.nama.replace(/'/g,"\\'")}';">
        <div class="nama-r">${r.nama} ${badge}</div>
        <div class="sub-r">Lt.${r.lantai||'-'} · ${r.kapasitas||0} orang</div>
      </div>
      <div class="aksi-r">
        <button style="border:none; background:#6C001B; color:white; font-size:14px; font-weight:700; padding:5px 10px; border-radius:6px; cursor:pointer;" onclick="editRuangan(${r.id})">Edit</button>
        <button style="border:none; background:#6C001B; color:white; font-size:14px; font-weight:700; padding:5px 10px; border-radius:6px; cursor:pointer;" onclick="hapusRuangan(${r.id}, '${r.nama.replace(/'/g,"\\'")}')">Hapus</button>
      </div>
    </div>`;
  }).join('');
}

function toggleFormRuangan(paksaTampil) {
  const box = document.getElementById('formRuanganBox');
  const tampil = typeof paksaTampil === 'boolean' ? paksaTampil : (box.style.display === 'none');
  box.style.display = tampil ? 'block' : 'none';
  if (!tampil) {
    // reset form saat ditutup
    document.getElementById('ruanganEditId').value = '';
    ['inputNamaRuangan','inputLantaiRuangan','inputKapasitasRuangan','inputEspRuangan'].forEach(id => document.getElementById(id).value = '');
  }
}

function editRuangan(id) {
  const r = daftarRuanganData.find(x => x.id == id);
  if (!r) return;
  document.getElementById('ruanganEditId').value = r.id;
  document.getElementById('inputNamaRuangan').value = r.nama;
  document.getElementById('inputLantaiRuangan').value = r.lantai || '';
  document.getElementById('inputKapasitasRuangan').value = r.kapasitas || '';
  document.getElementById('inputEspRuangan').value = r.esp32_ip || '';
  toggleFormRuangan(true);
}

function simpanRuangan() {
  const id       = document.getElementById('ruanganEditId').value;
  const nama     = document.getElementById('inputNamaRuangan').value.trim();
  const lantai   = document.getElementById('inputLantaiRuangan').value.trim();
  const kapasitas= document.getElementById('inputKapasitasRuangan').value || 0;
  const esp32_ip = document.getElementById('inputEspRuangan').value.trim();

  if (!nama) { alert('Nama ruangan wajib diisi!'); return; }

  const fd = new FormData();
  fd.append('nama', nama); fd.append('lantai', lantai);
  fd.append('kapasitas', kapasitas); fd.append('esp32_ip', esp32_ip);

  const url = id ? '../api/api_ruangan.php?action=edit_ruangan' : '../api/api_ruangan.php?action=tambah_ruangan';
  if (id) fd.append('id', id);

  fetch(url, { method:'POST', body:fd })
    .then(r => r.json())
    .then(h => {
      if (h.sukses) {
        showToast(id ? 'Ruangan berhasil diperbarui' : 'Ruangan baru berhasil ditambahkan', 'success');
        toggleFormRuangan(false);
        muatDaftarRuangan(!id); // kalau ruangan baru, langsung pilih otomatis
      } else {
        alert('Gagal: ' + (h.pesan || 'terjadi kesalahan'));
      }
    })
    .catch(() => alert('Gagal menyimpan ruangan. Cek koneksi server.'));
}

function hapusRuangan(id, nama) {
  if (!confirm(`Hapus ruangan "${nama}"?\nLog akses lama untuk ruangan ini tidak akan terhapus.`)) return;
  const fd = new FormData(); fd.append('id', id);
  fetch('../api/api_ruangan.php?action=hapus_ruangan', { method:'POST', body:fd })
    .then(r => r.json())
    .then(h => {
      if (h.sukses) { showToast('Ruangan dihapus', 'warning'); muatDaftarRuangan(true); }
      else alert('Gagal menghapus ruangan');
    })
    .catch(() => alert('Gagal menghapus ruangan.'));
}

/* ───────────── 9. EXPORT CSV & CETAK PDF ───────────── */
// 'YYYY-MM-DD HH:MM:SS' dari database -> tanggal / jam terpisah (tanpa koma, tanpa konversi zona waktu)

// Tombol CSV hanya menyimpan log pada tanggal yang sedang ditampilkan (default: hari ini).
function exportCSVRuangan() {
  fetch(urlLogRuangan())
    .then(r => r.json())
    .then(data => {
      if (!data.length) { alert('Tidak ada data pada tanggal ini!'); return; }
      const header = ['No','Tanggal','Nama','NIM','Jam Scan Masuk','Jam Scan Keluar','Status','Status Pintu','Jam Respons','Laboran Verifikator'];
      const rows = data.map((item, i) => {
        const tgl = csvTgl(item.waktu_scan || item.waktu_keluar);
        return [
          i + 1, tgl, item.nama || '', item.nim,
          item.arah !== 'keluar' ? csvJam(item.waktu_scan, tgl) : '',
          item.arah === 'keluar' ? csvJam(item.waktu_scan, tgl) : csvJam(item.waktu_keluar, tgl),
          item.status || '', item.status_pintu || '', csvJam(item.waktu_respons, tgl), item.laboran_verifikator || ''
        ];
      });
      unduhCSV(buatCSV(header, rows), 'log-akses-' + (ruanganAktif || 'semua') + '-' + (tanggalLogAktif() || 'semua-tanggal') + '.csv');
    });
}

// CETAK PDF LOG RUANGAN — mencetak log pada tanggal yang sedang ditampilkan (atau semua tanggal)
function cetakLogRuangan() {

  fetch(urlLogRuangan())
    .then(r => r.json())
    .then(data => {
      if (!data.length) { alert('Tidak ada data pada tanggal ini!'); return; }
      const t = tanggalLogAktif();
      const judulTgl = t ? new Date(t + 'T00:00:00').toLocaleDateString('id-ID', { weekday:'long', day:'numeric', month:'long', year:'numeric' }) : 'Semua Tanggal';
      const tglCetak = new Date().toLocaleString('id-ID', { weekday:'long', year:'numeric', month:'long', day:'numeric', hour:'2-digit', minute:'2-digit' });
      const fmt = w => w ? new Date(w).toLocaleString('id-ID') : '-';
      const sel = 'padding:6px;border:1px solid #000;';
      const baris = data.map(item => `<tr>
        <td style="${sel}">${esc(item.nama)}</td>
        <td style="${sel}">${esc(item.nim)}</td>
        <td style="${sel}">${item.arah !== 'keluar' ? fmt(item.waktu_scan) : '-'}</td>
        <td style="${sel}">${fmt(item.waktu_keluar)}</td>
        <td style="${sel}text-align:center;font-weight:bold">${esc(item.status)}</td>
        <td style="${sel}text-align:center;">${esc(item.status_pintu || '-')}</td>
        <td style="${sel}font-size:13px">${fmt(item.waktu_respons)}</td>
        <td style="${sel}font-size:13px">${esc(item.laboran_verifikator || '-')}</td></tr>`).join('');
      const win = window.open('', '_blank');
      win.document.write(`<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Log Akses Ruangan SimISFAL</title><style>@media print{@page{size:landscape;margin:12mm}}body{font-family:Arial,Helvetica,sans-serif;padding:16px;color:#000;background:#fff}table{width:100%;border-collapse:collapse;font-size:13px}th{background:#fff;color:#000;padding:7px 6px;border:1.5px solid #000;text-align:left;font-size:13px}td{border:1px solid #000!important}tr{page-break-inside:avoid}</style></head><body>
        <div style="text-align:center;margin-bottom:16px;border-bottom:2px solid #000;padding-bottom:10px"><h1 style="font-size:18px;margin:0 0 4px">LOG AKSES RUANGAN SimISFAL</h1><h2 style="font-size:15px;font-weight:normal;margin:0 0 4px">${esc(ruanganAktif || 'Semua Ruangan')} — Politeknik Negeri Batam</h2><p style="font-size:14px;margin:2px 0">Log: ${esc(judulTgl)} &nbsp;|&nbsp; Dicetak: ${esc(tglCetak)}</p></div>
        <table><thead><tr><th>Nama</th><th>NIM</th><th>Waktu Scan Masuk</th><th>Waktu Scan Keluar</th><th>Status</th><th>Pintu</th><th>Direspons</th><th>Laboran Verifikator</th></tr></thead><tbody>${baris}</tbody></table>
      </body></html>`);
      win.document.close();
      win.onload = () => win.print();
    })
    .catch(() => alert('Gagal memuat data untuk dicetak.'));
}

/* ───────────── 10. HAPUS SEMUA LOG ───────────── */
// HAPUS SEMUA LOG AKSES (ruangan yang sedang aktif)
function hapusSemuaLog() {
  if (!confirm(`Hapus semua log akses untuk ruangan "${ruanganAktif}" dari tampilan?\nCatatan: CSV utama (logs/log_ruangan_utama.csv) TIDAK ikut terhapus.\nTidak bisa dibatalkan!`)) return;
  const fd = new FormData(); fd.append('ruangan', ruanganAktif);
  fetch('../api/api_ruangan.php?action=hapus_semua', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(h => {
      if (h.sukses) { muatLogDanStat(); } else { alert('Gagal: ' + (h.pesan || 'terjadi kesalahan')); }
    })
    .catch(() => alert('Gagal menghapus log.'));
}

/* ───────────── 11. INISIALISASI (dijalankan saat halaman dibuka) ───────────── */
// Sambungkan database -> CSV utama (impor data lama yang belum ada di CSV; aman dipanggil berulang)
fetch('../api/sinkron_csv.php').catch(() => {});
muatDaftarRuangan(true);            // muat ruangan dulu, lalu otomatis mulai pollingPermintaan()
setInterval(pollingPermintaan, 3000); // polling tiap 3 detik (notifikasi, log, status pintu)
setInterval(() => muatDaftarRuangan(false), 10000); // refresh daftar ruangan tiap 10 detik (badge & data baru)

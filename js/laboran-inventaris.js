/* =============================================================================
   SimISFAL — js/laboran-inventaris.js
   Halaman : laboran/inventaris.html (Dashboard Inventaris Laboran)
   Fungsi  : Tabel peminjaman (jaminan, workshop, kondisi pinjam/kembali, nama laboran), kelola komponen & BLE tag (hanya komponen bertag),
             filter tanggal, export CSV, cetak PDF.
   Butuh   : js/common.js (esc, csv*, hariIniLokal, setLoading), api/api_peminjaman.php, api/api_komponen.php, api/sinkron_csv.php

   Isi file (urut dari atas ke bawah):
     1. PILIH TANGGAL LOG
     2. TAB (Peminjaman / Komponen / BLE)
     3. TABEL PEMINJAMAN & STATISTIK
     4. KELOLA KOMPONEN & BLE TAG
     5. EXPORT CSV & CETAK PDF
     6. HAPUS SEMUA DATA
     7. INISIALISASI (dijalankan saat halaman dibuka)
   ============================================================================= */

// Cek login
wajibLoginLaboran();

let editId = -1;

/* ───────────── 1. PILIH TANGGAL LOG ───────────── */
// Default = hari ini (ikut berganti otomatis saat lewat tengah malam). Laboran bisa pilih tanggal lain,
// atau "Semua Tanggal" untuk melihat seluruh data (termasuk peminjaman lama yang belum kembali).
let modeSemuaTanggal = false;
let modeHariIni = true;

function tanggalAktif() {
  if (modeSemuaTanggal) return '';
  if (modeHariIni) document.getElementById('filterTanggal').value = hariIniLokal();
  return document.getElementById('filterTanggal').value || '';
}
function urlLog() {
  const t = tanggalAktif();
  perbaruiInfoTanggal(t);
  return '../api/api_peminjaman.php?action=semua' + (t ? '&tanggal=' + encodeURIComponent(t) : '');
}
function perbaruiInfoTanggal(t) {
  const el = document.getElementById('infoTanggal');
  if (!t) { el.textContent = 'Menampilkan SEMUA data peminjaman.'; return; }
  const tgl = new Date(t + 'T00:00:00').toLocaleDateString('id-ID', { weekday:'long', day:'numeric', month:'long', year:'numeric' });
  el.textContent = 'Log tanggal ' + tgl + ' — peminjaman atau pengembalian pada tanggal ini.'
    + (t === hariIniLokal() ? ' Peminjaman lama yang belum kembali: klik "Semua Tanggal".' : '');
}
function gantiTanggal() {
  const v = document.getElementById('filterTanggal').value;
  modeSemuaTanggal = false;
  modeHariIni = (v === hariIniLokal());
  if (!v) { modeHariIni = true; }
  muatTabel();
}
function keHariIni() { modeSemuaTanggal = false; modeHariIni = true; muatTabel(); }
function semuaTanggal() { modeSemuaTanggal = true; document.getElementById('filterTanggal').value = ''; muatTabel(); }

/* ───────────── 2. TAB (Peminjaman / Komponen / BLE) ───────────── */
// GANTI TAB
let tabAktif = 'peminjaman';
function gantiTab(tab, btn) {
  tabAktif = tab;
  ['peminjaman','komponen','ble'].forEach(t => document.getElementById('tab-' + t).style.display = 'none');
  document.getElementById('tab-' + tab).style.display = 'block';
  document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
  btn.classList.add('active');
  if (tab === 'komponen') tampilkanKomponen();
  if (tab === 'ble') tampilkanBLE();
}

/* ───────────── 3. TABEL PEMINJAMAN & STATISTIK ───────────── */
// MUAT STATISTIK & TABEL
function muatTabel() {
  fetch(urlLog()).then(r => r.json()).then(data => {
    const search  = document.getElementById('searchInput')?.value.toLowerCase() || '';
    const fStatus = document.getElementById('filterStatus')?.value || '';
    const fSmt    = document.getElementById('filterSemester')?.value || '';

    // Data dasar = tanggal yang dipilih + semester + kata pencarian (BELUM dipotong filter status)
    const dasar = data.filter(item =>
      ((item.nama||'').toLowerCase().includes(search) || (item.nim||'').toLowerCase().includes(search) || (item.semester+'').includes(search)) &&
      (fSmt === '' || String(item.semester) === fSmt)
    );

    // STATISTIK: dijumlahkan otomatis dari data di atas, jadi ikut berubah saat tanggal / semester / pencarian diganti
    document.getElementById('stat-total').textContent    = dasar.length;
    document.getElementById('stat-dipinjam').textContent = dasar.filter(d => d.status === 'Dipinjam').length;
    document.getElementById('stat-kembali').textContent  = dasar.filter(d => d.status === 'Dikembalikan').length;
    document.getElementById('stat-rusak').textContent    = dasar.filter(d => d.kondisi === 'Tidak Oke').length;

    const filtered = dasar.filter(item => fStatus === '' || item.status === fStatus);

    // Susun kolom sesuai filter status yang dipilih
    const headRow = document.getElementById('tabelHeadRow');
    const tbody   = document.getElementById('tabelBody');
    // SEMUA kolom data selalu tampil (termasuk Workshop & Jaminan), walaupun isinya masih kosong ("-").
    // Dulu kolom yang kosong di semua baris disembunyikan otomatis, sehingga Workshop & Jaminan "hilang" dari tabel.
    let kolom;
    if (fStatus === 'Dipinjam') {
      kolom = ['No','Nama','NIM','Email','Kelas','Smt','Hari / Tanggal','Komponen','Jumlah','Kondisi Pinjam','Workshop','Tujuan','Pembimbing','Jaminan','Laboran Pinjam','Foto Pinjam'];
    } else if (fStatus === 'Dikembalikan') {
      kolom = ['No','Nama','NIM','Email','Kelas','Smt','Hari / Tanggal','Komponen','Jumlah','Kondisi Pinjam','Workshop','Tujuan','Pembimbing','Jaminan','Laboran Pinjam','Foto Pinjam','Kondisi Kembali','Laboran Kembali','Foto Kembali','Waktu Kembali'];
    } else {
      kolom = ['No','Nama','NIM','Email','Kelas','Smt','Hari / Tanggal','Komponen','Jumlah','Kondisi Pinjam','Workshop','Tujuan','Pembimbing','Jaminan','Laboran Pinjam','Status','Kondisi Kembali','Laboran Kembali','Foto Pinjam','Foto Kembali','Waktu Kembali'];
    }
    headRow.innerHTML = kolom.map(k => `<th>${k}</th>`).join('');

    if (filtered.length === 0) {
      const ket = tanggalAktif() ? 'Tidak ada log pada tanggal ini' : 'Belum ada data peminjaman';
      tbody.innerHTML = `<tr><td colspan="${kolom.length}" style="text-align:center;color:#a98d92;padding:40px;">${ket}</td></tr>`;
      return;
    }

    // Kolom yang SAMA untuk satu peminjam (digabung/rowspan), sisanya per komponen
    const KOLOM_GABUNG = ['No','Nama','NIM','Email','Kelas','Smt','Hari / Tanggal','Workshop','Tujuan','Pembimbing','Jaminan','Laboran Pinjam','Foto Pinjam'];

    // Foto tidak ditampilkan di tabel (supaya ringan) - cukup link nama file
    const fotoLinkHTML = (path) => path
      ? `<a href="${esc(path)}" target="_blank" onclick="lihatFoto(this.getAttribute('href')); return false;" title="Klik untuk melihat foto" style="color:#6C001B;font-size:13px;font-weight:600;word-break:break-all;text-decoration:underline;cursor:pointer;">${esc(path.split('/').pop())}</a>`
      : '<span style="color:#a98d92;font-size:14px;">-</span>';

    // Kelompokkan: satu pengajuan peminjaman (NIM + foto yang sama) = satu nama, banyak komponen
    const grup = [];
    const peta = {};
    filtered.forEach(item => {
      const kunci = item.foto
        ? `${item.nim}|${item.foto}|${item.tanggal}`
        : `${item.nim}|${item.tanggal}|${item.tujuan}|${item.pembimbing}`;
      if (!(kunci in peta)) { peta[kunci] = grup.length; grup.push({ items: [] }); }
      grup[peta[kunci]].items.push(item);
    });
    // kunci satu kali pengembalian: foto yang sama (atau, kalau tidak ada foto, waktu kembali yang sama)
    const kunciKembali = it => it.foto_kembali || (it.status === 'Dikembalikan' ? '#' + (it.waktu_kembali || '') : '');
    // di dalam grup: komponen yang BELUM kembali di atas urutan id; yang sudah kembali dikelompokkan per
    // pengembalian (foto yang sama = satu kali pengembalian), supaya Foto Kembali & Waktu Kembali bisa digabung
    grup.forEach(g => g.items.sort((x, y) => {
      const kx = kunciKembali(x), ky = kunciKembali(y);
      if (!kx !== !ky) return kx ? 1 : -1;                       // belum kembali dulu
      if (kx !== ky) return (x.waktu_kembali || '').localeCompare(y.waktu_kembali || '') || kx.localeCompare(ky);
      return x.id - y.id;
    }));

    // Unit yang sama (komponen, kondisi, dan pengembaliannya sama) digabung jadi satu baris + jumlahnya
    grup.forEach(g => {
      const unik = new Map();
      g.items.forEach(it => {
        const k = JSON.stringify([it.komponen, it.kondisi_pinjam, it.keterangan_pinjam, it.status, it.kondisi,
          it.laboran_kembali, it.foto_kembali, it.waktu_kembali]);
        if (unik.has(k)) unik.get(k).jumlah++;
        else unik.set(k, { ...it, jumlah: 1 });
      });
      g.items = [...unik.values()];
    });

    let html = '';
    const KOLOM_KEMBALI = ['Laboran Kembali','Foto Kembali','Waktu Kembali'];
    grup.forEach((g, gi) => {
      const n = g.items.length;
      // panjang "run" untuk kolom Foto Kembali / Waktu Kembali: item berurutan dengan foto kembali yang sama digabung
      const runLen = {};
      for (let i = 0; i < n; ) {
        let j = i + 1;
        const kf = kunciKembali(g.items[i]);
        while (j < n && kunciKembali(g.items[j]) === kf) j++;
        runLen[i] = j - i;
        i = j;
      }
      const mulaiRun = {};
      Object.keys(runLen).forEach(k => { mulaiRun[k] = true; });
      const first = g.items[0];
      const gabung = {
        'No': gi + 1,
        'Nama': `<strong>${esc(first.nama)}</strong>`,
        'NIM': esc(first.nim),
        'Email': esc(first.email || '-'),
        'Kelas': esc(first.kelas || '-'),
        'Smt': esc(first.semester),
        'Hari / Tanggal': `${esc(first.hari)}<br><span style="font-size:13px;color:#6b5a5d">${esc(first.tanggal)}</span>`,
        'Tujuan': `<span style="max-width:140px;font-size:14px;display:block;">${esc(first.tujuan || '-')}</span>`,
        'Workshop': esc(first.workshop || '-'),
        'Pembimbing': esc(first.pembimbing || '-'),
        'Jaminan': first.jaminan ? esc(first.jaminan) : '<span style="color:#a98d92">-</span>',
        'Laboran Pinjam': esc(first.laboran_pinjam || '-'),
        'Foto Pinjam': fotoLinkHTML(first.foto)
      };
      g.items.forEach((item, idx) => {
        const badgeStatus  = item.status === 'Dipinjam' ? '<span class="badge badge-dipinjam">Dipinjam</span>' : '<span class="badge badge-kembali">Dikembalikan</span>';
        const badgeKondisi = item.kondisi === 'Oke' ? '<span class="badge badge-oke">Oke</span>' : item.kondisi === 'Tidak Oke' ? '<span class="badge badge-rusak">Rusak</span>' : '<span style="color:#a98d92">-</span>';
        const badgeKondisiPinjam = item.kondisi_pinjam === 'Oke' ? '<span class="badge badge-oke">Oke</span>'
          : item.kondisi_pinjam === 'Tidak Oke' ? `<span class="badge badge-rusak">Rusak</span>${item.keterangan_pinjam && item.keterangan_pinjam !== '-' ? `<br><span style="font-size:13px;color:#6b5a5d;">${esc(item.keterangan_pinjam)}</span>` : ''}`
          : '<span style="color:#a98d92">-</span>';
        const perItem = {
          'Komponen': esc(item.komponen),
          'Jumlah': item.jumlah,
          'Kondisi Pinjam': badgeKondisiPinjam,
          'Status': badgeStatus,
          'Kondisi Kembali': badgeKondisi,
          'Laboran Kembali': esc(item.laboran_kembali || '-'),
          'Foto Kembali': fotoLinkHTML(item.foto_kembali),
          'Waktu Kembali': waktuKembaliHTML(item.waktu_kembali)
        };
        const sel = kolom.map(k => {
          if (KOLOM_GABUNG.includes(k)) {
            return idx === 0 ? `<td rowspan="${n}">${gabung[k]}</td>` : '';
          }
          if (KOLOM_KEMBALI.includes(k)) {
            // satu sel untuk semua komponen yang dikembalikan bersamaan (foto sama); bertahap = sel terpisah
            return mulaiRun[idx] ? `<td rowspan="${runLen[idx]}">${perItem[k]}</td>` : '';
          }
          return `<td>${perItem[k]}</td>`;
        }).join('');
        html += `<tr class="${idx === 0 ? 'grp-first' : 'grp-sub'}">${sel}</tr>`;
      });
    });
    tbody.innerHTML = html;
  }).catch(err => console.error('Gagal load data:', err));
}

// Sel "Waktu Kembali": hari tebal di atas, tanggal + jam kecil di bawah (gaya sama dengan kolom Hari / Tanggal)
function waktuKembaliHTML(w) {
  if (!w) return '<span style="color:#a98d92;font-size:14px;">-</span>';
  const d = new Date(String(w).replace(' ', 'T'));
  if (isNaN(d)) return esc(w);
  const hari    = d.toLocaleDateString('id-ID', { weekday: 'long' });
  const tanggal = d.toLocaleDateString('id-ID', { day: '2-digit', month: '2-digit', year: 'numeric' });
  const jam     = d.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
  return `${esc(hari)}<br><span style="font-size:13px;color:#6b5a5d">${esc(tanggal)} • ${esc(jam)}</span>`;
}

function filterTabel() { muatTabel(); }

function lihatFoto(src) {
  const modal = document.getElementById('modalFoto');
  document.getElementById('fotoFullscreen').src = src;
  modal.style.display = 'flex';
}

// Link BLE: isian placeholder ('-', '.', kosong, 'tidak ada', dst.) dianggap BELUM diisi.
// Link tanpa awalan (mis. "google.com/android/find") otomatis diberi https:// supaya tetap bisa diklik.
const BLE_KOSONG = ['', '-', '--', '.', '..', '...', '0', 'null', 'none', 'n/a', 'na', 'tidak ada', 'belum ada', 'kosong'];
function normalLinkBLE(link) {
  const l = String(link || '').trim();
  if (BLE_KOSONG.includes(l.toLowerCase())) return '';
  if (/^https?:\/\//i.test(l)) return l;
  if (/^[\w-]+(\.[\w-]+)+(\/\S*)?$/.test(l)) return 'https://' + l;   // domain tanpa https://
  return '';
}
function linkBLE(link, teks, gaya) {
  const l = normalLinkBLE(link);
  if (!l) return '<span style="color:#a98d92;">-</span>';
  return `<a href="${esc(l)}" target="_blank" rel="noopener" class="ble-link" style="${gaya||''}">${teks}</a>`;
}

/* ───────────── 4. KELOLA KOMPONEN & BLE TAG ───────────── */
// KOMPONEN
function tampilkanKomponen() {
  Promise.all([
    fetch('../api/api_komponen.php?action=semua').then(r => r.json()),
    fetch('../api/api_peminjaman.php?action=semua').then(r => r.json())
  ]).then(([data, pinjamData]) => {
    const dipinjam = {};
    pinjamData.forEach(p => { if (p.status === 'Dipinjam') dipinjam[p.komponen] = (dipinjam[p.komponen]||0)+1; });

    document.getElementById('jumlah-komponen').textContent = data.length;
    const cari = document.getElementById('cariKomponen')?.value.toLowerCase() || '';
    const filtered = data.filter(k => k.nama.toLowerCase().includes(cari));
    const tbody = document.getElementById('bodyKomponen');

    if (filtered.length === 0) {
      tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:#a98d92;padding:40px;">Komponen tidak ditemukan</td></tr>';
      return;
    }

    tbody.innerHTML = filtered.map((item, i) => {
      const jDipinjam = dipinjam[item.nama] || 0;
      const sisa = parseInt(item.jumlah) - jDipinjam;
      let badge = '';
      if (jDipinjam === 0)        badge = `<span class="badge badge-oke">Tersedia (${item.jumlah})</span>`;
      else if (sisa > 0)          badge = `<span class="badge badge-dipinjam">Sisa ${sisa}/${item.jumlah}</span>`;
      else                        badge = `<span class="badge badge-rusak">Semua Dipinjam</span>`;

      const namaE = item.nama.replace(/'/g,"\\'"), bleE = (item.ble_link||'').replace(/'/g,"\\'"), ketE = (item.keterangan||'').replace(/'/g,"\\'");
      return `<tr>
        <td>${i+1}</td><td><strong>${item.nama}</strong></td><td>${item.jumlah} unit</td>
        <td>${badge}</td>
        <td>${linkBLE(item.ble_link, 'Lacak BLE')}</td>
        <td style="color:#6b5a5d;">${esc(item.keterangan||'-')}</td>
        <td>
          <button class="btn-edit" onclick="editKomponen(${item.id},'${namaE}',${item.jumlah},'${bleE}','${ketE}')">Edit</button>
          <button class="btn-del" onclick="hapusKomponen(${item.id})">Hapus</button>
        </td>
      </tr>`;
    }).join('');
  });
}

// ── BLE TAG ──────────────────────────────────────────────────────────────────
// Komponen dianggap "terdaftar BLE" kalau (a) kolom Link BLE berisi link sungguhan (bukan '-' / '.' / kosong), atau
// (b) ESP32 scanner sudah pernah mengirim status untuk komponen itu (updated_ble terisi / status terdeteksi).
// Komponen lain (link '-', '.', kosong, NULL dan belum pernah terbaca) = belum dipasangi tag -> tidak masuk tabel.
function adaTagBLE(item) {
  return normalLinkBLE(item.ble_link) !== '' || !!item.updated_ble || item.status_ble === 'terdeteksi';
}

// 'YYYY-MM-DD HH:MM:SS' (jam server) -> "10 detik lalu" / "3 menit lalu" / "12/10/2026 14:05"
function waktuRelatif(w) {
  if (!w) return { teks: 'Belum ada data', menit: Infinity };
  const d = new Date(String(w).replace(' ', 'T'));
  if (isNaN(d)) return { teks: esc(w), menit: Infinity };
  const detik = Math.max(0, Math.round((Date.now() - d.getTime()) / 1000));
  let teks;
  if (detik < 60) teks = detik + ' detik lalu';
  else if (detik < 3600) teks = Math.floor(detik / 60) + ' menit lalu';
  else if (detik < 86400) teks = Math.floor(detik / 3600) + ' jam lalu';
  else teks = d.toLocaleString('id-ID', { day:'2-digit', month:'2-digit', year:'numeric', hour:'2-digit', minute:'2-digit' });
  return { teks, menit: detik / 60 };
}

// TAB BLE TAG — hanya komponen yang SUDAH dipasangi tag (punya link Find My Device)
function tampilkanBLE() {
  Promise.all([
    fetch('../api/api_komponen.php?action=semua').then(r => r.json()),
    fetch('../api/api_peminjaman.php?action=semua').then(r => r.json())
  ]).then(([data, pinjamData]) => {
    const dipinjam = {};
    pinjamData.forEach(p => { if (p.status === 'Dipinjam') { const k = String(p.komponen || '').trim(); dipinjam[k] = (dipinjam[k] || 0) + 1; } });

    const terdaftar = data.filter(adaTagBLE);
    const info = document.getElementById('infoBLE');
    if (info) info.textContent = terdaftar.length + ' dari ' + data.length + ' komponen terpasang tag';

    const tbody = document.getElementById('bodyBLE');
    if (terdaftar.length === 0) {
      tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;color:#a98d92;padding:40px;">Belum ada komponen yang dipasangi BLE Tag.<br><span style="font-size:14px;">Isi kolom "Link BLE" di tab Kelola Komponen agar komponen muncul di sini.</span></td></tr>';
      return;
    }
    tbody.innerHTML = terdaftar.map((item, i) => {
      const jDipinjam = dipinjam[String(item.nama || '').trim()] || 0;
      const upd = waktuRelatif(item.updated_ble);
      const basi = upd.menit > 5;   // scanner ESP32 tidak mengirim data > 5 menit -> status belum tentu terbaru
      let badge;
      if (jDipinjam > 0)                        badge = `<span class="ble-status pinjam">Dipinjam (${jDipinjam})</span>`;
      else if (!item.updated_ble)               badge = '<span class="ble-status belum">Belum terbaca</span>';
      else if (item.status_ble === 'terdeteksi') badge = '<span class="ble-status lab">Di Lab</span>';
      else                                      badge = '<span class="ble-status luar">Di Luar Lab</span>';
      return `<tr>
        <td>${i+1}</td><td><strong>${esc(item.nama)}</strong></td><td>${esc(item.jumlah)} unit</td>
        <td>${badge}</td>
        <td><span class="ble-update${basi ? ' basi' : ''}">${upd.teks}</span></td>
        <td>${linkBLE(item.ble_link, 'Buka di Google Find My Device', 'font-size:inherit;')}</td>
      </tr>`;
    }).join('');
  }).catch(err => console.error('Gagal load data BLE:', err));
}

  function simpanKomponen() {
  const nama = document.getElementById('inputNama').value.trim();
  const jumlah = document.getElementById('inputJumlah').value;
  const ble  = document.getElementById('inputBLE').value.trim();
  const ket  = document.getElementById('inputKeterangan').value.trim();
  if (!nama || !jumlah) { alert('Nama dan jumlah wajib diisi!'); return; }

  const fd = new FormData();
  fd.append('nama', nama); fd.append('jumlah', jumlah); fd.append('ble_link', ble); fd.append('keterangan', ket);
  let url = '../api/api_komponen.php?action=tambah';
  if (editId >= 0) { url = '../api/api_komponen.php?action=edit'; fd.append('id', editId); }

  const btnSimpan = document.querySelector('[onclick="simpanKomponen()"]');
  setLoading(btnSimpan, true, 'Menyimpan...');
  fetch(url, { method:'POST', body:fd })
.then(r => r.text().then(text => ({ status: r.status, text })))
.then(({status, text}) => {
  let h;
  try { h = JSON.parse(text); }
  catch (e) {
    alert('Server membalas bukan JSON (status ' + status + '):\n\n' + text.slice(0, 300));
    return;
  }
  if (h.sukses) { alert('Komponen berhasil disimpan!'); batalEdit(); tampilkanKomponen(); }
  else alert(h.pesan || JSON.stringify(h));
})
.catch(err => alert('Gagal terhubung ke server: ' + err.message))
.finally(() => setLoading(btnSimpan, false));
}
function editKomponen(id, nama, jumlah, ble, ket) {
  editId = id;
  document.getElementById('inputNama').value = nama;
  document.getElementById('inputJumlah').value = jumlah;
  document.getElementById('inputBLE').value = ble;
  document.getElementById('inputKeterangan').value = ket;
  document.getElementById('form-title').textContent = 'Edit Komponen';
  document.getElementById('btn-batal').style.display = 'block';
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

function hapusKomponen(id) {
  if (!confirm('Hapus komponen ini?')) return;
  const fd = new FormData(); fd.append('id', id);
  fetch('../api/api_komponen.php?action=hapus', { method:'POST', body:fd })
    .then(r => r.json())
    .then(h => { if (h.sukses) tampilkanKomponen(); else alert(h.pesan); });
}

function batalEdit() {
  editId = -1;
  ['inputNama','inputJumlah','inputBLE','inputKeterangan'].forEach(id => document.getElementById(id).value = '');
  document.getElementById('form-title').textContent = 'Tambah Komponen Baru';
  document.getElementById('btn-batal').style.display = 'none';
}

/* ───────────── 5. EXPORT CSV & CETAK PDF ───────────── */
// 'YYYY-MM-DD HH:MM:SS' dari database -> tanggal / jam terpisah (tanpa koma, tanpa konversi zona waktu)

// Tombol ini hanya menyimpan log pada tanggal yang sedang ditampilkan (default: hari ini).
// Seluruh log tetap tersimpan otomatis di logs/log_inventaris_utama.csv.
function exportCSV() {
  fetch(urlLog()).then(r => r.json()).then(data => {
    if (!data.length) { alert('Tidak ada data pada tanggal ini!'); return; }
    const header = ['No','Nama','NIM','Kelas','Semester','Hari','Tanggal','Komponen','Kondisi Pinjam','Workshop','Tujuan','Pembimbing','Jaminan','Laboran Pinjam','Status','Kondisi Kembali','Laboran Kembali','Tanggal Kembali','Jam Kembali'];
    // urut per peminjam supaya komponen satu orang berdekatan, nomor = nomor peminjam (sama seperti tampilan tabel)
    const peta = {}, urut = [];
    data.forEach(it => {
      const k = it.foto ? `${it.nim}|${it.foto}|${it.tanggal}` : `${it.nim}|${it.tanggal}|${it.tujuan}|${it.pembimbing}`;
      if (!(k in peta)) { peta[k] = urut.length; urut.push([]); }
      urut[peta[k]].push(it);
    });
    const rows = [];
    urut.forEach((g, gi) => {
      g.sort((x, y) => x.id - y.id).forEach(it => {
        rows.push([gi + 1, it.nama, it.nim, it.kelas || '', it.semester, it.hari, it.tanggal, it.komponen,
          it.kondisi_pinjam === 'Tidak Oke' ? 'Rusak' : (it.kondisi_pinjam || ''), it.workshop || '', it.tujuan,
          it.pembimbing || '', it.jaminan || '', it.laboran_pinjam || '', it.status,
          it.kondisi === 'Tidak Oke' ? 'Rusak' : (it.kondisi || ''), it.laboran_kembali || '',
          csvTgl(it.waktu_kembali), csvJam(it.waktu_kembali, '')]);
      });
    });
    unduhCSV(buatCSV(header, rows), 'inventaris-simisfal-' + (tanggalAktif() || 'semua') + '.csv');
  });
}

// Cetak PDF — HITAM PUTIH (hemat tinta), digabung per peminjam seperti tampilan tabel.
function cetakLaporan() {
  fetch(urlLog()).then(r => r.json()).then(data => {
    if (!data.length) { alert('Tidak ada data pada tanggal ini!'); return; }
    const tglCetak = new Date().toLocaleString('id-ID', { weekday:'long', year:'numeric', month:'long', day:'numeric', hour:'2-digit', minute:'2-digit' });
    const t = tanggalAktif();
    const judulTgl = t ? new Date(t + 'T00:00:00').toLocaleDateString('id-ID', { weekday:'long', day:'numeric', month:'long', year:'numeric' }) : 'Semua Tanggal';
    const dipinjam = data.filter(d => d.status === 'Dipinjam').length;
    const kembali  = data.filter(d => d.status === 'Dikembalikan').length;
    const rusak    = data.filter(d => d.kondisi === 'Tidak Oke').length;

    // kelompokkan: satu peminjam (satu pengajuan) = satu baris nama, komponen berbaris ke bawah
    const grup = [], peta = {};
    data.forEach(item => {
      const kunci = item.foto ? `${item.nim}|${item.foto}|${item.tanggal}` : `${item.nim}|${item.tanggal}|${item.tujuan}|${item.pembimbing}`;
      if (!(kunci in peta)) { peta[kunci] = grup.length; grup.push([]); }
      grup[peta[kunci]].push(item);
    });
    grup.forEach(g => g.sort((x, y) => x.id - y.id));

    const td = (isi, extra) => `<td${extra || ''}>${isi}</td>`;
    let baris = '';
    grup.forEach((g, gi) => {
      const f = g[0], n = g.length;
      g.forEach((item, idx) => {
        const wk = item.waktu_kembali ? new Date(item.waktu_kembali).toLocaleString('id-ID') : '-';
        const kondisi = item.kondisi === 'Tidak Oke' ? 'Rusak' : (item.kondisi || '-');
        const kondisiPinjam = item.kondisi_pinjam === 'Tidak Oke' ? 'Rusak' : (item.kondisi_pinjam || '-');
        let r = `<tr class="${idx === 0 ? 'awal' : ''}">`;
        if (idx === 0) {
          r += td(gi + 1, ` rowspan="${n}" class="c"`) + td(`<b>${esc(f.nama)}</b>`, ` rowspan="${n}"`) + td(esc(f.nim), ` rowspan="${n}"`)
             + td(esc(f.kelas || '-'), ` rowspan="${n}"`) + td(esc(f.semester), ` rowspan="${n}" class="c"`)
             + td(`${esc(f.hari)}, ${esc(f.tanggal)}`, ` rowspan="${n}"`);
        }
        r += td(esc(item.komponen)) + td(kondisiPinjam, ' class="c"');
        if (idx === 0) r += td(esc(f.workshop || '-'), ` rowspan="${n}" class="kecil"`) + td(esc(f.tujuan), ` rowspan="${n}" class="kecil"`) + td(esc(f.pembimbing || '-'), ` rowspan="${n}" class="kecil"`)
             + td(esc(f.jaminan || '-'), ` rowspan="${n}" class="kecil"`) + td(esc(f.laboran_pinjam || '-'), ` rowspan="${n}" class="kecil"`);
        r += td(`<b>${esc(item.status)}</b>`, ' class="c"') + td(kondisi, ' class="c"') + td(esc(item.laboran_kembali || '-'), ' class="kecil"') + td(wk, ' class="kecil"') + '</tr>';
        baris += r;
      });
    });

    const win = window.open('', '_blank');
    win.document.write(`<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Laporan Inventaris SimISFAL</title><style>
      @media print { @page { size: landscape; margin: 12mm; } }
      body { font-family: Arial, Helvetica, sans-serif; padding: 16px; color: #000; background: #fff; }
      h1 { font-size: 18px; margin: 0 0 4px; } h2 { font-size: 14px; font-weight: normal; margin: 0 0 4px; } p { margin: 2px 0; font-size: 12px; }
      .kop { text-align: center; border-bottom: 2px solid #000; padding-bottom: 10px; margin-bottom: 14px; }
      .ringkas { margin-bottom: 14px; font-size: 12px; }
      .ringkas span { display: inline-block; border: 1px solid #000; padding: 6px 14px; margin-right: 8px; }
      table { width: 100%; border-collapse: collapse; font-size: 11px; }
      th { background: #fff; color: #000; border: 1.5px solid #000; padding: 7px 6px; text-align: left; font-size: 11px; }
      td { border: 1px solid #000; padding: 6px; vertical-align: top; }
      tr.awal td { border-top: 1.5px solid #000; }
      .c { text-align: center; } .kecil { font-size: 10px; }
      tr { page-break-inside: avoid; }
    </style></head><body>
      <div class="kop"><h1>LAPORAN INVENTARIS SimISFAL</h1><h2>Laboratorium Mekatronika — Politeknik Negeri Batam</h2><p>Log: ${esc(judulTgl)} &nbsp;|&nbsp; Dicetak: ${esc(tglCetak)}</p></div>
      <div class="ringkas"><span>Total data: <b>${data.length}</b></span><span>Dipinjam: <b>${dipinjam}</b></span><span>Dikembalikan: <b>${kembali}</b></span><span>Rusak: <b>${rusak}</b></span></div>
      <table><thead><tr><th>No</th><th>Nama</th><th>NIM</th><th>Kelas</th><th>Smt</th><th>Hari / Tanggal</th><th>Komponen</th><th>Kondisi Pinjam</th><th>Workshop</th><th>Tujuan</th><th>Pembimbing</th><th>Jaminan</th><th>Laboran Pinjam</th><th>Status</th><th>Kondisi Kembali</th><th>Laboran Kembali</th><th>Waktu Kembali</th></tr></thead><tbody>${baris}</tbody></table>
    </body></html>`);
    win.document.close();
    win.onload = () => win.print();
  });
}

/* ───────────── 6. HAPUS SEMUA DATA ───────────── */
function hapusSemua() {
  if (!confirm('Hapus SEMUA data peminjaman dari database?\nCatatan: CSV utama (logs/log_inventaris_utama.csv) TIDAK ikut terhapus.\nTidak bisa dibatalkan!')) return;
  fetch('../api/api_peminjaman.php?action=hapus_semua', { method:'POST' })
    .then(r => r.json()).then(h => { if (h.sukses) muatTabel(); else alert('Gagal: '+h.pesan); });
}

/* ───────────── 7. INISIALISASI (dijalankan saat halaman dibuka) ───────────── */
// Sambungkan database -> CSV utama (impor data lama yang belum ada di CSV; aman dipanggil berulang)
fetch('../api/sinkron_csv.php').catch(() => {});
muatTabel();
setInterval(() => {
  if (tabAktif === 'peminjaman') muatTabel();
  else if (tabAktif === 'ble') tampilkanBLE();       // status Di Lab / Di Luar Lab dari ESP32 ikut diperbarui
  else if (tabAktif === 'komponen' && editId < 0) tampilkanKomponen();
}, 10000);

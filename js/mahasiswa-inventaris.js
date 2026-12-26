/* =============================================================================
   SimISFAL — js/mahasiswa-inventaris.js
   Halaman : mahasiswa/inventaris.html (Peminjaman & Pengembalian Komponen)
   Fungsi  : Alur 3 langkah: (1) isi data diri / cek NIM, (2) pilih Pinjam atau Kembalikan, (3) isi form lalu kirim.
             Peminjaman wajib: komponen + kondisi tiap komponen, workshop, jaminan (KTP/KTM/SIM), foto (maks 1 MB),
             nama laboran. Pengembalian wajib: komponen + kondisi, foto (maks 1 MB), nama laboran.
   Butuh   : js/common.js (esc, setLoading), api/api_peminjaman.php, api/api_komponen.php, api/api_mahasiswa.php

   Isi file (urut dari atas ke bawah):
     1. DATA MAHASISWA & AKUN LOKAL (localStorage)
     2. LANGKAH 1 — FORM DATA DIRI (cek NIM otomatis ke database)
     3. NAVIGASI ANTAR HALAMAN
     4. TANGGAL & HARI OTOMATIS
     5. FOTO: kamera, pratinjau, batas 1 MB
     6. PEMINJAMAN — pilih komponen, kondisi tiap komponen, jaminan
     7. PENGEMBALIAN — pilih komponen & kondisi
     8. KIRIM FORM KE SERVER (pinjam & kembali)
     9. MODAL SUKSES & RIWAYAT PEMINJAMAN
   ============================================================================= */

/* ───────────── 1. DATA MAHASISWA & AKUN LOKAL (localStorage) ───────────── */
let dataMahasiswa = { nama:'', nim:'', kelas:'', semester:'', email:'' };
let timerCekNIM = null;

// ===== "AKUN" LOKAL DI BROWSER — supaya mahasiswa cukup isi data SEKALI SAJA =====
// Setelah berhasil isi data pertama kali, NIM disimpan di localStorage perangkat ini.
// Kunjungan berikutnya dari perangkat/browser yang sama akan langsung lanjut tanpa isi ulang.
const AKUN_KEY = 'simisfal_akun_mahasiswa';
function simpanAkunLokal(data) { try { localStorage.setItem(AKUN_KEY, JSON.stringify(data)); } catch(e) {} }
function ambilAkunLokal() { try { return JSON.parse(localStorage.getItem(AKUN_KEY) || 'null'); } catch(e) { return null; } }
function hapusAkunLokal() { try { localStorage.removeItem(AKUN_KEY); } catch(e) {} }

const inputNama = document.getElementById('dNama');
const inputKelas = document.getElementById('dKelas');
const inputSemester = document.getElementById('dSemester');
const inputEmail = document.getElementById('dEmail');
const statusCekNIM = document.getElementById('statusCekNIM');

function kunciFieldLain(kunci) {
  [inputNama, inputKelas, inputSemester, inputEmail].forEach(el => el.readOnly = kunci);
  inputSemester.disabled = kunci;
}

// Tampilkan langsung ke Langkah 2 memakai data akun tersimpan (tanpa mahasiswa isi apa pun)
function tampilkanRingkasanDanLanjut(data) {
  document.getElementById('ringkasNama').textContent = data.nama;
  document.getElementById('ringkasInfo').textContent =
    'NIM: ' + data.nim + ' — ' + data.kelas + ' — Semester ' + data.semester;
  document.getElementById('halamanData').style.display = 'none';
  document.getElementById('halamanPilih').style.display = 'block';
}

// Coba auto-login dari akun lokal saat halaman pertama kali dibuka
(function cobaAutoLogin() {
  const akun = ambilAkunLokal();
  if (!akun || !akun.nim) return; // belum pernah isi data di perangkat ini — tampilkan form seperti biasa

  // Re-cek ke server (data mahasiswa terdaftar) supaya selalu terbaru, tapi tetap lanjut walau server tidak bisa dihubungi
  fetch('../api/api_mahasiswa.php?action=cek_data_diri&nim=' + encodeURIComponent(akun.nim))
    .then(r => r.json())
    .then(hasil => {
      dataMahasiswa = hasil.ditemukan
        ? { nim: akun.nim, nama: hasil.data.nama, kelas: hasil.data.kelas, semester: hasil.data.semester, email: hasil.data.email || '' }
        : akun;
      simpanAkunLokal(dataMahasiswa);
      tampilkanRingkasanDanLanjut(dataMahasiswa);
    })
    .catch(() => {
      // Server/DB belum bisa dihubungi — tetap lanjutkan pakai data lokal supaya mahasiswa tidak nge-block
      dataMahasiswa = akun;
      tampilkanRingkasanDanLanjut(dataMahasiswa);
    });
})();

// Ganti akun — untuk perangkat bersama/lab, atau kalau data yang tersimpan bukan milik mahasiswa ini
function gantiAkun() {
  if (!confirm('Keluar dari akun ini dan isi data mahasiswa lain?')) return;
  hapusAkunLokal();
  dataMahasiswa = { nama:'', nim:'', kelas:'', semester:'', email:'' };
  kembaliTerpilih = {};
  document.getElementById('formData').reset();
  terisiOtomatis = false;
  kunciFieldLain(false);
  statusCekNIM.textContent = '';
  document.getElementById('halamanPilih').style.display = 'none';
  document.getElementById('halamanData').style.display = 'block';
}

/* ───────────── 2. LANGKAH 1 — FORM DATA DIRI (cek NIM otomatis ke database) ───────────── */
// Begitu mahasiswa selesai ngetik NIM (jeda 500ms), cek ke database
let terisiOtomatis = false;   // true kalau kolom Nama/Kelas/Semester/Email sedang berisi data dari database
document.getElementById('dNIM').addEventListener('input', function() {
  const nim = this.value.trim();
  clearTimeout(timerCekNIM);
  kunciFieldLain(false);

  if (nim.length < 5) { statusCekNIM.textContent = ''; return; }

  statusCekNIM.textContent = 'Mengecek NIM...';
  statusCekNIM.style.color = '#6b5a5d';

  timerCekNIM = setTimeout(() => {
    fetch('../api/api_mahasiswa.php?action=cek_data_diri&nim=' + encodeURIComponent(nim))
      .then(r => r.json())
      .then(hasil => {
        if (hasil.ditemukan) {
          inputNama.value = hasil.data.nama;
          inputKelas.value = hasil.data.kelas;
          inputSemester.value = hasil.data.semester;
          inputEmail.value = hasil.data.email || '';
          terisiOtomatis = true;
          kunciFieldLain(true);
          statusCekNIM.textContent = '✓ Data ditemukan, otomatis terisi. Bukan kamu? Ketik ulang NIM yang benar.';
          statusCekNIM.style.color = '#16a34a';
        } else {
          kunciFieldLain(false);
          // Hapus isian HANYA kalau tadi terisi otomatis dari NIM lain; ketikan mahasiswa sendiri jangan dihapus
          if (terisiOtomatis) { inputNama.value = ''; inputKelas.value = ''; inputSemester.value = ''; inputEmail.value = ''; }
          terisiOtomatis = false;
          statusCekNIM.textContent = 'NIM belum terdaftar di data mahasiswa — lengkapi data di bawah (diingat di perangkat ini).';
          statusCekNIM.style.color = '#a98d92';
        }
      })
      .catch(() => { statusCekNIM.textContent = ''; });
  }, 500);
});

document.getElementById('formData').addEventListener('submit', function(e) {
  e.preventDefault();
  dataMahasiswa = {
    nama: document.getElementById('dNama').value.trim(),
    nim: document.getElementById('dNIM').value.trim(),
    kelas: document.getElementById('dKelas').value.trim(),
    semester: document.getElementById('dSemester').value,
    email: document.getElementById('dEmail').value.trim()
  };

  const lanjutkanKeStep2 = () => {
    // Simpan sebagai "akun" lokal supaya lain kali di perangkat ini tidak perlu isi ulang
    simpanAkunLokal(dataMahasiswa);

    // Tampilkan ringkasan di langkah 2
    document.getElementById('ringkasNama').textContent = dataMahasiswa.nama;
    document.getElementById('ringkasInfo').textContent =
    'NIM: ' + dataMahasiswa.nim + ' — ' + dataMahasiswa.kelas + ' — Semester ' + dataMahasiswa.semester;

    document.getElementById('halamanData').style.display = 'none';
    document.getElementById('halamanPilih').style.display = 'block';
  };

  // Data diri tidak disimpan ke server: mahasiswa terdaftar sudah ada di database,
  // sisanya cukup diingat di perangkat ini lewat simpanAkunLokal().
  lanjutkanKeStep2();
});


function kembaliKeData() {
  document.getElementById('halamanPilih').style.display = 'none';
  document.getElementById('halamanPinjam').style.display = 'none';
  document.getElementById('halamanKembali').style.display = 'none';
  document.getElementById('halamanData').style.display = 'block';
}

/* ───────────── 3. NAVIGASI ANTAR HALAMAN ───────────── */
function tampilHalaman(halaman) {
  document.getElementById('halamanPilih').style.display = 'none';
  document.getElementById('halamanPinjam').style.display = 'none';
  document.getElementById('halamanKembali').style.display = 'none';

  if (halaman === 'pilih') {
    document.getElementById('halamanPilih').style.display = 'block';
  }
  if (halaman === 'pinjam') {
    document.getElementById('halamanPinjam').style.display = 'block';
    document.getElementById('pinjamNamaTampil').value = dataMahasiswa.nama;
    document.getElementById('pinjamNIMTampil').value  = dataMahasiswa.nim;
    document.getElementById('pinjamEmailTampil').value = dataMahasiswa.email;
    loadKomponenTersedia();
  }
  if (halaman === 'kembali') {
    document.getElementById('halamanKembali').style.display = 'block';
    document.getElementById('kembaliNamaTampil').value = dataMahasiswa.nama;
    document.getElementById('kembaliNIMTampil').value  = dataMahasiswa.nim;
    document.getElementById('kembaliEmailTampil').value = dataMahasiswa.email;
    loadKomponenDipinjam();
  }
}

/* ───────────── 4. TANGGAL & HARI OTOMATIS ───────────── */
// Tanggal hari ini otomatis
const inputTanggal = document.getElementById('tanggal');
if (inputTanggal) inputTanggal.value = hariIniLokal();

// Hari otomatis mengikuti tanggal
const NAMA_HARI = ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'];
function updateHari() {
  const v = inputTanggal.value;
  document.getElementById('hari').value = v ? NAMA_HARI[new Date(v + 'T00:00:00').getDay()] : '';
}
inputTanggal.addEventListener('change', updateHari);
inputTanggal.addEventListener('input', updateHari);
updateHari();

/* ───────────── 5. FOTO: kamera, pratinjau, batas 1 MB ───────────── */
// Tombol kamera: buka kamera langsung (Android/iOS), hasilnya dimasukkan ke input #foto
document.getElementById('btnKamera').addEventListener('click', function() {
  document.getElementById('fotoKamera').click();
});
document.getElementById('fotoKamera').addEventListener('change', function() {
  const file = this.files[0];
  if (!file) return;
  try {
    const dt = new DataTransfer();
    dt.items.add(file);
    const foto = document.getElementById('foto');
    foto.files = dt.files;
    foto.dispatchEvent(new Event('change')); // memicu preview yang sudah ada
  } catch (e) {
    alert('Browser tidak mendukung ambil foto langsung. Gunakan area upload di atas.');
  }
  this.value = '';
});

// ===== FOTO: maksimal 1 MB =====
// Foto yang lebih besar dari 1 MB (misalnya hasil kamera HP) otomatis diperkecil di browser.
// Server juga memeriksa ulang, jadi batas 1 MB tidak bisa dilewati.
const MAKS_FOTO = 1024 * 1024;

function muatGambar(file) {
  return new Promise((res, rej) => {
    const url = URL.createObjectURL(file);
    const img = new Image();
    img.onload  = () => { URL.revokeObjectURL(url); res(img); };
    img.onerror = () => { URL.revokeObjectURL(url); rej(new Error('gambar tidak bisa dibaca')); };
    img.src = url;
  });
}

// Perkecil dimensi + kualitas sampai <= 1 MB. Mengembalikan File JPEG, atau null kalau gagal.
async function kecilkanFoto(file) {
  const img = await muatGambar(file);
  let skala = Math.min(1, 1920 / Math.max(img.width, img.height));
  for (let percobaan = 0; percobaan < 8; percobaan++) {
    const c = document.createElement('canvas');
    c.width  = Math.max(1, Math.round(img.width  * skala));
    c.height = Math.max(1, Math.round(img.height * skala));
    const ctx = c.getContext('2d');
    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height); // PNG transparan -> latar putih
    ctx.drawImage(img, 0, 0, c.width, c.height);
    for (let q = 0.85; q >= 0.4; q -= 0.15) {
      const blob = await new Promise(r => c.toBlob(r, 'image/jpeg', q));
      if (blob && blob.size <= MAKS_FOTO * 0.98) {
        return new File([blob], (file.name || 'foto').replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
      }
    }
    skala *= 0.75;
  }
  return null;
}

function pasangInputFoto(inputId, imgId, boxId, infoId) {
  const input = document.getElementById(inputId);
  const img   = document.getElementById(imgId);
  const box   = document.getElementById(boxId);
  const info  = document.getElementById(infoId);
  const tampilInfo = (teks, proses) => {
    info.textContent = teks; info.className = 'info-foto' + (proses ? ' proses' : '');
    info.style.display = teks ? 'block' : 'none';
  };
  const kosongkan = () => { input.value = ''; box.style.display = 'none'; };

  input.addEventListener('change', async function() {
    let file = this.files[0];
    tampilInfo('');
    if (!file) { box.style.display = 'none'; return; }
    if (!/^image\/(jpeg|png|webp)$/i.test(file.type)) {
      alert('Format foto harus JPG, PNG, atau WEBP.'); kosongkan(); return;
    }
    if (file.size > MAKS_FOTO) {
      const asalMB = (file.size / 1048576).toFixed(1);
      tampilInfo('Foto ' + asalMB + ' MB, sedang diperkecil menjadi maksimal 1 MB...', true);
      let kecil = null;
      try { kecil = await kecilkanFoto(file); } catch (e) { kecil = null; }
      if (!kecil) {
        tampilInfo('');
        alert('Foto lebih dari 1 MB dan tidak bisa diperkecil otomatis. Silakan pilih / ambil foto lain.');
        kosongkan(); return;
      }
      const dt = new DataTransfer(); dt.items.add(kecil); input.files = dt.files;
      file = kecil;
      tampilInfo('✓ Foto ' + asalMB + ' MB otomatis diperkecil menjadi ' + (file.size / 1048576).toFixed(2) + ' MB.', false);
    }
    const reader = new FileReader();
    reader.onload = e => { img.src = e.target.result; box.style.display = 'block'; };
    reader.readAsDataURL(file);
  });
}
pasangInputFoto('foto', 'foto-preview', 'preview-container', 'infoFoto');

// Tombol kamera (pengembalian): buka kamera langsung, hasilnya dimasukkan ke input #foto_kembali
document.getElementById('btnKameraKembali').addEventListener('click', function() {
  document.getElementById('fotoKameraKembali').click();
});
document.getElementById('fotoKameraKembali').addEventListener('change', function() {
  const file = this.files[0];
  if (!file) return;
  try {
    const dt = new DataTransfer();
    dt.items.add(file);
    const foto = document.getElementById('foto_kembali');
    foto.files = dt.files;
    foto.dispatchEvent(new Event('change')); // memicu preview yang sudah ada
  } catch (e) {
    alert('Browser tidak mendukung ambil foto langsung. Gunakan area upload di atas.');
  }
  this.value = '';
});

pasangInputFoto('foto_kembali', 'foto-preview-kembali', 'preview-kembali', 'infoFotoKembali');

/* ───────────── 6. PEMINJAMAN — pilih komponen, kondisi tiap komponen, jaminan ───────────── */
// ===== PEMILIH KOMPONEN (cari + boleh lebih dari satu) =====
let daftarKomponen = [];    // komponen tersedia dari server
let komponenTerpilih = [];  // nama komponen yang dipilih
let kondisiPinjam = {};     // nama -> { kondisi: '' | 'Oke' | 'Tidak Oke', keterangan: '' }
let jumlahPinjam = {};      // nama -> jumlah unit yang dipinjam (default 1)
const MAKS_UNIT_FORM = 20;  // sama dengan MAKS_UNIT_PINJAM di api/api_peminjaman.php

// Batas unit yang boleh diambil untuk satu komponen = sisa stok (maksimal MAKS_UNIT_FORM)
function maksUnit(nama) {
  const k = daftarKomponen.find(x => x.nama === nama);
  return Math.max(1, Math.min(k ? parseInt(k.sisa) || 1 : 1, MAKS_UNIT_FORM));
}

// Pengatur jumlah:  [ − ] [ 3 ] [ + ]   (dipakai saat meminjam dan saat mengembalikan)
function buatStepper(nilai, maks, onUbah) {
  const wrap = document.createElement('span');
  wrap.className = 'stepper';
  const kurang = document.createElement('button');
  kurang.type = 'button'; kurang.textContent = '\u2212'; kurang.setAttribute('aria-label', 'Kurangi jumlah');
  const tambah = document.createElement('button');
  tambah.type = 'button'; tambah.textContent = '+'; tambah.setAttribute('aria-label', 'Tambah jumlah');
  const input = document.createElement('input');
  input.type = 'number'; input.min = 1; input.max = maks; input.value = nilai;
  input.className = 'stepper-nilai'; input.setAttribute('inputmode', 'numeric');
  input.setAttribute('aria-label', 'Jumlah unit (maksimal ' + maks + ')');
  const atur = (v) => {
    v = parseInt(v); if (isNaN(v)) v = 1;
    v = Math.max(1, Math.min(maks, v));
    input.value = v;
    kurang.disabled = v <= 1; tambah.disabled = v >= maks;
    onUbah(v);
  };
  kurang.addEventListener('click', e => { e.stopPropagation(); atur(parseInt(input.value) - 1); });
  tambah.addEventListener('click', e => { e.stopPropagation(); atur(parseInt(input.value) + 1); });
  input.addEventListener('change', () => atur(input.value));
  input.addEventListener('click', e => e.stopPropagation());
  kurang.disabled = nilai <= 1; tambah.disabled = nilai >= maks;
  wrap.appendChild(kurang); wrap.appendChild(input); wrap.appendChild(tambah);
  return wrap;
}
const kompCari  = document.getElementById('kompCari');
const kompList  = document.getElementById('kompList');
const kompChips = document.getElementById('kompChips');

function renderChipsKomponen() {
  kompChips.innerHTML = '';
  komponenTerpilih.forEach(nama => {
    const chip = document.createElement('span');
    chip.className = 'komp-chip';
    const t = document.createElement('span');
    t.textContent = nama;
    const b = document.createElement('button');
    b.type = 'button';
    b.setAttribute('aria-label', 'Hapus ' + nama);
    b.innerHTML = '&times;';
    b.addEventListener('click', () => {
      komponenTerpilih = komponenTerpilih.filter(n => n !== nama);
      delete jumlahPinjam[nama];
      renderChipsKomponen();
      renderListKomponen();
    });
    chip.appendChild(t);
    // Pengatur jumlah hanya muncul kalau stok komponen ini lebih dari 1 unit
    const maks = maksUnit(nama);
    jumlahPinjam[nama] = Math.min(jumlahPinjam[nama] || 1, maks);
    if (maks > 1) {
      chip.appendChild(buatStepper(jumlahPinjam[nama], maks, v => { jumlahPinjam[nama] = v; renderKondisiPinjam(); }));
    }
    chip.appendChild(b);
    kompChips.appendChild(chip);
  });
  renderKondisiPinjam();
}

// Satu blok kondisi (Oke / Rusak) untuk SETIAP komponen yang dipilih saat meminjam
function renderKondisiPinjam() {
  const wrap = document.getElementById('kondisiPinjamWrap');
  const box  = document.getElementById('kondisiPinjamList');
  Object.keys(kondisiPinjam).forEach(n => { if (!komponenTerpilih.includes(n)) delete kondisiPinjam[n]; });
  box.innerHTML = '';
  wrap.style.display = komponenTerpilih.length ? 'block' : 'none';

  komponenTerpilih.forEach((n, idx) => {
    const st = kondisiPinjam[n] = kondisiPinjam[n] || { kondisi: '', keterangan: '' };
    const blok = document.createElement('div');
    blok.className = 'kondisi-blok';
    const jml = jumlahPinjam[n] || 1;
    const h = document.createElement('h4'); h.textContent = n + (jml > 1 ? ' \u2014 ' + jml + ' unit' : ''); blok.appendChild(h);
    if (jml > 1) {
      const p = document.createElement('p'); p.className = 'komp-hint';
      p.textContent = 'Kondisi ini berlaku untuk semua ' + jml + ' unit. Periksa semuanya sebelum dibawa.';
      blok.appendChild(p);
    }

    const ket = document.createElement('textarea');
    ket.rows = 2; ket.placeholder = 'Jelaskan kerusakan komponen ini...';
    ket.value = st.keterangan;
    ket.style.display = st.kondisi === 'Tidak Oke' ? 'block' : 'none';
    ket.addEventListener('input', () => { st.keterangan = ket.value; });

    const opts = document.createElement('div'); opts.className = 'kondisi-options';
    const buatKartu = (nilai, judul, desc, kelasPilih) => {
      const lbl = document.createElement('label');
      lbl.className = 'kondisi-card' + (st.kondisi === nilai ? ' ' + kelasPilih : '');
      const rb = document.createElement('input');
      rb.type = 'radio'; rb.name = 'kondisi_pinjam_' + idx; rb.value = nilai; rb.checked = st.kondisi === nilai;
      rb.addEventListener('change', () => {
        st.kondisi = nilai;
        kartuOke.classList.toggle('selected-oke', nilai === 'Oke');
        kartuRusak.classList.toggle('selected-tidak', nilai === 'Tidak Oke');
        ket.style.display = nilai === 'Tidak Oke' ? 'block' : 'none';
      });
      const c = document.createElement('div'); c.className = 'kondisi-content';
      const l1 = document.createElement('span'); l1.className = 'kondisi-label'; l1.textContent = judul;
      const l2 = document.createElement('span'); l2.className = 'kondisi-desc';  l2.textContent = desc;
      c.appendChild(l1); c.appendChild(l2); lbl.appendChild(rb); lbl.appendChild(c);
      return lbl;
    };
    const kartuOke   = buatKartu('Oke', 'Oke');
    const kartuRusak = buatKartu('Tidak Oke', 'Rusak');
    opts.appendChild(kartuOke); opts.appendChild(kartuRusak);
    blok.appendChild(opts); blok.appendChild(ket);
    box.appendChild(blok);
  });
}

// Tampilan kartu jaminan yang dipilih
function perbaruiKartuJaminan() {
  document.querySelectorAll('#jaminanOptions .jaminan-card').forEach(k => {
    k.classList.toggle('dipilih', k.querySelector('input').checked);
  });
}
document.querySelectorAll('#jaminanOptions input').forEach(r => r.addEventListener('change', perbaruiKartuJaminan));

function renderListKomponen() {
  const q = kompCari.value.trim().toLowerCase();
  const hasil = daftarKomponen.filter(k =>
    !komponenTerpilih.includes(k.nama) && k.nama.toLowerCase().includes(q));
  kompList.innerHTML = '';
  if (!hasil.length) {
    const li = document.createElement('li');
    li.className = 'kosong';
    li.textContent = daftarKomponen.length ? 'Komponen tidak ditemukan' : 'Tidak ada komponen tersedia';
    kompList.appendChild(li);
  }
  hasil.forEach(k => {
    const li = document.createElement('li');
    li.textContent = k.nama;
    if (parseInt(k.jumlah) > 1) {
      const sm = document.createElement('small');
      sm.textContent = `(sisa ${k.sisa}/${k.jumlah} unit)`;
      li.appendChild(sm);
    }
    li.addEventListener('click', () => tambahKomponen(k.nama));
    kompList.appendChild(li);
  });
}

function tambahKomponen(nama) {
  if (!komponenTerpilih.includes(nama)) komponenTerpilih.push(nama);
  kompCari.value = '';
  kompList.style.display = 'none';
  renderChipsKomponen();
}

function resetKomponen() {
  komponenTerpilih = [];
  kondisiPinjam = {};
  jumlahPinjam = {};
  kompCari.value = '';
  kompList.style.display = 'none';
  renderChipsKomponen();
}

kompCari.addEventListener('focus', () => { renderListKomponen(); kompList.style.display = 'block'; });
kompCari.addEventListener('input', () => { renderListKomponen(); kompList.style.display = 'block'; });
kompCari.addEventListener('keydown', e => {
  if (e.key === 'Enter') {
    e.preventDefault(); // jangan submit form
    const q = kompCari.value.trim().toLowerCase();
    const cocok = daftarKomponen.filter(k => !komponenTerpilih.includes(k.nama) && k.nama.toLowerCase().includes(q));
    // pilih yang namanya persis sama, kalau tidak ada ambil hasil pertama
    const pilih = cocok.find(k => k.nama.toLowerCase() === q) || cocok[0];
    if (pilih) tambahKomponen(pilih.nama);
  }
});
document.addEventListener('click', e => {
  if (!e.target.closest('#kompPicker')) kompList.style.display = 'none';
});

// LOAD KOMPONEN TERSEDIA
function loadKomponenTersedia() {
  fetch('../api/api_komponen.php?action=tersedia')
    .then(r => r.json())
    .then(data => {
      daftarKomponen = data;
      // buang pilihan yang sudah tidak tersedia lagi
      komponenTerpilih = komponenTerpilih.filter(n => data.some(k => k.nama === n));
      renderChipsKomponen();
      renderListKomponen();
    })
    .catch(() => console.error('Gagal load komponen'));
}

/* ───────────── 7. PENGEMBALIAN — pilih komponen & kondisi ───────────── */
// ===== PENGEMBALIAN: BANYAK KOMPONEN SEKALIGUS =====
let daftarDipinjam = [];   // nama komponen yang sedang dipinjam NIM ini
let jumlahDipinjam = {};   // nama -> berapa unit yang sedang dipegang NIM ini
let kembaliTerpilih = {};  // nama -> { kondisi: '' | 'Oke' | 'Tidak Oke', keterangan: '', jumlah: unit yang dikembalikan sekarang }

function stateKembaliBaru(nama) { return { kondisi: '', keterangan: '', jumlah: jumlahDipinjam[nama] || 1 }; }

function loadKomponenDipinjam() {
  fetch('../api/api_komponen.php?action=dipinjam&nim=' + encodeURIComponent(dataMahasiswa.nim))
    .then(r => r.json())
    .then(data => {
      daftarDipinjam = data.map(d => d.nama);
      jumlahDipinjam = {};
      data.forEach(d => { jumlahDipinjam[d.nama] = parseInt(d.jumlah) || 1; });
      // buang pilihan yang sudah tidak relevan, dan jaga jumlah tidak melebihi yang masih dipegang
      Object.keys(kembaliTerpilih).forEach(n => { if (!daftarDipinjam.includes(n)) delete kembaliTerpilih[n]; });
      Object.keys(kembaliTerpilih).forEach(n => { kembaliTerpilih[n].jumlah = Math.min(kembaliTerpilih[n].jumlah || 1, jumlahDipinjam[n]); });
      renderKembaliList();
      renderKondisiList();
    })
    .catch(() => console.error('Gagal load komponen dipinjam'));
}

function renderKembaliList() {
  const box = document.getElementById('kembaliList');
  const btnSemua = document.getElementById('btnPilihSemuaKembali');
  box.innerHTML = '';
  if (!daftarDipinjam.length) {
    const p = document.createElement('p');
    p.className = 'komp-hint';
    p.textContent = 'Tidak ada komponen yang sedang kamu pinjam.';
    box.appendChild(p);
    btnSemua.style.display = 'none';
    return;
  }
  daftarDipinjam.forEach(nama => {
    const lbl = document.createElement('label');
    lbl.className = 'kembali-item' + (kembaliTerpilih[nama] ? ' dipilih' : '');
    const cb = document.createElement('input');
    cb.type = 'checkbox';
    cb.checked = !!kembaliTerpilih[nama];
    cb.addEventListener('change', () => {
      if (cb.checked) kembaliTerpilih[nama] = kembaliTerpilih[nama] || stateKembaliBaru(nama);
      else delete kembaliTerpilih[nama];
      lbl.classList.toggle('dipilih', cb.checked);
      renderKondisiList();
      perbaruiTombolSemua();
    });
    const t = document.createElement('span');
    t.textContent = nama + (jumlahDipinjam[nama] > 1 ? ' (' + jumlahDipinjam[nama] + ' unit)' : '');
    lbl.appendChild(cb); lbl.appendChild(t);
    box.appendChild(lbl);
  });
  btnSemua.style.display = daftarDipinjam.length > 1 ? 'inline-block' : 'none';
  perbaruiTombolSemua();
}

function perbaruiTombolSemua() {
  const semua = daftarDipinjam.length > 0 && daftarDipinjam.every(n => kembaliTerpilih[n]);
  document.getElementById('btnPilihSemuaKembali').textContent = semua ? 'Batalkan semua' : 'Pilih semua';
}

document.getElementById('btnPilihSemuaKembali').addEventListener('click', () => {
  const semua = daftarDipinjam.every(n => kembaliTerpilih[n]);
  daftarDipinjam.forEach(n => {
    if (semua) delete kembaliTerpilih[n];
    else kembaliTerpilih[n] = kembaliTerpilih[n] || stateKembaliBaru(n);
  });
  renderKembaliList();
  renderKondisiList();
});

// Satu blok kondisi (Baik / Rusak) untuk SETIAP komponen yang dipilih
function renderKondisiList() {
  const sec = document.getElementById('kondisiSection');
  const box = document.getElementById('kondisiList');
  const nama = daftarDipinjam.filter(n => kembaliTerpilih[n]);
  box.innerHTML = '';
  sec.style.display = nama.length ? 'block' : 'none';

  nama.forEach((n, idx) => {
    const st = kembaliTerpilih[n];
    const blok = document.createElement('div');
    blok.className = 'kondisi-blok';

    const h = document.createElement('h4');
    h.textContent = n;
    blok.appendChild(h);

    // Dipinjam lebih dari 1 unit: pilih berapa unit yang dikembalikan sekarang
    const dipegang = jumlahDipinjam[n] || 1;
    if (dipegang > 1) {
      const baris = document.createElement('div');
      baris.className = 'baris-jumlah-kembali';
      const lb = document.createElement('span');
      lb.textContent = 'Jumlah dikembalikan (dari ' + dipegang + ' unit):';
      baris.appendChild(lb);
      baris.appendChild(buatStepper(Math.min(st.jumlah || dipegang, dipegang), dipegang, v => { st.jumlah = v; }));
      blok.appendChild(baris);
      const p = document.createElement('p');
      p.className = 'komp-hint';
      p.textContent = 'Kondisi di bawah berlaku untuk semua unit yang dikembalikan sekarang.';
      blok.appendChild(p);
    }

    const opts = document.createElement('div');
    opts.className = 'kondisi-options';
    const ket = document.createElement('textarea');
    ket.rows = 2;
    ket.placeholder = 'Jelaskan kerusakan yang terjadi...';
    ket.value = st.keterangan;
    ket.style.display = st.kondisi === 'Tidak Oke' ? 'block' : 'none';
    ket.addEventListener('input', () => { st.keterangan = ket.value; });

    const buatKartu = (nilai, judul, desc, kelasPilih) => {
      const lbl = document.createElement('label');
      lbl.className = 'kondisi-card' + (st.kondisi === nilai ? ' ' + kelasPilih : '');
      const rb = document.createElement('input');
      rb.type = 'radio'; rb.name = 'kondisi_' + idx; rb.value = nilai;
      rb.checked = st.kondisi === nilai;
      rb.addEventListener('change', () => {
        st.kondisi = nilai;
        kartuOke.classList.toggle('selected-oke', nilai === 'Oke');
        kartuRusak.classList.toggle('selected-tidak', nilai === 'Tidak Oke');
        ket.style.display = nilai === 'Tidak Oke' ? 'block' : 'none';
      });
      const c = document.createElement('div');
      c.className = 'kondisi-content';
      const l1 = document.createElement('span'); l1.className = 'kondisi-label'; l1.textContent = judul;
      const l2 = document.createElement('span'); l2.className = 'kondisi-desc';  l2.textContent = desc;
      c.appendChild(l1); c.appendChild(l2);
      lbl.appendChild(rb); lbl.appendChild(c);
      return lbl;
    };
    const kartuOke   = buatKartu('Oke', 'Oke',);
    const kartuRusak = buatKartu('Tidak Oke', 'Rusak');
    opts.appendChild(kartuOke); opts.appendChild(kartuRusak);
    blok.appendChild(opts);
    blok.appendChild(ket);
    box.appendChild(blok);
  });
}

/* ───────────── 8. KIRIM FORM KE SERVER (pinjam & kembali) ───────────── */
document.getElementById('formPinjam').addEventListener('submit', function(e) {
  e.preventDefault();
  const foto = document.getElementById('foto');
  if (komponenTerpilih.length === 0) { alert('Mohon pilih minimal 1 komponen!'); return; }
  for (const n of komponenTerpilih) {
    const st = kondisiPinjam[n] || {};
    if (!st.kondisi) { alert('Mohon pilih kondisi (Oke / Rusak) untuk "' + n + '"!'); return; }
    if (st.kondisi === 'Tidak Oke' && !(st.keterangan || '').trim()) { alert('Mohon isi keterangan kerusakan untuk "' + n + '"!'); return; }
  }
  const workshop = document.getElementById('workshop').value.trim();
  if (!workshop) { alert('Mohon isi workshop yang digunakan!'); return; }
  const jaminanDipilih = document.querySelector('input[name="jaminan"]:checked');
  if (!jaminanDipilih) { alert('Mohon pilih jaminan (KTP, KTM, atau SIM)!'); return; }
  if (!foto.files[0]) { alert('Mohon upload foto komponen sebelum dipinjam terlebih dahulu!'); return; }
  if (foto.files[0].size > MAKS_FOTO) { alert('Ukuran foto maksimal 1 MB. Silakan pilih foto lain.'); return; }
  const laboranPinjam = document.getElementById('laboranPinjam').value.trim();
  if (!laboranPinjam) { alert('Mohon isi nama laboran yang bertugas!'); return; }

  const fd = new FormData();
  fd.append('nama', dataMahasiswa.nama);
  fd.append('nim', dataMahasiswa.nim);
  fd.append('kelas', dataMahasiswa.kelas);
  fd.append('semester', dataMahasiswa.semester);
  fd.append('email', dataMahasiswa.email);
  fd.append('hari', document.getElementById('hari').value);
  fd.append('tanggal', document.getElementById('tanggal').value);
  komponenTerpilih.forEach(n => fd.append('komponen[]', n));
  fd.append('jumlah_items', JSON.stringify(Object.fromEntries(komponenTerpilih.map(n => [n, jumlahPinjam[n] || 1]))));
  fd.append('pembimbing', document.getElementById('pembimbing').value);
  fd.append('tujuan', document.getElementById('tujuan').value);
  fd.append('workshop', workshop);
  fd.append('jaminan', jaminanDipilih.value);
  fd.append('laboran', laboranPinjam);
  fd.append('kondisi_items', JSON.stringify(komponenTerpilih.map(n => ({
    komponen: n,
    kondisi: kondisiPinjam[n].kondisi,
    keterangan: kondisiPinjam[n].kondisi === 'Tidak Oke' ? kondisiPinjam[n].keterangan.trim() : '-'
  }))));
  fd.append('foto', foto.files[0]);

  const btnPinjam = this.querySelector('button[type="submit"]');
  setLoading(btnPinjam, true, 'Mengirim...');
  fetch('../api/api_peminjaman.php?action=pinjam', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(hasil => {
      if (hasil.sukses) {
        document.getElementById('modal-judul').textContent = 'Peminjaman Berhasil!';
        const unitPinjam = hasil.jumlah_unit || 1;
        document.getElementById('modal-pesan').textContent = 'Data peminjaman (' + unitPinjam + ' unit) telah tersimpan. Silakan ambil alat di laboratorium.';
        document.getElementById('modal-sukses').style.display = 'flex';
        document.getElementById('formPinjam').reset();
        document.getElementById('preview-container').style.display = 'none';
        document.getElementById('infoFoto').style.display = 'none';
        perbaruiKartuJaminan();
        resetKomponen();
        if (inputTanggal) inputTanggal.value = hariIniLokal();
        updateHari();
      } else {
        alert('Gagal: ' + hasil.pesan);
      }
    })
    .catch(() => alert('Terjadi kesalahan. Pastikan Laragon sudah Start All.'))
    .finally(() => setLoading(btnPinjam, false));
});

// SUBMIT KEMBALI (satu atau banyak komponen)
document.getElementById('formKembali').addEventListener('submit', function(e) {
  e.preventDefault();
  const namaDipilih = daftarDipinjam.filter(n => kembaliTerpilih[n]);
  if (!namaDipilih.length) { alert('Mohon pilih minimal 1 komponen yang dikembalikan!'); return; }
  for (const n of namaDipilih) {
    const st = kembaliTerpilih[n];
    if (!st.kondisi) { alert('Mohon pilih kondisi untuk "' + n + '"!'); return; }
    if (st.kondisi === 'Tidak Oke' && !st.keterangan.trim()) { alert('Mohon isi keterangan kerusakan untuk "' + n + '"!'); return; }
  }
  const foto = document.getElementById('foto_kembali');
  if (!foto.files[0]) { alert('Mohon upload foto barang yang dikembalikan terlebih dahulu!'); return; }
  if (foto.files[0].size > MAKS_FOTO) { alert('Ukuran foto maksimal 1 MB. Silakan pilih foto lain.'); return; }
  const laboranKembali = document.getElementById('laboranKembali').value.trim();
  if (!laboranKembali) { alert('Mohon isi nama laboran yang bertugas!'); return; }

  const items = namaDipilih.map(n => ({
    komponen: n,
    jumlah: Math.min(kembaliTerpilih[n].jumlah || 1, jumlahDipinjam[n] || 1),
    kondisi: kembaliTerpilih[n].kondisi,
    keterangan: kembaliTerpilih[n].kondisi === 'Tidak Oke' ? kembaliTerpilih[n].keterangan.trim() : '-'
  }));

  const fd = new FormData();
  fd.append('nim', dataMahasiswa.nim);
  fd.append('items', JSON.stringify(items));
  fd.append('laboran', laboranKembali);
  fd.append('foto', foto.files[0]);

  const btnKembali = this.querySelector('button[type="submit"]');
  setLoading(btnKembali, true, 'Mengirim...');
  fetch('../api/api_peminjaman.php?action=kembali', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(hasil => {
      if (hasil.sukses) {
        document.getElementById('modal-judul').textContent = 'Pengembalian Berhasil!';
        document.getElementById('modal-pesan').textContent =
          'Terima kasih! ' + items.reduce((a, it) => a + it.jumlah, 0) + ' unit berhasil dikembalikan.';
        document.getElementById('modal-sukses').style.display = 'flex';
        document.getElementById('formKembali').reset();
        document.getElementById('preview-kembali').style.display = 'none';
        document.getElementById('infoFotoKembali').style.display = 'none';
        kembaliTerpilih = {};
        loadKomponenDipinjam();
      } else {
        alert('Gagal: ' + hasil.pesan);
      }
    })
    .catch(() => alert('Terjadi kesalahan.'))
    .finally(() => setLoading(btnKembali, false));
});

/* ───────────── 9. MODAL SUKSES & RIWAYAT PEMINJAMAN ───────────── */
function tutupModal() {
  document.getElementById('modal-sukses').style.display = 'none';
  // Setelah modal ditutup, kembali ke halaman pilih aksi (data masih tersimpan)
  tampilHalaman('pilih');
}

function fmtWaktuR(w) {
  if (!w) return '-';
  const d = new Date(String(w).replace(' ', 'T'));
  if (isNaN(d)) return esc(w);
  return d.toLocaleString('id-ID', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}
function bukaRiwayat() {
  const nim = dataMahasiswa.nim;
  if (!nim) return;
  document.getElementById('riwayatSub').textContent = dataMahasiswa.nama + ' — NIM ' + nim;
  const isi = document.getElementById('riwayatIsi');
  isi.innerHTML = '<div class="riwayat-kosong">Memuat riwayat...</div>';
  document.getElementById('modalRiwayat').style.display = 'flex';
  fetch('../api/api_peminjaman.php?action=riwayat&nim=' + encodeURIComponent(nim))
    .then(r => r.json())
    .then(data => {
      if (!data.length) { isi.innerHTML = '<div class="riwayat-kosong">Belum ada riwayat peminjaman.</div>'; return; }
      // Database menyimpan satu baris per unit: unit yang datanya sama digabung lalu dihitung
      const grup = new Map();
      data.forEach(d => {
        const kunci = JSON.stringify([d.komponen, d.tujuan, d.pembimbing, d.tanggal, d.hari, d.workshop, d.jaminan,
          d.laboran_pinjam, d.laboran_kembali, d.status, d.kondisi, fmtWaktuR(d.waktu_pinjam), fmtWaktuR(d.waktu_kembali)]);
        if (grup.has(kunci)) grup.get(kunci).jumlah++;
        else grup.set(kunci, { ...d, jumlah: 1 });
      });
      const baris = [...grup.values()].map((d, i) => {
        const kls = d.status === 'Dipinjam' ? 'st-dipinjam' : 'st-kembali';
        const kond = d.kondisi ? `<span class="${d.kondisi === 'Oke' ? 'st-kembali' : 'st-rusak'}">${esc(d.kondisi)}</span>` : '-';
        return `<tr>
          <td>${i + 1}</td>
          <td>${esc(d.hari || '')}<br><small style="color:#6b5a5d">${esc(d.tanggal || '-')}</small></td>
          <td><b>${esc(d.komponen)}</b></td>
          <td style="text-align:center">${d.jumlah}</td>
          <td>${esc(d.tujuan || '-')}</td>
          <td>${esc(d.pembimbing || '-')}</td>
          <td>${esc(d.workshop || '-')}<br><small style="color:#6b5a5d">Jaminan: ${esc(d.jaminan || '-')}</small></td>
          <td>${esc(d.laboran_pinjam || '-')}${d.status === 'Dikembalikan' ? '<br><small style="color:#6b5a5d">Kembali: ' + esc(d.laboran_kembali || '-') + '</small>' : ''}</td>
          <td class="${kls}">${esc(d.status)}</td>
          <td>${kond}</td>
          <td>${fmtWaktuR(d.waktu_kembali)}</td>
        </tr>`;
      }).join('');
      isi.innerHTML = `<table class="riwayat-tabel"><thead><tr>
        <th>No</th><th>Hari / Tanggal</th><th>Komponen</th><th>Jumlah</th><th>Tujuan</th><th>Pembimbing</th><th>Workshop / Jaminan</th><th>Laboran</th><th>Status</th><th>Kondisi</th><th>Waktu Kembali</th>
      </tr></thead><tbody>${baris}</tbody></table>`;
    })
    .catch(() => { isi.innerHTML = '<div class="riwayat-kosong" style="color:#dc2626">Gagal memuat riwayat. Pastikan Laragon aktif.</div>'; });
}
function tutupRiwayat() { document.getElementById('modalRiwayat').style.display = 'none'; }
document.addEventListener('keydown', e => { if (e.key === 'Escape') tutupRiwayat(); });

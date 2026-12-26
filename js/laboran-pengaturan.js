/* =============================================================================
   SimISFAL — js/laboran-pengaturan.js
   Halaman : laboran/pengaturan.html (Pengaturan Laboran)
   Fungsi  : Ganti password laboran, sinkron foto wajah dari Hikvision, kelola data mahasiswa (tambah/edit/hapus/aktif).
   Butuh   : js/common.js (showToast, togglePw), api/api_auth.php, api/api_mahasiswa.php, sync_foto_hikvision.php (tombol sinkron foto)

   Isi file (urut dari atas ke bawah):
     1. GANTI PASSWORD
     2. SINKRON FOTO WAJAH DARI HIKVISION
     3. DATA MAHASISWA (tampil, tambah, edit, hapus, aktif/nonaktif)
   ============================================================================= */

wajibLoginLaboran();

let editMsId = -1;

/* ───────────── 1. GANTI PASSWORD ───────────── */
function gantiPassword() {
  const lama    = document.getElementById('pwLama').value;
  const baru    = document.getElementById('pwBaru').value;
  const konfirm = document.getElementById('pwKonfirm').value;
  const errEl   = document.getElementById('errPw');
  const okEl    = document.getElementById('okPw');

  errEl.style.display = 'none';
  okEl.style.display  = 'none';

  if (!lama || !baru || !konfirm) { errEl.textContent='Semua field wajib diisi!'; errEl.style.display='block'; return; }
  if (baru.length < 6)            { errEl.textContent='Password baru minimal 6 karakter!'; errEl.style.display='block'; return; }
  if (baru !== konfirm)           { errEl.textContent='Konfirmasi password tidak cocok!'; errEl.style.display='block'; return; }

  const fd = new FormData();
  fd.append('password_lama', lama);
  fd.append('password_baru', baru);

  fetch('../api/api_auth.php?action=ganti_password', { method:'POST', body:fd })
    .then(r => r.json())
    .then(data => {
      if (data.sukses) {
        okEl.style.display = 'block';
        ['pwLama','pwBaru','pwKonfirm'].forEach(id => {
          const el = document.getElementById(id);
          el.value = '';
          el.type = 'password';
          el.parentElement.querySelector('.pw-toggle').classList.remove('tampil');
        });
      } else {
        errEl.textContent = data.pesan || 'Gagal mengubah password';
        errEl.style.display = 'block';
      }
    });
}

/* ───────────── 2. SINKRON FOTO WAJAH DARI HIKVISION ───────────── */
function sinkronFotoHikvision() {
  const btn = document.getElementById('btnSinkronFoto');
  btn.disabled = true;
  btn.textContent = '⟳ Menyinkron...';

  window.open('../sync_foto_hikvision.php', '_blank');

  // Kasih waktu proses sinkron di tab baru, lalu refresh tabel di sini
  setTimeout(() => {
    btn.disabled = false;
    btn.textContent = '⟳ Sinkron Foto dari Hikvision';
    muatMahasiswa();
    showToast('Tabel diperbarui - cek tab baru untuk detail hasil sinkron', 'success');
  }, 4000);
}

/* ───────────── 3. DATA MAHASISWA (tampil, tambah, edit, hapus, aktif/nonaktif) ───────────── */
function muatMahasiswa() {
  const cari = document.getElementById('cariMs').value.toLowerCase();
  fetch('../api/api_mahasiswa.php?action=semua')
    .then(r => r.json())
    .then(data => {
      const filtered = data.filter(m =>
        m.nama.toLowerCase().includes(cari) || m.nim.toLowerCase().includes(cari)
      );
      document.getElementById('totalMs').textContent = filtered.length;
      const tbody = document.getElementById('bodyMs');

      if (!filtered.length) {
        tbody.innerHTML = '<tr><td colspan="9" style="text-align:center;color:#a98d92;padding:32px;">Belum ada data mahasiswa terdaftar</td></tr>';
        return;
      }

      tbody.innerHTML = filtered.map((m, i) => {
        const badge = m.aktif == 1
          ? '<span class="badge-aktif">Aktif</span>'
          : '<span class="badge-nonaktif">Nonaktif</span>';
        const nim = m.nim.replace(/'/g,"\\'"), nama = m.nama.replace(/'/g,"\\'");
        const kelas = (m.kelas||'').replace(/'/g,"\\'"), email = (m.email||'').replace(/'/g,"\\'"), uid = (m.uid_rfid||'').replace(/'/g,"\\'");
        return `<tr>
          <td>${i+1}</td>
          <td>${m.nim}</td>
          <td><strong>${m.nama}</strong></td>
          <td>${esc(m.email||'-')}</td>
          <td>${m.kelas||'-'}</td>
          <td>${m.semester||'-'}</td>
          <td>${m.uid_rfid||'-'}</td>
          <td>${badge}</td>
          <td>
            <button class="btn-edit" onclick="editMahasiswa(${m.id},'${nim}','${nama}','${kelas}','${m.semester||''}','${email}','${uid}')">Edit</button>
            <button class="btn-del"  onclick="hapusMahasiswa(${m.id},'${nama}')">Hapus</button>
          </td>
        </tr>`;
      }).join('');
    })
    .catch(() => {
      document.getElementById('bodyMs').innerHTML = '<tr><td colspan="9" style="text-align:center;color:#dc2626;padding:32px;">Gagal memuat data. Pastikan Laragon aktif.</td></tr>';
    });
}

function tampilFormTambah() {
  editMsId = -1;
  document.getElementById('formMsJudul').textContent = 'Tambah Mahasiswa';
  ['msNIM','msNama','msKelas','msEmail','msUID'].forEach(id => document.getElementById(id).value = '');
  document.getElementById('msSemester').value = '';
  document.getElementById('msNIM').disabled = false;
  document.getElementById('errMs').style.display = 'none';
  document.getElementById('formMs').style.display = 'block';
  document.getElementById('msNIM').focus();
}

function tutupFormMs() {
  document.getElementById('formMs').style.display = 'none';
  editMsId = -1;
}

function editMahasiswa(id, nim, nama, kelas, semester, email, uid) {
  editMsId = id;
  document.getElementById('formMsJudul').textContent = 'Edit Mahasiswa';
  document.getElementById('msNIM').value      = nim;
  document.getElementById('msNama').value     = nama;
  document.getElementById('msKelas').value    = kelas;
  document.getElementById('msSemester').value = semester;
  document.getElementById('msEmail').value    = email;
  document.getElementById('msUID').value      = uid;
  document.getElementById('msNIM').disabled   = true; // NIM tidak bisa diubah saat edit
  document.getElementById('errMs').style.display = 'none';
  document.getElementById('formMs').style.display = 'block';
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

function simpanMahasiswa() {
  const nim      = document.getElementById('msNIM').value.trim();
  const nama     = document.getElementById('msNama').value.trim();
  const kelas    = document.getElementById('msKelas').value.trim();
  const semester = document.getElementById('msSemester').value;
  const email    = document.getElementById('msEmail').value.trim();
  const uid      = document.getElementById('msUID').value.trim();
  const errEl    = document.getElementById('errMs');

  if (!nim || !nama) { errEl.textContent = 'NIM dan Nama wajib diisi!'; errEl.style.display = 'block'; return; }

  const fd = new FormData();
  fd.append('nim', nim); fd.append('nama', nama); fd.append('kelas', kelas);
  fd.append('semester', semester); fd.append('email', email); fd.append('uid_rfid', uid);

  let url = '../api/api_mahasiswa.php?action=tambah';
  if (editMsId >= 0) { url = '../api/api_mahasiswa.php?action=edit'; fd.append('id', editMsId); }

  fetch(url, { method:'POST', body:fd })
    .then(r => r.json())
    .then(data => {
      if (data.sukses) {
        showToast('Data mahasiswa berhasil disimpan!', 'success');
        tutupFormMs();
        muatMahasiswa();
      } else {
        errEl.textContent = data.pesan || 'Gagal menyimpan data';
        errEl.style.display = 'block';
      }
    });
}

function hapusMahasiswa(id, nama) {
  if (!confirm(`Hapus mahasiswa "${nama}"? Data akses terkait juga akan dihapus.`)) return;
  const fd = new FormData(); fd.append('id', id);
  fetch('../api/api_mahasiswa.php?action=hapus', { method:'POST', body:fd })
    .then(r => r.json())
    .then(data => {
      if (data.sukses) { showToast('Mahasiswa dihapus.', 'warning'); muatMahasiswa(); }
      else showToast(data.pesan || 'Gagal hapus', 'danger');
    });
}

muatMahasiswa();

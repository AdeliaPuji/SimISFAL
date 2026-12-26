# SimISFAL

Sistem Manajemen Smart Laboratory Mekatronika Berbasis IoT dengan Integrasi Verifikasi Wajah, RFID, dan BLE.
Tugas Akhir, Program Studi Teknik Mekatronika, Politeknik Negeri Batam, 2026.

## Tim
- Muhammad Zaki Ananta (4212301005)
- Dika Alfhat Rizky (4212301030)
- Adelia Puji Astuti (4212301033)
- Ribka Belyana (4212301048)

## Fitur
- Akses ruangan dengan RFID dan verifikasi wajah, disetujui laboran lewat web atau Telegram
- Peminjaman dan pengembalian inventaris
- Status tag BLE (Di Lab / Di Luar Lab) dan tautan Google Find Hub

## Perangkat
Hikvision DS-K1T320MFX, ESP32 DevKit V1, electromagnetic door lock, reed switch MC-38, Mili MiCard dan MiTag.

## Struktur folder
| Folder / file | Isi |
|---|---|
| `mahasiswa/`, `laboran/`, `index.html` | Halaman web |
| `css/`, `js/`, `assets/` | Tampilan dan logika browser |
| `api/` | Backend PHP |
| `webhook_v8.php` | Penerima data dari Hikvision |
| `telegram.php`, `telegram_bot.php` | Notifikasi dan bot Telegram |
| `sync_foto_hikvision.php` | Sinkron foto dari Hikvision |
| `esp32/` | Program Arduino |
| `tools/` | Skrip pemeliharaan |
| `SimISFAL_db.sql` | Struktur database |

## Instalasi
1. Salin folder proyek ke `C:\laragon\www\SimISFAL`, lalu jalankan Apache dan MySQL di Laragon.
2. Import `SimISFAL_db.sql` lewat HeidiSQL.
3. Salin `config_rahasia.contoh.php` menjadi `config_rahasia.php`, lalu isi token bot dan akun Hikvision.
4. Sesuaikan database, nama ruangan, dan IP Hikvision di `api/config.php`.
5. Di Hikvision, atur HTTP Listening ke IP server dengan URL `/SimISFAL/webhook_v8.php`.
6. Upload program di `esp32/`, lalu isi IP ESP32 pada menu Kelola Ruangan.
7. Jalankan bot: `php telegram_bot.php`.
8. Buka `http://localhost/SimISFAL/`.

Password awal laboran adalah `12345678`. Segera ganti lewat menu Pengaturan.

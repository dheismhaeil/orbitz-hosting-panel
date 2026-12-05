# Orbitz Hosting Panel

**Testing Build** untuk instalasi baru Armbian berbasis Ubuntu 24.04 (Noble) ARM64.

Repository ini berisi paket pengujian Orbitz Hosting Panel. Paket mengambil source aplikasi dari salinan MASTER, tetapi tidak membawa database pelanggan, konfigurasi rahasia, token Cloudflare, sertifikat SSL, maupun kredensial produksi.

> **Status: TESTING / BELUM RILIS PRODUKSI.** Jalankan hanya pada perangkat Armbian fresh atau mesin uji. Jangan jalankan pada server MASTER atau server yang sudah memiliki konfigurasi Nginx, MariaDB, PHP-FPM, phpMyAdmin, atau Orbitz Panel yang perlu dipertahankan.

## Target dan konfigurasi awal

- OS: Armbian berbasis Ubuntu 24.04 LTS (Noble), arsitektur `arm64`.
- Panel: Nginx, port awal `8081`, listen pada seluruh interface.
- Database panel: MariaDB lokal; database dan user aplikasi dibuat baru saat instalasi.
- PHP hosting: PHP 7.4 dan PHP 8.3.
- PHP panel dan phpMyAdmin: PHP 8.3.
- Zona waktu: `Asia/Jakarta`.
- Admin awal: `ORBITZ`.
- Password awal: `1234@` — segera ubah setelah login pertama.
- Alamat IP: mengikuti DHCP server; installer tidak mengubah konfigurasi jaringan.

## Persiapan

1. Siapkan Armbian fresh 64-bit berbasis Ubuntu 24.04 Noble.
2. Pastikan perangkat memiliki koneksi internet dan DNS berfungsi.
3. Login melalui SSH sebagai `root`.
4. Pastikan port TCP `8081` dapat diakses dari jaringan lokal.
5. Pastikan tidak ada instalasi Orbitz Panel lama atau konfigurasi panel dengan nama yang sama.

Disarankan menggunakan media penyimpanan dan RAM yang memadai. Pengujian pada perangkat RAM 1 GB/eMMC harus dipantau karena proses instalasi paket dan layanan dapat membutuhkan memori sementara.

## Instalasi

Clone repository:

```bash
git clone https://github.com/dheismhaeil/orbitz-hosting-panel.git
cd orbitz-hosting-panel
```

Jalankan installer:

```bash
chmod +x install.sh
./install.sh
```

Installer memeriksa arsitektur, OS, dan file SSO sebelum melakukan perubahan. Installer memasang dependensi, menyiapkan MariaDB, membuat kredensial database acak, membuat kunci Sodium baru, mengimpor schema kosong, memasang aplikasi, lalu memvalidasi layanan.

Jika installer berhenti karena pemeriksaan preflight, baca pesan error terlebih dahulu. Jangan menghapus file atau database secara manual sebelum memahami penyebabnya.

## Login pertama

Setelah installer menyatakan berhasil, buka alamat berikut dari perangkat dalam jaringan yang sama:

```text
http://IP-ARMbian:8081
```

Gunakan:

```text
Username: ORBITZ
Password: 1234@
```

Segera ubah password admin melalui panel setelah berhasil login. IP yang dicetak installer adalah IP yang terdeteksi saat proses instalasi; jika DHCP mengganti alamatnya, gunakan IP terbaru dari router atau jalankan `hostname -I` pada Armbian.

## Fitur yang perlu diuji

Build ini ditujukan untuk pengujian fungsi berikut:

- Login, logout, dan perubahan password admin.
- Penambahan, pengubahan, dan penghapusan domain.
- Pemilihan PHP-FPM 7.4 dan 8.3 per domain.
- Pembuatan database hosting dan akses phpMyAdmin melalui SSO.
- Pembuatan serta pembaruan SSL.
- Pengelolaan cron job.
- File Manager dan upload logo.
- Terminal web berbasis ttyd.
- Pengaturan Cloudflare Tunnel.
- Pengubahan port panel.

Tidak semua fitur dinyatakan lulus hanya karena instalasi berhasil. Catat hasil uji, log, dan langkah reproduksi untuk setiap masalah.

## Pemeriksaan layanan

```bash
systemctl --no-pager --full status nginx mariadb php8.3-fpm php7.4-fpm ttyd cron
```

Periksa listener panel:

```bash
ss -lntp | grep ':8081'
```

Periksa konfigurasi Nginx:

```bash
nginx -t
```

Periksa versi PHP:

```bash
php8.3 -v
php7.4 -v
```

Log yang berguna:

```bash
journalctl -u nginx -u mariadb -u php8.3-fpm -u php7.4-fpm -u ttyd -n 150 --no-pager
```

## Keamanan dan batasan pengujian

- Password database aplikasi dibuat acak pada saat instalasi.
- Password admin disimpan dalam bentuk hash, bukan plaintext di database.
- Kunci enkripsi database hosting dibuat baru pada saat instalasi.
- Data pelanggan dan kredensial dari MASTER tidak disertakan.
- phpMyAdmin dibatasi untuk alamat IPv4 private/LAN sesuai konfigurasi Nginx paket.
- Jangan membuka port panel atau phpMyAdmin langsung ke internet tanpa rancangan keamanan tambahan.
- Ganti password admin awal sebelum penggunaan lebih lanjut.
- Jangan mengunggah file konfigurasi rahasia, database produksi, `db-key.bin`, token Cloudflare, private key, atau sertifikat ke repository.

## Troubleshooting dan pelaporan bug

Saat melaporkan masalah, sertakan:

1. Model perangkat dan kapasitas RAM/storage.
2. Output `cat /etc/os-release` dan `dpkg --print-architecture`.
3. Perintah yang dijalankan dan pesan error lengkap.
4. Output pemeriksaan layanan terkait dan potongan log yang relevan.
5. Langkah yang dapat mengulang masalah.

Sebelum membagikan log, sensor alamat publik, password, token, cookie, private key, dan data pelanggan.

## Status pengujian

Repository `orbitz-hosting-panel` merupakan kanal pengembangan dan pengujian Orbitz Hosting Panel. Instalasi bersih pada Armbian fresh dan pengujian end-to-end semua fitur masih harus dilakukan sebelum dinyatakan stabil atau dipakai untuk produksi.

# Orbitz Hosting Panel

**Orbitz Hosting Panel** adalah panel pengelolaan hosting berbasis web untuk Armbian 64-bit dengan Ubuntu 24.04 LTS (Noble).

Repository ini merupakan repository utama pengembangan dan distribusi Orbitz Hosting Panel. Source aplikasi tidak menyertakan database pelanggan, konfigurasi rahasia, token Cloudflare, sertifikat SSL, maupun kredensial server.

> **Status: STABLE / SIAP DIGUNAKAN.** Ikuti petunjuk instalasi dan keamanan di bawah ini. Installer ditujukan untuk instalasi baru pada perangkat Armbian yang memenuhi persyaratan. Jangan jalankan pada server yang sudah memiliki konfigurasi Nginx, MariaDB, PHP-FPM, phpMyAdmin, atau Orbitz Panel yang perlu dipertahankan tanpa melakukan pencadangan dan pemeriksaan terlebih dahulu.

## Persyaratan dan konfigurasi awal

- OS: Armbian berbasis Ubuntu 24.04 LTS (Noble), arsitektur `arm64`.
- Web server: Nginx, port awal `8081`, listen pada seluruh interface.
- Database panel: MariaDB lokal; database dan user aplikasi dibuat saat instalasi.
- PHP hosting: PHP 7.4 dan PHP 8.3.
- PHP panel dan phpMyAdmin: PHP 8.3.
- Zona waktu: `Asia/Jakarta`.
- Admin awal: `ORBITZ`.
- Password awal: `1234@` — wajib segera diganti setelah login pertama.
- Alamat IP: mengikuti DHCP server; installer tidak mengubah konfigurasi jaringan.

Gunakan perangkat dengan RAM dan media penyimpanan yang memadai. Kapasitas RAM 1 GB dan eMMC memiliki keterbatasan sumber daya; pantau penggunaan memori dan ruang penyimpanan sesuai beban layanan.

## Image Armbian yang direkomendasikan

Untuk instalasi pada perangkat yang kompatibel, gunakan image **Armbian 25.05.0 Noble** berikut:

- Versi image: Armbian 25.05.0 HG680P
- Basis sistem: Ubuntu 24.04 LTS (Noble)
- Target perangkat: Amlogic S905X
- Kernel: 6.1.137
- Varian: Server (tanpa desktop)
- Kredensial awal: ``` User :root Pass : 1234```

**[Download Armbian 25.05.0 Noble – Amlogic S905X HG680P (MediaFire)](https://www.mediafire.com/file/c5ki8gu5cju2qbr/Armbian_25.05.0_amlogic_s905x_noble_6.1.137_server_2025.05.05.img.gz/file?action=check)**

> **Penting:** image ini ditujukan untuk perangkat berbasis Amlogic S905X yang kompatibel. Pastikan image sesuai dengan model dan konfigurasi perangkat sebelum melakukan flashing. Jangan gunakan image ini pada perangkat dengan chipset atau device tree yang berbeda hanya karena sama-sama menggunakan Armbian.

## Persiapan instalasi

Sebelum menjalankan installer, perbarui daftar paket dan paket sistem terlebih dahulu agar dependensi yang dipasang menggunakan versi terbaru yang tersedia dari repository Armbian/Ubuntu:

```bash
apt update
apt upgrade -y
```

Jika proses upgrade meminta konfirmasi layanan atau konfigurasi, periksa pilihan yang ditampilkan sebelum melanjutkan. Setelah proses selesai, disarankan reboot jika ada pembaruan kernel atau komponen sistem inti:

```bash
reboot
```

Setelah server aktif kembali, login melalui SSH sebagai `root`, lalu lanjutkan instalasi.

1. Siapkan Armbian fresh 64-bit berbasis Ubuntu 24.04 Noble.
2. Pastikan perangkat memiliki koneksi internet dan DNS berfungsi.
3. Login melalui SSH sebagai `root`.
4. Pastikan port TCP `8081` dapat diakses dari jaringan yang diperlukan.
5. Pastikan tidak ada instalasi Orbitz Panel lama atau konfigurasi layanan yang akan tertimpa.
6. Buat cadangan data penting sebelum melakukan instalasi atau perubahan sistem.

## Instalasi

### Ambil source code terbaru dari GitHub

**Penting:** selalu ambil installer dan seluruh source aplikasi langsung dari branch `master` terbaru. Jangan menjalankan `install.sh` dari folder repository lama atau salinan ZIP yang pernah diunduh sebelumnya, karena file aplikasi yang dipasang mengikuti isi folder source tersebut.

Pasang Git jika belum tersedia:

```bash
apt update
apt install -y git
```

Untuk instalasi fresh, clone branch `master` secara eksplisit:

```bash
cd /root
git clone --branch master --single-branch https://github.com/dheismhaeil/orbitz-hosting-panel.git
cd orbitz-hosting-panel
```

Pastikan source yang akan dipasang berasal dari commit terbaru:

```bash
git fetch origin
git pull --ff-only origin master
git log -1 --oneline
```

Jalankan pemeriksaan berikut untuk memastikan file utama tersedia:

```bash
test -s install.sh && test -s app/public/module.php && test -s app/public/index.php && test -s app/public/assets/style.css && echo "Source instalasi siap"
```

Jalankan installer dari folder repository yang baru diambil:

```bash
chmod +x install.sh
./install.sh
```

**Jika folder repository sudah pernah di-clone dan ingin memperbaruinya sebelum instalasi**, masuk ke folder tersebut lalu jalankan:

```bash
cd /root/orbitz-hosting-panel
git fetch origin
git pull --ff-only origin master
git log -1 --oneline
```

Jika ada perubahan lokal pada source, periksa dan simpan terlebih dahulu sebelum memperbarui. Jangan gunakan `git reset --hard` kecuali memang ingin membuang seluruh perubahan lokal.

Installer menyalin aplikasi dari folder repository yang sedang digunakan. Karena itu, memperbarui file di GitHub saja tidak otomatis memperbarui folder repository lokal atau file panel yang sudah terpasang.

Installer memeriksa arsitektur, OS, dan file SSO sebelum melakukan perubahan. Installer memasang dependensi, menyiapkan MariaDB, membuat kredensial database acak, membuat kunci Sodium baru, mengimpor schema kosong, memasang aplikasi, lalu memvalidasi layanan.

Jika installer berhenti karena pemeriksaan preflight, baca pesan error terlebih dahulu. Jangan menghapus file atau database secara manual sebelum memahami penyebabnya.

## Login pertama

Setelah installer menyatakan berhasil, buka alamat berikut dari perangkat yang dapat menjangkau server:

```text
http://IP-ARMbian:8081
```

Kredensial awal:

```text
Username: ORBITZ
Password: 1234@
```

**Penting:** segera ubah password admin awal setelah berhasil login. Jangan biarkan kredensial bawaan tetap digunakan. IP yang dicetak installer adalah IP yang terdeteksi saat proses instalasi; jika DHCP mengganti alamatnya, gunakan IP terbaru dari router atau jalankan `hostname -I` pada Armbian.

## Fitur Orbitz Hosting Panel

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

Ketersediaan fitur tertentu bergantung pada konfigurasi server, izin sistem, konektivitas jaringan, dan layanan pendukung yang terpasang.

## Pemeriksaan layanan

Periksa status layanan:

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

## Keamanan dan pemeliharaan

- Password database aplikasi dibuat acak pada saat instalasi.
- Password admin disimpan dalam bentuk hash, bukan plaintext di database.
- Kunci enkripsi database hosting dibuat baru pada saat instalasi.
- Data pelanggan dan kredensial server tidak disertakan di repository.
- phpMyAdmin dibatasi untuk alamat IPv4 private/LAN sesuai konfigurasi Nginx paket.
- Jangan membuka port panel atau phpMyAdmin langsung ke internet tanpa pengamanan akses yang sesuai.
- Ganti password admin awal sebelum menggunakan panel lebih lanjut.
- Lakukan backup database dan data website secara berkala, serta uji proses pemulihannya.
- Jaga sistem operasi dan seluruh paket tetap diperbarui.
- Jangan mengunggah file konfigurasi rahasia, database pelanggan, `db-key.bin`, token Cloudflare, private key, atau sertifikat ke repository.

## Troubleshooting dan pelaporan masalah

Saat melaporkan masalah, sertakan:

1. Model perangkat dan kapasitas RAM/storage.
2. Output `cat /etc/os-release` dan `dpkg --print-architecture`.
3. Perintah yang dijalankan dan pesan error lengkap.
4. Output pemeriksaan layanan terkait dan potongan log yang relevan.
5. Langkah yang dapat mengulang masalah.

Sebelum membagikan log, sensor alamat publik, password, token, cookie, private key, dan data pelanggan.

## Repository dan pengembangan

Repository `orbitz-hosting-panel` merupakan repository utama Orbitz Hosting Panel. Perubahan selanjutnya dikembangkan dan dipelihara melalui repository ini. Simpan konfigurasi produksi, kredensial, backup, dan data pelanggan di luar repository.

## Pengembang dan hak cipta

- **Pengembang:** DheIsMhaeil
- **Perusahaan:** PT Orbitz Digital Akses
- **Brand:** Orbitz Network
- **YouTube:** [youtube.com/dheismhaeil](https://youtube.com/dheismhaeil)

© 2026 PT Orbitz Digital Akses. All rights reserved.

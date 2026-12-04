# Orbitz Hosting Panel — Status Paket Installer

Target: Armbian 26.11.3 Noble / Ubuntu 24.04 LTS / ARM64.

## Isi paket
- `app/public/`: aplikasi MASTER, UI, CSS, JavaScript, dan endpoint asli.
- `assets/logo.png`: logo MASTER.
- `helpers/`, `sudoers/`, `nginx/`, `systemd/`, `config/`: helper dan konfigurasi layanan.
- `phpmyadmin-sso/`: dua file SSO yang diberikan langsung dari server MASTER.
- `schema.sql`: struktur 6 tabel, tanpa data pelanggan.
- `install.sh`: installer clean-install dengan kredensial database acak, key Sodium acak, hash password admin, PHP 7.4/8.3, Nginx, MariaDB, phpMyAdmin, ttyd, Cloudflared, dan timezone Asia/Jakarta.

## Penyesuaian SSO DHCP
- `phpmyadmin-signon.php` dipertahankan sesuai isi file MASTER yang diberikan.
- `orbitz-sso.php` mempertahankan konfigurasi profil database MASTER, tetapi `SignonURL` dibuat dinamis dari host request aktif agar tidak terkunci ke `192.168.1.18`.
- Host request divalidasi sebelum dipakai dalam URL.

## Pengamanan installer
- Hanya clean-install; menolak jika direktori/config Orbitz atau database `orbitz_panel` sudah ada.
- Database baru dibuat kosong dan hanya menerima schema; tidak mengimpor data pelanggan.
- `schema.sql` mengandung `DROP TABLE IF EXISTS`, tetapi hanya dijalankan setelah installer memastikan database `orbitz_panel` belum ada dan baru dibuat oleh installer.
- Password DB dan key Sodium dibuat acak saat instalasi; password admin disimpan sebagai hash `password_hash()`.
- Jika proses gagal, installer berusaha memulihkan file yang dicadangkan, menghapus path baru yang tercatat, dan menghapus database/user yang dibuat proses tersebut.
- Paket APT yang sudah terpasang saat kegagalan tidak dihapus otomatis.

## Kredensial awal
- Username: `ORBITZ`
- Password: `1234@`
- Port: `8081`
- Akses: `http://IP-DHCP-SERVER:8081`
- Timezone: `Asia/Jakarta`

Ubah password admin setelah login pertama.

## Catatan uji lokal
- Seluruh file PHP pada paket: `php -l` lolos.
- Helper Python: `py_compile` lolos.
- Helper reset terminal dan installer: `bash -n` lolos.
- Pemeriksaan alamat IP lama `192.168.1.18`, subnet lama `192.168.1.0/24`, dan port lama `8080`: tidak ditemukan pada kode aktif; catatan status ini tidak dihitung.

## Batas status
Paket sudah memuat kedua file SSO dan pemeriksaan sintaks lokal lolos. Namun belum dilakukan instalasi end-to-end pada mesin Armbian bersih, termasuk uji login SSO nyata, phpMyAdmin, terminal, SSL, cron, dan pemilihan PHP per domain. Karena itu paket ini masih **paket audit**, belum dinyatakan rilis produksi. Jangan jalankan di MASTER.

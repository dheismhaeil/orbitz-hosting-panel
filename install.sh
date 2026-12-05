#!/usr/bin/env bash
set -Eeuo pipefail

# Orbitz Hosting Panel installer for Armbian Ubuntu Noble ARM64
# Installs the audited MASTER application files without importing production data.

APP_DIR=/var/www/orbitz-panel
CONF_DIR=/etc/orbitz-panel
LIB_DIR=/usr/local/lib/orbitz
HELPER_DIR=/usr/local/sbin
LOGO_DIR=/var/lib/orbitz-panel/logo
DOMAIN_DIR=/home/orbitz/domains
BACKUP_ROOT=/root/orbitz-installer-backups
PANEL_PORT=8081
ADMIN_USER=ORBITZ
ADMIN_PASS='1234@'
TIMEZONE=Asia/Jakarta
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
STAGE="$(mktemp -d /tmp/orbitz-install.XXXXXX)"
CHANGED=0
DB_CREATED=0
DB_USER_CREATED=0
CLOUDFLARED_GROUP_CREATED=0
CLOUDFLARED_USER_CREATED=0

log(){ printf '\n[ORBITZ] %s\n' "$*"; }
die(){ printf '\n[ERROR] %s\n' "$*" >&2; exit 1; }
need_root(){ [[ ${EUID:-$(id -u)} -eq 0 ]] || die 'Jalankan sebagai root.'; }
cleanup(){ rm -rf "$STAGE"; }
rollback(){
  rc=$?
  if (( rc != 0 )); then
    log "Instalasi gagal (exit $rc). Menjalankan rollback file konfigurasi."
    if [[ -d "$STAGE/backup" ]]; then
      while IFS= read -r -d '' f; do
        rel=${f#"$STAGE/backup/"}
        target="/$rel"
        rm -rf -- "$target"
        mkdir -p "$(dirname "$target")"
        cp -a "$f" "$target"
      done < <(find "$STAGE/backup" -type f -print0)
    fi
    if [[ -f "$STAGE/created-paths" ]]; then
      tac "$STAGE/created-paths" | while IFS= read -r p; do rm -rf -- "$p"; done
    fi
    if (( DB_CREATED == 1 )); then mariadb --protocol=socket -e "DROP DATABASE IF EXISTS orbitz_panel;" >/dev/null 2>&1 || true; fi
    if (( DB_USER_CREATED == 1 )); then mariadb --protocol=socket -e "DROP USER IF EXISTS 'orbitz_app'@'localhost';" >/dev/null 2>&1 || true; fi
    if (( CLOUDFLARED_USER_CREATED == 1 )); then userdel cloudflared >/dev/null 2>&1 || true; fi
    if (( CLOUDFLARED_GROUP_CREATED == 1 )); then groupdel cloudflared >/dev/null 2>&1 || true; fi
    systemctl daemon-reload 2>/dev/null || true
    systemctl restart ttyd 2>/dev/null || true
    nginx -t >/dev/null 2>&1 && systemctl reload nginx 2>/dev/null || true
    systemctl restart php8.3-fpm php7.4-fpm 2>/dev/null || true
  fi
  cleanup
  exit "$rc"
}
trap rollback EXIT
mark_created(){ printf '%s\n' "$1" >> "$STAGE/created-paths"; }
backup_path(){
  local p="$1"
  if [[ -e "$p" || -L "$p" ]]; then
    mkdir -p "$STAGE/backup/$(dirname "${p#/}")"
    cp -a "$p" "$STAGE/backup/${p#/}"
  else
    mark_created "$p"
  fi
}

need_root
[[ -f "$SCRIPT_DIR/schema.sql" && -d "$SCRIPT_DIR/app/public" ]] || die 'Jalankan installer dari folder hasil ekstrak paket Orbitz.'
[[ -s "$SCRIPT_DIR/assets/logo.png" ]] || die 'Logo default assets/logo.png tidak ditemukan atau kosong.'
[[ "$(dpkg --print-architecture)" == arm64 ]] || die 'Installer ini ditargetkan untuk Armbian ARM64 (arm64).'
. /etc/os-release
[[ "${ID:-}" == ubuntu || "${ID_LIKE:-}" == *ubuntu* ]] || die 'OS harus berbasis Ubuntu.'
[[ "${VERSION_CODENAME:-}" == noble ]] || die 'Target OS saat ini Ubuntu 24.04 Noble.'

# The custom SSO implementation is part of MASTER and must be supplied verbatim.
[[ -s "$SCRIPT_DIR/phpmyadmin-sso/orbitz-sso.php" ]] || die 'File MASTER orbitz-sso.php belum ada di paket. Instalasi dihentikan agar SSO tidak diganti implementasi tebakan.'
[[ -s "$SCRIPT_DIR/phpmyadmin-sso/phpmyadmin-signon.php" ]] || die 'File MASTER phpmyadmin-signon.php belum ada di paket. Instalasi dihentikan agar SSO tidak diganti implementasi tebakan.'

if [[ -e "$APP_DIR" || -e "$CONF_DIR" || -e /etc/nginx/sites-available/orbitz-panel ]]; then
  die 'Direktori/konfigurasi Orbitz sudah ada. Installer clean-install menolak menimpa data atau konfigurasi yang sudah terpasang.'
fi

# Simpan konfigurasi yang akan disentuh sebelum perubahan pertama.
backup_path /etc/nginx/nginx.conf
backup_path /etc/default/ttyd
backup_path /etc/systemd/system/ttyd.service.d
backup_path /etc/systemd/system/php8.3-fpm.service.d/orbitz-cron.conf
backup_path /etc/systemd/system/php7.4-fpm.service.d/orbitz-cron.conf
backup_path /etc/systemd/system/cloudflared.service
backup_path /etc/php/7.4/fpm/pool.d/www.conf
backup_path /etc/php/8.3/fpm/pool.d/www.conf
backup_path /etc/phpmyadmin/conf.d/orbitz-sso.php
backup_path /usr/local/lib/orbitz/phpmyadmin-signon.php
backup_path /etc/orbitz-panel
backup_path /var/www/orbitz-panel
backup_path /var/lib/orbitz-panel/logo
backup_path /etc/nginx/sites-available/orbitz-panel
backup_path /etc/nginx/sites-enabled/orbitz-panel
for f in "$SCRIPT_DIR"/sudoers/*; do backup_path "/etc/sudoers.d/$(basename "$f")"; done
for f in "$SCRIPT_DIR"/helpers/orbitz-*; do backup_path "/usr/local/sbin/$(basename "$f")"; done

log 'Mengatur timezone Asia/Jakarta'
timedatectl set-timezone "$TIMEZONE"

log 'Memasang repository PHP Sury untuk PHP 7.4 dan 8.3'
apt-get update
DEBIAN_FRONTEND=noninteractive apt-get install -y ca-certificates curl wget gnupg lsb-release apt-transport-https software-properties-common
install -d -m 0755 /etc/apt/keyrings
curl -fsSL https://packages.sury.org/php/apt.gpg | gpg --dearmor --yes -o /etc/apt/keyrings/sury-php.gpg
chmod 0644 /etc/apt/keyrings/sury-php.gpg
printf 'deb [arch=arm64 signed-by=/etc/apt/keyrings/sury-php.gpg] https://packages.sury.org/php/ %s main\n' "$VERSION_CODENAME" > /etc/apt/sources.list.d/sury-php.list
apt-get update

log 'Memasang Nginx, MariaDB, PHP, phpMyAdmin, ttyd, dan utilitas'
export DEBIAN_FRONTEND=noninteractive
apt-get install -y nginx mariadb-server cron sudo python3 python3-venv \
  php8.3-fpm php8.3-cli php8.3-common php8.3-mysql php8.3-curl php8.3-gd \
  php8.3-intl php8.3-mbstring php8.3-xml php8.3-zip php8.3-bcmath \
  php7.4-fpm php7.4-cli php7.4-common php7.4-mysql php7.4-curl php7.4-gd \
  php7.4-intl php7.4-mbstring php7.4-xml php7.4-zip php7.4-bcmath php7.4-opcache \
  phpmyadmin ttyd unzip openssl iproute2

# Cloudflared official Cloudflare APT repository.
log 'Memasang cloudflared dari repository resmi Cloudflare'
install -d -m 0755 /usr/share/keyrings
curl -fsSL https://pkg.cloudflare.com/cloudflare-main.gpg | gpg --dearmor --yes -o /usr/share/keyrings/cloudflare-main.gpg
chmod 0644 /usr/share/keyrings/cloudflare-main.gpg
printf 'deb [signed-by=/usr/share/keyrings/cloudflare-main.gpg] https://pkg.cloudflare.com/cloudflared any main\n' > /etc/apt/sources.list.d/cloudflared.list
apt-get update
apt-get install -y cloudflared

log 'Memastikan modul PHP dan layanan aktif'
for ext in pdo_mysql mysqli sodium curl mbstring xml zip gd intl; do
  php8.3 -m | grep -qi "^${ext}$" || die "Ekstensi PHP 8.3 tidak tersedia: $ext"
done
php7.4 -m | grep -qi '^pdo_mysql$' || die 'Ekstensi PDO MySQL PHP 7.4 tidak tersedia.'
# Ensure services are running before database initialization.
systemctl enable --now mariadb nginx cron php8.3-fpm php7.4-fpm

log 'Membuat akun layanan dan direktori hosting'
if ! id orbitz-proxy >/dev/null 2>&1; then useradd --system --no-create-home --shell /usr/sbin/nologin orbitz-proxy; fi
if ! getent group orbitz-terminal >/dev/null; then groupadd --system orbitz-terminal; fi
usermod -a -G orbitz-terminal,www-data orbitz-proxy

# Cloudflare Tunnel service account.
if ! getent group cloudflared >/dev/null 2>&1; then
  groupadd --system cloudflared
  CLOUDFLARED_GROUP_CREATED=1
fi
if ! id cloudflared >/dev/null 2>&1; then
  useradd --system --gid cloudflared --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin cloudflared
  CLOUDFLARED_USER_CREATED=1
fi
if ! id -nG cloudflared | tr ' ' '\n' | grep -Fxq cloudflared; then
  usermod -a -G cloudflared cloudflared
fi
[[ -s /etc/nginx/nginx.conf ]] || die 'File /etc/nginx/nginx.conf tidak ditemukan setelah instalasi paket Nginx. Pulihkan nginx-common lalu jalankan ulang installer.'
if ! grep -qE '^[[:space:]]*user[[:space:]]+orbitz-proxy;' /etc/nginx/nginx.conf; then
  sed -i -E 's/^[[:space:]]*user[[:space:]]+[^;]+;/user orbitz-proxy;/' /etc/nginx/nginx.conf
fi
install -d -o root -g orbitz-terminal -m 0750 /run/orbitz-terminal
install -d -o root -g root -m 0755 /home/orbitz
install -d -o root -g root -m 0755 "$DOMAIN_DIR"
install -d -o root -g root -m 0755 /home/orbitz/.trash-domains /home/orbitz/.orbitz-delete-staging
install -d -o root -g root -m 0755 /var/lib/orbitz-cron
install -d -o root -g root -m 0755 /etc/cloudflared
install -d -o root -g root -m 0700 /var/backups/orbitz-ssl

log 'Menyiapkan database Orbitz tanpa data produksi'
DB_NAME=orbitz_panel
DB_USER=orbitz_app
DB_PASS="$(openssl rand -hex 32)"
DB_ROOT_CMD=(mariadb --protocol=socket)
DB_EXISTS="$("${DB_ROOT_CMD[@]}" -Nse "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='${DB_NAME}';")"
[[ "$DB_EXISTS" == "0" ]] || die "Database ${DB_NAME} sudah ada; menolak menghapus atau menimpa data."
"${DB_ROOT_CMD[@]}" -e "CREATE DATABASE \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
DB_CREATED=1
"${DB_ROOT_CMD[@]}" -e "CREATE USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}'; GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost'; FLUSH PRIVILEGES;"
DB_USER_CREATED=1
"${DB_ROOT_CMD[@]}" "$DB_NAME" < "$SCRIPT_DIR/schema.sql"

log 'Membuat konfigurasi rahasia dan key Sodium baru'
install -d -o root -g www-data -m 0750 "$CONF_DIR"
install -d -o root -g root -m 0700 "$CONF_DIR/ssl"
install -d -o root -g www-data -m 0750 "$LIB_DIR"
install -d -o root -g www-data -m 0750 "$LOGO_DIR"
php8.3 -r '$p=$argv[1]; $s="<?php\nreturn [\n  \x27db_host\x27 => \x27localhost\x27,\n  \x27db_name\x27 => \x27orbitz_panel\x27,\n  \x27db_user\x27 => \x27orbitz_app\x27,\n  \x27db_pass\x27 => \x27".addslashes($p)."\x27,\n];\n"; file_put_contents("/etc/orbitz-panel/config.php",$s,LOCK_EX);' "$DB_PASS"
chown root:www-data "$CONF_DIR/config.php"
chmod 0640 "$CONF_DIR/config.php"
php8.3 -r 'file_put_contents("/etc/orbitz-panel/db-key.bin", random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES), LOCK_EX);'
chown root:www-data "$CONF_DIR/db-key.bin"
chmod 0640 "$CONF_DIR/db-key.bin"

ADMIN_HASH="$(php8.3 -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$ADMIN_PASS")"
"${DB_ROOT_CMD[@]}" "$DB_NAME" -e "INSERT INTO admins (username,password) VALUES ('${ADMIN_USER}','${ADMIN_HASH}') ON DUPLICATE KEY UPDATE password=VALUES(password);"

log 'Memasang file aplikasi MASTER dan logo'
install -d -o root -g www-data -m 0750 "$APP_DIR"
cp -a "$SCRIPT_DIR/app/public/." "$APP_DIR/"
install -d -o root -g www-data -m 0750 "$APP_DIR/includes"
cp -a "$SCRIPT_DIR/app/includes/." "$APP_DIR/includes/"
chown -R root:www-data "$APP_DIR"
find "$APP_DIR" -type d -exec chmod 0750 {} +
find "$APP_DIR" -type f -name '*.php' -exec chmod 0640 {} +
find "$APP_DIR/assets" -type f -exec chmod 0644 {} +
install -m 0644 -o root -g root "$SCRIPT_DIR/assets/logo.png" "$LOGO_DIR/logo.png"
[[ -s "$LOGO_DIR/logo.png" ]] || die 'Logo default gagal disalin ke direktori logo.'
php8.3 -r '$i=@getimagesize($argv[1]); if (!$i || $i[2] !== IMAGETYPE_PNG) { fwrite(STDERR, "Logo hasil instalasi tidak valid.\\n"); exit(1); }' "$LOGO_DIR/logo.png" || die 'Validasi logo hasil instalasi gagal.'
install -o root -g www-data -m 0640 "$SCRIPT_DIR/config/terminal-auth.php" "$CONF_DIR/terminal-auth.php"

log 'Memasang helper dan sudoers'
for f in "$SCRIPT_DIR"/helpers/orbitz-*; do install -o root -g root -m 0755 "$f" "$HELPER_DIR/$(basename "$f")"; done
for f in "$SCRIPT_DIR"/sudoers/*; do install -o root -g root -m 0440 "$f" "/etc/sudoers.d/$(basename "$f")"; done
visudo -c

log 'Memasang konfigurasi Nginx panel'
install -o root -g root -m 0644 "$SCRIPT_DIR/nginx/orbitz-panel" /etc/nginx/sites-available/orbitz-panel
ln -sfn /etc/nginx/sites-available/orbitz-panel /etc/nginx/sites-enabled/orbitz-panel

log 'Memasang unit service Cloudflare Tunnel'
install -o root -g root -m 0644 "$SCRIPT_DIR/systemd/cloudflared.service" /etc/systemd/system/cloudflared.service

log 'Memasang konfigurasi PHP-FPM untuk kedua versi'
for ver in 7.4 8.3; do
  install -d -m 0755 "/etc/systemd/system/php${ver}-fpm.service.d"
  install -o root -g root -m 0644 "$SCRIPT_DIR/systemd/php${ver}-fpm.service.d/orbitz-cron.conf" "/etc/systemd/system/php${ver}-fpm.service.d/orbitz-cron.conf"
  pool="/etc/php/${ver}/fpm/pool.d/www.conf"
  if [[ -f "$pool" ]]; then
    sed -i -E '/^[[:space:]]*listen\.(owner|group)[[:space:]]*=/d' "$pool"
    if grep -q '^;\?listen.acl_users' "$pool"; then
      sed -i -E 's/^;?[[:space:]]*listen.acl_users[[:space:]]*=.*/listen.acl_users = www-data,orbitz-proxy/' "$pool"
    else
      printf '\nlisten.acl_users = www-data,orbitz-proxy\n' >> "$pool"
    fi
  fi
done

log 'Memasang ttyd dan konfigurasi socket privat'
install -o root -g root -m 0644 "$SCRIPT_DIR/config/ttyd" /etc/default/ttyd
install -d -m 0755 /etc/systemd/system/ttyd.service.d
install -o root -g root -m 0644 "$SCRIPT_DIR/systemd/ttyd.service.d/runtime.conf" /etc/systemd/system/ttyd.service.d/runtime.conf

log 'Memasang konfigurasi phpMyAdmin SSO MASTER'
install -d -m 0755 /etc/phpmyadmin/conf.d
install -o root -g root -m 0644 "$SCRIPT_DIR/phpmyadmin-sso/orbitz-sso.php" /etc/phpmyadmin/conf.d/orbitz-sso.php
install -d -o root -g root -m 0755 "$LIB_DIR"
install -o root -g root -m 0644 "$SCRIPT_DIR/phpmyadmin-sso/phpmyadmin-signon.php" "$LIB_DIR/phpmyadmin-signon.php"

log 'Mengaktifkan layanan dan validasi konfigurasi'
systemctl daemon-reload
systemctl enable ttyd
systemctl restart ttyd
systemctl restart php8.3-fpm php7.4-fpm
nginx -t
systemctl reload nginx

# Verify sockets and panel listener.
for sock in /run/php/php8.3-fpm.sock /run/php/php7.4-fpm.sock /run/orbitz-terminal/ttyd.sock; do
  for _ in {1..10}; do [[ -S "$sock" ]] && break; sleep 1; done
  [[ -S "$sock" ]] || die "Socket tidak muncul: $sock"
done

systemctl cat ttyd | grep -Fq "/etc/systemd/system/ttyd.service.d/runtime.conf" \
  || die "Drop-in konfigurasi ttyd tidak aktif."

TTYD_SOCKET_OWNER="$(stat -c '%U:%G' /run/orbitz-terminal/ttyd.sock)"
[[ "$TTYD_SOCKET_OWNER" == "orbitz-proxy:orbitz-proxy" ]] \
  || die "Pemilik socket ttyd salah: $TTYD_SOCKET_OWNER"

ss -lnt | grep -Eq ":${PANEL_PORT}[[:space:]]" || die "Nginx belum listen pada port ${PANEL_PORT}."

log 'Pemeriksaan akhir'
php8.3 -l "$APP_DIR/login.php" >/dev/null
php8.3 -l "$APP_DIR/module.php" >/dev/null
php8.3 -l "$APP_DIR/logo.php" >/dev/null
php8.3 -l /etc/phpmyadmin/conf.d/orbitz-sso.php >/dev/null
php8.3 -l "$LIB_DIR/phpmyadmin-signon.php" >/dev/null
systemctl is-active --quiet nginx mariadb php8.3-fpm php7.4-fpm ttyd cron || die 'Ada layanan inti yang tidak aktif.'

IP_ADDR="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1);exit}}')"
[[ -n "$IP_ADDR" ]] || IP_ADDR="$(hostname -I | awk '{print $1}')"
log 'INSTALASI SELESAI'
printf '\nPanel URL : http://%s:%s\nAdmin     : %s\nPassword  : %s\nTimezone  : %s\nPHP       : 7.4 dan 8.3\n\n' "$IP_ADDR" "$PANEL_PORT" "$ADMIN_USER" "$ADMIN_PASS" "$TIMEZONE"
printf 'PENTING: segera ubah password admin setelah login pertama.\n'
trap - EXIT
cleanup
 || die 'pdo_mysql PHP 7.4 tidak tersedia.'
php8.3 -r '$i=@getimagesize($argv[1]); if (!$i || $i[2] !== IMAGETYPE_PNG) { fwrite(STDERR, "Logo default harus berupa PNG valid.\\n"); exit(1); }' "$SCRIPT_DIR/assets/logo.png" || die 'File logo default bukan PNG valid.'

# Ensure services are running before database initialization.
systemctl enable --now mariadb nginx cron php8.3-fpm php7.4-fpm

log 'Membuat akun layanan dan direktori hosting'
if ! id orbitz-proxy >/dev/null 2>&1; then useradd --system --no-create-home --shell /usr/sbin/nologin orbitz-proxy; fi
if ! getent group orbitz-terminal >/dev/null; then groupadd --system orbitz-terminal; fi
usermod -a -G orbitz-terminal,www-data orbitz-proxy

# Cloudflare Tunnel service account.
if ! getent group cloudflared >/dev/null 2>&1; then
  groupadd --system cloudflared
  CLOUDFLARED_GROUP_CREATED=1
fi
if ! id cloudflared >/dev/null 2>&1; then
  useradd --system --gid cloudflared --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin cloudflared
  CLOUDFLARED_USER_CREATED=1
fi
if ! id -nG cloudflared | tr ' ' '\n' | grep -Fxq cloudflared; then
  usermod -a -G cloudflared cloudflared
fi
[[ -s /etc/nginx/nginx.conf ]] || die 'File /etc/nginx/nginx.conf tidak ditemukan setelah instalasi paket Nginx. Pulihkan nginx-common lalu jalankan ulang installer.'
if ! grep -qE '^[[:space:]]*user[[:space:]]+orbitz-proxy;' /etc/nginx/nginx.conf; then
  sed -i -E 's/^[[:space:]]*user[[:space:]]+[^;]+;/user orbitz-proxy;/' /etc/nginx/nginx.conf
fi
install -d -o root -g orbitz-terminal -m 0750 /run/orbitz-terminal
install -d -o root -g root -m 0755 /home/orbitz
install -d -o root -g root -m 0755 "$DOMAIN_DIR"
install -d -o root -g root -m 0755 /home/orbitz/.trash-domains /home/orbitz/.orbitz-delete-staging
install -d -o root -g root -m 0755 /var/lib/orbitz-cron
install -d -o root -g root -m 0755 /etc/cloudflared
install -d -o root -g root -m 0700 /var/backups/orbitz-ssl

log 'Menyiapkan database Orbitz tanpa data produksi'
DB_NAME=orbitz_panel
DB_USER=orbitz_app
DB_PASS="$(openssl rand -hex 32)"
DB_ROOT_CMD=(mariadb --protocol=socket)
DB_EXISTS="$("${DB_ROOT_CMD[@]}" -Nse "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='${DB_NAME}';")"
[[ "$DB_EXISTS" == "0" ]] || die "Database ${DB_NAME} sudah ada; menolak menghapus atau menimpa data."
"${DB_ROOT_CMD[@]}" -e "CREATE DATABASE \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
DB_CREATED=1
"${DB_ROOT_CMD[@]}" -e "CREATE USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}'; GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost'; FLUSH PRIVILEGES;"
DB_USER_CREATED=1
"${DB_ROOT_CMD[@]}" "$DB_NAME" < "$SCRIPT_DIR/schema.sql"

log 'Membuat konfigurasi rahasia dan key Sodium baru'
install -d -o root -g www-data -m 0750 "$CONF_DIR"
install -d -o root -g root -m 0700 "$CONF_DIR/ssl"
install -d -o root -g www-data -m 0750 "$LIB_DIR"
install -d -o root -g www-data -m 0750 "$LOGO_DIR"
php8.3 -r '$p=$argv[1]; $s="<?php\nreturn [\n  \x27db_host\x27 => \x27localhost\x27,\n  \x27db_name\x27 => \x27orbitz_panel\x27,\n  \x27db_user\x27 => \x27orbitz_app\x27,\n  \x27db_pass\x27 => \x27".addslashes($p)."\x27,\n];\n"; file_put_contents("/etc/orbitz-panel/config.php",$s,LOCK_EX);' "$DB_PASS"
chown root:www-data "$CONF_DIR/config.php"
chmod 0640 "$CONF_DIR/config.php"
php8.3 -r 'file_put_contents("/etc/orbitz-panel/db-key.bin", random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES), LOCK_EX);'
chown root:www-data "$CONF_DIR/db-key.bin"
chmod 0640 "$CONF_DIR/db-key.bin"

ADMIN_HASH="$(php8.3 -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$ADMIN_PASS")"
"${DB_ROOT_CMD[@]}" "$DB_NAME" -e "INSERT INTO admins (username,password) VALUES ('${ADMIN_USER}','${ADMIN_HASH}') ON DUPLICATE KEY UPDATE password=VALUES(password);"

log 'Memasang file aplikasi MASTER dan logo'
install -d -o root -g www-data -m 0750 "$APP_DIR"
cp -a "$SCRIPT_DIR/app/public/." "$APP_DIR/"
install -d -o root -g www-data -m 0750 "$APP_DIR/includes"
cp -a "$SCRIPT_DIR/app/includes/." "$APP_DIR/includes/"
chown -R root:www-data "$APP_DIR"
find "$APP_DIR" -type d -exec chmod 0750 {} +
find "$APP_DIR" -type f -name '*.php' -exec chmod 0640 {} +
find "$APP_DIR/assets" -type f -exec chmod 0644 {} +
install -m 0644 -o root -g root "$SCRIPT_DIR/assets/logo.png" "$LOGO_DIR/logo.png"
[[ -s "$LOGO_DIR/logo.png" ]] || die 'Logo default gagal disalin ke direktori logo.'
php8.3 -r '$i=@getimagesize($argv[1]); if (!$i || $i[2] !== IMAGETYPE_PNG) { fwrite(STDERR, "Logo hasil instalasi tidak valid.\\n"); exit(1); }' "$LOGO_DIR/logo.png" || die 'Validasi logo hasil instalasi gagal.'
install -o root -g www-data -m 0640 "$SCRIPT_DIR/config/terminal-auth.php" "$CONF_DIR/terminal-auth.php"

log 'Memasang helper dan sudoers'
for f in "$SCRIPT_DIR"/helpers/orbitz-*; do install -o root -g root -m 0755 "$f" "$HELPER_DIR/$(basename "$f")"; done
for f in "$SCRIPT_DIR"/sudoers/*; do install -o root -g root -m 0440 "$f" "/etc/sudoers.d/$(basename "$f")"; done
visudo -c

log 'Memasang konfigurasi Nginx panel'
install -o root -g root -m 0644 "$SCRIPT_DIR/nginx/orbitz-panel" /etc/nginx/sites-available/orbitz-panel
ln -sfn /etc/nginx/sites-available/orbitz-panel /etc/nginx/sites-enabled/orbitz-panel

log 'Memasang unit service Cloudflare Tunnel'
install -o root -g root -m 0644 "$SCRIPT_DIR/systemd/cloudflared.service" /etc/systemd/system/cloudflared.service

log 'Memasang konfigurasi PHP-FPM untuk kedua versi'
for ver in 7.4 8.3; do
  install -d -m 0755 "/etc/systemd/system/php${ver}-fpm.service.d"
  install -o root -g root -m 0644 "$SCRIPT_DIR/systemd/php${ver}-fpm.service.d/orbitz-cron.conf" "/etc/systemd/system/php${ver}-fpm.service.d/orbitz-cron.conf"
  pool="/etc/php/${ver}/fpm/pool.d/www.conf"
  if [[ -f "$pool" ]]; then
    sed -i -E '/^[[:space:]]*listen\.(owner|group)[[:space:]]*=/d' "$pool"
    if grep -q '^;\?listen.acl_users' "$pool"; then
      sed -i -E 's/^;?[[:space:]]*listen.acl_users[[:space:]]*=.*/listen.acl_users = www-data,orbitz-proxy/' "$pool"
    else
      printf '\nlisten.acl_users = www-data,orbitz-proxy\n' >> "$pool"
    fi
  fi
done

log 'Memasang ttyd dan konfigurasi socket privat'
install -o root -g root -m 0644 "$SCRIPT_DIR/config/ttyd" /etc/default/ttyd
install -d -m 0755 /etc/systemd/system/ttyd.service.d
install -o root -g root -m 0644 "$SCRIPT_DIR/systemd/ttyd.service.d/runtime.conf" /etc/systemd/system/ttyd.service.d/runtime.conf

log 'Memasang konfigurasi phpMyAdmin SSO MASTER'
install -d -m 0755 /etc/phpmyadmin/conf.d
install -o root -g root -m 0644 "$SCRIPT_DIR/phpmyadmin-sso/orbitz-sso.php" /etc/phpmyadmin/conf.d/orbitz-sso.php
install -d -o root -g root -m 0755 "$LIB_DIR"
install -o root -g root -m 0644 "$SCRIPT_DIR/phpmyadmin-sso/phpmyadmin-signon.php" "$LIB_DIR/phpmyadmin-signon.php"

log 'Mengaktifkan layanan dan validasi konfigurasi'
systemctl daemon-reload
systemctl enable ttyd
systemctl restart ttyd
systemctl restart php8.3-fpm php7.4-fpm
nginx -t
systemctl reload nginx

# Verify sockets and panel listener.
for sock in /run/php/php8.3-fpm.sock /run/php/php7.4-fpm.sock /run/orbitz-terminal/ttyd.sock; do
  for _ in {1..10}; do [[ -S "$sock" ]] && break; sleep 1; done
  [[ -S "$sock" ]] || die "Socket tidak muncul: $sock"
done

systemctl cat ttyd | grep -Fq "/etc/systemd/system/ttyd.service.d/runtime.conf" \
  || die "Drop-in konfigurasi ttyd tidak aktif."

TTYD_SOCKET_OWNER="$(stat -c '%U:%G' /run/orbitz-terminal/ttyd.sock)"
[[ "$TTYD_SOCKET_OWNER" == "orbitz-proxy:orbitz-proxy" ]] \
  || die "Pemilik socket ttyd salah: $TTYD_SOCKET_OWNER"

ss -lnt | grep -Eq ":${PANEL_PORT}[[:space:]]" || die "Nginx belum listen pada port ${PANEL_PORT}."

log 'Pemeriksaan akhir'
php8.3 -l "$APP_DIR/login.php" >/dev/null
php8.3 -l "$APP_DIR/module.php" >/dev/null
php8.3 -l "$APP_DIR/logo.php" >/dev/null
php8.3 -l /etc/phpmyadmin/conf.d/orbitz-sso.php >/dev/null
php8.3 -l "$LIB_DIR/phpmyadmin-signon.php" >/dev/null
systemctl is-active --quiet nginx mariadb php8.3-fpm php7.4-fpm ttyd cron || die 'Ada layanan inti yang tidak aktif.'

IP_ADDR="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1);exit}}')"
[[ -n "$IP_ADDR" ]] || IP_ADDR="$(hostname -I | awk '{print $1}')"
log 'INSTALASI SELESAI'
printf '\nPanel URL : http://%s:%s\nAdmin     : %s\nPassword  : %s\nTimezone  : %s\nPHP       : 7.4 dan 8.3\n\n' "$IP_ADDR" "$PANEL_PORT" "$ADMIN_USER" "$ADMIN_PASS" "$TIMEZONE"
printf 'PENTING: segera ubah password admin setelah login pertama.\n'
trap - EXIT
cleanup
 || die 'Ekstensi PDO MySQL PHP 7.4 tidak tersedia.'
# Ensure services are running before database initialization.
systemctl enable --now mariadb nginx cron php8.3-fpm php7.4-fpm

log 'Membuat akun layanan dan direktori hosting'
if ! id orbitz-proxy >/dev/null 2>&1; then useradd --system --no-create-home --shell /usr/sbin/nologin orbitz-proxy; fi
if ! getent group orbitz-terminal >/dev/null; then groupadd --system orbitz-terminal; fi
usermod -a -G orbitz-terminal,www-data orbitz-proxy

# Cloudflare Tunnel service account.
if ! getent group cloudflared >/dev/null 2>&1; then
  groupadd --system cloudflared
  CLOUDFLARED_GROUP_CREATED=1
fi
if ! id cloudflared >/dev/null 2>&1; then
  useradd --system --gid cloudflared --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin cloudflared
  CLOUDFLARED_USER_CREATED=1
fi
if ! id -nG cloudflared | tr ' ' '\n' | grep -Fxq cloudflared; then
  usermod -a -G cloudflared cloudflared
fi
[[ -s /etc/nginx/nginx.conf ]] || die 'File /etc/nginx/nginx.conf tidak ditemukan setelah instalasi paket Nginx. Pulihkan nginx-common lalu jalankan ulang installer.'
if ! grep -qE '^[[:space:]]*user[[:space:]]+orbitz-proxy;' /etc/nginx/nginx.conf; then
  sed -i -E 's/^[[:space:]]*user[[:space:]]+[^;]+;/user orbitz-proxy;/' /etc/nginx/nginx.conf
fi
install -d -o root -g orbitz-terminal -m 0750 /run/orbitz-terminal
install -d -o root -g root -m 0755 /home/orbitz
install -d -o root -g root -m 0755 "$DOMAIN_DIR"
install -d -o root -g root -m 0755 /home/orbitz/.trash-domains /home/orbitz/.orbitz-delete-staging
install -d -o root -g root -m 0755 /var/lib/orbitz-cron
install -d -o root -g root -m 0755 /etc/cloudflared
install -d -o root -g root -m 0700 /var/backups/orbitz-ssl

log 'Menyiapkan database Orbitz tanpa data produksi'
DB_NAME=orbitz_panel
DB_USER=orbitz_app
DB_PASS="$(openssl rand -hex 32)"
DB_ROOT_CMD=(mariadb --protocol=socket)
DB_EXISTS="$("${DB_ROOT_CMD[@]}" -Nse "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='${DB_NAME}';")"
[[ "$DB_EXISTS" == "0" ]] || die "Database ${DB_NAME} sudah ada; menolak menghapus atau menimpa data."
"${DB_ROOT_CMD[@]}" -e "CREATE DATABASE \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
DB_CREATED=1
"${DB_ROOT_CMD[@]}" -e "CREATE USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}'; GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost'; FLUSH PRIVILEGES;"
DB_USER_CREATED=1
"${DB_ROOT_CMD[@]}" "$DB_NAME" < "$SCRIPT_DIR/schema.sql"

log 'Membuat konfigurasi rahasia dan key Sodium baru'
install -d -o root -g www-data -m 0750 "$CONF_DIR"
install -d -o root -g root -m 0700 "$CONF_DIR/ssl"
install -d -o root -g www-data -m 0750 "$LIB_DIR"
install -d -o root -g www-data -m 0750 "$LOGO_DIR"
php8.3 -r '$p=$argv[1]; $s="<?php\nreturn [\n  \x27db_host\x27 => \x27localhost\x27,\n  \x27db_name\x27 => \x27orbitz_panel\x27,\n  \x27db_user\x27 => \x27orbitz_app\x27,\n  \x27db_pass\x27 => \x27".addslashes($p)."\x27,\n];\n"; file_put_contents("/etc/orbitz-panel/config.php",$s,LOCK_EX);' "$DB_PASS"
chown root:www-data "$CONF_DIR/config.php"
chmod 0640 "$CONF_DIR/config.php"
php8.3 -r 'file_put_contents("/etc/orbitz-panel/db-key.bin", random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES), LOCK_EX);'
chown root:www-data "$CONF_DIR/db-key.bin"
chmod 0640 "$CONF_DIR/db-key.bin"

ADMIN_HASH="$(php8.3 -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$ADMIN_PASS")"
"${DB_ROOT_CMD[@]}" "$DB_NAME" -e "INSERT INTO admins (username,password) VALUES ('${ADMIN_USER}','${ADMIN_HASH}') ON DUPLICATE KEY UPDATE password=VALUES(password);"

log 'Memasang file aplikasi MASTER dan logo'
install -d -o root -g www-data -m 0750 "$APP_DIR"
cp -a "$SCRIPT_DIR/app/public/." "$APP_DIR/"
install -d -o root -g www-data -m 0750 "$APP_DIR/includes"
cp -a "$SCRIPT_DIR/app/includes/." "$APP_DIR/includes/"
chown -R root:www-data "$APP_DIR"
find "$APP_DIR" -type d -exec chmod 0750 {} +
find "$APP_DIR" -type f -name '*.php' -exec chmod 0640 {} +
find "$APP_DIR/assets" -type f -exec chmod 0644 {} +
install -m 0644 -o root -g root "$SCRIPT_DIR/assets/logo.png" "$LOGO_DIR/logo.png"
[[ -s "$LOGO_DIR/logo.png" ]] || die 'Logo default gagal disalin ke direktori logo.'
php8.3 -r '$i=@getimagesize($argv[1]); if (!$i || $i[2] !== IMAGETYPE_PNG) { fwrite(STDERR, "Logo hasil instalasi tidak valid.\\n"); exit(1); }' "$LOGO_DIR/logo.png" || die 'Validasi logo hasil instalasi gagal.'
install -o root -g www-data -m 0640 "$SCRIPT_DIR/config/terminal-auth.php" "$CONF_DIR/terminal-auth.php"

log 'Memasang helper dan sudoers'
for f in "$SCRIPT_DIR"/helpers/orbitz-*; do install -o root -g root -m 0755 "$f" "$HELPER_DIR/$(basename "$f")"; done
for f in "$SCRIPT_DIR"/sudoers/*; do install -o root -g root -m 0440 "$f" "/etc/sudoers.d/$(basename "$f")"; done
visudo -c

log 'Memasang konfigurasi Nginx panel'
install -o root -g root -m 0644 "$SCRIPT_DIR/nginx/orbitz-panel" /etc/nginx/sites-available/orbitz-panel
ln -sfn /etc/nginx/sites-available/orbitz-panel /etc/nginx/sites-enabled/orbitz-panel

log 'Memasang unit service Cloudflare Tunnel'
install -o root -g root -m 0644 "$SCRIPT_DIR/systemd/cloudflared.service" /etc/systemd/system/cloudflared.service

log 'Memasang konfigurasi PHP-FPM untuk kedua versi'
for ver in 7.4 8.3; do
  install -d -m 0755 "/etc/systemd/system/php${ver}-fpm.service.d"
  install -o root -g root -m 0644 "$SCRIPT_DIR/systemd/php${ver}-fpm.service.d/orbitz-cron.conf" "/etc/systemd/system/php${ver}-fpm.service.d/orbitz-cron.conf"
  pool="/etc/php/${ver}/fpm/pool.d/www.conf"
  if [[ -f "$pool" ]]; then
    sed -i -E '/^[[:space:]]*listen\.(owner|group)[[:space:]]*=/d' "$pool"
    if grep -q '^;\?listen.acl_users' "$pool"; then
      sed -i -E 's/^;?[[:space:]]*listen.acl_users[[:space:]]*=.*/listen.acl_users = www-data,orbitz-proxy/' "$pool"
    else
      printf '\nlisten.acl_users = www-data,orbitz-proxy\n' >> "$pool"
    fi
  fi
done

log 'Memasang ttyd dan konfigurasi socket privat'
install -o root -g root -m 0644 "$SCRIPT_DIR/config/ttyd" /etc/default/ttyd
install -d -m 0755 /etc/systemd/system/ttyd.service.d
install -o root -g root -m 0644 "$SCRIPT_DIR/systemd/ttyd.service.d/runtime.conf" /etc/systemd/system/ttyd.service.d/runtime.conf

log 'Memasang konfigurasi phpMyAdmin SSO MASTER'
install -d -m 0755 /etc/phpmyadmin/conf.d
install -o root -g root -m 0644 "$SCRIPT_DIR/phpmyadmin-sso/orbitz-sso.php" /etc/phpmyadmin/conf.d/orbitz-sso.php
install -d -o root -g root -m 0755 "$LIB_DIR"
install -o root -g root -m 0644 "$SCRIPT_DIR/phpmyadmin-sso/phpmyadmin-signon.php" "$LIB_DIR/phpmyadmin-signon.php"

log 'Mengaktifkan layanan dan validasi konfigurasi'
systemctl daemon-reload
systemctl enable ttyd
systemctl restart ttyd
systemctl restart php8.3-fpm php7.4-fpm
nginx -t
systemctl reload nginx

# Verify sockets and panel listener.
for sock in /run/php/php8.3-fpm.sock /run/php/php7.4-fpm.sock /run/orbitz-terminal/ttyd.sock; do
  for _ in {1..10}; do [[ -S "$sock" ]] && break; sleep 1; done
  [[ -S "$sock" ]] || die "Socket tidak muncul: $sock"
done

systemctl cat ttyd | grep -Fq "/etc/systemd/system/ttyd.service.d/runtime.conf" \
  || die "Drop-in konfigurasi ttyd tidak aktif."

TTYD_SOCKET_OWNER="$(stat -c '%U:%G' /run/orbitz-terminal/ttyd.sock)"
[[ "$TTYD_SOCKET_OWNER" == "orbitz-proxy:orbitz-proxy" ]] \
  || die "Pemilik socket ttyd salah: $TTYD_SOCKET_OWNER"

ss -lnt | grep -Eq ":${PANEL_PORT}[[:space:]]" || die "Nginx belum listen pada port ${PANEL_PORT}."

log 'Pemeriksaan akhir'
php8.3 -l "$APP_DIR/login.php" >/dev/null
php8.3 -l "$APP_DIR/module.php" >/dev/null
php8.3 -l "$APP_DIR/logo.php" >/dev/null
php8.3 -l /etc/phpmyadmin/conf.d/orbitz-sso.php >/dev/null
php8.3 -l "$LIB_DIR/phpmyadmin-signon.php" >/dev/null
systemctl is-active --quiet nginx mariadb php8.3-fpm php7.4-fpm ttyd cron || die 'Ada layanan inti yang tidak aktif.'

IP_ADDR="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1);exit}}')"
[[ -n "$IP_ADDR" ]] || IP_ADDR="$(hostname -I | awk '{print $1}')"
log 'INSTALASI SELESAI'
printf '\nPanel URL : http://%s:%s\nAdmin     : %s\nPassword  : %s\nTimezone  : %s\nPHP       : 7.4 dan 8.3\n\n' "$IP_ADDR" "$PANEL_PORT" "$ADMIN_USER" "$ADMIN_PASS" "$TIMEZONE"
printf 'PENTING: segera ubah password admin setelah login pertama.\n'
trap - EXIT
cleanup
 || die 'pdo_mysql PHP 7.4 tidak tersedia.'
php8.3 -r '$i=@getimagesize($argv[1]); if (!$i || $i[2] !== IMAGETYPE_PNG) { fwrite(STDERR, "Logo default harus berupa PNG valid.\\n"); exit(1); }' "$SCRIPT_DIR/assets/logo.png" || die 'File logo default bukan PNG valid.'

# Ensure services are running before database initialization.
systemctl enable --now mariadb nginx cron php8.3-fpm php7.4-fpm

log 'Membuat akun layanan dan direktori hosting'
if ! id orbitz-proxy >/dev/null 2>&1; then useradd --system --no-create-home --shell /usr/sbin/nologin orbitz-proxy; fi
if ! getent group orbitz-terminal >/dev/null; then groupadd --system orbitz-terminal; fi
usermod -a -G orbitz-terminal,www-data orbitz-proxy

# Cloudflare Tunnel service account.
if ! getent group cloudflared >/dev/null 2>&1; then
  groupadd --system cloudflared
  CLOUDFLARED_GROUP_CREATED=1
fi
if ! id cloudflared >/dev/null 2>&1; then
  useradd --system --gid cloudflared --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin cloudflared
  CLOUDFLARED_USER_CREATED=1
fi
if ! id -nG cloudflared | tr ' ' '\n' | grep -Fxq cloudflared; then
  usermod -a -G cloudflared cloudflared
fi
[[ -s /etc/nginx/nginx.conf ]] || die 'File /etc/nginx/nginx.conf tidak ditemukan setelah instalasi paket Nginx. Pulihkan nginx-common lalu jalankan ulang installer.'
if ! grep -qE '^[[:space:]]*user[[:space:]]+orbitz-proxy;' /etc/nginx/nginx.conf; then
  sed -i -E 's/^[[:space:]]*user[[:space:]]+[^;]+;/user orbitz-proxy;/' /etc/nginx/nginx.conf
fi
install -d -o root -g orbitz-terminal -m 0750 /run/orbitz-terminal
install -d -o root -g root -m 0755 /home/orbitz
install -d -o root -g root -m 0755 "$DOMAIN_DIR"
install -d -o root -g root -m 0755 /home/orbitz/.trash-domains /home/orbitz/.orbitz-delete-staging
install -d -o root -g root -m 0755 /var/lib/orbitz-cron
install -d -o root -g root -m 0755 /etc/cloudflared
install -d -o root -g root -m 0700 /var/backups/orbitz-ssl

log 'Menyiapkan database Orbitz tanpa data produksi'
DB_NAME=orbitz_panel
DB_USER=orbitz_app
DB_PASS="$(openssl rand -hex 32)"
DB_ROOT_CMD=(mariadb --protocol=socket)
DB_EXISTS="$("${DB_ROOT_CMD[@]}" -Nse "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='${DB_NAME}';")"
[[ "$DB_EXISTS" == "0" ]] || die "Database ${DB_NAME} sudah ada; menolak menghapus atau menimpa data."
"${DB_ROOT_CMD[@]}" -e "CREATE DATABASE \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
DB_CREATED=1
"${DB_ROOT_CMD[@]}" -e "CREATE USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}'; GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost'; FLUSH PRIVILEGES;"
DB_USER_CREATED=1
"${DB_ROOT_CMD[@]}" "$DB_NAME" < "$SCRIPT_DIR/schema.sql"

log 'Membuat konfigurasi rahasia dan key Sodium baru'
install -d -o root -g www-data -m 0750 "$CONF_DIR"
install -d -o root -g root -m 0700 "$CONF_DIR/ssl"
install -d -o root -g www-data -m 0750 "$LIB_DIR"
install -d -o root -g www-data -m 0750 "$LOGO_DIR"
php8.3 -r '$p=$argv[1]; $s="<?php\nreturn [\n  \x27db_host\x27 => \x27localhost\x27,\n  \x27db_name\x27 => \x27orbitz_panel\x27,\n  \x27db_user\x27 => \x27orbitz_app\x27,\n  \x27db_pass\x27 => \x27".addslashes($p)."\x27,\n];\n"; file_put_contents("/etc/orbitz-panel/config.php",$s,LOCK_EX);' "$DB_PASS"
chown root:www-data "$CONF_DIR/config.php"
chmod 0640 "$CONF_DIR/config.php"
php8.3 -r 'file_put_contents("/etc/orbitz-panel/db-key.bin", random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES), LOCK_EX);'
chown root:www-data "$CONF_DIR/db-key.bin"
chmod 0640 "$CONF_DIR/db-key.bin"

ADMIN_HASH="$(php8.3 -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$ADMIN_PASS")"
"${DB_ROOT_CMD[@]}" "$DB_NAME" -e "INSERT INTO admins (username,password) VALUES ('${ADMIN_USER}','${ADMIN_HASH}') ON DUPLICATE KEY UPDATE password=VALUES(password);"

log 'Memasang file aplikasi MASTER dan logo'
install -d -o root -g www-data -m 0750 "$APP_DIR"
cp -a "$SCRIPT_DIR/app/public/." "$APP_DIR/"
install -d -o root -g www-data -m 0750 "$APP_DIR/includes"
cp -a "$SCRIPT_DIR/app/includes/." "$APP_DIR/includes/"
chown -R root:www-data "$APP_DIR"
find "$APP_DIR" -type d -exec chmod 0750 {} +
find "$APP_DIR" -type f -name '*.php' -exec chmod 0640 {} +
find "$APP_DIR/assets" -type f -exec chmod 0644 {} +
install -m 0644 -o root -g root "$SCRIPT_DIR/assets/logo.png" "$LOGO_DIR/logo.png"
[[ -s "$LOGO_DIR/logo.png" ]] || die 'Logo default gagal disalin ke direktori logo.'
php8.3 -r '$i=@getimagesize($argv[1]); if (!$i || $i[2] !== IMAGETYPE_PNG) { fwrite(STDERR, "Logo hasil instalasi tidak valid.\\n"); exit(1); }' "$LOGO_DIR/logo.png" || die 'Validasi logo hasil instalasi gagal.'
install -o root -g www-data -m 0640 "$SCRIPT_DIR/config/terminal-auth.php" "$CONF_DIR/terminal-auth.php"

log 'Memasang helper dan sudoers'
for f in "$SCRIPT_DIR"/helpers/orbitz-*; do install -o root -g root -m 0755 "$f" "$HELPER_DIR/$(basename "$f")"; done
for f in "$SCRIPT_DIR"/sudoers/*; do install -o root -g root -m 0440 "$f" "/etc/sudoers.d/$(basename "$f")"; done
visudo -c

log 'Memasang konfigurasi Nginx panel'
install -o root -g root -m 0644 "$SCRIPT_DIR/nginx/orbitz-panel" /etc/nginx/sites-available/orbitz-panel
ln -sfn /etc/nginx/sites-available/orbitz-panel /etc/nginx/sites-enabled/orbitz-panel

log 'Memasang unit service Cloudflare Tunnel'
install -o root -g root -m 0644 "$SCRIPT_DIR/systemd/cloudflared.service" /etc/systemd/system/cloudflared.service

log 'Memasang konfigurasi PHP-FPM untuk kedua versi'
for ver in 7.4 8.3; do
  install -d -m 0755 "/etc/systemd/system/php${ver}-fpm.service.d"
  install -o root -g root -m 0644 "$SCRIPT_DIR/systemd/php${ver}-fpm.service.d/orbitz-cron.conf" "/etc/systemd/system/php${ver}-fpm.service.d/orbitz-cron.conf"
  pool="/etc/php/${ver}/fpm/pool.d/www.conf"
  if [[ -f "$pool" ]]; then
    sed -i -E '/^[[:space:]]*listen\.(owner|group)[[:space:]]*=/d' "$pool"
    if grep -q '^;\?listen.acl_users' "$pool"; then
      sed -i -E 's/^;?[[:space:]]*listen.acl_users[[:space:]]*=.*/listen.acl_users = www-data,orbitz-proxy/' "$pool"
    else
      printf '\nlisten.acl_users = www-data,orbitz-proxy\n' >> "$pool"
    fi
  fi
done

log 'Memasang ttyd dan konfigurasi socket privat'
install -o root -g root -m 0644 "$SCRIPT_DIR/config/ttyd" /etc/default/ttyd
install -d -m 0755 /etc/systemd/system/ttyd.service.d
install -o root -g root -m 0644 "$SCRIPT_DIR/systemd/ttyd.service.d/runtime.conf" /etc/systemd/system/ttyd.service.d/runtime.conf

log 'Memasang konfigurasi phpMyAdmin SSO MASTER'
install -d -m 0755 /etc/phpmyadmin/conf.d
install -o root -g root -m 0644 "$SCRIPT_DIR/phpmyadmin-sso/orbitz-sso.php" /etc/phpmyadmin/conf.d/orbitz-sso.php
install -d -o root -g root -m 0755 "$LIB_DIR"
install -o root -g root -m 0644 "$SCRIPT_DIR/phpmyadmin-sso/phpmyadmin-signon.php" "$LIB_DIR/phpmyadmin-signon.php"

log 'Mengaktifkan layanan dan validasi konfigurasi'
systemctl daemon-reload
systemctl enable ttyd
systemctl restart ttyd
systemctl restart php8.3-fpm php7.4-fpm
nginx -t
systemctl reload nginx

# Verify sockets and panel listener.
for sock in /run/php/php8.3-fpm.sock /run/php/php7.4-fpm.sock /run/orbitz-terminal/ttyd.sock; do
  for _ in {1..10}; do [[ -S "$sock" ]] && break; sleep 1; done
  [[ -S "$sock" ]] || die "Socket tidak muncul: $sock"
done

systemctl cat ttyd | grep -Fq "/etc/systemd/system/ttyd.service.d/runtime.conf" \
  || die "Drop-in konfigurasi ttyd tidak aktif."

TTYD_SOCKET_OWNER="$(stat -c '%U:%G' /run/orbitz-terminal/ttyd.sock)"
[[ "$TTYD_SOCKET_OWNER" == "orbitz-proxy:orbitz-proxy" ]] \
  || die "Pemilik socket ttyd salah: $TTYD_SOCKET_OWNER"

ss -lnt | grep -Eq ":${PANEL_PORT}[[:space:]]" || die "Nginx belum listen pada port ${PANEL_PORT}."

log 'Pemeriksaan akhir'
php8.3 -l "$APP_DIR/login.php" >/dev/null
php8.3 -l "$APP_DIR/module.php" >/dev/null
php8.3 -l "$APP_DIR/logo.php" >/dev/null
php8.3 -l /etc/phpmyadmin/conf.d/orbitz-sso.php >/dev/null
php8.3 -l "$LIB_DIR/phpmyadmin-signon.php" >/dev/null
systemctl is-active --quiet nginx mariadb php8.3-fpm php7.4-fpm ttyd cron || die 'Ada layanan inti yang tidak aktif.'

IP_ADDR="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1);exit}}')"
[[ -n "$IP_ADDR" ]] || IP_ADDR="$(hostname -I | awk '{print $1}')"
log 'INSTALASI SELESAI'
printf '\nPanel URL : http://%s:%s\nAdmin     : %s\nPassword  : %s\nTimezone  : %s\nPHP       : 7.4 dan 8.3\n\n' "$IP_ADDR" "$PANEL_PORT" "$ADMIN_USER" "$ADMIN_PASS" "$TIMEZONE"
printf 'PENTING: segera ubah password admin setelah login pertama.\n'
trap - EXIT
cleanup

#!/bin/bash

# =============================================================
#  DEPLOY SCRIPT — EMR System (Laravel 12 + PHP 8.3)
#  Ubuntu 22.04 LTS — AMAN untuk VPS yang sudah ada PHP 7.4
#
#  CARA PAKAI:
#  Tahap 1 (tanpa database)     : sudo bash deploy.sh --skip-db
#  Tahap 2 (setup database)     : sudo bash deploy.sh --only-db
#  Tahap 2b (MySQL sudah ada,
#    hanya buat DB kosong,
#    user/pass & migrate manual): sudo bash deploy.sh --create-db
#  Pasang backup harian saja     : sudo bash deploy.sh --backup
#  Full sekaligus                : sudo bash deploy.sh
# =============================================================

set -e

# ── Konfigurasi — SESUAIKAN INI ─────────────────────────────
SERVER_IP="xxx.xxx.xxx.xxx"            # ganti dengan IP VPS Anda
PORT="8080"                            # port EMR
ADMINER_PORT="8081"                    # port Adminer (database manager)
PROJECT_DIR="/var/www/livewire-klinik"
REPO_URL="https://github.com/wayanbudiastra/livewire-klinik.git"

# Database EMR
DB_NAME="emr_db"
DB_USER="emr_user"
DB_PASS="ganti_password_kuat"

# User MySQL admin (untuk Adminer)
MYSQL_ADMIN_USER="admin"
MYSQL_ADMIN_PASS="Admin2030@"

# Backup database harian (cron)
BACKUP_DIR="/var/backups/emr"          # lokasi file backup
BACKUP_KEEP_DAYS="7"                   # simpan maksimal N hari
BACKUP_HOUR="2"                        # jam backup (0-23)
# ────────────────────────────────────────────────────────────

GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
RED='\033[0;31m'
NC='\033[0m'

info()    { echo -e "${GREEN}[INFO]${NC} $1"; }
warning() { echo -e "${YELLOW}[WARN]${NC} $1"; }
step()    { echo -e "\n${BLUE}━━━ $1 ━━━${NC}"; }
error()   { echo -e "${RED}[ERROR]${NC} $1"; exit 1; }

# ── Parse argumen ────────────────────────────────────────────
SKIP_DB=false
ONLY_DB=false
CREATE_DB=false
BACKUP_ONLY=false

for arg in "$@"; do
    case $arg in
        --skip-db) SKIP_DB=true ;;
        --only-db) ONLY_DB=true ;;
        --create-db) CREATE_DB=true ;;
        --backup) BACKUP_ONLY=true ;;
    esac
done

echo ""
echo "╔══════════════════════════════════════════════╗"
echo "║   Deploy EMR System — Laravel 12 + PHP 8.3   ║"
echo "╚══════════════════════════════════════════════╝"

if $SKIP_DB; then
    echo -e "  Mode: ${YELLOW}Tahap 1 — Tanpa Database${NC}"
elif $ONLY_DB; then
    echo -e "  Mode: ${YELLOW}Tahap 2 — Setup Database Saja${NC}"
elif $CREATE_DB; then
    echo -e "  Mode: ${YELLOW}Buat Database Saja (MySQL sudah ada)${NC}"
elif $BACKUP_ONLY; then
    echo -e "  Mode: ${YELLOW}Pasang Backup Harian Saja${NC}"
else
    echo -e "  Mode: ${GREEN}Full Deploy${NC}"
fi
echo ""

# ════════════════════════════════════════════════════════════
#  FUNGSI: INSTALL MYSQL + ADMIN USER + ADMINER
# ════════════════════════════════════════════════════════════
setup_mysql() {

    step "Install MySQL Server"
    if ! command -v mysql &> /dev/null; then
        info "Menginstall MySQL Server..."
        apt install -y mysql-server > /dev/null 2>&1
        systemctl enable mysql
        systemctl start mysql
        info "MySQL berhasil diinstall: $(mysql --version)"
    else
        info "MySQL sudah ada: $(mysql --version)"
        systemctl start mysql 2>/dev/null || true
    fi

    step "Buat MySQL Admin User (untuk Adminer)"
    mysql -u root -e "
        CREATE USER IF NOT EXISTS '${MYSQL_ADMIN_USER}'@'localhost'
            IDENTIFIED BY '${MYSQL_ADMIN_PASS}';
        GRANT ALL PRIVILEGES ON *.* TO '${MYSQL_ADMIN_USER}'@'localhost'
            WITH GRANT OPTION;
        FLUSH PRIVILEGES;
    " 2>/dev/null || \
    mysql -u root -e "
        ALTER USER '${MYSQL_ADMIN_USER}'@'localhost'
            IDENTIFIED BY '${MYSQL_ADMIN_PASS}';
        GRANT ALL PRIVILEGES ON *.* TO '${MYSQL_ADMIN_USER}'@'localhost'
            WITH GRANT OPTION;
        FLUSH PRIVILEGES;
    " 2>/dev/null || true
    info "User MySQL '${MYSQL_ADMIN_USER}' siap."

    step "Buat Database EMR & User Aplikasi"
    mysql -u "${MYSQL_ADMIN_USER}" -p"${MYSQL_ADMIN_PASS}" -e "
        CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\`
            CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
        CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost'
            IDENTIFIED BY '${DB_PASS}';
        GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
        FLUSH PRIVILEGES;
    "
    info "Database '${DB_NAME}' dan user '${DB_USER}' siap."

    step "Install Adminer"
    ADMINER_DIR="/var/www/adminer"
    mkdir -p "$ADMINER_DIR"
    curl -sL https://www.adminer.org/latest.php -o "$ADMINER_DIR/adminer.php"
    chown -R www-data:www-data "$ADMINER_DIR"
    info "Adminer berhasil didownload."

    step "Konfigurasi Nginx untuk Adminer (port $ADMINER_PORT)"
    ADMINER_CONF="/etc/nginx/sites-available/adminer"
    cat > "$ADMINER_CONF" <<ADMINERCONF
server {
    listen ${ADMINER_PORT};
    server_name ${SERVER_IP};
    root /var/www/adminer;
    index adminer.php;

    charset utf-8;

    location / {
        try_files \$uri \$uri/ /adminer.php?\$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.ht {
        deny all;
    }
}
ADMINERCONF

    ln -sf "$ADMINER_CONF" /etc/nginx/sites-enabled/adminer
    nginx -t && systemctl reload nginx
    ufw allow "$ADMINER_PORT" > /dev/null 2>&1 || true
    info "Adminer tersedia di http://${SERVER_IP}:${ADMINER_PORT}/adminer.php"
}

# ════════════════════════════════════════════════════════════
#  FUNGSI: BACKUP DATABASE HARIAN (cron, simpan N hari)
# ════════════════════════════════════════════════════════════
setup_backup() {

    step "Setup Backup Database Harian"
    command -v mysqldump &> /dev/null || error "mysqldump tidak ditemukan. Install mysql-client dulu."

    # Kredensial di file khusus (chmod 600) — tidak tampil di daftar proses
    install -m 600 /dev/null /etc/emr-backup.cnf
    cat > /etc/emr-backup.cnf <<BACKUPCNF
[client]
user="${DB_USER}"
password="${DB_PASS}"
BACKUPCNF

    mkdir -p "$BACKUP_DIR"
    chmod 700 "$BACKUP_DIR"

    cat > /usr/local/bin/backup-emr.sh <<BACKUPSCRIPT
#!/bin/bash
set -euo pipefail
FILE="${BACKUP_DIR}/${DB_NAME}_\$(date +%F_%H%M).sql.gz"

# tulis ke .tmp dulu agar dump gagal tidak meninggalkan file yang tampak valid
mysqldump --defaults-extra-file=/etc/emr-backup.cnf \\
    --single-transaction --routines --triggers --no-tablespaces ${DB_NAME} \\
    | gzip > "\$FILE.tmp"
mv "\$FILE.tmp" "\$FILE"

# hapus backup lebih lama dari ${BACKUP_KEEP_DAYS} hari
find "${BACKUP_DIR}" -name '${DB_NAME}_*.sql.gz' -mtime +$((BACKUP_KEEP_DAYS - 1)) -delete
BACKUPSCRIPT
    chmod 700 /usr/local/bin/backup-emr.sh

    echo "0 ${BACKUP_HOUR} * * * root /usr/local/bin/backup-emr.sh >> /var/log/backup-emr.log 2>&1" \
        > /etc/cron.d/backup-emr
    chmod 644 /etc/cron.d/backup-emr

    info "Uji backup pertama..."
    /usr/local/bin/backup-emr.sh || error "Backup gagal. Cek kredensial DB_USER/DB_PASS dan database '${DB_NAME}'."
    info "Backup harian aktif: jam ${BACKUP_HOUR}:00, simpan ${BACKUP_KEEP_DAYS} hari di ${BACKUP_DIR}"
    warning "Salinan masih di server yang sama — salin juga ke luar server (rsync/rclone)."
}

# ════════════════════════════════════════════════════════════
#  MODE: --backup  (pasang backup harian saja)
# ════════════════════════════════════════════════════════════
if $BACKUP_ONLY; then
    setup_backup
    echo ""
    ls -lh "$BACKUP_DIR"
    echo ""
    exit 0
fi

# ════════════════════════════════════════════════════════════
#  MODE: --create-db  (MySQL sudah terpasang di VPS — hanya
#  buat database kosong. User/password & migrate dilakukan
#  manual: isi .env sendiri lalu jalankan sudo bash update.sh)
# ════════════════════════════════════════════════════════════
if $CREATE_DB; then
    step "Buat Database '${DB_NAME}'"
    mysql -u root -e "
        CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\`
            CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    " || error "Gagal buat database via 'mysql -u root' (root butuh password?). Coba manual: mysql -u root -p -e \"CREATE DATABASE IF NOT EXISTS \\\`${DB_NAME}\\\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\""
    info "Database '${DB_NAME}' siap."

    echo ""
    echo "╔══════════════════════════════════════════════╗"
    echo -e "║        ${GREEN}DATABASE DIBUAT!${NC}                       ║"
    echo "╚══════════════════════════════════════════════╝"
    echo ""
    echo "  Langkah selanjutnya (manual):"
    echo "  1. Isi $PROJECT_DIR/.env dengan kredensial MySQL kamu:"
    echo "       DB_CONNECTION=mysql"
    echo "       DB_HOST=127.0.0.1"
    echo "       DB_DATABASE=${DB_NAME}"
    echo "       DB_USERNAME=<user MySQL kamu>"
    echo "       DB_PASSWORD=<password MySQL kamu>"
    echo "  2. Jalankan migrate & seed via:"
    echo "       sudo bash $PROJECT_DIR/update.sh"
    echo ""
    exit 0
fi

# ════════════════════════════════════════════════════════════
#  MODE: --only-db
# ════════════════════════════════════════════════════════════
if $ONLY_DB; then
    setup_mysql

    step "Update .env dengan Konfigurasi Database"
    cd "$PROJECT_DIR"
    sed -i "s|DB_CONNECTION=.*|DB_CONNECTION=mysql|" .env
    # Baris DB_HOST/DB_DATABASE/DB_USERNAME/DB_PASSWORD di .env.example
    # DIKOMENTARI ("# DB_HOST=..."). sed tanpa anchor ^ cuma mengganti isi
    # di belakang "=", tanda # di depan tetap nempel shg baris TETAP tidak
    # aktif. Anchor ^#?[[:space:]]* menghapus komentarnya sekaligus, aman
    # juga dipakai berulang kalau baris sudah aktif.
    sed -i -E "s|^#?[[:space:]]*DB_HOST=.*|DB_HOST=127.0.0.1|" .env
    sed -i -E "s|^#?[[:space:]]*DB_DATABASE=.*|DB_DATABASE=$DB_NAME|" .env
    sed -i -E "s|^#?[[:space:]]*DB_USERNAME=.*|DB_USERNAME=$DB_USER|" .env
    sed -i -E "s|^#?[[:space:]]*DB_PASSWORD=.*|DB_PASSWORD=$DB_PASS|" .env
    info ".env database diupdate."

    step "Migrasi & Seed Database"
    php8.3 artisan migrate --force
    php8.3 artisan db:seed --force
    info "Database berhasil dimigrate & di-seed."

    setup_backup

    step "Rebuild Cache"
    php8.3 artisan config:clear
    php8.3 artisan config:cache
    systemctl restart php8.3-fpm

    echo ""
    echo "╔══════════════════════════════════════════════╗"
    echo -e "║     ${GREEN}DATABASE SETUP SELESAI!${NC}                   ║"
    echo "╚══════════════════════════════════════════════╝"
    echo ""
    echo "  EMR App  : http://$SERVER_IP:$PORT"
    echo "  Adminer  : http://$SERVER_IP:$ADMINER_PORT/adminer.php"
    echo ""
    echo "  Login EMR     : superadmin@emr.app / password"
    echo "  Login Adminer : $MYSQL_ADMIN_USER / $MYSQL_ADMIN_PASS"
    echo ""
    exit 0
fi

# ════════════════════════════════════════════════════════════
#  MODE: FULL DEPLOY / --skip-db
# ════════════════════════════════════════════════════════════

step "STEP 1: Update sistem & install tools dasar"
apt update -qq
apt install -y software-properties-common curl git unzip > /dev/null 2>&1
info "Tools dasar siap."

step "STEP 2: Install PHP 8.3"
add-apt-repository ppa:ondrej/php -y > /dev/null 2>&1
apt update -qq
apt install -y \
    php8.3 php8.3-cli php8.3-fpm \
    php8.3-mysql php8.3-mbstring \
    php8.3-xml php8.3-curl \
    php8.3-zip php8.3-bcmath \
    php8.3-intl php8.3-gd \
    php8.3-tokenizer php8.3-fileinfo \
    php8.3-opcache \
    > /dev/null 2>&1
info "PHP 8.3: $(php8.3 -v | head -1)"

step "STEP 3: Install Nginx"
if ! command -v nginx &> /dev/null; then
    apt install -y nginx > /dev/null 2>&1
    systemctl enable nginx && systemctl start nginx
    info "Nginx berhasil diinstall."
else
    info "Nginx sudah ada: $(nginx -v 2>&1)"
fi

step "STEP 4: Install Composer"
# Cek di semua lokasi umum
COMPOSER_BIN=""
for loc in /usr/local/bin/composer /usr/bin/composer /root/.config/composer/composer "$HOME/.composer/composer"; do
    if [ -f "$loc" ]; then
        COMPOSER_BIN="$loc"
        break
    fi
done
command -v composer &> /dev/null && COMPOSER_BIN="composer"

if [ -n "$COMPOSER_BIN" ]; then
    info "Composer sudah ada, skip install: $(php8.3 $COMPOSER_BIN --version 2>&1 | head -1)"
    # Pastikan bisa dipanggil global
    [ "$COMPOSER_BIN" != "composer" ] && ln -sf "$COMPOSER_BIN" /usr/local/bin/composer 2>/dev/null || true
else
    info "Download Composer via curl..."
    curl -sS https://getcomposer.org/installer -o /tmp/composer-setup.php
    php8.3 /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet
    rm -f /tmp/composer-setup.php
    command -v composer &> /dev/null \
        && info "Composer: $(composer --version 2>&1 | head -1)" \
        || error "Gagal install Composer! Coba manual: curl -sS https://getcomposer.org/installer | php8.3 -- --install-dir=/usr/local/bin --filename=composer"
fi

step "STEP 5: Install Node.js"
if ! command -v node &> /dev/null; then
    curl -fsSL https://deb.nodesource.com/setup_20.x | bash - > /dev/null 2>&1
    apt install -y nodejs > /dev/null 2>&1
    info "Node.js: $(node -v)"
else
    info "Node.js: $(node -v)"
fi

step "STEP 6: Clone repo dari GitHub"
if [ -d "$PROJECT_DIR/.git" ]; then
    info "Git pull..."
    cd "$PROJECT_DIR" && git pull origin main
else
    git clone "$REPO_URL" "$PROJECT_DIR"
    cd "$PROJECT_DIR"
    info "Repo berhasil di-clone."
fi

step "STEP 7: Install Composer dependencies"
php8.3 $(which composer) install \
    --no-dev --optimize-autoloader --no-interaction 2>&1 | tail -3

step "STEP 8: Setup .env"
[ ! -f "$PROJECT_DIR/.env" ] && cp "$PROJECT_DIR/.env.example" "$PROJECT_DIR/.env"

sed -i "s|APP_NAME=.*|APP_NAME=\"EMR System\"|" .env
sed -i "s|APP_ENV=.*|APP_ENV=local|" .env
sed -i "s|APP_DEBUG=.*|APP_DEBUG=true|" .env
sed -i "s|APP_URL=.*|APP_URL=http://$SERVER_IP:$PORT|" .env
sed -i "s|LOG_CHANNEL=.*|LOG_CHANNEL=daily|" .env
sed -i "s|SESSION_DRIVER=.*|SESSION_DRIVER=database|" .env
sed -i "s|CACHE_STORE=.*|CACHE_STORE=database|" .env
sed -i "s|DB_CONNECTION=.*|DB_CONNECTION=mysql|" .env
# Lihat catatan sama di setup_mysql() di atas -- DB_HOST/DB_DATABASE/
# DB_USERNAME/DB_PASSWORD di .env.example dikomentari, perlu anchor ^
# supaya sed benar2 mengaktifkan baris, bukan cuma ganti isi di belakang.
sed -i -E "s|^#?[[:space:]]*DB_HOST=.*|DB_HOST=127.0.0.1|" .env
sed -i -E "s|^#?[[:space:]]*DB_DATABASE=.*|DB_DATABASE=$DB_NAME|" .env
sed -i -E "s|^#?[[:space:]]*DB_USERNAME=.*|DB_USERNAME=$DB_USER|" .env

if $SKIP_DB; then
    sed -i -E "s|^#?[[:space:]]*DB_PASSWORD=.*|DB_PASSWORD=|" .env
    warning "DB Password dikosongkan — isi nanti via: sudo bash /root/deploy.sh --only-db"
else
    sed -i -E "s|^#?[[:space:]]*DB_PASSWORD=.*|DB_PASSWORD=$DB_PASS|" .env
fi

php8.3 artisan key:generate --force
info ".env siap."

step "STEP 9: Permission storage"
chown -R www-data:www-data "$PROJECT_DIR/storage" "$PROJECT_DIR/bootstrap/cache"
chmod -R 775 "$PROJECT_DIR/storage" "$PROJECT_DIR/bootstrap/cache"

step "STEP 10: Build frontend assets"
npm install --silent && npm run build
info "Frontend assets siap."

# MySQL + Adminer (skip jika --skip-db)
if ! $SKIP_DB; then
    setup_mysql

    step "STEP 12: Migrasi & Seed Database"
    php8.3 artisan migrate --force
    php8.3 artisan db:seed --force
    info "Database siap."

    setup_backup
fi

step "STEP 13: Konfigurasi Nginx untuk EMR"
NGINX_CONF="/etc/nginx/sites-available/emr-klinik"
cat > "$NGINX_CONF" <<NGINXCONF
server {
    listen ${PORT};
    server_name ${SERVER_IP};
    root ${PROJECT_DIR}/public;
    index index.php;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";
    charset utf-8;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }
    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known).* { deny all; }
}
NGINXCONF

ln -sf "$NGINX_CONF" /etc/nginx/sites-enabled/emr-klinik
nginx -t && systemctl reload nginx
info "Nginx EMR: $SERVER_IP:$PORT"

step "Aktifkan PHP 8.3 FPM"
systemctl enable php8.3-fpm && systemctl restart php8.3-fpm

# Buka firewall
ufw allow "$PORT" > /dev/null 2>&1 || true

# Cache Laravel
if ! $SKIP_DB; then
    php8.3 artisan config:cache
    php8.3 artisan route:cache
    php8.3 artisan view:cache
    php8.3 artisan event:cache
fi

# ── Ringkasan Akhir ──────────────────────────────────────────
echo ""
echo "╔══════════════════════════════════════════════╗"
echo -e "║        ${GREEN}DEPLOY SELESAI!${NC}                        ║"
echo "╚══════════════════════════════════════════════╝"
echo ""
echo "  ┌─ EMR Application ─────────────────────────┐"
echo "  │  URL   : http://$SERVER_IP:$PORT"
if ! $SKIP_DB; then
echo "  │  Login : superadmin@emr.app / password"
fi
echo "  └───────────────────────────────────────────┘"
echo ""
if ! $SKIP_DB; then
echo "  ┌─ Adminer (Database Manager) ──────────────┐"
echo "  │  URL    : http://$SERVER_IP:$ADMINER_PORT/adminer.php"
echo "  │  Server : 127.0.0.1"
echo "  │  User   : $MYSQL_ADMIN_USER"
echo "  │  Pass   : $MYSQL_ADMIN_PASS"
echo "  │  DB     : $DB_NAME"
echo "  └───────────────────────────────────────────┘"
echo ""
fi
if $SKIP_DB; then
echo -e "  ${YELLOW}⚠ Database belum dikonfigurasi.${NC}"
echo "  Jalankan setelah MySQL siap:"
echo "    sudo bash /root/deploy.sh --only-db"
echo ""
fi
echo "  Update berikutnya:"
echo "    sudo bash $PROJECT_DIR/update.sh"
echo ""

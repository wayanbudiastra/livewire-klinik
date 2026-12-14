#!/bin/bash

# =============================================================
#  DOMAIN SETUP — EMR System (Laravel 12 + PHP 8.3)
#  Tambahkan site baru berbasis domain+HTTPS ke VPS yang SUDAH
#  punya project lain live di production -- lihat penjelasan
#  lengkap di docs/deploy_ungasan_medical.md.
#
#  BEDA dari deploy.sh (mode Full Deploy):
#  - TIDAK menginstall ulang PHP/Nginx/MySQL/Composer/Node --
#    cuma mengecek sudah ada, berhenti kalau belum (supaya tidak
#    menyentuh setup project lain yang sudah memakainya).
#  - Nama direktori/DB/user WAJIB unik (lihat "GANTI INI" di
#    bawah) -- tidak memakai default emr_db/emr_user dari
#    deploy.sh yang berisiko bentrok.
#  - Nginx & PHP-FPM: file/pool BARU, tidak pernah menimpa
#    konfigurasi yang sudah ada. nginx -t WAJIB lulus sebelum
#    reload -- gagal berarti script berhenti SEBELUM menyentuh
#    nginx services yang dipakai project lain.
#  - Aman dijalankan ulang (idempotent): kalau terputus di
#    tengah jalan, jalankan lagi -- langkah yang sudah selesai
#    di-skip, bukan diulang/ditimpa.
#
#  CARA PAKAI:
#    1. Edit bagian "GANTI INI" di bawah.
#    2. sudo bash domain.sh
# =============================================================

set -euo pipefail

# ── GANTI INI — SESUAIKAN PER DOMAIN ────────────────────────
DOMAIN="ungasan-medical.wirasa-solutions.com"
PROJECT_DIR="/var/www/ungasan-medical"
REPO_URL="https://github.com/wayanbudiastra/livewire-klinik.git"
APP_DISPLAY_NAME="EMR Ungasan Medical"

DB_NAME="ungasan_medical_db"
DB_USER="ungasan_medical_user"
# DB_PASS TIDAK diisi manual -- digenerate otomatis sekali saat
# database baru dibuat (lihat STEP 4), lalu disimpan ke .env.

PHP_FPM_POOL_NAME="ungasan-medical"   # nama pool PHP-FPM terpisah
PHP_VERSION="8.3"
LETSENCRYPT_EMAIL="admin@wirasa-solutions.com"   # penerima notifikasi renewal SSL -- pastikan email ini benar2 dipantau
# ──────────────────────────────────────────────────────────────

GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
RED='\033[0;31m'
NC='\033[0m'

info()    { echo -e "${GREEN}[INFO]${NC} $1"; }
warning() { echo -e "${YELLOW}[WARN]${NC} $1"; }
step()    { echo -e "\n${BLUE}━━━ $1 ━━━${NC}"; }
error()   { echo -e "${RED}[ERROR]${NC} $1"; exit 1; }

[ "$(id -u)" -eq 0 ] || error "Jalankan dengan sudo: sudo bash domain.sh"

FPM_SOCK="/run/php/php${PHP_VERSION}-fpm-${PHP_FPM_POOL_NAME}.sock"
NGINX_SITE="/etc/nginx/sites-available/${PHP_FPM_POOL_NAME}"
FIRST_RUN=true   # dipakai utk skip icd10_setup_awal.sh kalau ini re-run

echo ""
echo "╔══════════════════════════════════════════════╗"
echo "║  Domain Setup — ${APP_DISPLAY_NAME}"
echo "║  ${DOMAIN}"
echo "╚══════════════════════════════════════════════╝"
echo ""

# ════════════════════════════════════════════════════════════
#  STEP 0: Pre-flight -- pastikan dependency SUDAH ada.
#  TIDAK auto-install -- VPS ini sudah punya project lain yang
#  memakai PHP/Nginx/MySQL yang sama, jangan ganggu versinya.
# ════════════════════════════════════════════════════════════
step "STEP 0: Cek dependency yang sudah harus ada"

MISSING=""
command -v nginx >/dev/null 2>&1 || MISSING="${MISSING}nginx "
command -v "php${PHP_VERSION}" >/dev/null 2>&1 || MISSING="${MISSING}php${PHP_VERSION} "
command -v mysql >/dev/null 2>&1 || MISSING="${MISSING}mysql-client "
command -v composer >/dev/null 2>&1 || MISSING="${MISSING}composer "
command -v node >/dev/null 2>&1 || MISSING="${MISSING}node "
command -v git >/dev/null 2>&1 || MISSING="${MISSING}git "

if [ -n "$MISSING" ]; then
    error "Belum terpasang: ${MISSING}-- pasang dulu manual (lihat deploy.sh STEP 2-5 sebagai referensi), baru jalankan domain.sh lagi. Script ini SENGAJA tidak auto-install supaya tidak mengubah setup project lain yang sudah live."
fi
info "nginx, php${PHP_VERSION}, mysql client, composer, node, git -- semua sudah ada."

systemctl is-active --quiet nginx || error "nginx terpasang tapi tidak aktif -- cek: systemctl status nginx (JANGAN start kalau project lain sedang ada masalah, cek dulu kenapa mati)."
systemctl is-active --quiet "php${PHP_VERSION}-fpm" || error "php${PHP_VERSION}-fpm terpasang tapi tidak aktif."
info "nginx & php${PHP_VERSION}-fpm aktif."

step "STEP 0b: Cek DNS domain"
VPS_IP=$(curl -s --max-time 5 ifconfig.me || echo "")
DOMAIN_IP=$(dig +short "$DOMAIN" 2>/dev/null | tail -1 || echo "")
if [ -z "$VPS_IP" ] || [ -z "$DOMAIN_IP" ]; then
    warning "Tidak bisa cek DNS otomatis (curl/dig gagal) -- pastikan manual bahwa ${DOMAIN} sudah mengarah ke IP VPS ini sebelum lanjut ke STEP SSL."
elif [ "$VPS_IP" != "$DOMAIN_IP" ]; then
    warning "DNS ${DOMAIN} -> ${DOMAIN_IP}, tapi IP VPS ini = ${VPS_IP}. Kalau beda, SSL (certbot) nanti akan GAGAL -- itu wajar & aman, cuma perlu DNS dibetulkan dulu lalu jalankan ulang domain.sh (HTTP tanpa SSL tetap akan jalan)."
else
    info "DNS sudah benar: ${DOMAIN} -> ${VPS_IP}"
fi

# ════════════════════════════════════════════════════════════
#  STEP 1: Clone / pull repo -- idempotent
# ════════════════════════════════════════════════════════════
step "STEP 1: Clone / update repo"
if [ -d "$PROJECT_DIR/.git" ]; then
    FIRST_RUN=false
    info "Direktori sudah ada -- git pull (bukan clone ulang)."
    cd "$PROJECT_DIR"
    git pull origin main
elif [ -e "$PROJECT_DIR" ]; then
    error "${PROJECT_DIR} sudah ada tapi BUKAN git repo -- cek manual, domain.sh tidak akan menimpa folder yang tidak dikenali."
else
    git clone "$REPO_URL" "$PROJECT_DIR"
    cd "$PROJECT_DIR"
    info "Repo berhasil di-clone ke ${PROJECT_DIR}."
fi

step "STEP 2: Composer install"
php"${PHP_VERSION}" "$(which composer)" install --no-dev --optimize-autoloader --no-interaction 2>&1 | tail -5

# ════════════════════════════════════════════════════════════
#  STEP 3: .env -- buat kalau belum ada, lalu set nilai production
# ════════════════════════════════════════════════════════════
step "STEP 3: Setup .env"
ENV_IS_NEW=false
if [ ! -f "$PROJECT_DIR/.env" ]; then
    cp "$PROJECT_DIR/.env.example" "$PROJECT_DIR/.env"
    ENV_IS_NEW=true
    info ".env dibuat dari .env.example."
else
    info ".env sudah ada -- nilai di bawah akan disamakan (idempotent), nilai lain yang sudah dikustom tidak disentuh."
fi

sed -i "s|APP_NAME=.*|APP_NAME=\"${APP_DISPLAY_NAME}\"|" .env
sed -i "s|APP_ENV=.*|APP_ENV=production|" .env
sed -i "s|APP_DEBUG=.*|APP_DEBUG=false|" .env
sed -i "s|APP_URL=.*|APP_URL=https://${DOMAIN}|" .env
sed -i "s|APP_TIMEZONE=.*|APP_TIMEZONE=Asia/Makassar|" .env
sed -i "s|LOG_CHANNEL=.*|LOG_CHANNEL=daily|" .env
sed -i "s|LOG_LEVEL=.*|LOG_LEVEL=error|" .env
sed -i "s|SESSION_DRIVER=.*|SESSION_DRIVER=database|" .env
if grep -q "^SESSION_SECURE_COOKIE=" .env; then
    sed -i "s|^SESSION_SECURE_COOKIE=.*|SESSION_SECURE_COOKIE=true|" .env
else
    echo "SESSION_SECURE_COOKIE=true" >> .env
fi
sed -i "s|CACHE_STORE=.*|CACHE_STORE=database|" .env
sed -i "s|DB_CONNECTION=.*|DB_CONNECTION=mysql|" .env
# DB_HOST/DB_DATABASE/DB_USERNAME/DB_PASSWORD di .env.example DIKOMENTARI
# ("# DB_HOST=...") -- sed biasa (tanpa anchor ^) cuma mengganti isi di
# belakang "=", tanda # di depan tetap nempel shg baris TETAP tidak aktif
# (bug yg sama persis ada di deploy.sh/update.sh asli). Anchor ^#?\s* di
# sini menghapus komentarnya sekaligus, aman juga dipakai berulang kalau
# baris sudah aktif (tidak ada # lagi utk dicocokkan, -E tetap jalan).
sed -i -E "s|^#?[[:space:]]*DB_HOST=.*|DB_HOST=127.0.0.1|" .env
sed -i -E "s|^#?[[:space:]]*DB_DATABASE=.*|DB_DATABASE=${DB_NAME}|" .env
sed -i -E "s|^#?[[:space:]]*DB_USERNAME=.*|DB_USERNAME=${DB_USER}|" .env

if $ENV_IS_NEW; then
    php"${PHP_VERSION}" artisan key:generate --force
fi
info ".env production siap (APP_DEBUG=false, SESSION_SECURE_COOKIE=true)."

# ════════════════════════════════════════════════════════════
#  STEP 4: Database — IF NOT EXISTS, generate password sekali
# ════════════════════════════════════════════════════════════
step "STEP 4: Database"
DB_EXISTS=$(mysql -u root -N -e "SHOW DATABASES LIKE '${DB_NAME}';" 2>/dev/null | head -1 || echo "")

if [ -n "$DB_EXISTS" ]; then
    info "Database '${DB_NAME}' sudah ada -- tidak dibuat ulang (idempotent)."
    CURRENT_DB_PASS=$(grep "^DB_PASSWORD=" .env | cut -d'=' -f2- || echo "")
    if [ -z "$CURRENT_DB_PASS" ]; then
        error "Database '${DB_NAME}' sudah ada tapi .env tidak punya DB_PASSWORD -- isi manual dulu (password yang sama dgn saat DB ini dibuat), baru jalankan ulang domain.sh."
    fi
else
    DB_PASS_NEW=$(openssl rand -base64 32 | tr -dc 'A-Za-z0-9' | head -c 24)
    mysql -u root -e "
        CREATE DATABASE \`${DB_NAME}\`
            CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
        CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS_NEW}';
        CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS_NEW}';
        GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'127.0.0.1';
        GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
        FLUSH PRIVILEGES;
    " || error "Gagal membuat database via 'mysql -u root' (root butuh password?). Buat manual lalu isi DB_PASSWORD di .env, jalankan ulang domain.sh."
    sed -i -E "s|^#?[[:space:]]*DB_PASSWORD=.*|DB_PASSWORD=${DB_PASS_NEW}|" .env
    info "Database '${DB_NAME}' & user '${DB_USER}' baru dibuat, password tersimpan ke .env."
fi

php"${PHP_VERSION}" artisan config:clear >/dev/null 2>&1
php"${PHP_VERSION}" artisan db:show >/dev/null 2>&1 || error "Koneksi database gagal. Cek .env (DB_DATABASE/DB_USERNAME/DB_PASSWORD) lalu jalankan ulang."
info "Koneksi database OK."

# ════════════════════════════════════════════════════════════
#  STEP 5: Permission, migrate, seed
# ════════════════════════════════════════════════════════════
step "STEP 5: Permission storage"
chown -R www-data:www-data "$PROJECT_DIR/storage" "$PROJECT_DIR/bootstrap/cache"
chmod -R 775 "$PROJECT_DIR/storage" "$PROJECT_DIR/bootstrap/cache"

step "STEP 6: Migrasi & seed database"
php"${PHP_VERSION}" artisan migrate --force
php"${PHP_VERSION}" artisan db:seed --force
info "Migrasi & seed selesai."

if $FIRST_RUN; then
    step "STEP 6b: Setup awal ICD-10 (SATU KALI SAJA -- lihat icd10_setup_awal.sh)"
    bash icd10_setup_awal.sh
else
    info "STEP 6b: Bukan first-run -- skip icd10_setup_awal.sh (jangan jalankan berulang, lihat komentar di file itu)."
fi

step "STEP 7: Storage link & build frontend"
if [ -L "$PROJECT_DIR/public/storage" ]; then
    info "Symlink public/storage sudah ada, skip."
else
    php"${PHP_VERSION}" artisan storage:link
fi
npm install --silent
npm run build
info "Frontend assets siap."

step "STEP 8: Fix permission (final, setelah artisan/npm jalan sbg root)"
chown -R www-data:www-data "$PROJECT_DIR/storage" "$PROJECT_DIR/bootstrap/cache"
chmod -R 775 "$PROJECT_DIR/storage" "$PROJECT_DIR/bootstrap/cache"

step "STEP 9: Rebuild cache Laravel"
php"${PHP_VERSION}" artisan config:clear
php"${PHP_VERSION}" artisan route:clear
php"${PHP_VERSION}" artisan view:clear
php"${PHP_VERSION}" artisan event:clear
php"${PHP_VERSION}" artisan config:cache
php"${PHP_VERSION}" artisan route:cache
php"${PHP_VERSION}" artisan view:cache
php"${PHP_VERSION}" artisan event:cache

# ════════════════════════════════════════════════════════════
#  STEP 10: PHP-FPM pool TERPISAH -- supaya reload service ini
#  tidak ikut memengaruhi proses PHP project lain yang pakai
#  pool default/www.
# ════════════════════════════════════════════════════════════
step "STEP 10: PHP-FPM pool terpisah (${PHP_FPM_POOL_NAME})"
FPM_POOL_FILE="/etc/php/${PHP_VERSION}/fpm/pool.d/${PHP_FPM_POOL_NAME}.conf"
if [ -f "$FPM_POOL_FILE" ]; then
    info "Pool PHP-FPM '${PHP_FPM_POOL_NAME}' sudah ada, skip pembuatan."
else
    cat > "$FPM_POOL_FILE" <<FPMPOOL
[${PHP_FPM_POOL_NAME}]
user = www-data
group = www-data
listen = ${FPM_SOCK}
listen.owner = www-data
listen.group = www-data
pm = dynamic
; VPS 2GB RAM dipakai bersama -- pool kecil, jangan rebutan memori dgn project lain
pm.max_children = 5
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
php_admin_value[memory_limit] = 256M
FPMPOOL
    info "Pool PHP-FPM baru dibuat: ${FPM_POOL_FILE}"
fi

# reload (BUKAN restart) -- pool lain yg sedang menangani request
# project lain tidak ikut terputus.
systemctl reload "php${PHP_VERSION}-fpm" || error "Reload php${PHP_VERSION}-fpm gagal -- cek: journalctl -u php${PHP_VERSION}-fpm -n 50. Pool project lain mungkin masih jalan normal (reload gagal = config lama tetap dipakai), tapi JANGAN restart manual sebelum cek penyebabnya."
info "php${PHP_VERSION}-fpm reload OK, pool '${PHP_FPM_POOL_NAME}' aktif di ${FPM_SOCK}"

# ════════════════════════════════════════════════════════════
#  STEP 11: Nginx vhost -- file BARU, tidak pernah menimpa
# ════════════════════════════════════════════════════════════
step "STEP 11: Nginx vhost"
if [ -f "$NGINX_SITE" ]; then
    warning "${NGINX_SITE} sudah ada -- TIDAK ditimpa (mungkin sudah diedit certbot). Skip, cek manual kalau perlu ubah."
else
    cat > "$NGINX_SITE" <<NGINXCONF
server {
    listen 80;
    listen [::]:80;
    server_name ${DOMAIN};
    root ${PROJECT_DIR}/public;
    index index.php;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";
    charset utf-8;

    client_max_body_size 20M;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }
    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass unix:${FPM_SOCK};
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known).* { deny all; }
}
NGINXCONF
    ln -sf "$NGINX_SITE" "/etc/nginx/sites-enabled/${PHP_FPM_POOL_NAME}"
    info "Vhost baru dibuat: ${NGINX_SITE}"
fi

# nginx -t WAJIB lulus SEBELUM reload -- kalau gagal, berhenti di
# sini TANPA menyentuh nginx services sama sekali (config lama,
# termasuk punya project lain, tetap utuh & tetap jalan).
if ! nginx -t 2>&1; then
    error "nginx -t GAGAL -- domain.sh BERHENTI DI SINI, nginx TIDAK direload. Vhost project lain tidak terpengaruh (masih pakai config lama). Perbaiki error di atas (cek ${NGINX_SITE}), lalu jalankan ulang domain.sh."
fi
systemctl reload nginx
info "nginx -t lulus, reload OK."

step "STEP 11b: Tes HTTP (sebelum SSL)"
sleep 1
HTTP_CODE=$(curl -s -o /dev/null -w "%{http_code}" --max-time 5 "http://${DOMAIN}" || echo "000")
if [ "$HTTP_CODE" = "000" ]; then
    warning "Tidak bisa curl http://${DOMAIN} dari server ini (mungkin DNS belum propagasi atau firewall) -- lanjut ke STEP firewall/SSL, tes manual dari luar nanti."
else
    info "http://${DOMAIN} merespons HTTP ${HTTP_CODE}."
fi

# ════════════════════════════════════════════════════════════
#  STEP 12: Firewall -- cek dulu, jangan allow berulang
# ════════════════════════════════════════════════════════════
step "STEP 12: Firewall"
if command -v ufw >/dev/null 2>&1; then
    if ufw status | grep -qi "Nginx Full"; then
        info "Rule 'Nginx Full' (80/443) sudah ada."
    else
        ufw allow 'Nginx Full' >/dev/null 2>&1 || warning "Gagal menambah rule ufw -- cek manual: sudo ufw allow 'Nginx Full'"
        info "Rule 'Nginx Full' ditambahkan."
    fi
else
    warning "ufw tidak terpasang -- skip, pastikan firewall VPS (mis. provider-level) sudah izinkan port 80/443."
fi

# ════════════════════════════════════════════════════════════
#  STEP 13: SSL (Certbot) -- skip kalau sudah ada blok 443
# ════════════════════════════════════════════════════════════
step "STEP 13: SSL (Let's Encrypt)"
if grep -q "listen 443" "$NGINX_SITE" 2>/dev/null; then
    info "Vhost sudah punya blok 443 -- SSL sepertinya sudah terpasang, skip certbot."
else
    if ! command -v certbot >/dev/null 2>&1; then
        info "certbot belum ada, install dulu (additive, tidak memengaruhi service lain)..."
        apt install -y certbot python3-certbot-nginx >/dev/null 2>&1 || warning "Gagal install certbot otomatis -- pasang manual: sudo apt install certbot python3-certbot-nginx"
    fi
    if command -v certbot >/dev/null 2>&1; then
        certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos -m "$LETSENCRYPT_EMAIL" --redirect \
            || warning "Certbot gagal (biasanya karena DNS belum propagasi) -- domain tetap bisa diakses via HTTP, jalankan manual nanti: sudo certbot --nginx -d ${DOMAIN}"
    fi
fi

# ════════════════════════════════════════════════════════════
#  STEP 14: Rotasi password akun seed default -- JANGAN biarkan
#  "password" dipakai di domain publik.
# ════════════════════════════════════════════════════════════
step "STEP 14: Rotasi password akun default (keamanan wajib)"
ROTATE_OUTPUT=$(php"${PHP_VERSION}" artisan tinker --execute="
\$emails = ['superadmin@emr.app','admin@emr.app','dokter@emr.app','perawat@emr.app','apoteker@emr.app','kasir@emr.app'];
foreach (\$emails as \$email) {
    \$u = App\Models\User::where('email', \$email)->first();
    if (! \$u) continue;
    \$pass = bin2hex(random_bytes(6));
    \$u->update(['password' => \Illuminate\Support\Facades\Hash::make(\$pass)]);
    echo \$email . ' : ' . \$pass . PHP_EOL;
}
" 2>/dev/null)
echo ""
echo -e "${YELLOW}==================================================${NC}"
echo -e "${YELLOW}  PASSWORD BARU -- CATAT SEKARANG, hanya tampil sekali${NC}"
echo -e "${YELLOW}==================================================${NC}"
echo "$ROTATE_OUTPUT"
echo -e "${YELLOW}==================================================${NC}"
echo ""
warning "Password 'password' bawaan seeder SUDAH diganti di atas. Simpan baik-baik, lalu buat akun staf sungguhan lewat menu Pengaturan > User."

php"${PHP_VERSION}" artisan config:cache
systemctl reload "php${PHP_VERSION}-fpm"

# ── Ringkasan ────────────────────────────────────────────────
echo ""
echo "╔══════════════════════════════════════════════╗"
echo -e "║        ${GREEN}DOMAIN SETUP SELESAI!${NC}                     ║"
echo "╚══════════════════════════════════════════════╝"
echo ""
echo "  URL         : https://${DOMAIN}"
echo "  Direktori   : ${PROJECT_DIR}"
echo "  Database    : ${DB_NAME}"
echo "  PHP-FPM pool: ${PHP_FPM_POOL_NAME} (${FPM_SOCK})"
echo ""
echo "  Langkah berikutnya:"
echo "    1. Login pakai password baru di atas, lalu buat akun staf sungguhan."
echo "    2. sudo bash healthcheck.sh   (cek kesehatan dasar)"
echo "    3. Update berikutnya cukup: cd ${PROJECT_DIR} && sudo bash update.sh"
echo "       (PASTIKAN PROJECT_DIR/DB_NAME/DB_USER di update.sh sudah diedit sesuai domain.sh ini)"
echo ""

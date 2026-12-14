#!/bin/bash

# =============================================================
#  DOMAIN SETUP — EMR System (Laravel 12 + PHP 8.3)
#  Ganti akses aplikasi yang SUDAH LIVE dari IP:PORT ke domain+HTTPS.
#
#  TIDAK melakukan (sengaja):
#  - TIDAK clone repo baru / direktori baru -- pakai PROJECT_DIR yang
#    SUDAH ADA, kode & versi aplikasi TIDAK disentuh (tidak ada
#    composer install/npm build/migrate/seed di script ini).
#  - TIDAK membuat database baru -- .env tetap menunjuk ke database
#    yang sudah ada, datanya tidak disentuh sama sekali.
#  - TIDAK membuat PHP-FPM pool baru -- socket PHP-FPM yang sudah
#    dipakai vhost lama dideteksi otomatis & dipakai ulang persis sama.
#
#  YANG dilakukan:
#  1. Backup .env & matikan vhost Nginx IP:port yang lama (file asli
#     di sites-available TIDAK dihapus, cuma di-unlink dari
#     sites-enabled -- gampang dikembalikan kalau perlu).
#  2. Buat vhost Nginx baru berbasis domain (port 80), pakai socket
#     PHP-FPM yang SAMA dgn vhost lama.
#  3. nginx -t WAJIB lulus sebelum reload -- gagal = vhost lama
#     otomatis di-restore, nginx TIDAK direload dgn config yg rusak.
#  4. SSL via Certbot.
#  5. Update .env: APP_URL ke domain, APP_ENV=production,
#     APP_DEBUG=false (lihat alasan keamanan di README/chat).
#  6. config:cache ulang supaya .env baru terbaca -- TIDAK ada
#     migrate/seed/composer/npm.
#
#  Setelah ini, update aplikasi berikutnya cukup pakai update.sh
#  seperti biasa -- domain.sh HANYA dijalankan sekali (setup awal
#  pindah ke domain), bukan bagian dari alur update rutin.
#
#  CARA PAKAI:
#    1. Edit bagian "GANTI INI" di bawah.
#    2. sudo bash domain.sh
# =============================================================

set -euo pipefail

# ── GANTI INI — SESUAIKAN ───────────────────────────────────
DOMAIN="ungasan-medical.wirasa-solutions.com"
PROJECT_DIR="/var/www/livewire-klinik"   # direktori aplikasi yang SUDAH live
LETSENCRYPT_EMAIL="admin@wirasa-solutions.com"   # penerima notifikasi renewal SSL -- pastikan email ini benar2 dipantau
PHP_VERSION="8.3"

# Nama default yang dipakai deploy.sh -- sesuaikan kalau vhost lama
# Anda beda nama filenya.
OLD_NGINX_CONF="/etc/nginx/sites-available/emr-klinik"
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

NEW_NGINX_CONF="/etc/nginx/sites-available/${DOMAIN}"
TIMESTAMP=$(date +%Y%m%d-%H%M%S)

echo ""
echo "╔══════════════════════════════════════════════╗"
echo "║  Domain Setup — pindah ke ${DOMAIN}"
echo "╚══════════════════════════════════════════════╝"
echo ""
echo "  Direktori aplikasi : ${PROJECT_DIR}  (TIDAK akan disentuh kode/DB-nya)"
echo "  Vhost lama         : ${OLD_NGINX_CONF}  (akan dimatikan, bukan dihapus)"
echo ""

# ════════════════════════════════════════════════════════════
#  STEP 0: Pre-flight
# ════════════════════════════════════════════════════════════
step "STEP 0: Pre-flight check"

[ -f "$PROJECT_DIR/artisan" ] || error "${PROJECT_DIR}/artisan tidak ditemukan -- pastikan PROJECT_DIR di atas benar2 menunjuk ke direktori aplikasi Laravel yang sudah live."
[ -f "$PROJECT_DIR/.env" ] || error "${PROJECT_DIR}/.env tidak ditemukan -- aplikasi ini sepertinya belum pernah di-setup, domain.sh versi ini tidak cocok (lihat deploy.sh utk setup awal)."

command -v nginx >/dev/null 2>&1 || error "nginx tidak ditemukan."
command -v "php${PHP_VERSION}" >/dev/null 2>&1 || error "php${PHP_VERSION} tidak ditemukan."
systemctl is-active --quiet nginx || error "nginx tidak aktif -- cek dulu: systemctl status nginx"
systemctl is-active --quiet "php${PHP_VERSION}-fpm" || error "php${PHP_VERSION}-fpm tidak aktif -- cek dulu: systemctl status php${PHP_VERSION}-fpm"
info "Direktori aplikasi, nginx, dan php${PHP_VERSION}-fpm semua OK."

if [ ! -f "$OLD_NGINX_CONF" ]; then
    warning "${OLD_NGINX_CONF} tidak ditemukan -- kalau vhost lama Anda beda nama file, edit variabel OLD_NGINX_CONF di atas lalu jalankan ulang. Script tetap lanjut (anggap belum ada vhost IP:port yang perlu dimatikan)."
fi

step "STEP 0b: Cek DNS domain"
VPS_IP=$(curl -s --max-time 5 ifconfig.me || echo "")
DOMAIN_IP=$(dig +short "$DOMAIN" 2>/dev/null | tail -1 || echo "")
if [ -z "$VPS_IP" ] || [ -z "$DOMAIN_IP" ]; then
    warning "Tidak bisa cek DNS otomatis -- pastikan manual ${DOMAIN} sudah mengarah ke IP VPS ini sebelum STEP SSL."
elif [ "$VPS_IP" != "$DOMAIN_IP" ]; then
    warning "DNS ${DOMAIN} -> ${DOMAIN_IP}, IP VPS ini = ${VPS_IP}. Beda berarti SSL (Certbot) nanti GAGAL -- aman, HTTP tetap jalan, betulkan DNS lalu jalankan ulang domain.sh untuk SSL saja."
else
    info "DNS sudah benar: ${DOMAIN} -> ${VPS_IP}"
fi

# ════════════════════════════════════════════════════════════
#  STEP 1: Deteksi socket PHP-FPM yang SUDAH dipakai vhost lama
#  -- dipakai ulang persis sama, TIDAK membuat pool baru.
# ════════════════════════════════════════════════════════════
step "STEP 1: Deteksi socket PHP-FPM dari vhost lama"
FPM_SOCK="unix:/var/run/php/php${PHP_VERSION}-fpm.sock"   # fallback default deploy.sh
if [ -f "$OLD_NGINX_CONF" ]; then
    DETECTED=$(grep -oE 'fastcgi_pass[[:space:]]+unix:[^;]+' "$OLD_NGINX_CONF" | awk '{print $2}' || echo "")
    if [ -n "$DETECTED" ]; then
        FPM_SOCK="$DETECTED"
        info "Socket terdeteksi dari vhost lama: ${FPM_SOCK}"
    else
        warning "Tidak bisa deteksi socket dari vhost lama, pakai default: ${FPM_SOCK}"
    fi
else
    info "Vhost lama tidak ada, pakai socket default: ${FPM_SOCK}"
fi

# ════════════════════════════════════════════════════════════
#  STEP 2: Backup .env sebelum diubah
# ════════════════════════════════════════════════════════════
step "STEP 2: Backup .env"
cp "$PROJECT_DIR/.env" "$PROJECT_DIR/.env.bak-${TIMESTAMP}"
info "Backup tersimpan: ${PROJECT_DIR}/.env.bak-${TIMESTAMP}"

# ════════════════════════════════════════════════════════════
#  STEP 3: Matikan vhost IP:port lama (unlink saja, file asli di
#  sites-available TETAP ADA -- gampang di-restore kalau perlu:
#  ln -sf OLD_NGINX_CONF /etc/nginx/sites-enabled/ lalu nginx reload)
# ════════════════════════════════════════════════════════════
step "STEP 3: Matikan vhost IP:port lama"
OLD_ENABLED_LINK=""
if [ -f "$OLD_NGINX_CONF" ]; then
    for f in /etc/nginx/sites-enabled/*; do
        [ -e "$f" ] || continue
        if [ "$(readlink -f "$f" 2>/dev/null)" = "$(readlink -f "$OLD_NGINX_CONF")" ]; then
            OLD_ENABLED_LINK="$f"
            break
        fi
    done
    if [ -n "$OLD_ENABLED_LINK" ]; then
        rm -f "$OLD_ENABLED_LINK"
        info "Vhost lama dimatikan (unlink ${OLD_ENABLED_LINK}). File asli tetap ada di ${OLD_NGINX_CONF}."
    else
        info "Vhost lama sudah tidak aktif di sites-enabled, tidak ada yang perlu dimatikan."
    fi
fi

# ════════════════════════════════════════════════════════════
#  STEP 4: Vhost baru berbasis domain -- file BARU, nama unik
# ════════════════════════════════════════════════════════════
step "STEP 4: Buat vhost domain baru"
if [ -f "$NEW_NGINX_CONF" ]; then
    warning "${NEW_NGINX_CONF} sudah ada -- TIDAK ditimpa (mungkin sudah diedit Certbot dari run sebelumnya). Skip pembuatan, lanjut ke validasi."
else
    cat > "$NEW_NGINX_CONF" <<NGINXCONF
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
        fastcgi_pass ${FPM_SOCK};
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known).* { deny all; }
}
NGINXCONF
    info "Vhost baru dibuat: ${NEW_NGINX_CONF}"
fi
ln -sf "$NEW_NGINX_CONF" "/etc/nginx/sites-enabled/${DOMAIN}"

# nginx -t WAJIB lulus. Kalau gagal: restore vhost lama supaya
# aplikasi tetap bisa diakses (via IP:port) selagi error dibetulkan,
# baru exit.
if ! nginx -t 2>&1; then
    warning "nginx -t GAGAL -- mengembalikan vhost lama supaya aplikasi tetap bisa diakses."
    rm -f "/etc/nginx/sites-enabled/${DOMAIN}"
    if [ -n "$OLD_ENABLED_LINK" ]; then
        ln -sf "$OLD_NGINX_CONF" "$OLD_ENABLED_LINK"
        nginx -t && systemctl reload nginx
        info "Vhost lama berhasil dikembalikan, aplikasi tetap bisa diakses seperti semula."
    fi
    error "Perbaiki error nginx -t di atas (cek ${NEW_NGINX_CONF}), lalu jalankan ulang domain.sh."
fi
systemctl reload nginx
info "nginx -t lulus, reload OK. Akses IP:port lama sudah TIDAK aktif."

step "STEP 4b: Tes HTTP (sebelum SSL)"
sleep 1
HTTP_CODE=$(curl -s -o /dev/null -w "%{http_code}" --max-time 5 "http://${DOMAIN}" || echo "000")
if [ "$HTTP_CODE" = "000" ]; then
    warning "Tidak bisa curl http://${DOMAIN} dari server ini (mungkin DNS belum propagasi) -- lanjut ke SSL, tes manual dari luar nanti."
else
    info "http://${DOMAIN} merespons HTTP ${HTTP_CODE}."
fi

# ════════════════════════════════════════════════════════════
#  STEP 5: Firewall
# ════════════════════════════════════════════════════════════
step "STEP 5: Firewall"
if command -v ufw >/dev/null 2>&1; then
    if ufw status | grep -qi "Nginx Full"; then
        info "Rule 'Nginx Full' (80/443) sudah ada."
    else
        ufw allow 'Nginx Full' >/dev/null 2>&1 || warning "Gagal menambah rule ufw -- cek manual: sudo ufw allow 'Nginx Full'"
        info "Rule 'Nginx Full' ditambahkan."
    fi
else
    warning "ufw tidak terpasang -- pastikan firewall VPS (mis. provider-level) sudah izinkan port 80/443."
fi

# ════════════════════════════════════════════════════════════
#  STEP 6: SSL (Certbot)
# ════════════════════════════════════════════════════════════
step "STEP 6: SSL (Let's Encrypt)"
if grep -q "listen 443" "$NEW_NGINX_CONF" 2>/dev/null; then
    info "Vhost sudah punya blok 443 -- SSL sepertinya sudah terpasang, skip certbot."
else
    if ! command -v certbot >/dev/null 2>&1; then
        info "certbot belum ada, install dulu..."
        apt install -y certbot python3-certbot-nginx >/dev/null 2>&1 || warning "Gagal install certbot otomatis -- pasang manual: sudo apt install certbot python3-certbot-nginx"
    fi
    if command -v certbot >/dev/null 2>&1; then
        certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos -m "$LETSENCRYPT_EMAIL" --redirect \
            || warning "Certbot gagal (biasanya DNS belum propagasi) -- domain tetap bisa diakses via HTTP, jalankan manual nanti: sudo certbot --nginx -d ${DOMAIN}"
    fi
fi

# ════════════════════════════════════════════════════════════
#  STEP 7: Update .env -- HANYA config, TIDAK ada migrate/seed/
#  composer/npm, database & versi aplikasi tidak disentuh.
# ════════════════════════════════════════════════════════════
step "STEP 7: Update .env (APP_URL, APP_ENV, APP_DEBUG)"
cd "$PROJECT_DIR"
sed -i "s|APP_URL=.*|APP_URL=https://${DOMAIN}|" .env
sed -i "s|APP_ENV=.*|APP_ENV=production|" .env
sed -i "s|APP_DEBUG=.*|APP_DEBUG=false|" .env
if grep -q "^SESSION_SECURE_COOKIE=" .env; then
    sed -i "s|^SESSION_SECURE_COOKIE=.*|SESSION_SECURE_COOKIE=true|" .env
else
    echo "SESSION_SECURE_COOKIE=true" >> .env
fi
info "APP_URL -> https://${DOMAIN}"
info "APP_ENV=production, APP_DEBUG=false (WAJIB utk domain publik -- lihat catatan di awal file ini)."
info "SESSION_SECURE_COOKIE=true (cookie sesi cuma lewat HTTPS)."

step "STEP 8: Rebuild config cache (TIDAK ada migrate/seed)"
php"${PHP_VERSION}" artisan config:clear
php"${PHP_VERSION}" artisan config:cache
systemctl reload "php${PHP_VERSION}-fpm"
info "Config cache diperbarui, php${PHP_VERSION}-fpm direload (bukan restart)."

# ── Ringkasan ────────────────────────────────────────────────
echo ""
echo "╔══════════════════════════════════════════════╗"
echo -e "║        ${GREEN}DOMAIN SETUP SELESAI!${NC}                     ║"
echo "╚══════════════════════════════════════════════╝"
echo ""
echo "  URL baru    : https://${DOMAIN}"
echo "  Direktori   : ${PROJECT_DIR}  (kode & database TIDAK diubah)"
echo "  Backup .env : ${PROJECT_DIR}/.env.bak-${TIMESTAMP}"
echo ""
echo "  Akses IP:port LAMA sudah TIDAK aktif (vhost di-unlink, file"
echo "  aslinya masih ada di ${OLD_NGINX_CONF} kalau perlu dikembalikan:"
echo "    sudo ln -sf ${OLD_NGINX_CONF} /etc/nginx/sites-enabled/"
echo "    sudo nginx -t && sudo systemctl reload nginx"
echo ""
echo "  Langkah berikutnya:"
echo "    1. Buka https://${DOMAIN} di browser, pastikan login & data lama masih utuh."
echo "    2. Update aplikasi berikutnya cukup: cd ${PROJECT_DIR} && sudo bash update.sh"
echo "       (domain.sh ini TIDAK perlu dijalankan lagi untuk update rutin)."
echo ""

#!/bin/bash

# =============================================================
#  DOMAIN SETUP — EMR System (Laravel 12 + PHP 8.3)
#  Ganti akses aplikasi yang SUDAH LIVE dari IP:PORT ke domain+HTTPS,
#  via REVERSE PROXY -- vhost lama (emr-klinik, port APP_PORT) TIDAK
#  disentuh/dimatikan sama sekali, cuma ditambah "pintu depan" baru.
#
#  Arsitektur akhir:
#    https://DOMAIN -> Cloudflare (DNS only utk sekarang) -> Nginx
#    (vhost baru, port 80/443) -> proxy_pass -> 127.0.0.1:APP_PORT
#    (vhost emr-klinik yang SUDAH ADA, TIDAK diubah)
#
#  PENTING -- jalankan "sudo bash update.sh" DULU sebelum script ini,
#  supaya perbaikan Trusted Proxy di bootstrap/app.php sudah tertarik
#  ke server. Tanpa itu, Laravel akan mengira SEMUA request datang
#  dari 127.0.0.1 lewat HTTP (bukan IP pengunjung asli lewat HTTPS) --
#  log aktivitas bisa salah catat IP, dan deteksi HTTPS bisa keliru.
#
#  TIDAK melakukan (sengaja):
#  - TIDAK menyentuh/mematikan vhost emr-klinik yang sudah live --
#    cuma menambah vhost BARU yang meneruskan traffic ke situ.
#  - TIDAK membuat database baru, TIDAK composer install/npm build/
#    migrate/seed -- kode & data aplikasi SAMA SEKALI tidak disentuh
#    oleh script ini sendiri (lihat update.sh utk urusan kode).
#  - TIDAK menutup port APP_PORT di firewall -- sengaja dibiarkan
#    terbuka sbg jalur akses cadangan (lihat rollback_domain.sh),
#    ditutup belakangan setelah domain terbukti stabil.
#
#  YANG dilakukan:
#  1. Backup .env.
#  2. Vhost Nginx baru berbasis domain (port 80), proxy_pass ke
#     127.0.0.1:APP_PORT. nginx -t WAJIB lulus sebelum reload --
#     gagal = vhost baru dihapus lagi, vhost lama tidak pernah
#     tersentuh sama sekali sepanjang proses ini.
#  3. SSL via Certbot.
#  4. Update .env: APP_URL ke domain, APP_ENV=production,
#     APP_DEBUG=false. SESSION_SECURE_COOKIE SENGAJA tidak dipaksa
#     true (dibiarkan auto per-request) -- lihat catatan di STEP 4,
#     karena IP:APP_PORT (HTTP) sengaja masih jadi jalur cadangan.
#  5. config:cache ulang -- TIDAK ada migrate/seed/composer/npm.
#
#  CARA PAKAI:
#    1. sudo bash update.sh   (tarik perbaikan Trusted Proxy dulu)
#    2. Edit bagian "GANTI INI" di bawah.
#    3. sudo bash domain.sh
# =============================================================

set -euo pipefail

# ── GANTI INI — SESUAIKAN ───────────────────────────────────
DOMAIN="ungasan-medical.wirasa-solutions.com"
PROJECT_DIR="/var/www/livewire-klinik"   # direktori aplikasi yang SUDAH live
APP_PORT="8080"                          # port vhost emr-klinik yang sudah ada
LETSENCRYPT_EMAIL="admin@wirasa-solutions.com"   # penerima notifikasi renewal SSL -- pastikan email ini benar2 dipantau
PHP_VERSION="8.3"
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
echo "║  Domain Setup (reverse proxy) — ${DOMAIN}"
echo "╚══════════════════════════════════════════════╝"
echo ""
echo "  Target         : https://${DOMAIN} -> Nginx -> 127.0.0.1:${APP_PORT}"
echo "  Vhost lama     : TIDAK disentuh/dimatikan sama sekali"
echo ""

# ════════════════════════════════════════════════════════════
#  STEP 0: Pre-flight
# ════════════════════════════════════════════════════════════
step "STEP 0: Pre-flight check"

[ -f "$PROJECT_DIR/artisan" ] || error "${PROJECT_DIR}/artisan tidak ditemukan -- pastikan PROJECT_DIR di atas benar2 menunjuk ke direktori aplikasi Laravel yang sudah live."
[ -f "$PROJECT_DIR/.env" ] || error "${PROJECT_DIR}/.env tidak ditemukan."

command -v nginx >/dev/null 2>&1 || error "nginx tidak ditemukan."
command -v "php${PHP_VERSION}" >/dev/null 2>&1 || error "php${PHP_VERSION} tidak ditemukan."
systemctl is-active --quiet nginx || error "nginx tidak aktif -- cek dulu: systemctl status nginx"
systemctl is-active --quiet "php${PHP_VERSION}-fpm" || error "php${PHP_VERSION}-fpm tidak aktif -- cek dulu: systemctl status php${PHP_VERSION}-fpm"
info "nginx & php${PHP_VERSION}-fpm aktif."

APP_HTTP_CODE=$(curl -s -o /dev/null -w "%{http_code}" --max-time 5 "http://127.0.0.1:${APP_PORT}/" || echo "000")
if [ "$APP_HTTP_CODE" = "000" ]; then
    error "http://127.0.0.1:${APP_PORT}/ tidak merespons -- vhost emr-klinik yang sudah live sepertinya bermasalah. BUKAN dampak dari domain.sh (belum ada perubahan apa pun) -- cek dulu: systemctl status nginx, curl -v http://127.0.0.1:${APP_PORT}/"
fi
info "http://127.0.0.1:${APP_PORT}/ merespons HTTP ${APP_HTTP_CODE} (app lama sehat, siap jadi target reverse proxy)."

if ! grep -q "trustProxies" "$PROJECT_DIR/bootstrap/app.php" 2>/dev/null; then
    warning "bootstrap/app.php belum punya trustProxies() -- jalankan 'sudo bash update.sh' DULU sebelum lanjut, supaya Laravel baca IP/HTTPS pengunjung asli dgn benar lewat reverse proxy ini. Script tetap lanjut (bukan fatal), tapi log aktivitas bisa salah catat IP sampai update.sh dijalankan."
else
    info "bootstrap/app.php sudah punya trustProxies() -- Trusted Proxy fix sudah ter-deploy."
fi

step "STEP 0b: Cek DNS domain"
VPS_IP=$(curl -s --max-time 5 ifconfig.me || echo "")
DOMAIN_IP=$(dig +short "$DOMAIN" 2>/dev/null | tail -1 || echo "")
if [ -z "$VPS_IP" ] || [ -z "$DOMAIN_IP" ]; then
    warning "Tidak bisa cek DNS otomatis -- pastikan manual ${DOMAIN} sudah mengarah ke IP VPS ini (DNS only/abu-abu di Cloudflare) sebelum STEP SSL."
elif [ "$VPS_IP" != "$DOMAIN_IP" ]; then
    warning "DNS ${DOMAIN} -> ${DOMAIN_IP}, IP VPS ini = ${VPS_IP}. Beda berarti SSL (Certbot) nanti GAGAL -- aman, HTTP tetap jalan, betulkan DNS (pastikan proxy status 'DNS only' di Cloudflare) lalu jalankan ulang domain.sh utk SSL saja."
else
    info "DNS sudah benar: ${DOMAIN} -> ${VPS_IP}"
fi

# ════════════════════════════════════════════════════════════
#  STEP 1: Backup .env
# ════════════════════════════════════════════════════════════
step "STEP 1: Backup .env"
cp "$PROJECT_DIR/.env" "$PROJECT_DIR/.env.bak-${TIMESTAMP}"
info "Backup tersimpan: ${PROJECT_DIR}/.env.bak-${TIMESTAMP}"

# ════════════════════════════════════════════════════════════
#  STEP 2: Vhost Nginx baru -- reverse proxy, vhost lama TIDAK
#  disentuh sama sekali (tidak ada unlink/matikan apa pun).
# ════════════════════════════════════════════════════════════
step "STEP 2: Buat vhost domain baru (reverse proxy)"
if [ -f "$NEW_NGINX_CONF" ]; then
    warning "${NEW_NGINX_CONF} sudah ada -- TIDAK ditimpa (mungkin sudah diedit Certbot dari run sebelumnya). Skip pembuatan, lanjut ke validasi."
else
    cat > "$NEW_NGINX_CONF" <<NGINXCONF
server {
    listen 80;
    listen [::]:80;
    server_name ${DOMAIN};

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    client_max_body_size 20M;

    location / {
        proxy_pass http://127.0.0.1:${APP_PORT};
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host \$host;
    }
}
NGINXCONF
    info "Vhost baru dibuat: ${NEW_NGINX_CONF}"
fi
ln -sf "$NEW_NGINX_CONF" "/etc/nginx/sites-enabled/${DOMAIN}"

# nginx -t WAJIB lulus. Kalau gagal: vhost BARU dihapus lagi -- vhost
# emr-klinik lama TIDAK PERNAH disentuh sepanjang proses ini, jadi
# tidak ada apa pun yang perlu di-restore.
if ! nginx -t 2>&1; then
    warning "nginx -t GAGAL -- vhost baru dihapus lagi. Vhost emr-klinik lama tidak pernah disentuh, aplikasi tetap jalan normal di http://<IP>:${APP_PORT}/."
    rm -f "/etc/nginx/sites-enabled/${DOMAIN}"
    error "Perbaiki error nginx -t di atas (cek ${NEW_NGINX_CONF}), lalu jalankan ulang domain.sh."
fi
systemctl reload nginx
info "nginx -t lulus, reload OK."

step "STEP 2b: Tes HTTP lewat domain (sebelum SSL)"
sleep 1
HTTP_CODE=$(curl -s -o /dev/null -w "%{http_code}" --max-time 5 "http://${DOMAIN}" || echo "000")
if [ "$HTTP_CODE" = "000" ]; then
    warning "Tidak bisa curl http://${DOMAIN} dari server ini (mungkin DNS belum propagasi) -- lanjut ke SSL, tes manual dari luar nanti."
else
    info "http://${DOMAIN} merespons HTTP ${HTTP_CODE} (lewat reverse proxy)."
fi

# ════════════════════════════════════════════════════════════
#  STEP 3: SSL (Certbot)
# ════════════════════════════════════════════════════════════
step "STEP 3: SSL (Let's Encrypt)"
if grep -q "listen 443" "$NEW_NGINX_CONF" 2>/dev/null; then
    info "Vhost sudah punya blok 443 -- SSL sepertinya sudah terpasang, skip certbot."
else
    if ! command -v certbot >/dev/null 2>&1; then
        info "certbot belum ada, install dulu..."
        apt install -y certbot python3-certbot-nginx >/dev/null 2>&1 || warning "Gagal install certbot otomatis -- pasang manual: sudo apt install certbot python3-certbot-nginx"
    fi
    if command -v certbot >/dev/null 2>&1; then
        certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos -m "$LETSENCRYPT_EMAIL" --redirect \
            || warning "Certbot gagal (biasanya DNS belum propagasi, atau proxy status di Cloudflare belum 'DNS only') -- domain tetap bisa diakses via HTTP, jalankan manual nanti: sudo certbot --nginx -d ${DOMAIN}"
    fi
fi

# ════════════════════════════════════════════════════════════
#  STEP 4: Update .env -- HANYA config, TIDAK ada migrate/seed/
#  composer/npm, database & versi aplikasi tidak disentuh.
# ════════════════════════════════════════════════════════════
step "STEP 4: Update .env (APP_URL, APP_ENV, APP_DEBUG)"
cd "$PROJECT_DIR"
sed -i "s|APP_URL=.*|APP_URL=https://${DOMAIN}|" .env
sed -i "s|APP_ENV=.*|APP_ENV=production|" .env
sed -i "s|APP_DEBUG=.*|APP_DEBUG=false|" .env
# SESSION_SECURE_COOKIE SENGAJA TIDAK dipaksa true di sini. .env ini
# dipakai bersama oleh DUA jalur akses sekaligus (domain HTTPS, DAN
# IP:APP_PORT via HTTP yang sengaja dibiarkan terbuka sbg cadangan --
# lihat STEP 2/"TIDAK melakukan" di atas). Kalau dipaksa true, cookie
# sesi dapat atribut Secure -> browser MENOLAK kirim/simpan cookie itu
# lewat HTTP biasa -> login via IP:APP_PORT langsung 419 PAGE EXPIRED
# (CSRF/session tidak pernah nyambung), padahal login via domain HTTPS
# baik2 saja. Dibiarkan TIDAK di-set (null) di .env supaya Laravel
# auto-deteksi per-request (lihat config/session.php: 'secure' =>
# env('SESSION_SECURE_COOKIE'), dan vendor/symfony/http-foundation/
# Cookie.php: secure null = ikut skema request saat itu) -- otomatis
# benar utk HTTPS lewat domain MAUPUN HTTP lewat IP:APP_PORT, dan tetap
# benar nanti kalau IP:APP_PORT sudah ditutup (semua request lewat
# proxy akan terdeteksi HTTPS lewat trustProxies + X-Forwarded-Proto).
sed -i "/^SESSION_SECURE_COOKIE=/d" .env
info "APP_URL -> https://${DOMAIN}"
info "APP_ENV=production, APP_DEBUG=false (WAJIB utk domain publik -- lihat catatan di awal file ini)."
info "SESSION_SECURE_COOKIE dibiarkan tidak di-set (auto per-request) -- supaya login via IP:${APP_PORT} (HTTP, jalur cadangan) tidak kena 419."

step "STEP 5: Publish aset Livewire (hindari 404 livewire.min.js)"
# Livewire default-nya mendaftarkan URL asetnya lewat ROUTE PHP yang
# path-nya beda tergantung APP_DEBUG saat route didaftarkan
# (/livewire/livewire.js kalau true, /livewire/livewire.min.js kalau
# false -- lihat vendor/livewire/livewire/src/Mechanisms/FrontendAssets/
# FrontendAssets.php), dan pendaftaran itu ikut ke-cache oleh
# route:cache. Begitu APP_DEBUG berubah di STEP 4, route LAMA (cache)
# bisa tidak sinkron dgn path yg diminta browser (baca APP_DEBUG
# TERBARU) -- 404 di browser (pernah kejadian). Publish aset sbg file
# statis (public/vendor/livewire/) menghilangkan ketergantungan ini
# SAMA SEKALI -- Livewire otomatis pakai file statis itu begitu
# manifest.json-nya ada, apa pun isi route cache-nya. --force aman
# dipakai ulang (livewire:publish sudah pakai --force secara internal).
php"${PHP_VERSION}" artisan livewire:publish --assets
chown -R www-data:www-data "$PROJECT_DIR/public/vendor" 2>/dev/null || true
info "Aset Livewire dipublish ke public/vendor/livewire/."

step "STEP 6: Rebuild cache (TIDAK ada migrate/seed)"
php"${PHP_VERSION}" artisan config:clear
php"${PHP_VERSION}" artisan route:clear
php"${PHP_VERSION}" artisan view:clear
php"${PHP_VERSION}" artisan event:clear
php"${PHP_VERSION}" artisan config:cache
php"${PHP_VERSION}" artisan route:cache
php"${PHP_VERSION}" artisan view:cache
php"${PHP_VERSION}" artisan event:cache
systemctl reload "php${PHP_VERSION}-fpm"
info "Config/route/view/event cache diperbarui, php${PHP_VERSION}-fpm direload (bukan restart)."

# ── Ringkasan ────────────────────────────────────────────────
echo ""
echo "╔══════════════════════════════════════════════╗"
echo -e "║        ${GREEN}DOMAIN SETUP SELESAI!${NC}                     ║"
echo "╚══════════════════════════════════════════════╝"
echo ""
echo "  URL baru    : https://${DOMAIN}"
echo "  Arsitektur  : Nginx (domain) -> proxy_pass -> 127.0.0.1:${APP_PORT} (vhost lama, tidak diubah)"
echo "  Backup .env : ${PROJECT_DIR}/.env.bak-${TIMESTAMP}"
echo ""
echo "  Akses http://<IP>:${APP_PORT}/ MASIH AKTIF (sengaja tidak ditutup,"
echo "  jalur cadangan). Kalau perlu rollback penuh -- jalankan:"
echo "    sudo bash rollback_domain.sh"
echo ""
echo "  Langkah berikutnya:"
echo "    1. Buka https://${DOMAIN} di browser, pastikan login & data lama masih utuh."
echo "    2. Setelah stabil beberapa hari, boleh tutup akses publik ke port"
echo "       ${APP_PORT}: sudo ufw delete allow ${APP_PORT}"
echo "    3. Kalau rencananya proxy Cloudflare diaktifkan (oranye) nanti,"
echo "       pastikan dulu mode SSL/TLS di Cloudflare = Full atau Full (strict)."
echo ""

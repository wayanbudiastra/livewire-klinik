#!/bin/bash

# =============================================================
#  ROLLBACK DOMAIN SETUP — kembalikan akses ke IP:PORT lama
#  Pasangan dari domain.sh -- jalankan ini kalau setelah pindah
#  ke domain ada yang tidak beres dan Anda mau kembali dulu ke
#  http://43.157.243.77:8080/ selagi masalah dicari.
#
#  TIDAK menyentuh kode aplikasi atau database -- murni
#  mengembalikan vhost Nginx & .env ke kondisi sebelum domain.sh
#  dijalankan.
#
#  CARA PAKAI:
#    sudo bash rollback_domain.sh
# =============================================================

set -euo pipefail

# ── GANTI INI — HARUS SAMA PERSIS DENGAN domain.sh ──────────
DOMAIN="ungasan-medical.wirasa-solutions.com"
PROJECT_DIR="/var/www/livewire-klinik"
OLD_NGINX_CONF="/etc/nginx/sites-available/emr-klinik"
OLD_URL="http://43.157.243.77:8080"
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

[ "$(id -u)" -eq 0 ] || error "Jalankan dengan sudo: sudo bash rollback_domain.sh"

echo ""
echo "╔══════════════════════════════════════════════╗"
echo "║  Rollback — kembali ke ${OLD_URL}"
echo "╚══════════════════════════════════════════════╝"
echo ""

# ════════════════════════════════════════════════════════════
#  STEP 0: Pre-flight
# ════════════════════════════════════════════════════════════
step "STEP 0: Pre-flight check"
[ -f "$OLD_NGINX_CONF" ] || error "${OLD_NGINX_CONF} tidak ditemukan -- tanpa file ini rollback vhost tidak bisa otomatis. Vhost lama mungkin sudah terlanjur dihapus manual (domain.sh sendiri TIDAK PERNAH menghapusnya, cuma unlink) -- cek manual isi /etc/nginx/sites-available/."
[ -f "$PROJECT_DIR/.env" ] || error "${PROJECT_DIR}/.env tidak ditemukan."
command -v nginx >/dev/null 2>&1 || error "nginx tidak ditemukan."
info "Vhost lama & direktori aplikasi ditemukan."

# ════════════════════════════════════════════════════════════
#  STEP 1: Cari backup .env paling baru dari domain.sh
# ════════════════════════════════════════════════════════════
step "STEP 1: Cari backup .env"
ENV_BACKUP=$(ls -t "$PROJECT_DIR"/.env.bak-* 2>/dev/null | head -1 || echo "")
if [ -z "$ENV_BACKUP" ]; then
    warning "Tidak ada file .env.bak-* di ${PROJECT_DIR} -- berarti domain.sh belum pernah dijalankan di direktori ini, ATAU backup-nya sudah dihapus manual. .env TIDAK akan disentuh otomatis -- lanjut rollback vhost Nginx saja."
else
    info "Backup ditemukan: ${ENV_BACKUP}"
fi

# ════════════════════════════════════════════════════════════
#  STEP 2: Matikan vhost domain, aktifkan lagi vhost IP:port lama
# ════════════════════════════════════════════════════════════
step "STEP 2: Kembalikan vhost Nginx"
NEW_LINK="/etc/nginx/sites-enabled/${DOMAIN}"
if [ -e "$NEW_LINK" ] || [ -L "$NEW_LINK" ]; then
    rm -f "$NEW_LINK"
    info "Vhost domain (${DOMAIN}) dimatikan."
else
    info "Vhost domain sudah tidak aktif, tidak ada yang perlu dimatikan."
fi

ln -sf "$OLD_NGINX_CONF" "/etc/nginx/sites-enabled/$(basename "$OLD_NGINX_CONF")"
info "Vhost lama diaktifkan kembali: ${OLD_NGINX_CONF}"

# nginx -t WAJIB lulus sebelum reload. Ini vhost yang SUDAH PERNAH
# jalan normal sebelum domain.sh -- kalau sampai gagal di sini,
# kemungkinan ada perubahan lain di luar domain.sh/rollback ini,
# JANGAN paksa reload, nginx yang sedang berjalan tetap aman
# memakai config lama (reload belum terjadi).
if ! nginx -t 2>&1; then
    error "nginx -t GAGAL -- nginx TIDAK direload (config lama yg sedang berjalan tetap aman/utuh). Cek error di atas secara manual sebelum mencoba lagi."
fi
systemctl reload nginx
info "nginx -t lulus, reload OK."

# ════════════════════════════════════════════════════════════
#  STEP 3: Kembalikan .env (kalau ada backup)
# ════════════════════════════════════════════════════════════
step "STEP 3: Kembalikan .env"
if [ -n "$ENV_BACKUP" ]; then
    TIMESTAMP=$(date +%Y%m%d-%H%M%S)
    cp "$PROJECT_DIR/.env" "$PROJECT_DIR/.env.sebelum-rollback-${TIMESTAMP}"
    info "State .env saat ini (sebelum rollback) disimpan: .env.sebelum-rollback-${TIMESTAMP} (jaga2 kalau ternyata perlu dilihat lagi)."

    cp "$ENV_BACKUP" "$PROJECT_DIR/.env"
    info ".env dikembalikan dari ${ENV_BACKUP} (APP_URL, APP_ENV, APP_DEBUG kembali ke nilai sebelum domain.sh)."

    cd "$PROJECT_DIR"
    php"${PHP_VERSION}" artisan config:clear
    php"${PHP_VERSION}" artisan config:cache
    systemctl reload "php${PHP_VERSION}-fpm"
    info "Config cache dibangun ulang, php${PHP_VERSION}-fpm reload."
else
    warning ".env TIDAK dikembalikan (tidak ada backup ditemukan) -- APP_URL/APP_ENV/APP_DEBUG mungkin masih menunjuk ke domain. Cek manual kalau perlu."
fi

# ════════════════════════════════════════════════════════════
#  STEP 4: Tes akses IP:port lama
# ════════════════════════════════════════════════════════════
step "STEP 4: Tes akses ${OLD_URL}"
sleep 1
HTTP_CODE=$(curl -s -o /dev/null -w "%{http_code}" --max-time 5 "$OLD_URL" || echo "000")
if [ "$HTTP_CODE" = "000" ]; then
    warning "Tidak bisa curl ${OLD_URL} dari server ini -- cek manual dari browser/luar server."
else
    info "${OLD_URL} merespons HTTP ${HTTP_CODE}."
fi

echo ""
echo "╔══════════════════════════════════════════════╗"
echo -e "║        ${GREEN}ROLLBACK SELESAI${NC}                           ║"
echo "╚══════════════════════════════════════════════╝"
echo ""
echo "  Akses lama  : ${OLD_URL}"
echo "  Vhost domain (${DOMAIN}) sudah dimatikan (file aslinya tetap"
echo "  ada di /etc/nginx/sites-available/${DOMAIN} kalau mau dicoba lagi)."
echo ""
echo "  Catatan: sertifikat SSL (kalau sempat terpasang Certbot) TIDAK"
echo "  dihapus -- tidak mengganggu akses via IP:port, aman dibiarkan"
echo "  sampai Anda siap mencoba pindah domain lagi."
echo ""

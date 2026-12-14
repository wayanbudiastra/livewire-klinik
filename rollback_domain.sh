#!/bin/bash

# =============================================================
#  ROLLBACK DOMAIN SETUP — kembalikan akses ke IP:PORT lama
#  Pasangan dari domain.sh (arsitektur reverse proxy) -- jalankan
#  ini kalau setelah pindah ke domain ada yang tidak beres dan Anda
#  mau kembali dulu ke http://43.157.243.77:8080/ selagi masalah
#  dicari.
#
#  Catatan: domain.sh TIDAK PERNAH mematikan/mengubah vhost lama
#  (emr-klinik) -- jadi rollback ini cuma perlu (1) matikan vhost
#  domain yang baru, dan (2) kembalikan .env. Vhost lama tidak perlu
#  "dikembalikan" karena memang tidak pernah disentuh/mati.
#
#  TIDAK menyentuh kode aplikasi atau database.
#
#  CARA PAKAI:
#    sudo bash rollback_domain.sh
# =============================================================

set -euo pipefail

# ── GANTI INI — HARUS SAMA PERSIS DENGAN domain.sh ──────────
DOMAIN="ungasan-medical.wirasa-solutions.com"
PROJECT_DIR="/var/www/livewire-klinik"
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
echo "  Vhost emr-klinik lama TIDAK pernah disentuh domain.sh --"
echo "  rollback ini cuma mematikan vhost domain baru + kembalikan .env."
echo ""

# ════════════════════════════════════════════════════════════
#  STEP 0: Pre-flight
# ════════════════════════════════════════════════════════════
step "STEP 0: Pre-flight check"
[ -f "$PROJECT_DIR/.env" ] || error "${PROJECT_DIR}/.env tidak ditemukan."
command -v nginx >/dev/null 2>&1 || error "nginx tidak ditemukan."
info "Direktori aplikasi ditemukan."

# ════════════════════════════════════════════════════════════
#  STEP 1: Cari backup .env paling baru dari domain.sh
# ════════════════════════════════════════════════════════════
step "STEP 1: Cari backup .env"
ENV_BACKUP=$(ls -t "$PROJECT_DIR"/.env.bak-* 2>/dev/null | head -1 || echo "")
if [ -z "$ENV_BACKUP" ]; then
    warning "Tidak ada file .env.bak-* di ${PROJECT_DIR} -- berarti domain.sh belum pernah dijalankan di direktori ini, ATAU backup-nya sudah dihapus manual. .env TIDAK akan disentuh otomatis -- lanjut matikan vhost domain saja."
else
    info "Backup ditemukan: ${ENV_BACKUP}"
fi

# ════════════════════════════════════════════════════════════
#  STEP 2: Matikan vhost domain baru. Vhost lama (emr-klinik) TIDAK
#  perlu di-apa-apakan -- dia memang tidak pernah berhenti/diubah.
# ════════════════════════════════════════════════════════════
step "STEP 2: Matikan vhost domain"
NEW_LINK="/etc/nginx/sites-enabled/${DOMAIN}"
if [ -e "$NEW_LINK" ] || [ -L "$NEW_LINK" ]; then
    rm -f "$NEW_LINK"
    info "Vhost domain (${DOMAIN}) dimatikan. File aslinya tetap ada di /etc/nginx/sites-available/${DOMAIN} kalau mau dicoba lagi nanti."

    if ! nginx -t 2>&1; then
        error "nginx -t GAGAL setelah vhost domain dimatikan -- ini seharusnya tidak terjadi (menghapus satu vhost tidak akan membuat config invalid). Cek manual, JANGAN reload dulu."
    fi
    systemctl reload nginx
    info "nginx reload OK."
else
    info "Vhost domain sudah tidak aktif, tidak ada yang perlu dimatikan."
fi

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
echo ""
echo "  Catatan: sertifikat SSL (kalau sempat terpasang Certbot) TIDAK"
echo "  dihapus -- tidak mengganggu akses via IP:port, aman dibiarkan"
echo "  sampai Anda siap mencoba pindah domain lagi."
echo ""

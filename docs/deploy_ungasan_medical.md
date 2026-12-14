# Setup Production: ungasan-medical.wirasa-solutions.com

Panduan ini untuk menambahkan Livewire Klinik ke VPS yang **sudah punya
project lain live di production** (2 vCPU / 2GB RAM, dipakai bersama).
Beda dari mode "Full Deploy" di `deploy.sh` (yang menginstall PHP/Nginx/
MySQL dari nol dan memakai `http://IP:PORT`): panduan ini mengasumsikan
PHP 8.3, Nginx, MySQL, Composer, dan Node.js **sudah terpasang** dari
setup project sebelumnya, dan aplikasi diakses lewat domain asli +
HTTPS, bukan IP + port kustom.

Status saat dokumen ini ditulis (14 Desember 2026):
- DNS `ungasan-medical.wirasa-solutions.com` **sudah** diarahkan (A
  record) ke IP VPS oleh pemilik repo.
- VPS sudah punya project lain live -- **jangan jalankan** mode Full
  Deploy `deploy.sh` tanpa modifikasi (akan mencoba reinstall Nginx/
  MySQL dan menimpa konfigurasi Nginx `server_name` berbasis IP yang
  bisa bentrok dengan vhost project lain).

---

## 0. Sebelum mulai -- cek dulu di VPS

```bash
# Konfirmasi service yang dibutuhkan sudah ada (project lain sudah pakai ini)
nginx -v
php8.3 -v
mysql --version
composer --version
node -v
certbot --version || echo "certbot BELUM ada, install di langkah 4"

# Konfirmasi DNS sudah benar-benar mengarah ke VPS ini
curl -s ifconfig.me   # catat IP VPS ini
dig +short ungasan-medical.wirasa-solutions.com   # harus sama dgn IP di atas
```

Kalau salah satu dari PHP/Nginx/MySQL/Composer/Node belum ada, baru
pakai bagian terkait dari `deploy.sh` (lihat komentar `STEP 2`-`STEP 5`
di file itu) untuk menginstallnya -- **jangan jalankan `deploy.sh` tanpa
argumen** (mode Full Deploy) di VPS yang sudah ada project lain.

---

## 1. Pilih nama unik -- JANGAN pakai default `deploy.sh`

`deploy.sh`/`update.sh` punya nilai default `DB_NAME="emr_db"`,
`DB_USER="emr_user"` yang disebut "SESUAIKAN INI" di komentarnya.
Karena VPS ini dipakai bersama, pakai nama yang jelas identitasnya
supaya tidak membingungkan/bentrok dengan project lain:

| Variabel | Nilai disarankan |
|---|---|
| `PROJECT_DIR` | `/var/www/ungasan-medical` |
| `DB_NAME` | `ungasan_medical_db` |
| `DB_USER` | `ungasan_medical_user` |
| `DB_PASS` | *generate baru, jangan pakai contoh di file* |

Edit nilai ini di **bagian atas** `deploy.sh` dan `update.sh` sebelum
dipakai (baris `SERVER_IP`, `PORT`, `PROJECT_DIR`, `DB_NAME`, `DB_USER`,
`DB_PASS` di `deploy.sh`; `PROJECT_DIR`, `DB_NAME`, `DB_USER` di
`update.sh`). `PORT`/`ADMINER_PORT` di `deploy.sh` tidak lagi relevan
untuk setup berbasis domain ini -- diabaikan, lihat §3.

---

## 2. Clone & siapkan aplikasi

```bash
sudo mkdir -p /var/www/ungasan-medical
cd /var/www
sudo git clone https://github.com/wayanbudiastra/livewire-klinik.git ungasan-medical
cd ungasan-medical

sudo php8.3 $(which composer) install --no-dev --optimize-autoloader --no-interaction
cp .env.example .env
sudo php8.3 artisan key:generate
```

Edit `.env` (nilai yang WAJIB beda dari `.env.example`/mode demo IP):

```env
APP_NAME="EMR Ungasan Medical"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://ungasan-medical.wirasa-solutions.com
APP_TIMEZONE=Asia/Makassar

LOG_CHANNEL=daily
LOG_LEVEL=error

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true

CACHE_STORE=database

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=ungasan_medical_db
DB_USERNAME=ungasan_medical_user
DB_PASSWORD=<password kuat yang baru digenerate>
```

Catatan nilai di atas:
- `APP_DEBUG=false` **wajib** -- domain publik dengan HTTPS berarti
  siapa saja di internet bisa mengakses; `APP_DEBUG=true` membocorkan
  stack trace, path server, dan isi `.env` kalau terjadi error.
- `SESSION_SECURE_COOKIE=true` -- cookie sesi hanya dikirim lewat
  HTTPS, aman karena domain ini akan selalu HTTPS (lihat §4).
- `LOG_LEVEL=error` -- supaya `storage/logs` tidak membengkak di VPS
  2GB RAM; `debug` cocok untuk lokal, bukan production.

Buat database & user MySQL (root MySQL VPS sudah ada dari project
sebelumnya, jadi **jangan** jalankan `setup_mysql()` dari `deploy.sh`
yang akan membuat ulang user admin/Adminer):

```bash
sudo mysql -u root -e "
    CREATE DATABASE IF NOT EXISTS \`ungasan_medical_db\`
        CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE USER IF NOT EXISTS 'ungasan_medical_user'@'127.0.0.1'
        IDENTIFIED BY '<password sama dgn di .env>';
    CREATE USER IF NOT EXISTS 'ungasan_medical_user'@'localhost'
        IDENTIFIED BY '<password sama dgn di .env>';
    GRANT ALL PRIVILEGES ON \`ungasan_medical_db\`.* TO 'ungasan_medical_user'@'127.0.0.1';
    GRANT ALL PRIVILEGES ON \`ungasan_medical_db\`.* TO 'ungasan_medical_user'@'localhost';
    FLUSH PRIVILEGES;
"
```

Migrasi, seed, dan build:

```bash
cd /var/www/ungasan-medical
sudo php8.3 artisan migrate --force
sudo php8.3 artisan db:seed --force
sudo bash icd10_setup_awal.sh    # SATU KALI SAJA -- lihat komentar di file itu

sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache
sudo php8.3 artisan storage:link

sudo npm install --silent && sudo npm run build

sudo php8.3 artisan config:cache
sudo php8.3 artisan route:cache
sudo php8.3 artisan view:cache
sudo php8.3 artisan event:cache
```

---

## 3. Nginx -- vhost baru berbasis domain (bukan IP:port)

Buat file **baru**, jangan timpa vhost project lain:

```nginx
# /etc/nginx/sites-available/ungasan-medical
server {
    listen 80;
    listen [::]:80;
    server_name ungasan-medical.wirasa-solutions.com;
    root /var/www/ungasan-medical/public;
    index index.php;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";
    charset utf-8;

    client_max_body_size 20M;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }
    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known).* { deny all; }
}
```

```bash
sudo ln -sf /etc/nginx/sites-available/ungasan-medical /etc/nginx/sites-enabled/
sudo nginx -t      # WAJIB lulus dulu -- kalau gagal, cek vhost project lain tidak ikut rusak
sudo systemctl reload nginx
```

Tes dulu **sebelum** pasang SSL (harus dapat halaman login, bukan 502/404):

```bash
curl -I http://ungasan-medical.wirasa-solutions.com
```

Kalau yang muncul malah halaman project lain: berarti ada vhost project
lain dengan `server_name _;` (catch-all) atau urutan file yang menang
lebih dulu -- cek `/etc/nginx/sites-enabled/` project lain, pastikan
tidak ada yang catch-all di port 80 sebelum vhost ini.

---

## 4. SSL (Let's Encrypt / Certbot)

```bash
# kalau belum ada dari setup project sebelumnya:
sudo apt install -y certbot python3-certbot-nginx

sudo certbot --nginx -d ungasan-medical.wirasa-solutions.com
```

Certbot otomatis menambah blok `listen 443 ssl` + redirect 80->443 ke
file vhost yang sama. Certbot juga otomatis memasang renewal timer
(`systemctl list-timers | grep certbot`) -- tidak perlu cron manual.

Setelah SSL aktif, `curl -I https://ungasan-medical.wirasa-solutions.com`
harus memberi `HTTP/2 200` atau redirect ke halaman login, bukan error
sertifikat.

---

## 5. Firewall

```bash
sudo ufw status            # cek dulu, jangan ufw allow berulang kalau sudah ada
sudo ufw allow 'Nginx Full'   # kalau belum ada rule 80/443 dari project sebelumnya
```

**Jangan** buka port Adminer (8081 di `deploy.sh`) ke publik untuk
setup ini -- kalau butuh database manager, batasi lewat SSH tunnel
(`ssh -L 8081:127.0.0.1:8081 user@vps` lalu buka `localhost:8081` di
laptop) atau firewall per-IP, bukan expose ke internet.

---

## 6. WAJIB sebelum dipakai staf sungguhan

`DatabaseSeeder` membuat 6 akun dengan **password yang sama persis**
(`password`) untuk semua role: `superadmin@emr.app`, `admin@emr.app`,
`dokter@emr.app`, `perawat@emr.app`, `apoteker@emr.app`,
`kasir@emr.app`. Ini cukup untuk demo/testing lokal, **tidak boleh**
dibiarkan di domain publik:

1. Login sebagai `superadmin@emr.app` / `password`.
2. Ganti password akun itu dulu (menu profil/pengaturan user).
3. Buat akun staf sungguhan dengan role yang sesuai lewat menu
   Pengaturan > User, lalu **nonaktifkan atau ganti password** kelima
   akun contoh lainnya (jangan dihapus kalau ada data yang sudah
   tertaut ke `user_id`-nya, cukup set `is_active=false` + ganti
   password acak).

---

## 7. Verifikasi akhir

```bash
cd /var/www/ungasan-medical
sudo bash healthcheck.sh
```

Lalu buka `https://ungasan-medical.wirasa-solutions.com` di browser,
pastikan login berhasil dan tidak ada warning sertifikat.

---

## 8. Backup

`deploy.sh` punya fungsi `setup_backup()` untuk backup harian via cron
-- tapi itu dipanggil otomatis dari mode `--only-db`/Full Deploy yang
TIDAK kita pakai di sini. Pasang manual kalau mau fungsi yang sama:

```bash
sudo bash deploy.sh --backup
```

(Pastikan `DB_NAME`/`DB_USER`/`DB_PASS` di bagian atas `deploy.sh` sudah
diedit ke nilai `ungasan_medical_*` sesuai §1 sebelum menjalankan ini,
supaya backup menyasar database yang benar.)

Ingat: backup ini tersimpan di server yang sama. Salin juga ke luar
server (mis. `rclone`/`rsync` ke storage lain) secara berkala --
`deploy.sh` sudah memperingatkan hal ini juga.

---

## 9. Update berikutnya

Setelah setup awal ini selesai, update rutin pakai `update.sh` seperti
biasa (`PROJECT_DIR`/`DB_NAME`/`DB_USER` di bagian atas file itu harus
sudah diedit sesuai §1):

```bash
cd /var/www/ungasan-medical
sudo bash update.sh
```

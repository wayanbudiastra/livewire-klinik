# PRD: Alat Tes Koneksi SATUSEHAT (Next.js, Repo Terpisah)

**Nama proyek:** satusehat-koneksi-test (nama sementara, bebas diganti)
**Status:** DRAFT — perancangan, belum dikoding
**Tanggal:** 1 Desember 2026
**Repo:** terpisah dari `livewire-klinik`, dideploy ke Vercel
**Pemicu:** menu SatuSehat di `livewire-klinik` yang dijalankan dari VPS terus menerima `HTTP 429`/`401` yang tidak konsisten saat tes koneksi ke SATUSEHAT, termasuk dengan kredensial RS yang sudah terbukti valid di tempat lain. Perlu alat independen untuk menguji apakah penyebabnya jaringan/IP VPS, bukan kredensial atau kode aplikasi.

---

## 1. Ringkasan Eksekutif

Aplikasi kecil, satu halaman, yang hanya melakukan satu hal: mengirim request OAuth2 `client_credentials` ke endpoint SATUSEHAT (sandbox atau production) dan menampilkan hasil mentahnya apa adanya — kode HTTP, body respons, header yang relevan, dan IP keluar yang dipakai saat request dikirim.

Tujuannya murni diagnostik: membandingkan hasil tes dari jaringan Vercel (IP data center berbeda dari VPS yang bermasalah) dengan hasil dari VPS, untuk mempersempit apakah `429`/`401` yang dialami disebabkan oleh:

- IP/jaringan asal request, atau
- kredensial, atau
- sesuatu di kode aplikasi `livewire-klinik`.

Alat ini **bukan** pengganti menu SatuSehat di `livewire-klinik` dan **tidak** menyimpan data apa pun secara permanen.

---

## 2. Latar Belakang dan Masalah

### 2.1 Kondisi saat ini

Di `livewire-klinik` (lihat [docs/resep_kasir.md](resep_kasir.md) untuk gaya dokumen serupa), menu **Pengaturan > SatuSehat** sudah bisa menyimpan konfigurasi dan mengirim tes koneksi lewat [`ConfigSatuSehat::testKoneksi()`](../app/Livewire/Pengaturan/ConfigSatuSehat.php) dan [`SatuSehatIhsService`](../app/Services/SatuSehat/SatuSehatIhsService.php). Alur OAuth-nya sudah diverifikasi benar (client_credentials via Basic Auth, sesuai pola standar SATUSEHAT).

Gejala yang terjadi di VPS production:

1. Tes koneksi sandbox/production bergantian memberi `429 Too Many Requests` dan `401 invalid_client` untuk kredensial dan payload yang **identik**, dalam rentang waktu singkat.
2. Kredensial RS lain yang **terbukti valid** (sudah pernah berhasil kirim data sandbox dari tempat lain) tetap menerima `429` saat dicoba dari VPS yang sama.
3. Tidak ditemukan proses lain di VPS (cron, queue worker, aplikasi lain) yang memanggil endpoint SATUSEHAT secara bersamaan.

Pola ini (kredensial valid tetap gagal, hasil tidak konsisten `429`/`401` untuk payload sama) mengarah ke dugaan bahwa penyebabnya ada di **IP/jaringan VPS**, bukan di kredensial atau kode `livewire-klinik`. Belum ada cara memverifikasi dugaan itu dari jaringan lain secara independen.

### 2.2 Masalah yang ingin diselesaikan

Butuh alat yang berjalan dari **infrastruktur yang berbeda total** (Vercel, bukan VPS ini) untuk:

- mengirim request OAuth yang sama persis ke SATUSEHAT,
- menunjukkan IP keluar yang dipakai,
- menunjukkan hasil mentah (status code + body + header) tanpa diproses/disaring aplikasi,

sehingga hasilnya bisa dibandingkan apel-ke-apel dengan hasil dari VPS.

---

## 3. Tujuan

### 3.1 Tujuan utama

1. Mengirim request `client_credentials` ke endpoint OAuth SATUSEHAT (sandbox dan production) dari server Vercel.
2. Menampilkan hasil mentah: kode HTTP, body respons JSON, header respons yang relevan (termasuk header rate-limit jika ada), waktu tempuh request.
3. Menampilkan IP keluar (egress IP) yang dipakai Vercel saat mengirim request, untuk dibandingkan dengan IP VPS.
4. Tidak menyimpan kredensial di mana pun — tidak di database, tidak di log, tidak di environment variable yang persisten per pengguna (kredensial diinput ulang setiap sesi tes).
5. Bisa diakses lewat browser biasa, tanpa perlu login, karena ini alat internal sementara untuk diagnostik — tapi dengan proteksi dasar (lihat §9).

### 3.2 Tujuan non-fungsional

- Deploy sekali klik ke Vercel dari repo terpisah.
- Tidak membutuhkan database.
- Tidak membutuhkan autentikasi kompleks — cukup proteksi akses dasar.
- Kode sekecil mungkin: satu halaman, satu API route.
- Tidak mengirim data pasien atau data medis apa pun — ini murni tes koneksi OAuth, tidak pernah memanggil endpoint FHIR (`Patient`, `Practitioner`, dst).

---

## 4. Di Luar Ruang Lingkup

1. Mengirim/membaca resource FHIR (Patient, Practitioner, Encounter, dst) — hanya OAuth token.
2. Menyimpan histori tes ke database.
3. Multi-user, role, atau permission.
4. Mengganti atau menggantikan menu SatuSehat di `livewire-klinik` — aplikasi itu tetap jalan apa adanya.
5. Automasi/scheduler yang mengetes berkala (justru berisiko memperparah rate limit).
6. Mengirim data ke pihak ketiga selain SATUSEHAT itu sendiri.

---

## 5. Arsitektur dan Teknologi

```text
Browser (Anda)
      │
      ▼
Next.js App Router (Vercel)
      │
      ├── Halaman (Client Component): form input + tampilan hasil
      │
      └── API Route (Server, Node.js runtime — BUKAN Edge):
             │
             ▼
          fetch() → SATUSEHAT OAuth endpoint
             │
             ▼
          Kembalikan status, body, header, IP egress, latency
```

### Keputusan arsitektur

| Keputusan | Pilihan | Alasan |
|---|---|---|
| Framework | Next.js (App Router) | Sesuai permintaan, mudah deploy ke Vercel. |
| Tempat eksekusi request OAuth | **API Route di server (Node.js runtime)** | Kredensial tidak boleh dikirim dari browser langsung ke SATUSEHAT (CORS kemungkinan juga diblokir, dan Client Secret tidak boleh terlihat di DevTools browser). |
| Runtime: Node.js vs Edge | **Node.js serverless function**, bukan Edge Function | Edge Function Vercel berjalan di banyak Point of Presence (PoP) global dengan IP yang bisa berbeda-beda per request — sulit dipakai untuk diagnosis IP yang konsisten. Node.js serverless function berjalan di region tertentu (bisa dipilih eksplisit), sehingga IP keluarnya lebih dapat diprediksi untuk satu region. |
| Region Vercel | Pilih satu region eksplisit (`vercel.json` → `regions`), mis. `sin1` (Singapura) — terdekat dengan Indonesia | Konsistensi IP dan latency lebih relevan secara geografis dengan SATUSEHAT. |
| Database | Tidak ada | Tidak ada state yang perlu disimpan. |
| Autentikasi halaman | Basic proteksi (lihat §9) | Alat ini membuka form yang menerima Client Secret — tidak boleh benar-benar publik tanpa proteksi apa pun. |

---

## 6. Alur Pengguna

```text
1. Buka halaman (URL Vercel)
2. Pilih environment: Sandbox atau Production
3. Isi Organization ID (opsional, hanya untuk catatan di layar, tidak dikirim ke OAuth)
4. Isi Client ID
5. Isi Client Secret
6. Klik "Tes Koneksi"
7. Halaman menampilkan:
   - Status: Berhasil / Gagal
   - Kode HTTP mentah
   - Body respons (format JSON ditampilkan apa adanya)
   - Header respons relevan (jika SATUSEHAT mengirim header rate-limit, retry-after, dst)
   - IP egress yang dipakai Vercel saat request ini
   - Waktu request (timestamp) dan durasi (ms)
8. Hasil ditampilkan di layar SAJA — tidak tersimpan, hilang saat refresh halaman
```

Tidak ada tombol "simpan", tidak ada riwayat. Setiap refresh halaman = form kosong lagi.

---

## 7. Desain API Route (Server-Side)

### 7.1 Endpoint

```text
POST /api/test-koneksi
```

### 7.2 Request body (dikirim dari form, lewat HTTPS Vercel otomatis)

```json
{
  "environment": "sandbox" | "production",
  "clientId": "string",
  "clientSecret": "string"
}
```

### 7.3 Proses di server

1. Validasi input dasar: `environment` harus salah satu dari dua nilai, `clientId`/`clientSecret` tidak boleh kosong.
2. Tentukan `authUrl` berdasarkan environment:
   - sandbox: `https://api-satusehat-stg.dto.kemkes.go.id/oauth2/v1/accesstoken`
   - production: `https://api-satusehat.kemkes.go.id/oauth2/v1/accesstoken`

   (Sama persis dengan konstanta `ConfigSatuSehat::AUTH_URL` di `livewire-klinik` — supaya hasil tes benar-benar sebanding.)
3. Catat waktu mulai (`performance.now()` atau `Date.now()`).
4. Kirim request:
   ```text
   POST {authUrl}?grant_type=client_credentials
   Header: Authorization: Basic base64(clientId:clientSecret)
   Header: Content-Type: application/x-www-form-urlencoded
   Body: grant_type=client_credentials
   ```
5. Catat waktu selesai → hitung durasi.
6. Ambil IP egress dengan memanggil layanan IP-echo independen **sebelum atau sesudah** request SATUSEHAT (mis. `https://api.ipify.org?format=json`) dari fungsi server yang sama, supaya IP yang ditampilkan adalah IP yang benar-benar dipakai saat itu.
7. Susun hasil, kembalikan ke browser sebagai JSON.
8. **Tidak pernah** menulis `clientSecret` ke `console.log`, ke file, atau ke response — secret hanya dipakai sekali untuk membentuk header Basic Auth lalu dibuang dari memori function setelah response dikirim (tidak ada langkah tambahan yang perlu menyimpannya).

### 7.4 Bentuk response API (ke browser)

```json
{
  "requestedAt": "2026-12-01T09:12:03.000Z",
  "durationMs": 842,
  "environment": "sandbox",
  "authUrl": "https://api-satusehat-stg.dto.kemkes.go.id/oauth2/v1/accesstoken",
  "egressIp": "xx.xx.xx.xx",
  "httpStatus": 429,
  "ok": false,
  "responseHeaders": {
    "retry-after": "...",
    "x-ratelimit-remaining": "...",
    "content-type": "application/json"
  },
  "responseBody": { "...": "apa adanya dari SATUSEHAT, termasuk field fault/error jika ada" }
}
```

Field `clientId`/`clientSecret` **tidak pernah** diikutsertakan dalam response ini.

### 7.5 Penanganan error

| Kasus | Penanganan |
|---|---|
| `fetch` ke SATUSEHAT gagal total (timeout, DNS, dst) | Tangkap exception, kembalikan `httpStatus: null`, `ok: false`, `responseBody: { error: "connection_failed", detail: "<pesan error jaringan>" }` |
| SATUSEHAT membalas non-JSON | Tampilkan body sebagai teks mentah di field `responseBodyRaw` |
| Input tidak lengkap | Balas `400` dari API route sendiri, pesan jelas, sebelum sempat menghubungi SATUSEHAT |
| Gagal ambil IP egress (layanan ipify down) | Tetap lanjutkan tes SATUSEHAT, isi `egressIp: null` dengan catatan "tidak dapat diambil" — jangan sampai kegagalan cek IP menggagalkan tes utama |

---

## 8. Desain UI

Satu halaman (`app/page.tsx`), sederhana:

```text
┌─────────────────────────────────────────────┐
│  Tes Koneksi SATUSEHAT (Diagnostik)          │
│  Alat sementara — tidak menyimpan data apa pun│
├─────────────────────────────────────────────┤
│  Environment:  ( ) Sandbox   ( ) Production  │
│                                               │
│  Organization ID (catatan saja): [________]  │
│  Client ID:                      [________]  │
│  Client Secret:                  [________]  │
│                                               │
│  [ Tes Koneksi ]                             │
├─────────────────────────────────────────────┤
│  HASIL                                       │
│  Waktu   : 2026-12-01 09:12:03               │
│  Durasi  : 842 ms                            │
│  IP keluar (Vercel): xx.xx.xx.xx             │
│  Auth URL : https://api-satusehat-stg...     │
│  Status  : 429 Too Many Requests             │
│                                               │
│  Header respons:                             │
│  { ...raw json... }                          │
│                                               │
│  Body respons:                               │
│  { ...raw json... }                          │
└─────────────────────────────────────────────┘
```

Catatan desain:

- Field Client Secret pakai `type="password"` dengan toggle lihat/sembunyikan (pola sama seperti di `livewire-klinik`).
- Tombol "Tes Koneksi" disabled selama request berjalan (`isLoading`), mencegah klik ganda yang memperparah rate limit.
- Beri jeda minimal di UI: setelah satu tes selesai, tombol tetap disabled beberapa detik (mis. 3 detik) sebelum bisa diklik lagi — supaya alat diagnostik ini sendiri tidak menambah beban ke rate limiter SATUSEHAT.
- Tampilkan peringatan statis di bagian atas halaman: *"Alat ini hanya untuk diagnostik jaringan. Jangan uji berulang kali dalam waktu singkat — setiap klik adalah request nyata ke server SATUSEHAT."*

---

## 9. Keamanan dan Privasi Kredensial

Ini bagian paling penting karena alat ini menangani Client Secret sungguhan.

1. **Tidak ada database, tidak ada penyimpanan apa pun.** Kredensial hanya hidup di memori selama satu request HTTP, lalu hilang.
2. **Tidak ada logging kredensial.** Tidak boleh ada `console.log` yang mencetak `clientSecret` atau `clientId` di server. Vercel mencatat log function ke dashboard mereka — kalau secret sempat tercetak ke log, itu bocor ke log provider pihak ketiga (Vercel), jadi ini aturan keras, bukan saran.
3. **Proteksi akses halaman.** Karena ini menangani Client Secret organisasi (RS), halaman tidak boleh benar-benar terbuka untuk siapa pun yang menemukan URL-nya. Pilihan, urutan dari paling sederhana:
   - **Vercel Password Protection** (fitur bawaan Vercel untuk proyek, tersedia di beberapa paket) — paling simpel, tidak perlu kode tambahan.
   - Atau: satu environment variable `ACCESS_CODE` di Vercel, dicek sederhana sebelum form bisa dipakai (bukan sistem login penuh, cukup satu kode akses yang dibagikan manual).
   - **Jangan** publikasikan URL alat ini di tempat umum (README publik, media sosial, dst).
4. **HTTPS otomatis.** Vercel menyediakan HTTPS secara default — tidak perlu konfigurasi tambahan, tapi perlu dipastikan tidak ada redirect ke HTTP di konfigurasi domain custom (kalau dipakai).
5. **Repo terpisah, jangan commit kredensial.** Pastikan tidak ada `.env` berisi Client ID/Secret sungguhan yang ter-commit ke repo Git ini. Kredensial hanya diisi lewat form saat pakai, bukan lewat environment variable permanen.
6. **Setelah selesai dipakai untuk diagnosis, pertimbangkan hapus deployment ini** dari Vercel (atau minimal cabut proteksi akses dan nonaktifkan), karena ini alat sementara, bukan aplikasi yang perlu hidup selamanya.

---

## 10. Observability / Diagnostic Output

Supaya hasil tes benar-benar berguna untuk dibandingkan dengan hasil VPS, setiap tes harus menampilkan (bukan hanya menyimpan di log Vercel — tapi **di layar**, supaya bisa langsung difoto/disalin):

- Waktu persis request (untuk dicocokkan dengan waktu tes di VPS, jika ingin dibandingkan berdekatan).
- IP egress Vercel.
- Region Vercel yang menjalankan function (`process.env.VERCEL_REGION`).
- Kode HTTP mentah dari SATUSEHAT.
- Seluruh body respons SATUSEHAT apa adanya (termasuk field `fault`/`error_description` jika SATUSEHAT memberi pesan error terstruktur seperti pada `livewire-klinik`).
- Header respons yang kemungkinan mengandung info rate limit (`retry-after`, header apa pun berawalan `x-ratelimit-*`, atau header lain yang SATUSEHAT kirim — tampilkan semua header respons, jangan difilter, supaya tidak ada info yang terlewat saat diagnosis).

---

## 11. Deployment ke Vercel

### 11.1 Struktur proyek (ringkas)

```text
satusehat-koneksi-test/
├── app/
│   ├── page.tsx                  # form + tampilan hasil (client component)
│   └── api/
│       └── test-koneksi/
│           └── route.ts          # API route (server, Node.js runtime)
├── vercel.json                   # pin region
├── package.json
└── README.md                     # catatan: alat sementara, cara pakai, cara cabut akses
```

### 11.2 `vercel.json` (konsep, bukan kode final)

Menentukan:
- runtime Node.js untuk API route (bukan Edge),
- region eksplisit (mis. `sin1`).

### 11.3 Langkah deploy (ringkas)

1. Push repo ke GitHub (repo baru, terpisah dari `livewire-klinik`).
2. Import project ke Vercel dari repo tersebut.
3. Set proteksi akses (lihat §9.3) di pengaturan proyek Vercel sebelum deployment pertama jadi publik.
4. Deploy.
5. Catat IP egress yang muncul saat tes pertama — bandingkan dengan IP publik VPS (`curl ifconfig.me` di VPS) untuk memastikan keduanya benar-benar berbeda jaringan.

---

## 12. Rencana Pengujian (Apa yang Ingin Dibuktikan)

Setelah alat ini jadi, urutan pengujian yang disarankan:

| # | Tes | Yang dibandingkan |
|---|---|---|
| 1 | Tes koneksi sandbox dari Vercel, pakai kredensial RS yang **terbukti valid** | Jika berhasil (`200` + `access_token`) → masalah di VPS (IP/jaringan), bukan di kredensial atau kode. Jika tetap `429`/`401` → kemungkinan rate limit SATUSEHAT memang sedang ketat secara global, atau kredensial itu sendiri bermasalah untuk environment ini. |
| 2 | Tes koneksi production dari Vercel, pakai kredensial yang sama yang dicoba di VPS | Bandingkan kode HTTP dan isi respons dengan yang didapat di VPS pada waktu berdekatan. |
| 3 | Ulangi tes #1 sekali lagi setelah jeda 10–15 menit | Memastikan hasil konsisten, bukan kebetulan satu kali. |
| 4 | Bandingkan IP egress Vercel dengan IP publik VPS | Pastikan keduanya benar-benar beda — kalau ternyata sama (misal karena proxy/NAT tertentu), kesimpulan IP perlu ditinjau ulang. |

### Kriteria kesimpulan

- **Vercel berhasil, VPS gagal (kredensial sama)** → kuat mengarah ke masalah IP/jaringan VPS. Langkah lanjut: hubungi dukungan SATUSEHAT dengan menyertakan IP VPS, minta dicek status blokir/limit untuk IP tersebut.
- **Vercel juga gagal dengan kredensial yang terbukti valid** → mengarah ke rate limit SATUSEHAT yang sedang ketat secara global/Infra mereka, bukan spesifik ke VPS. Tunggu lebih lama, atau eskalasi ke dukungan SATUSEHAT dengan bukti dari dua jaringan berbeda yang sama-sama gagal.
- **Vercel gagal dengan pesan `invalid_client` yang konsisten (bukan 429)** → mengarah balik ke masalah kredensial/status aplikasi di dashboard SATUSEHAT, bukan jaringan.

---

## 13. Risiko dan Mitigasi

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Client Secret RS tersebar lewat screenshot/chat saat berbagi hasil tes | Kebocoran kredensial sensitif | Field secret selalu tersembunyi (`type="password"`) secara default; ingatkan untuk tidak screenshot saat secret sedang "ditampilkan" |
| Halaman diagnostik ditemukan pihak luar tanpa proteksi | Orang luar bisa mencoba kredensial siapa pun lewat alat ini | Wajib aktifkan proteksi akses Vercel (§9.3) sebelum dipakai |
| Tes berulang memperparah rate limit SATUSEHAT | Memperpanjang masa pembatasan untuk semua kredensial yang diuji | Jeda otomatis di UI antar klik; batasi jumlah percobaan manual oleh pemakai |
| Hasil tes disalahartikan sebagai "pasti IP yang salah" padahal rate limit SATUSEHAT memang sedang global | Kesimpulan diagnosis keliru | Ikuti matriks kesimpulan di §12, uji dari kedua arah (Vercel dan VPS) sebelum menyimpulkan |
| Vercel Edge Network memakai IP yang berubah-ubah jika salah pilih runtime | Hasil IP tidak konsisten, diagnosis tidak valid | Pastikan pakai Node.js serverless runtime dengan region dipin (§5), bukan Edge Function |
| Alat ini dibiarkan hidup lama setelah tidak dipakai | Potensi disalahgunakan di kemudian hari | Cabut proteksi/hapus deployment setelah diagnosis selesai (§9.6) |

---

## 14. Tahapan Implementasi

### Tahap 0 — Persetujuan rencana (dokumen ini)
- [ ] Setuju runtime Node.js (bukan Edge) dan region dipin.
- [ ] Setuju mekanisme proteksi akses (Vercel Password Protection vs kode akses sendiri).
- [ ] Setuju bahwa tidak ada data yang disimpan permanen.

### Tahap 1 — Setup proyek Next.js
- Inisialisasi repo baru, App Router, TypeScript.
- Konfigurasi `vercel.json` (region + runtime).

### Tahap 2 — API Route
- Implementasi `POST /api/test-koneksi` sesuai §7.
- Tambah pengambilan IP egress (panggil layanan IP-echo eksternal).
- Pastikan tidak ada logging kredensial di mana pun.

### Tahap 3 — Halaman UI
- Form input (environment, Organization ID, Client ID, Client Secret).
- Tampilan hasil mentah sesuai §8 dan §10.
- Jeda antar klik, disable saat loading.

### Tahap 4 — Proteksi akses
- Aktifkan Vercel Password Protection, atau implementasi kode akses sederhana.
- Verifikasi halaman tidak bisa diakses tanpa proteksi tersebut.

### Tahap 5 — Deploy & uji manual
- Deploy ke Vercel.
- Jalankan rencana pengujian §12 dengan kredensial RS yang terbukti valid.
- Catat hasil (screenshot/salin teks) untuk dibandingkan dengan hasil VPS.

### Tahap 6 — Tindak lanjut
- Simpulkan berdasarkan matriks §12.
- Kalau mengarah ke masalah IP VPS: siapkan laporan ke dukungan SATUSEHAT (sertakan IP VPS, waktu-waktu percobaan, kode HTTP yang diterima).
- Setelah diagnosis selesai: cabut proteksi/hapus deployment Vercel sesuai §9.6.

---

## 15. Kriteria Selesai

- [ ] Bisa mengirim tes OAuth sandbox dan production dari Vercel.
- [ ] Hasil mentah (status, body, header, IP egress, durasi) tampil di layar.
- [ ] Tidak ada kredensial yang tersimpan di database, file, atau log server.
- [ ] Halaman tidak bisa diakses tanpa proteksi akses.
- [ ] Minimal satu perbandingan hasil Vercel vs VPS sudah dilakukan dan dicatat kesimpulannya (mengarah ke §12).

---

**Dokumen ini adalah rencana (PRD) untuk proyek terpisah di luar `livewire-klinik`. Tidak ada kode yang dibuat berdasarkan dokumen ini sampai ada persetujuan eksplisit untuk mulai implementasi.**

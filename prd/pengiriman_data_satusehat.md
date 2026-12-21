# Pengiriman Data SATUSEHAT — Encounter & Condition (Tahapan & Desain Teknis)

| | |
|---|---|
| **Status** | Tahap 1–4 selesai di kode (fondasi, builder, client/service, queue & pemicu). **Tahap 4:** job `KirimEncounterJob`, `KirimConditionJob`, `SelesaikanEncounterJob`; pemicu saat selesai, revisi SOAP, dan batal; saklar `kirim_otomatis` default OFF; IHS juga ditulis ke `satusehat_ids`. **Belum:** pemindahan `ihs_id` lama ke `satusehat_ids` (opsional, karena pengambilan IHS ulang sudah menulis ke sana), pemisahan Organization ID per environment, pembatalan otomatis (ditandai untuk koreksi manual), dan tahap 5 (halaman & tombol kirim ulang). Belum ada yang terkirim ke production.
| **Tanggal** | 17 Desember 2026 |
| **Acuan** | `prd/Persiapan Integrasi SATUSEHAT — Encounter & Condition.md` (dokumen persiapan), `prd/setup_ihs_satusehat.md` (IHS lookup yang sudah jalan) |
| **Lingkup** | Tahap 1: kirim **Encounter** (kunjungan rawat jalan) dan **Condition** (diagnosa ICD-10) ke SATUSEHAT, lewat halaman **SatuSehat → Pengiriman Data** |

---

## 1. Ringkasan

Halaman **SatuSehat → Pengiriman Data** sudah ada di menu tetapi masih berupa placeholder *coming-soon* (`routes/web.php`, route `satusehat.pengiriman`). Dokumen ini merencanakan isi halaman tersebut beserta mesin pengiriman di belakangnya.

Prinsip utama:
1. **Prasyarat IHS dulu.** Encounter tidak dikirim kalau pasien atau dokter belum punya IHS ID. Kondisi ini ditandai `blocked_master`, bukan dikirim setengah-setengah.
2. **Semua pengiriman lewat queue**, tidak di dalam request user (sesuai `CLAUDE.md` §7).
3. **Idempoten.** Kalau `satusehat_encounter_id` sudah ada, operasi berikutnya adalah PUT, bukan POST baru.
4. **Sandbox dulu.** Produksi hanya dipakai setelah skenario uji lolos dan ada persetujuan eksplisit dari pemilik klinik.
5. **Data pasien tidak masuk log** dalam bentuk utuh (`CLAUDE.md` §5). Ini berlaku untuk log pengiriman juga (lihat §9, pertanyaan 2).

## 2. Kondisi saat ini (hasil pengecekan kode, 17 Des 2026)

| Aspek | Kondisi | Catatan |
|---|---|---|
| Halaman Pengiriman Data | Placeholder `coming-soon` | Route `satusehat.pengiriman`, middleware `permission:pengaturan.satusehat` |
| IHS Pasien/Dokter/Perawat | **Sudah jalan** | `SatuSehatIhsService`, token sudah di-cache (commit `c23907a`) |
| Organization ID | Ada | `config_satusehat.organization_id` |
| Kredensial sandbox & production | Ada | `config_satusehat` (tabel DB, bukan `.env`) |
| Queue | **Belum dipakai** | Tidak ada satu pun class `ShouldQueue`. `.env` lokal `QUEUE_CONNECTION=sync`, `.env.example` = `database`. Tabel `jobs` & `failed_jobs` sudah ada |
| Status kunjungan | `menunggu` → `dalam_pemeriksaan` → `selesai` / `dibatalkan` | Transisi di `KunjunganService` (baris 253 untuk panggil, 297 untuk selesai) |
| Waktu panggil | `kunjungan.waktu_panggil` | Sudah ada |
| Waktu selesai | **Belum ada** | Perlu kolom baru (`completed_at`) |
| Diagnosa SOAP | Kolom JSON `soap_note.icd_codes` berisi `kode`, `nama`, `is_primary` | **Bukan** tabel terpisah |
| Status SOAP final & revisi | Ada (`is_final`, `finalized_at`, `revision_count`, dll.) | Revisi diagnosa setelah final harus memicu PUT Condition |
| Master ICD-10 | Tabel `icd10` (kolom `kode`, `nama_en`, `nama_id`) | Bukan `icd10_codes` seperti di PRD persiapan |
| Location per poli | **Belum ada** | Perlu kolom `poli.satusehat_location_id` |
| Encounter/Condition ID | **Belum ada** | Perlu kolom/tabel baru |

## 3. Koreksi terhadap dokumen persiapan

Dokumen persiapan memakai nama tabel generik. Pemetaannya ke aplikasi ini:

| Di dokumen persiapan | Di aplikasi ini | Keterangan |
|---|---|---|
| `patients` | `pasien` | `ihs_id`, `ihs_status` sudah ada (PRD persiapan menyebut `satusehat_ihs`) |
| `doctors` | `dokter` | `nik`, `ihs_id` sudah ada |
| `polikliniks` | `poli` | Perlu kolom `satusehat_location_id` |
| `hospital_profiles` | `config_satusehat` + `klinik` | Org ID ada di `config_satusehat` |
| `registrations` | `kunjungan` | Nomor registrasi = `nomor_antrean` |
| `medical_record_diagnoses` | `soap_note.icd_codes` (JSON) | Perlu tabel baru untuk menyimpan ID Condition per diagnosa (lihat §4.2) |
| `icd10_codes` | `icd10` | Kolom `kode`, `nama_en` |

Satu hal dari dokumen persiapan yang **tidak berubah**: kode Encounter `status` dan `statusHistory` (arrived / in-progress / finished) harus diuji di sandbox sebelum dikunci. Dokumen itu sendiri mencatat ada perbedaan antara daftar R5 dan contoh yang beredar.

---

## 3a. Sandbox vs production: apa yang sama dan apa yang beda

Bentuk teknisnya sama: endpoint FHIR R4, alur OAuth2 client credentials, struktur resource, dan sistem kode terminologi. Yang berbeda adalah **data, ID, dan kuota**.

| Aspek | Sandbox (stg) | Production | Dampak ke desain |
|---|---|---|---|
| Base URL & auth URL | `api-satusehat-stg.dto.kemkes.go.id` | `api-satusehat.kemkes.go.id` | Sudah dipisah per environment di `ConfigSatuSehat` |
| Client ID & secret | Terpisah | Terpisah | Sudah dipisah (`sandbox_*` / `prod_*`) |
| **Organization ID** | Berbeda | Berbeda | **Satu kolom** `config_satusehat.organization_id` untuk kedua environment. Harus dipisah |
| **IHS ID pasien/dokter/perawat** | Berbeda | Berbeda | **Satu kolom** per entitas tanpa penanda environment. ID sandbox bisa terbawa ke production |
| Location ID | Dibuat terpisah | Dibuat terpisah | Kolom `poli.satusehat_location_id` juga perlu penanda environment |
| Isi data penduduk | Terbatas, data uji | Data riil | Terbukti hari ini: NIK pasien riil tidak ditemukan di sandbox, tapi ditemukan di production |
| Batas kuota (rate limit) | Tidak diketahui | Terbukti kena 429 (15 Des) | Pengiriman harus tetap pelan dan berhenti saat 429, di kedua environment |
| Validasi & aturan | Bisa berbeda, terutama soal status Encounter | Menjadi acuan akhir | Lulus sandbox belum berarti lulus production |

**Konsekuensi untuk tahap 1 (sebelum migration dibuat):**
1. `organization_id` dipisah menjadi `organization_id_sandbox` dan `organization_id_production`, atau disimpan sebagai pasangan per environment.
2. IHS ID dan ID Location diberi penanda environment asal (misalnya kolom `ihs_env`). Saat environment berganti, ID dari environment lain dianggap tidak valid dan tidak dipakai untuk kirim. Alternatifnya: kolom ID dipisah per environment. Lihat pertanyaan 8.
3. `kunjungan.satusehat_encounter_id` juga perlu penanda environment, karena Encounter sandbox tidak boleh dipakai sebagai acuan PUT di production.
4. Tahap 0 (uji sandbox) tetap dilakukan untuk menguji format dan alur, tapi keberhasilan di sandbox **bukan** bukti kesiapan production. Uji produksi tetap perlu dilakukan dengan data nyata yang disetujui.

## 4. Desain teknis

### 4.1 Perubahan database (migration baru, tanpa edit migration lama)

| Tabel | Perubahan | Alasan |
|---|---|---|
| `kunjungan` | `completed_at` (datetime, nullable), `satusehat_encounter_id` (varchar, nullable, index), `satusehat_status` (enum: `pending`, `sent`, `failed`, `blocked_master`, `cancelled`), `satusehat_error_msg` (text, nullable), `satusehat_sent_at` (datetime, nullable) | Encounter + statusHistory + idempotensi |
| `poli` | `satusehat_location_id` (varchar, nullable) | Location per poli (lihat §9 pertanyaan 3) |
| `satusehat_conditions` (baru) | `id`, `kunjungan_id`, `soap_note_id`, `kode_icd10`, `nama_diagnosis`, `is_primary`, `rank`, `satusehat_condition_id` (nullable), `satusehat_status`, `satusehat_error_msg`, `dikirim_pada`, timestamps; index `(kunjungan_id, kode_icd10)` | Satu baris = satu Condition. Tidak bisa disimpan di JSON `icd_codes` karena perlu melacak ID balikan & status per diagnosa |
| `satusehat_logs` (baru) | `id`, `resource_type`, `local_type`, `local_id`, `method`, `endpoint`, `request_ringkas` (json, **tanpa identitas pasien**, lihat §4.5), `response_code`, `response_ringkas` (json), `attempt`, `created_at` | Audit setiap request ke SATUSEHAT |

Tidak memakai `SoftDeletes` untuk tabel log. Baris `satusehat_conditions` juga tidak di-hard-delete: diagnosa yang dihapus dari SOAP cukup ditandai `inactive` di sisi SATUSEHAT.

### 4.2 Struktur kode

```
app/Services/SatuSehat/
  SatuSehatIhsService.php        (sudah ada, tidak diubah di tahap ini)
  SatuSehatClient.php            (BARU) HTTP + token; token dibagi dgn IhsService lewat Cache key yang sama
  EncounterBuilder.php           (BARU) susun array FHIR Encounter dari Kunjungan (tanpa HTTP)
  ConditionBuilder.php           (BARU) susun array FHIR Condition dari satu diagnosa (tanpa HTTP)
  EncounterService.php           (BARU) POST / PUT Encounter, simpan ID balikan
  ConditionService.php           (BARU) POST / PUT Condition, simpan ID balikan
  PengirimanKunjunganService.php (BARU) orkestrasi: cek prasyarat -> Encounter -> Condition -> update diagnosis Encounter
app/Jobs/SatuSehat/
  KirimEncounterJob.php          (BARU) queue 'satusehat', tries 5, backoff 60/300/900/3600 detik
  KirimConditionJob.php          (BARU)
  SelesaikanEncounterJob.php     (BARU) PUT Encounter status finished + diagnosis[] setelah semua Condition sukses
app/Livewire/SatuSehat/
  PengirimanData.php             (BARU) halaman utama (§6)
  DetailLogPengiriman.php        (BARU) drawer detail
resources/views/livewire/satusehat/...
```

**Catatan refactor:** `SatuSehatClient` mengambil alih logika token dari `SatuSehatIhsService::getAccessToken()`. Refactor ini menyentuh kode IHS yang sudah berjalan dan sudah dites (22 test SatuSehat). Diusulkan: `SatuSehatIhsService` tetap dipakai apa adanya di tahap 1, dan `SatuSehatClient` hanya menyamakan key cache token. Refactor penuh ditunda sampai pengiriman stabil.

### 4.3 Alur status per kunjungan

| Peristiwa di aplikasi | Aksi ke SATUSEHAT (mode yang dipilih, lihat §9 pertanyaan 1) | `satusehat_status` |
|---|---|---|
| Kunjungan dibuat, IHS pasien & dokter belum ada | Tidak ada, tandai | `blocked_master` |
| Kunjungan dibuat, IHS lengkap | **Mode A:** POST Encounter `arrived`. **Mode B:** tidak ada | `pending` |
| Panggil pasien (`dalam_pemeriksaan`) | **Mode A:** PUT Encounter `in-progress` | `sent` |
| Pemeriksaan selesai (`selesai`) | POST Encounter `arrived` (statusHistory arrived), lalu POST Condition, lalu PUT Encounter `finished` dengan diagnosis[] dan statusHistory lengkap. Koreksi 21 Des 2026: POST `finished` langsung ditolak SATUSEHAT (lihat bagian koreksi di bawah) | `sent` / `failed` |
| Diagnosa berubah setelah terkirim | PUT Condition dengan ID yang sama, lalu PUT Encounter bila `diagnosis[]` berubah | `sent` |
| Kunjungan dibatalkan | PUT Encounter status `cancelled` (hanya jika sudah pernah terkirim) | `cancelled` |

**Urutan wajib:** IHS pasien & dokter → Encounter (dapat ID) → Condition (merujuk ID Encounter) → PUT Encounter dengan `diagnosis[]` yang berisi referensi Condition.

### 4.4 Ketahanan (retry, idempotensi, rate limit)

- **Retry** untuk 429, 5xx, timeout: backoff 1, 5, 15, 60 menit (job `tries = 5`).
- **Tidak di-retry otomatis** untuk 400 / `OperationOutcome` (format data salah): status `failed`, `response_ringkas` disimpan, tampil di halaman untuk diperbaiki manual.
- **401:** refresh token sekali lalu ulangi. Kalau tetap gagal, alert admin.
- **Idempotensi:** sebelum POST Encounter, cek dulu `satusehat_encounter_id`. Kalau sudah ada, pakai PUT. Identifier `system/value` juga dipakai untuk mencari Encounter yang mungkin terkirim tapi ID-nya tidak tersimpan (mis. timeout setelah server menerima).
- **Rate limit (kejadian nyata hari ini):** worker memproses satu job per waktu dengan jeda, dan berhenti (release ke queue dengan delay) begitu kena 429. Tidak ada loop yang membuang kuota, sama seperti pola `fetchIhsSemua()`.
- **Batch di halaman:** "Kirim ulang yang gagal" dibatasi 20 kunjungan per klik, sama alasannya dengan `IHS_BATCH_SIZE`.

### 4.5 Log, data pribadi, dan keamanan

- `satusehat_logs.request_ringkas` **hanya** memuat: resource, ID lokal, ID IHS pasien/dokter, kode ICD-10, waktu, status. **Tidak** memuat nama pasien, NIK, alamat, atau tanggal lahir. Ini sesuai `CLAUDE.md` §5. Dokumen persiapan (`PRD` bagian Error handling) mengusulkan request JSON utuh, dan itu bertentangan dengan aturan tersebut. Lihat pertanyaan 2.
- `response_ringkas` hanya menyimpan `OperationOutcome` / ID balikan, bukan body mentah.
- Retensi log 90 hari (usulan dari dokumen persiapan), dibersihkan lewat scheduler.
- Client secret tetap hanya di `config_satusehat`, tidak di-log. Saat ini kolom secret **tidak dienkripsi** (model `ConfigSatuSehat` tidak punya cast `encrypted`), lihat pertanyaan 6.

### 4.6 Konfigurasi dan permission

- Halaman dan aksi kirim ulang: permission **baru** `satusehat.kirim` (dan `satusehat.kirim.lihat` untuk read-only), didaftarkan di `RolePermissionSeeder` dan diberikan ke `admin`. Tanpa itu, tombol tidak muncul (`CLAUDE.md` §4). Lihat pertanyaan 4.
- Pengiriman otomatis hanya aktif kalau toggle "Kirim otomatis" di halaman dinyalakan **dan** `config_satusehat.is_active = 1`. Dua kunci ini mencegah pengiriman tanpa sengaja ke production.
- Worker: `php artisan queue:work --queue=satusehat --sleep=3 --tries=1 --max-time=3600`, dijalankan Supervisor di VPS (2 GB RAM, satu worker cukup).

---

## 5. Tahapan implementasi

Setiap tahap **menunggu persetujuan** sebelum dimulai (`CLAUDE.md` §3, data medis). Setiap tahap punya gate uji sendiri.

| Tahap | Isi | Keluaran | Gate sebelum lanjut |
|---|---|---|---|
| **0. Prasyarat (tanpa kode)** | Pastikan kredensial sandbox aktif (ping OK). Cari daftar NIK dokter & pasien uji **yang memang terdaftar di sandbox** (sandbox tidak punya data penduduk lengkap, lihat catatan §7). Buat Location ID sandbox untuk poli uji. Konfirmasi status Encounter yang diterima sandbox (R4 vs R5) | Daftar data uji tervalidasi | Jawaban pertanyaan §9 |
| **1. Fondasi data** | Migration §4.1, permission `satusehat.kirim`, seeder, model baru, `completed_at` diisi di `KunjunganService::selesaiPemeriksaan()` | Migration + test skema & permission | Review migration (index, FK, `down()`) |
| **2. Builder (tanpa HTTP)** | `EncounterBuilder`, `ConditionBuilder`, normalisasi waktu WITA `+08:00`, pemetaan ICD-10 dari `icd10` | Unit test dengan data dummy untuk: pasien baru, multi diagnosa, diagnosa utama vs sekunder, batal | Output array dicocokkan dengan contoh di dokumen persiapan |
| **3. Client & service** | `SatuSehatClient`, `EncounterService`, `ConditionService` (POST/PUT, simpan ID, log ringkas), `Http::fake()` untuk semua jalur, termasuk 401/429/500/400 | Test layanan lulus; belum ada job, belum ada trigger | Uji manual satu kunjungan ke **sandbox** lewat tombol di halaman (belum otomatis) |
| **4. Queue & trigger** | Job `KirimEncounterJob`, `KirimConditionJob`, `SelesaikanEncounterJob`; dispatch dari `KunjunganService` (panggil, selesai, batal) dan dari revisi SOAP final; cek prasyarat `blocked_master` | Alur otomatis di sandbox | Uji 20 skenario (§8) minimal sampai bagian yang disepakati |
| **5. Halaman Pengiriman Data** | Ganti placeholder `coming-soon` dengan `PengirimanData` (§6); tombol kirim ulang, batch, drawer log | Halaman operasional | Uji oleh admin klinik di sandbox |
| **6. Go-live production** | Ganti `environment` ke `production` dengan kredensial production, Location ID production per poli, IHS semua dokter & pasien aktif terisi, Supervisor worker di VPS, `update.sh` | Pengiriman production | **Persetujuan tertulis pemilik klinik** |

Estimasi kasar (1 developer): tahap 0 = 2–3 hari (tergantung respon Kemkes/dashboard), tahap 1–4 = sekitar 2–3 minggu, tahap 5 = 1 minggu, tahap 6 = 2–3 hari + UAT.

---

## 6. Desain halaman "Pengiriman Data"

Menggantikan route `satusehat.pengiriman` (nama route tetap, view diganti ke komponen Livewire).

**Header**
- Badge environment: `SANDBOX` (kuning) atau `PRODUCTION` (hijau), plus endpoint.
- Peringatan merah jika production dan toggle "Kirim otomatis" aktif.
- Toggle "Kirim otomatis" (hanya untuk `satusehat.kirim`).

**Kartu ringkasan (hari ini / rentang tanggal)**
- Kunjungan selesai
- Encounter terkirim
- Condition terkirim (dari total diagnosa)
- Gagal
- Terblokir master data (IHS pasien/dokter kosong)
- Kelengkapan = kunjungan selesai dengan Encounter `sent` + Condition lengkap ÷ kunjungan selesai

**Filter:** rentang tanggal, poli, dokter, status (`pending`, `sent`, `failed`, `blocked_master`, `cancelled`).

**Tabel kunjungan**
- Kolom: tanggal, nomor antrean, pasien (nama saja, **tanpa NIK**), dokter, poli, status Encounter, jumlah diagnosa terkirim/total, waktu kirim terakhir, aksi.
- Badge per resource: Pasien (IHS), Dokter (IHS), Encounter, Condition.
- Aksi per baris: **Kirim ulang** (hanya bila gagal/blocked dan prasyarat sudah lengkap), **Lihat log**.
- Aksi massal: **Kirim ulang yang gagal** (maks. 20 per klik, lanjutkan dengan klik berikutnya, sama seperti IHS).
- Polling status tiap 10 detik saat ada job berjalan (sesuai `CLAUDE.md` §4), berhenti otomatis saat tidak ada yang berjalan.

**Drawer detail log**
- Urutan request: resource, metode, endpoint, waktu, status HTTP, pesan error.
- Payload yang tampil sudah versi ringkas (tanpa identitas pasien).
- Tombol "Kirim ulang" di drawer hanya untuk kasus yang bisa diperbaiki.

**Empty state & pesan**
- Jika integrasi belum aktif: pesan dan link ke Setup IHS (pola yang sama dengan `dokter-ihs-form`).
- `blocked_master`: tampilkan siapa yang belum punya IHS (dokter/pasien), dengan link ke halamannya.

---

## 7. Risiko

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Sandbox tidak punya NIK pasien klinik (sudah terbukti hari ini: `total: 0` di sandbox) | Tahap uji sandbox tidak bisa memakai pasien asli | Tahap 0: pakai daftar NIK uji dari Kemkes; data pasien asli baru diuji di production dengan persetujuan |
| Rate limit OAuth & FHIR (kejadian nyata 15 Des) | Pengiriman terhenti di tengah | Token cache (sudah), batch, delay antar job, berhenti saat 429 |
| Format status Encounter (R4 vs R5) berbeda antar dokumentasi | Payload ditolak 400 | Uji di sandbox sebelum builder dikunci (tahap 0) |
| Diagnosa direvisi setelah terkirim | Data SATUSEHAT tidak sinkron | PUT Condition dengan ID yang sama; diuji di tahap 4 |
| Kunjungan selesai sebelum IHS dokter/pasien tersedia | Encounter tidak terkirim | Status `blocked_master`, dikirim ulang begitu IHS terisi |
| Data pasien bocor lewat log | Pelanggaran `CLAUDE.md` §5 dan privasi | Log ringkas tanpa identitas (§4.5), dan dibersihkan berkala |
| Pengiriman tidak sengaja ke production | Data sungguhan terkirim sebelum siap | Dua kunci (toggle + `is_active`) dan badge peringatan (§6) |
| Worker mati di VPS | Antrean menumpuk | Supervisor auto-restart, dan halaman menampilkan jumlah job `pending` yang lama |
| VPS 2 GB dipakai bersama 4 app lain | Worker berebut memori | Satu worker, `--max-time`, job ringan |

---

## 8. Skenario uji minimal (dari dokumen persiapan, dipakai sebagai daftar tahap 4)

1. Pasien baru dengan IHS, dokter dengan IHS, satu diagnosa utama
2. Pasien lama dengan IHS, multi diagnosa (utama + 2 sekunder)
3. Diagnosa diubah setelah Encounter terkirim (PUT Condition)
4. Diagnosa ditambah setelah selesai (Condition baru + PUT Encounter `diagnosis[]`)
5. Kunjungan dibatalkan setelah sudah terkirim
6. Kunjungan dibatalkan sebelum terkirim (tidak ada request)
7. IHS pasien tidak ada (`tidak_ditemukan`) → `blocked_master`
8. IHS dokter tidak ada → `blocked_master`
9. Pasien tanpa NIK (WNA/bayi) → dicatat sebagai pengecualian, bukan error
10. Server down (timeout) → retry sampai batas, lalu `failed`
11. 429 di tengah batch → berhenti, sisa tetap `pending`
12. 401 → refresh token, ulangi sekali
13. 400 dari format ICD-10 → `failed`, tidak di-retry
14. Duplikat identifier (timeout setelah Encounter diterima) → ambil ID lewat pencarian identifier, lalu PUT
15. Waktu lewat tengah malam & offset WITA benar
16. Revisi SOAP final tanpa mengubah diagnosa (tidak ada request)
17. Dokter tanpa NIK / belum dipetakan → `blocked_master`
18. Poli tanpa Location ID → `blocked_master`
19. Kirim ulang massal, batas 20
20. Dua klik "Kirim ulang" berurutan → hanya satu pengiriman (idempotensi)

---

## 9. Keputusan (dijawab 17 Des 2026) dan pertanyaan terbuka

**Sudah diputuskan:**
1. **Urutan pengiriman (dikoreksi 21 Des 2026):** POST Encounter `arrived`, lalu Condition, lalu PUT Encounter `finished` dengan diagnosis[] dan statusHistory lengkap. Mode A (real-time) ditunda. Rincian dan alasan ada di bagian koreksi di bawah.
2. **Isi log: tanpa identitas pasien.** Log hanya memuat ID, kode ICD-10, waktu, dan status HTTP (sesuai §4.5).
3. **Location ID: diisi manual** dari dashboard SATUSEHAT ke kolom `poli.satusehat_location_id`. Tidak ada POST Location di tahap 1.
4. **Permission: baru `satusehat.kirim`** untuk halaman dan aksi kirim, diberikan ke admin.

**Sudah dijawab dan dikerjakan (17 Des 2026):**

5. **Worker di production:** boleh. Satu proses Supervisor untuk queue `satusehat`, dengan `QUEUE_CONNECTION=database` di production.
6. **Enkripsi client secret:** sudah dikerjakan (commit `b0d391a`). `sandbox_client_secret` dan `prod_client_secret` dienkripsi dengan APP_KEY, dan migration `2026_12_17_000001` mengenkripsi data lama.

**Masih terbuka:**

7. **Data uji sandbox.** **Dijawab 17 Des 2026: klinik belum punya NIK uji sandbox.** Keputusan: **dry-run di production dulu.** Builder dan service dibuat dengan mode kirim nonaktif. Payload Encounter dan Condition dibentuk dari data kunjungan production asli dan ditampilkan di halaman, tanpa request ke SATUSEHAT. Pengiriman sungguhan dibuka per batch kecil dengan persetujuan tertulis pemilik klinik. Alasan: data production adalah data pasien riil, dan koreksi di SATUSEHAT tidak semudah menghapus data lokal.
8. **Pemisahan ID per environment (baru, §3a).** Pilih salah satu:
   - **A. Kolom terpisah per environment** (`ihs_id_sandbox`, `ihs_id_production`, dst.). Aman, tapi migration dan kode lebih banyak.
   - **B. Penanda environment** (`ihs_env`) dengan pembersihan saat berganti environment. Lebih sederhana, tapi ID dari environment lama harus diambil ulang saat pindah.
   - **Dijawab 17 Des 2026: A.** Kolom ID dipisah per environment. Migration dan kode untuk pemisahan ini belum dibuat (menunggu persetujuan tahap 1).

---

## 10. Di luar scope tahap 1

Observation (tanda vital), Procedure, MedicationRequest, Composition, ServiceRequest, integrasi klaim BPJS / E-Klaim, dan pengiriman data pasien WNA tanpa NIK serta bayi baru lahir.

## Koreksi 21 Des 2026: urutan kirim dan kirim ulang langsung

**Penyebab.** POST Encounter berstatus `finished` tanpa `diagnosis` ditolak SATUSEHAT: HTTP 400, RuleNumber 10457, "Element not found: Encounter.diagnosis". Kejadian ini tercatat di production untuk kunjungan 21/12/2026 16:22 sampai 17:02. Tidak ada data yang tersimpan di SATUSEHAT. Urutan lama (Mode B: POST `finished`, lalu Condition, lalu PUT diagnosis) tidak bisa dijalankan. Template Postman juga memperlihatkan bahwa POST memakai `arrived` dan `finished` baru muncul bersama diagnosa.

**Urutan baru.**
1. POST Encounter dengan `status: arrived` dan `statusHistory` berisi `arrived` (start = kedatangan). Tanpa `period.end`.
2. POST Condition untuk setiap diagnosa, merujuk ID Encounter dari langkah 1.
3. PUT Encounter (ID dari langkah 1) dengan `status: finished`, `diagnosis[]`, `period.end`, dan `statusHistory` lengkap (`arrived`, `in-progress` jika pasien pernah dipanggil, `finished`).

**Syarat kirim.** Kunjungan wajib punya minimal satu kode diagnosa di SOAP. Kunjungan tanpa diagnosa ditahan (status blokir dengan keterangan) dan tidak ada request ke SATUSEHAT.

**Kirim ulang per baris dikirim langsung.** Tombol "Kirim ulang" pada satu kunjungan memanggil endpoint SATUSEHAT dalam request halaman, tanpa antrean. Hasilnya langsung tampil di halaman. Sebabnya, admin perlu hasil segera untuk satu kunjungan. Lama tunggu bisa beberapa detik per kunjungan.

**Kirim ulang massal dan kirim paket juga langsung (diperluas 21 Des 2026).** Tombol "Kirim ulang yang gagal" (maks. 20) dan "Kirim paket" berjalan sinkron. Batas waktu PHP dinaikkan menjadi 300 detik supaya batch tidak terputus. Antrean `satusehat` hanya dipakai pengiriman otomatis (saklar kirim otomatis). Worker dan crontab ditunda sampai rata-rata kunjungan di atas 10 per hari, karena klinik saat ini kecil.

**Yang tidak berubah.** Kirim otomatis tetap OFF. Penanganan 400, 404, timeout, dan rate limit sama seperti sebelumnya.

**Catatan tata kelola.** CLAUDE.md §7 menyatakan pengiriman resource berjalan di queue. Kirim langsung untuk tombol per baris adalah keputusan pemilik repo (21 Des 2026). CLAUDE.md perlu diperbarui agar tidak bertentangan dengan keputusan ini.

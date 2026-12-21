# Persiapan Integrasi SATUSEHAT — Encounter & Condition (livewire-klinik)

Dec 17, 2026 · @Wayan Budiastra

## Ringkasan dan ruang lingkup

Tahap 1 integrasi livewire-klinik ke SATUSEHAT hanya mengirim dua resource FHIR untuk setiap kunjungan rawat jalan: **Encounter** (kunjungan) dan **Condition** (diagnosa ICD-10). Keduanya adalah data dasar yang dipantau Kemenkes, dan Condition hanya bisa dikirim setelah Encounter mendapat ID dari SATUSEHAT.

**Masuk ruang lingkup**

- Pengambilan IHS Number pasien (by NIK) dan dokter (by NIK) sebagai prasyarat.
- POST Encounter saat pasien registrasi/dipanggil, lalu update hingga selesai.
- POST Condition untuk setiap diagnosa (primer dan sekunder) dari form Assessment/SOAP.
- Log pengiriman, retry otomatis, dan dashboard status sederhana.

**Di luar ruang lingkup tahap 1**

- Observation (tanda vital), Procedure, MedicationRequest, Composition, ServiceRequest.
- Integrasi klaim BPJS / E-Klaim.

**Konteks teknis aplikasi**: Laravel 12, PHP 8.3, Livewire, MySQL, berjalan di VPS 2 vCPU / 2 GB RAM. Desain di bawah memakai Laravel Queue (driver database) agar pengiriman tidak membebani layar dokter.

## Prasyarat administratif dan akses API

Semua akses dimulai dari registrasi faskes di portal SATUSEHAT; tanpa Organization ID dan kredensial, tidak ada resource yang bisa dikirim.

| No | Kebutuhan | Sumber / cara mendapatkan | Disimpan di |
| --- | --- | --- | --- |
| 1 | Kode faskes (Kemenkes) & akun SATUSEHAT | Registrasi faskes di portal SATUSEHAT oleh penanggung jawab klinik | Dokumen internal |
| 2 | Organization ID (IHS faskes) | Dashboard SATUSEHAT setelah faskes terverifikasi | `.env` → `SATUSEHAT_ORG_ID` |
| 3 | Client ID & Client Secret **sandbox** | Menu kredensial di dashboard SATUSEHAT | `.env` (staging) |
| 4 | Client ID & Client Secret **production** | Diberikan setelah lolos uji sandbox | `.env` (production) |
| 5 | Base URL auth & FHIR | Dokumentasi resmi (sandbox dan production berbeda) | `config/satusehat.php` |
| 6 | NIK seluruh dokter praktik | Data SDM klinik | Master dokter |
| 7 | NIK pasien | Registrasi pasien (sudah ada, auto-deduplicate by NIK) | Master pasien |

**Autentikasi**: OAuth2 client credentials. Token berlaku terbatas (cek field `expires_in` di respons), jadi token di-cache dan diperbarui otomatis sebelum kedaluwarsa.

**Variabel `.env` yang disiapkan**

```
SATUSEHAT_ENV=sandbox
SATUSEHAT_AUTH_URL=
SATUSEHAT_BASE_URL=
SATUSEHAT_CLIENT_ID=
SATUSEHAT_CLIENT_SECRET=
SATUSEHAT_ORG_ID=
```

Nilai URL sengaja dikosongkan: ambil dari halaman dokumentasi resmi saat implementasi karena endpoint sandbox/production bisa berubah.

## Data master yang wajib disiapkan

Encounter merujuk ke empat resource lain (Organization, Location, Practitioner, Patient); keempat ID-nya harus sudah ada sebelum kunjungan pertama dikirim.

| Resource | Dipakai di Encounter sebagai | Cara mendapatkan ID | Kolom baru di livewire-klinik | Kapan |
| --- | --- | --- | --- | --- |
| Organization | `serviceProvider` | Org ID dari dashboard (faskes induk); opsional buat sub-organization per poli via POST Organization | `hospital_profiles.satusehat_org_id` | Sekali, saat setup |
| Location | `location[].location` | POST Location per ruang/poli, `managingOrganization` = Org ID | `polikliniks.satusehat_location_id` | Sekali per poli |
| Practitioner | `participant[].individual` | GET Practitioner by NIK dokter | `doctors.nik`, `doctors.satusehat_ihs` | Saat dokter ditambahkan |
| Patient | `subject` | GET Patient by NIK; bayi/tanpa NIK perlu alur khusus | `patients.satusehat_ihs`, `patients.ihs_checked_at` | Saat registrasi |

**Aturan praktis**

- Jangan kirim Encounter jika pasien atau dokter belum punya IHS Number; tandai status kunjungan `blocked_master` agar admin tahu apa yang kurang.
- Cari IHS pasien di background setelah registrasi tersimpan, supaya target registrasi < 5 menit tidak terganggu.
- Pasien WNA tanpa NIK dan bayi baru lahir belum ditangani di tahap 1; catat sebagai pengecualian.
- Simpan respons mentah pencarian IHS di tabel log untuk audit.

## Alur integrasi per kunjungan

Satu kunjungan rawat jalan = satu Encounter; Condition dikirim setelah dokter menyimpan Assessment dan Encounter sudah punya ID SATUSEHAT.

| Tahap di livewire-klinik | Aksi ke SATUSEHAT | Status Encounter |
| --- | --- | --- |
| 1. Registrasi poliklinik tersimpan | Job: cari IHS pasien (jika belum ada) | — |
| 2. Pasien masuk antrian (In Queue) | POST Encounter, simpan `id` balikan | `arrived` |
| 3. Dokter panggil pasien (Ongoing) | PUT Encounter + tambah `statusHistory` | `in-progress` |
| 4. Dokter simpan Assessment (diagnosa) | POST Condition per diagnosa, simpan `id` balikan | — |
| 5. Pemeriksaan selesai (Completed) | PUT Encounter: `period.end`, `diagnosis[]` berisi referensi Condition, `statusHistory` lengkap | `finished` |
| 6. Diagnosa diubah setelah terkirim | PUT Condition dengan `id` yang sama (bukan POST baru) | — |
| 7. Kunjungan dibatalkan | PUT Encounter status batal | `cancelled` |

**Opsi lebih sederhana untuk klinik kecil**: kirim Encounter sekali saja saat kunjungan Completed (langsung status selesai dengan `statusHistory` lengkap), lalu Condition. Lebih sedikit request dan lebih mudah di-retry, tapi data tidak real-time. Pilih satu opsi sebelum coding dimulai.

**Urutan wajib**: Patient IHS + Practitioner IHS → Encounter (dapat ID) → Condition (rujuk Encounter ID) → update Encounter.diagnosis.

## Pemetaan field Encounter

Setiap field FHIR di bawah dipetakan ke tabel/kolom livewire-klinik; kolom “Sumber data” menunjukkan apa yang harus ada sebelum pengiriman.

| Field FHIR | Nilai / sistem kode | Sumber data livewire-klinik |
| --- | --- | --- |
| `identifier[].system` | `http://sys-ids.kemkes.go.id/encounter/{ORG_ID}` | config `SATUSEHAT_ORG_ID` |
| `identifier[].value` | Nomor registrasi lokal (unik) | `registrations.registration_no` |
| `status` | `arrived` → `in-progress` → `finished` (atau `cancelled`) | `registrations.status` (In Queue / Ongoing / Completed) |
| `class` | system `http://terminology.hl7.org/CodeSystem/v3-ActCode`, code `AMB` (ambulatory) | Konstanta (rawat jalan) |
| `subject.reference` | `Patient/{IHS}` | `patients.satusehat_ihs` |
| `subject.display` | Nama pasien | `patients.name` |
| `participant[].type` | system `http://terminology.hl7.org/CodeSystem/v3-ParticipationType`, code `ATND` | Konstanta |
| `participant[].individual.reference` | `Practitioner/{IHS}` | `doctors.satusehat_ihs` |
| `period.start` / `period.end` | Waktu ISO 8601 dengan zona waktu | `registrations.created_at` / `completed_at` |
| `location[].location.reference` | `Location/{id}` | `polikliniks.satusehat_location_id` |
| `statusHistory[]` | Status + `period` setiap tahap | Kolom waktu: `queued_at`, `called_at`, `completed_at` |
| `diagnosis[].condition.reference` | `Condition/{id}` | `medical_record_diagnoses.satusehat_condition_id` |
| `diagnosis[].use` | system `http://terminology.hl7.org/CodeSystem/diagnosis-role`, code `DD` (discharge diagnosis) | Konstanta |
| `diagnosis[].rank` | 1 = diagnosa utama, 2.. = sekunder | `medical_record_diagnoses.is_primary` / urutan |
| `serviceProvider.reference` | `Organization/{ORG_ID}` | config |

**Catatan zona waktu**: Bali memakai WITA (UTC+08:00). Kirim dengan offset eksplisit, misalnya `2026-12-17T09:00:00+08:00`, atau konversi ke UTC (`Z`). Simpan semua waktu di database dalam satu zona yang konsisten.

**Perlu diverifikasi di sandbox**: halaman terminologi Encounter di dokumentasi SATUSEHAT saat ini mencantumkan daftar status gaya FHIR R5 (`planned`, `in-progress`, `completed`, `discharged`, …) sekaligus menyebut `arrived`/`in-progress`/`finished` wajib di `statusHistory`. Contoh payload sandbox yang beredar masih memakai `arrived` → `in-progress` → `finished`. Uji keduanya di sandbox dan pakai yang diterima tanpa error sebelum mengunci kode.

## Pemetaan field Condition

Satu payload Condition hanya memuat satu kode ICD-10; pasien dengan tiga diagnosa berarti tiga kali POST Condition.

| Field FHIR | Nilai / sistem kode | Sumber data livewire-klinik |
| --- | --- | --- |
| `identifier[].system` | `http://sys-ids.kemkes.go.id/condition/{ORG_ID}` | config |
| `identifier[].value` | ID lokal diagnosa (unik) | `medical_record_diagnoses.id` |
| `clinicalStatus` | system `http://terminology.hl7.org/CodeSystem/condition-clinical`, code `active` (pilihan lain: recurrence, relapse, inactive, remission, resolved) | Default `active` |
| `category` | system `http://terminology.hl7.org/CodeSystem/condition-category`, code `encounter-diagnosis` | Konstanta |
| `code.coding[].system` | `http://hl7.org/fhir/sid/icd-10` | Konstanta |
| `code.coding[].code` / `display` | Kode dan nama ICD-10, contoh `J06.9` | `icd10_codes.code`, `icd10_codes.name_en` |
| `subject.reference` | `Patient/{IHS}` | `patients.satusehat_ihs` |
| `encounter.reference` | `Encounter/{id SATUSEHAT}` | `registrations.satusehat_encounter_id` |
| `onsetDateTime` / `recordedDate` | Waktu diagnosa ditegakkan / dicatat | `medical_record_diagnoses.created_at` |

**Kesiapan master ICD-10**

- Pastikan tabel `icd10_codes` memakai ICD-10 versi 2010 (WHO) yang dipakai SATUSEHAT, dengan `display` berbahasa Inggris.
- Nonaktifkan kode kategori 3 karakter yang punya subkode (misalnya `J06` tanpa `.9`) di lookup dokter jika validasi sandbox menolaknya.
- Field `severity` yang sudah ada di modul diagnosa tidak wajib dikirim pada tahap 1.

**Diagnosa utama vs sekunder** tidak dibedakan di Condition, tetapi di `Encounter.diagnosis[].rank`. Karena itu kolom `is_primary` (atau urutan) wajib terisi saat dokter menyimpan Assessment.

## Contoh payload JSON

Contoh berikut memakai ID dummy; ganti `{ORG_ID}`, IHS pasien/dokter, dan Location ID dengan nilai sandbox klinik.

**POST /Encounter — saat pasien masuk antrian**

```json
{
  "resourceType": "Encounter",
  "identifier": [{
    "system": "http://sys-ids.kemkes.go.id/encounter/{ORG_ID}",
    "value": "REG-20261217-0001"
  }],
  "status": "arrived",
  "class": {
    "system": "http://terminology.hl7.org/CodeSystem/v3-ActCode",
    "code": "AMB",
    "display": "ambulatory"
  },
  "subject": { "reference": "Patient/P00000000001", "display": "Nama Pasien" },
  "participant": [{
    "type": [{ "coding": [{
      "system": "http://terminology.hl7.org/CodeSystem/v3-ParticipationType",
      "code": "ATND", "display": "attender"
    }]}],
    "individual": { "reference": "Practitioner/N10000001", "display": "dr. Nama Dokter" }
  }],
  "period": { "start": "2026-12-17T08:00:00+08:00" },
  "location": [{
    "location": { "reference": "Location/{LOCATION_ID}", "display": "Poli Umum" }
  }],
  "statusHistory": [{
    "status": "arrived",
    "period": { "start": "2026-12-17T08:00:00+08:00" }
  }],
  "serviceProvider": { "reference": "Organization/{ORG_ID}" }
}
```

**POST /Condition — satu per diagnosa**

```json
{
  "resourceType": "Condition",
  "identifier": [{
    "system": "http://sys-ids.kemkes.go.id/condition/{ORG_ID}",
    "value": "DX-1001"
  }],
  "clinicalStatus": { "coding": [{
    "system": "http://terminology.hl7.org/CodeSystem/condition-clinical",
    "code": "active", "display": "Active"
  }]},
  "category": [{ "coding": [{
    "system": "http://terminology.hl7.org/CodeSystem/condition-category",
    "code": "encounter-diagnosis", "display": "Encounter Diagnosis"
  }]}],
  "code": { "coding": [{
    "system": "http://hl7.org/fhir/sid/icd-10",
    "code": "J06.9",
    "display": "Acute upper respiratory infection, unspecified"
  }]},
  "subject": { "reference": "Patient/P00000000001", "display": "Nama Pasien" },
  "encounter": { "reference": "Encounter/{ENCOUNTER_ID}" },
  "onsetDateTime": "2026-12-17T08:20:00+08:00",
  "recordedDate": "2026-12-17T08:20:00+08:00"
}
```

**PUT /Encounter/{id} — saat selesai** (cuplikan field yang berubah; PUT mengirim resource lengkap termasuk `id`)

```json
{
  "id": "{ENCOUNTER_ID}",
  "status": "finished",
  "period": { "start": "2026-12-17T08:00:00+08:00", "end": "2026-12-17T08:30:00+08:00" },
  "diagnosis": [{
    "condition": { "reference": "Condition/{CONDITION_ID}", "display": "Acute upper respiratory infection, unspecified" },
    "use": { "coding": [{
      "system": "http://terminology.hl7.org/CodeSystem/diagnosis-role",
      "code": "DD", "display": "Discharge diagnosis"
    }]},
    "rank": 1
  }],
  "statusHistory": [
    { "status": "arrived",     "period": { "start": "2026-12-17T08:00:00+08:00", "end": "2026-12-17T08:10:00+08:00" } },
    { "status": "in-progress", "period": { "start": "2026-12-17T08:10:00+08:00", "end": "2026-12-17T08:30:00+08:00" } },
    { "status": "finished",    "period": { "start": "2026-12-17T08:30:00+08:00", "end": "2026-12-17T08:30:00+08:00" } }
  ]
}
```

Payload lengkap dan terbaru ada di koleksi Postman resmi Kemenkes untuk modul Rawat Jalan; cocokkan struktur di atas dengan koleksi tersebut sebelum implementasi.

## Desain teknis di livewire-klinik

Integrasi dibuat sebagai modul terpisah (`app/Services/SatuSehat`) yang dipanggil lewat event dan queue job, sehingga komponen Livewire yang sudah ada cukup memicu event tanpa tahu detail API.

**Perubahan database**

| Tabel | Kolom baru | Keterangan |
| --- | --- | --- |
| `patients` | `satusehat_ihs`, `ihs_checked_at` | IHS Number pasien |
| `doctors` | `nik`, `satusehat_ihs` | IHS Number dokter |
| `polikliniks` | `satusehat_location_id` | Location ID per poli |
| `hospital_profiles` | `satusehat_org_id` | Org ID faskes |
| `registrations` | `satusehat_encounter_id`, `satusehat_status`, `queued_at`, `called_at`, `completed_at` | Status: pending / sent / failed / blocked\_master |
| `medical_record_diagnoses` | `is_primary`, `rank`, `satusehat_condition_id`, `satusehat_status` | Satu baris = satu Condition |
| `satusehat_logs` (baru) | `resource_type`, `local_id`, `method`, `endpoint`, `request_json`, `response_code`, `response_json`, `attempt`, `created_at` | Audit setiap request |
| `satusehat_tokens` (opsional) | `access_token`, `expires_at` | Bisa diganti `Cache::remember` |

**Struktur kode**

```
app/Services/SatuSehat/
  SatuSehatClient.php        // HTTP client + token OAuth2 (cache, auto refresh)
  PatientService.php         // GET Patient by NIK
  PractitionerService.php    // GET Practitioner by NIK
  EncounterBuilder.php       // susun array FHIR Encounter dari Registration
  ConditionBuilder.php       // susun array FHIR Condition dari Diagnosis
  EncounterService.php       // POST/PUT Encounter, simpan id
  ConditionService.php       // POST/PUT Condition, simpan id
app/Jobs/SatuSehat/
  ResolvePatientIhsJob.php
  SendEncounterJob.php
  SendConditionJob.php
  FinishEncounterJob.php
app/Events/   RegistrationQueued, PatientCalled, AssessmentSaved, VisitCompleted
app/Livewire/SatuSehat/   MonitoringDashboard.php, LogDetail.php
config/satusehat.php
```

**Prinsip implementasi**

- Builder hanya membentuk array; Service yang mengirim. Builder mudah di-unit test dengan data dummy.
- Job memakai `tries = 5` dan `backoff` bertingkat (1, 5, 15, 60 menit); `FinishEncounterJob` menunggu semua `SendConditionJob` sukses (job chain atau cek status).
- Idempoten: jika `satusehat_encounter_id` sudah terisi, job melakukan PUT, bukan POST, agar tidak terjadi Encounter ganda.
- Queue driver `database` + satu worker via Supervisor sudah cukup untuk VPS 2 GB RAM; jalankan `php artisan queue:work --queue=satusehat --sleep=3 --max-jobs=500`.
- Tambah perintah `php artisan satusehat:resend {registration}` dan scheduler harian yang mengirim ulang data `failed`.

## Error handling dan monitoring

Targetnya: setiap kunjungan Completed punya Encounter `finished` dan minimal satu Condition terkirim, karena Kemenkes menilai kepatuhan dari pasangan Encounter + Condition.

| Gejala | Penyebab umum | Penanganan di aplikasi |
| --- | --- | --- |
| HTTP 401 | Token kedaluwarsa / kredensial salah | Refresh token lalu ulangi sekali; jika masih gagal, alert admin |
| Pasien IHS tidak ditemukan | NIK salah ketik / belum terdaftar | Status `blocked_master`, tampilkan di dashboard untuk dikoreksi |
| Practitioner tidak ditemukan | NIK dokter belum terdaftar di SISDMK | Blokir kirim, beri tahu admin untuk update data dokter |
| HTTP 400 / OperationOutcome | Format field/kode salah (ICD-10, waktu, referensi) | Simpan `response_json`, tandai `failed`, tidak di-retry otomatis |
| Duplikat identifier | Encounter dikirim dua kali | Cari Encounter by identifier, simpan ID-nya, ubah ke PUT |
| HTTP 429 / 5xx / timeout | Server SATUSEHAT sibuk | Retry dengan backoff bertingkat |

**Dashboard monitoring (Livewire)**

- Kartu ringkas per hari: jumlah kunjungan, Encounter terkirim, Condition terkirim, gagal, terblokir master data.
- Persentase kelengkapan = kunjungan dengan Encounter + Condition sukses ÷ total kunjungan Completed.
- Tabel data gagal dengan tombol “Kirim ulang” dan tampilan request/response JSON.
- Filter tanggal, poli, dokter, status.

**Keamanan**

- Client secret hanya di `.env`, tidak pernah di-commit; akses dashboard dan log terbatas role admin/IT.
- Log JSON berisi data pasien: atur retensi (misalnya 90 hari) dan jangan tampilkan NIK utuh di UI.

## Checklist go-live dan timeline

Estimasi total sekitar 4 minggu untuk satu developer, dengan go-live production setelah sandbox stabil.

| Minggu | Pekerjaan | Hasil |
| --- | --- | --- |
| 1 | Kredensial sandbox, `config/satusehat.php`, `SatuSehatClient` + token, migrasi kolom baru | Token didapat, GET Patient/Practitioner by NIK jalan |
| 2 | Location per poli, IHS dokter, `EncounterBuilder` + `SendEncounterJob`, event dari modul antrian | Encounter `arrived` → `finished` diterima sandbox |
| 3 | `ConditionBuilder` + `SendConditionJob`, update `Encounter.diagnosis`, form Assessment wajib isi diagnosa utama | Condition terhubung ke Encounter di sandbox |
| 4 | Dashboard monitoring, retry & resend, UAT dengan dokter/admin, pindah ke kredensial production | Go-live |

**Checklist sebelum go-live**

- [ ] Faskes terdaftar dan Org ID production tersedia
- [ ] Client ID/Secret production tersimpan di `.env` server
- [ ] Location ID production dibuat untuk semua poli
- [ ] Semua dokter aktif punya IHS Number production
- [ ] Format status Encounter sudah dipastikan lewat uji sandbox
- [ ] Master ICD-10 versi 2010 dan lookup dokter sudah dicek
- [ ] Zona waktu WITA dikirim dengan offset `+08:00` (atau UTC)
- [ ] Minimal 20 skenario uji lolos: pasien baru, pasien lama, multi diagnosa, edit diagnosa, batal kunjungan, IHS tidak ditemukan, server down
- [ ] Supervisor queue worker aktif dan auto-restart di VPS
- [ ] Dashboard monitoring bisa diakses admin klinik
- [ ] SOP: siapa yang memperbaiki data gagal dan dalam berapa hari

## Sumber

- [Katalog Modul Interoperabilitas SATUSEHAT](https://dokumentasisatusehat-stg.dto.kemkes.go.id/modul-interoperabilitas/katalog-modul-interoperabilitas)
- [Playbook Rawat Jalan](https://dokumentasisatusehat-stg.dto.kemkes.go.id/modul-interoperabilitas/rawat-jalan)
- [Terminologi Encounter](https://dokumentasisatusehat-stg.dto.kemkes.go.id/resource-and-terminologi/daftar-resources-and-terminologi/encounter)
- [Terminologi Condition](https://dokumentasisatusehat-stg.dto.kemkes.go.id/resource-and-terminologi/daftar-resources-and-terminologi/condition)
- [Koleksi Postman Pelayanan Rawat Jalan (Kemenkes)](https://link.kemkes.go.id/PostmanModulPelayananRawatJalan)

# PRD Mapping KFA SATUSEHAT — livewire-klinik

21 Des 2026 · @Wayan Budiastra

## Ringkasan

Modul ini menambahkan mapping kode KFA (POV/POA/POAK), Kode Form KFA, Route, dan Satuan HL7 ke master obat livewire-klinik. Tujuannya agar resource Medication, MedicationRequest, dan MedicationDispense bisa dikirim ke SATUSEHAT tanpa ditolak karena kode belum dipetakan.

**Latar belakang.** Integrasi SATUSEHAT tahap awal baru mencakup Encounter dan Condition. Tahap berikutnya adalah resep dan pemberian obat, yang mewajibkan setiap obat punya kode KFA beserta atribut bentuk sediaan, rute, dan satuan. Saat ini master barang (tabel `barang`, model `Barang`) belum menyimpan atribut tersebut.

**Tujuan**

- Setiap obat aktif punya kode KFA yang tervalidasi ke API KFA.
- Kode Form dan Route terisi otomatis dari data KFA, bukan diketik manual.
- Satuan HL7 terisi lewat tabel mapping yang bisa dipakai ulang.
- Petugas farmasi bisa memantau progres mapping dan obat yang belum ter-mapping.

**Metrik sukses**

| Metrik | Target |
| --- | --- |
| Obat aktif dengan kode KFA tervalidasi | ≥ 95% dalam 4 minggu setelah rilis |
| Form & Route terisi otomatis dari API | 100% dari obat yang punya kode KFA |
| Waktu mapping per obat (manual) | < 1 menit |
| Penolakan SATUSEHAT karena kode obat | 0 setelah go-live resep |

## Ruang lingkup

Rilis ini fokus pada data induk (master) obat; pengiriman resource resep ke SATUSEHAT dikerjakan di modul terpisah yang memakai hasil mapping ini.

**Termasuk**

- Penambahan kolom KFA di master barang kategori obat dan BMHP.
- Pencarian dan validasi kode KFA via API KFA SATUSEHAT.
- Auto-fill Kode Form KFA dan Route dari response API.
- Master tabel mapping Satuan HL7 (v3-orderableDrugForm).
- Halaman mapping massal (bulk) dengan filter status mapping.
- Import/export CSV untuk mapping offline oleh apoteker.
- Cache lokal data KFA dan riwayat perubahan mapping (audit log).

**Tidak termasuk**

- Pengiriman Medication, MedicationRequest, MedicationDispense ke SATUSEHAT.
- Mapping alat kesehatan non-obat yang tidak terdaftar di KFA.
- Sinkronisasi harga dari KFA (harga tetap dari master tarif klinik).
- Pencocokan nama obat otomatis berbasis AI/fuzzy tingkat lanjut (hanya saran sederhana).

## Konsep KFA dan field yang dipetakan

Kode utama yang disimpan per item adalah POA (produk aktual, bermerek). POV dan BZA ikut tersimpan sebagai turunan, sedangkan POAK dipakai bila klinik mencatat per kemasan.

| Level KFA | Format | Contoh nama | Dipakai untuk |
| --- | --- | --- | --- |
| BZA — Bahan Zat Aktif | 91xxxxxx | Paracetamol | Referensi zat aktif |
| POV — Produk Obat Virtual | 92xxxxxx | Paracetamol 500 mg Tablet | Obat generik tanpa merek |
| POA — Produk Obat Aktual | 93xxxxxx | Paracetamol 500 mg Tablet (Panadol) | Kode utama item klinik |
| POAK — Produk Obat Aktual Kemasan | 94xxxxxx | ... Dus isi 10 | Item yang dicatat per kemasan |

**Field yang dipetakan ke resource FHIR**

| Field di aplikasi | Sumber data | Elemen FHIR SATUSEHAT | Code system |
| --- | --- | --- | --- |
| Kode KFA (POA/POV) | API KFA, dipilih user | `Medication.code` | `http://sys-ids.kemkes.go.id/kfa` |
| Kode Form KFA | API KFA (`dosage_form`) | `Medication.form` | `http://terminology.kemkes.go.id/CodeSystem/medication-form` |
| Route | API KFA (`rute_pemberian`) | `MedicationRequest.dosageInstruction.route` | Sesuai contoh dokumentasi SATUSEHAT (perlu verifikasi) |
| Satuan HL7 | Tabel mapping lokal | `doseQuantity`, `dispenseRequest.quantity` | `http://terminology.hl7.org/CodeSystem/v3-orderableDrugForm` |
| Kode Infocom | Opsional, input manual | Tidak dikirim | — |

Catatan: code system Route dan contoh payload wajib dicek ulang ke Playbook SATUSEHAT terbaru sebelum development, karena spesifikasi bisa berubah.

## Alur pengguna

Pengguna utama adalah apoteker atau petugas farmasi; admin IT hanya mengatur kredensial API dan tabel Satuan HL7.

**Mapping satu obat (dari daftar Farmasi)**

1. Buka menu **Farmasi → tab Stok Obat & Alkes**, lalu klik tombol **KFA** di baris obat.
2. Klik **KFA Browser**: modal pencarian terbuka, kata kunci terisi otomatis dari nama obat.
3. Pilih hasil yang sesuai (POA bila bermerek, POV bila generik).
4. Sistem mengisi BZA, POV, POA, Kode Form KFA, dan Route dari response API.
5. Satuan HL7 terisi otomatis dari tabel mapping; user bisa mengubahnya.
6. Simpan → status berubah menjadi **Mapped**, perubahan tercatat di Riwayat Edit.

**Mapping massal**

1. Buka menu **Farmasi → tab Stok Obat & Alkes**, filter status **Belum mapping**.
2. Per baris, sistem menampilkan 3 saran KFA teratas berdasarkan nama obat.
3. User memilih saran atau mencari manual, lalu konfirmasi beberapa baris sekaligus.
4. Alternatif offline: export CSV → apoteker mengisi kolom kode KFA → import → sistem memvalidasi tiap kode ke API dan mengisi atribut lainnya.

**Sinkronisasi ulang**

1. Scheduler mingguan mengecek ulang kode KFA yang tersimpan.
2. Kode yang tidak aktif lagi atau atributnya berubah ditandai **Perlu review**.

## Kebutuhan fungsional

Prioritas P1 wajib ada di rilis pertama; P2 boleh menyusul di iterasi berikutnya.

| ID | Kebutuhan | Prioritas |
| --- | --- | --- |
| FR-01 | Tombol **KFA** di daftar Farmasi (tab Stok Obat & Alkes, di sebelah Edit) membuka modal “Kode Lain-lain (KFA)” dengan field BZA, POV, POA, POAK, Kode Form KFA, Route, Satuan HL7, Kode Infocom | P1 |
| FR-02 | Modal KFA Browser: cari by nama/kode, tampilkan nama, POA/POV, bentuk sediaan, rute, pabrikan, NIE | P1 |
| FR-03 | Pilih hasil KFA → auto-fill BZA, POV, POA, Form, Route; field hasil API read-only kecuali di-override | P1 |
| FR-04 | Auto-fill Satuan HL7 dari tabel mapping bentuk sediaan → kode HL7 | P1 |
| FR-05 | Validasi: obat berstatus Mapped wajib punya kode KFA, Form, Route, dan Satuan HL7 | P1 |
| FR-06 | Status mapping per item: Belum mapping, Mapped, Perlu review, Tidak berlaku (non-KFA) | P1 |
| FR-07 | Halaman Mapping KFA massal dengan filter status, kategori, dan pencarian | P1 |
| FR-08 | Audit log setiap perubahan field KFA (user, waktu, nilai lama/baru) — tombol Riwayat Edit | P1 |
| FR-09 | Master Satuan HL7 (CRUD) dan tabel mapping bentuk sediaan → Satuan HL7 | P1 |
| FR-10 | Cache response API KFA di database lokal untuk mengurangi pemanggilan API | P1 |
| FR-11 | Export/import CSV mapping dengan validasi per baris dan laporan error | P2 |
| FR-12 | Saran 3 kandidat KFA teratas berdasarkan kemiripan nama | P2 |
| FR-13 | Scheduler sinkronisasi mingguan untuk menandai kode berubah/non-aktif | P2 |
| FR-14 | Dashboard progres: % obat ter-mapping, per kategori | P2 |

## Desain database

Atribut KFA disimpan di tabel terpisah `item_kfa_mappings` (relasi 1:1 ke `barang`), supaya tabel `barang` tidak perlu diubah.

**`item_kfa_mappings`**

| Kolom | Tipe | Keterangan |
| --- | --- | --- |
| id | bigint PK |  |
| barang\_id | FK → barang, unique |  |
| kfa\_bza | varchar(20) null | 91xxxxxx |
| kfa\_pov | varchar(20) null | 92xxxxxx |
| kfa\_poa | varchar(20) null, index | 93xxxxxx, kode utama |
| kfa\_poak | varchar(20) null | 94xxxxxx |
| kfa\_display | varchar(255) | Nama resmi dari KFA |
| dosage\_form\_code | varchar(20) | Kode Form KFA |
| dosage\_form\_name | varchar(100) |  |
| route\_code | varchar(20) |  |
| route\_name | varchar(100) |  |
| hl7\_unit\_id | FK → hl7\_units null | Satuan HL7 |
| infocom\_code | varchar(50) null | Opsional |
| status | enum: unmapped, mapped, need\_review, not\_applicable | index |
| is\_overridden | boolean default false | Form/Route diubah manual |
| verified\_at | timestamp null | Terakhir divalidasi ke API |
| mapped\_by | FK → users null |  |
| timestamps |  |  |

**`hl7_units`** — master Satuan HL7: `id`, `code` (TAB, CAP, ...), `display`, `system` (default URL v3-orderableDrugForm), `is_active`.

**`kfa_form_hl7_maps`** — mapping bentuk sediaan ke Satuan HL7: `id`, `dosage_form_code` (unique), `dosage_form_name`, `hl7_unit_id`.

**`kfa_product_cache`** — cache API: `kfa_code` (PK), `level` (pov/poa/poak), `name`, `payload` (json), `fetched_at`. Cache dianggap kedaluwarsa setelah 30 hari.

**Audit log** — memakai `spatie/laravel-activitylog` yang sudah dipakai proyek (log name `kfa_mapping`, subject `Barang`), menyimpan nilai lama dan baru. Tabel `audit_logs` tidak ada di proyek ini.

## Integrasi API KFA dan service layer

Semua pemanggilan API dibungkus di satu service `KfaService` yang memakai token OAuth2 SATUSEHAT yang sama dengan modul Encounter/Condition.

**Endpoint (verifikasi ulang ke Playbook SATUSEHAT)**

| Fungsi | Method & path |
| --- | --- |
| Token | `POST /oauth2/v1/accesstoken?grant_type=client_credentials` |
| Cari produk | `GET /kfa-v2/products/all?page=1&size=10&product_type=farmasi&keyword={nama}` |
| Detail by kode | `GET /kfa-v2/products?identifier=kfa&code={kode}` |

Base URL dibedakan per environment lewat konstanta `ConfigSatuSehat::BASE_URL`, sama dengan modul SATUSEHAT lain. Tidak memakai `.env` untuk base URL.

**Kelas dan tanggung jawab**

- `SatusehatAuthService` — ambil dan cache token (Laravel Cache, TTL sedikit di bawah masa berlaku token).
- `KfaService::search(string $keyword, int $page)` — pencarian, hasil disimpan ke `kfa_product_cache`.
- `KfaService::findByCode(string $code)` — cek cache dulu, panggil API bila tidak ada atau kedaluwarsa.
- `KfaMappingService::apply(Barang $barang, string $kfaCode)` — isi BZA/POV/POA/Form/Route, cari Satuan HL7 dari `kfa_form_hl7_maps`, set status, tulis audit log, dalam satu transaksi DB.
- `KfaPayloadParser` — satu tempat untuk membaca field response (`dosage_form`, `rute_pemberian`, `uom`, dsb.), sehingga bila struktur JSON berubah cukup diubah di sini.

**Contoh pemakaian**

```php
$product = app(KfaService::class)->findByCode('93000123');
app(KfaMappingService::class)->apply($barang, $product->kfaCode);
```

**Penanganan error**

- Timeout 10 detik, retry 2 kali dengan jeda bertahap.
- HTTP 401 → refresh token sekali, lalu ulangi request.
- HTTP 429/5xx → tampilkan pesan “API KFA sedang tidak tersedia”, user tetap bisa memakai data cache.
- Semua error dicatat di log channel `satusehat`.

**Job antrian**

Import CSV dan sinkronisasi mingguan dijalankan sebagai queued job (`database` driver) dengan batch 50 item, jeda antar request, agar aman untuk VPS 2 vCPU / 2 GB RAM.

## Seed awal mapping Satuan HL7

Tabel ini menjadi seeder awal `kfa_form_hl7_maps`; kode HL7 wajib dicocokkan dengan daftar resmi v3-orderableDrugForm sebelum dipakai di production.

| Bentuk sediaan KFA | Kode HL7 | Display |
| --- | --- | --- |
| Tablet, Tablet Salut Selaput, Kaplet | TAB | Tablet |
| Kapsul | CAP | Capsule |
| Sirup | SYRUP | Syrup |
| Suspensi, Sirup Kering | SUSP | Suspension |
| Tetes Oral, Tetes Mata, Tetes Telinga | DROP | Drops |
| Salep | OINT | Ointment |
| Krim | CRM | Cream |
| Gel | GEL | Gel |
| Suppositoria | SUPP | Suppository |
| Injeksi | INJ | Injection |
| Infus | INJ | Injection |
| Serbuk | PWD | Powder |
| Aerosol | AERO | Aerosol |
| Aerosol Foam | FOAM | Foam |

Bentuk sediaan yang belum ada di tabel ini membuat Satuan HL7 kosong dan item berstatus **Perlu review**, sehingga admin bisa menambah baris mapping baru.

## Komponen Livewire dan UI

Komponen mengikuti pola yang sudah ada di livewire-klinik: Page → Feature → Form → Shared UI, dengan live search ber-debounce dan komunikasi antarkomponen lewat event.

| Komponen | Tipe | Fungsi |
| --- | --- | --- |
| `Farmasi\KfaMappingModal` | Form | Modal “Kode Lain-lain” dari tombol KFA di daftar Farmasi; field KFA, Form, Route, Satuan HL7, Infocom |
| `Kfa\KfaBrowserModal` | Shared UI | Modal pencarian KFA (debounce 400 ms, paginasi 10); emit `kfa-selected` |
| `Kfa\KfaMappingIndex` | Page | Halaman mapping massal: filter status/kategori, kolom saran, aksi konfirmasi |
| `Kfa\KfaImport` | Feature | Upload CSV, preview validasi, jalankan job import |
| `Kfa\KfaProgressCard` | Shared UI | Kartu % obat ter-mapping untuk dashboard |
| `Settings\Hl7UnitManager` | Page | CRUD Satuan HL7 dan mapping bentuk sediaan |
| `Shared\AuditHistoryModal` | Shared UI | Tombol Riwayat Edit, memakai komponen audit log yang ada |

**Aturan tampilan tab KFA**

- BZA, POV, POA, POAK tampil read-only setelah dipilih dari KFA Browser.
- Kode Form dan Route berupa dropdown yang terisi otomatis; mengubahnya manual menyalakan flag `is_overridden` dan label “Diubah manual”.
- Satuan HL7 berupa dropdown dari `hl7_units`.
- Badge status mapping tampil di pojok tab dan di kolom daftar Master Barang.

**Route dan menu**

- Tombol **KFA** di daftar Farmasi (tab Stok Obat & Alkes, di sebelah Edit) → `inventory.kfa.index?barang={id}`.
- Mapping massal: menu Farmasi → tab Stok Obat & Alkes, filter status Belum mapping.
- `settings.hl7-units.index` → menu Pengaturan → Satuan HL7.
- Akses: permission `obat.view` untuk membuka dan `obat.edit` untuk mengubah mapping. Role Apoteker sudah memiliki keduanya. Role Admin saat ini tidak punya `obat.view`; menambahkannya adalah keputusan terpisah.

## Kebutuhan non-fungsional

- **Performa:** pencarian KFA dari cache < 300 ms; dari API < 3 detik.
- **Resource:** job import memakai memori < 256 MB agar aman di VPS 2 GB yang juga menjalankan project lain.
- **Keamanan:** Client ID/Secret tersimpan terenkripsi di `config_satusehat` (sesuai modul SATUSEHAT lain), tidak pernah dikirim ke browser; endpoint mapping dilindungi permission.
- **Ketersediaan:** bila API KFA down, form tetap bisa disimpan dengan status Belum mapping.
- **Keterlacakan:** semua perubahan mapping punya audit log.

## Kriteria penerimaan

- [ ] Memilih POA di KFA Browser mengisi BZA, POV, Form, Route, dan Satuan HL7 dalam satu klik.
- [ ] Obat tidak bisa disimpan berstatus Mapped bila salah satu dari kode KFA, Form, Route, atau Satuan HL7 kosong.
- [ ] Import CSV 500 baris selesai tanpa error memori dan menghasilkan laporan baris gagal.
- [ ] Riwayat Edit menampilkan nilai lama dan baru, user, serta waktu.
- [ ] Pemanggilan ulang kode yang sama dalam 30 hari diambil dari cache, bukan API.
- [ ] Pengujian di sandbox SATUSEHAT: payload Medication contoh diterima tanpa error kode.

## Roadmap

Development fitur P1 diperkirakan **2–3 hari kerja**. Estimasi awal 1 hari terlalu optimistis karena ada migration, audit, beberapa komponen, dan test. Fitur P2 dan mapping data riil oleh apoteker dikerjakan terpisah.

| Jam | Pekerjaan |
| --- | --- |
| 1 | Migration `item_kfa_mappings`, `hl7_units`, `kfa_form_hl7_maps`, `kfa_product_cache`; model; seeder Satuan HL7 |
| 2 | `KfaService` (search, findByCode, cache) memakai token SATUSEHAT yang sudah ada; `KfaPayloadParser` |
| 3–4 | `KfaBrowserModal` dan `KfaMappingTab` di form master barang, auto-fill Form/Route/Satuan HL7 |
| 5 | `KfaMappingService` (transaksi, status, audit log) dan validasi status Mapped |
| 6 | `KfaMappingIndex` sederhana: daftar obat + filter status + tombol mapping |
| 7 | `Hl7UnitManager` dan uji payload Medication di sandbox SATUSEHAT |
| 8 | Buffer perbaikan bug dan deploy ke VPS |

**Setelah hari pertama (iterasi berikutnya):** import/export CSV, saran kandidat otomatis, scheduler sinkronisasi, dashboard progres. Mapping ±3.000 item oleh apoteker berjalan paralel dan tidak termasuk estimasi 1 hari.

## Risiko dan pertanyaan terbuka

| Risiko | Dampak | Mitigasi |
| --- | --- | --- |
| Struktur response API KFA berubah | Auto-fill gagal | Parsing dipusatkan di `KfaPayloadParser` + test dengan fixture JSON |
| Nama obat di klinik tidak sama dengan nama KFA | Mapping lambat | Saran kandidat + mapping massal via CSV oleh apoteker |
| Rate limit API saat import besar | Import tertunda | Batch 50, jeda antar request, retry bertahap |
| Obat tidak terdaftar di KFA (racikan, alkes) | Item tidak bisa dikirim | Status Tidak berlaku, ditangani di modul resep |
| Perubahan pada tabel `barang` (area farmasi dan stok) | Menyentuh modul yang dilindungi | Rancangan hanya menambah tabel dan tombol. Tidak ada perubahan stok atau tagihan. Perlu persetujuan pemilik repo (CLAUDE.md, bagian 2) |

**Pertanyaan terbuka**

- Apakah klinik mencatat stok per kemasan (perlu POAK) atau cukup per POA?
- Code system Route yang dipakai di Playbook SATUSEHAT versi terbaru?
- Obat racikan: dikirim sebagai Medication compound atau di luar lingkup tahap ini?

**Verifikasi wajib sebelum migration dibuat:** endpoint KFA (bagian Integrasi API), code system Route, dan kode HL7 pada seed Satuan HL7.

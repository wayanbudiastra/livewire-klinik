# PRD Medication SATUSEHAT (Obat dan Kode Form Kemkes)

Written for: pemilik repo dan pengembang yang mengerjakan modul SATUSEHAT dan Farmasi.
Sumber: `docs/PRD_medication.md` (contoh request Postman, tidak diubah), `prd/PRD Mapping KFA SATUSEHAT livewire-klinik.md`.

## 1. Tujuan

Mengirim resource `Medication` ke SATUSEHAT untuk setiap obat yang sudah dipetakan ke KFA. Resource ini menjadi dasar untuk `MedicationRequest` (resep) dan `MedicationDispense` (obat diambil) di tahap berikutnya.

## 2. Ruang lingkup

**Masuk:**
- POST `Medication` untuk obat yang belum punya ID SATUSEHAT.
- PUT `Medication/{id}` saat data mapping berubah setelah terkirim.
- Status nonaktif saat barang dinonaktifkan.

**Tidak masuk (tahap ini):**
- Racikan (`MedicationType` C). Klinik belum melayani racikan.
- `manufacturer`. Dikosongkan dulu sesuai keputusan pemilik.
- `MedicationRequest` dan `MedicationDispense`.
- Pengiriman otomatis. Kirim otomatis tetap OFF.

## 3. Sumber data per field

| Field SATUSEHAT | Sumber | Status |
|---|---|---|
| `identifier[0].system` | `http://sys-ids.kemkes.go.id/medication/{Org_id}`. `Org_id` dari `organizationIdUntuk(env)` | Ada |
| `identifier[0].value` | `barang.kode` | Ada. Perlu dipastikan unik di SATUSEHAT (lihat bagian 8) |
| `code.coding[0]` (KFA produk) | `item_kfa_mappings.kfa_poa` (prefiks 93) | Ada |
| `code.coding[0].display` | `item_kfa_mappings.kfa_display` | Ada |
| `form.coding[0]` (medication-form Kemkes, contoh `BS023`) | `item_kfa_mappings.kemkes_form_code` dan `kemkes_form_display` | **Baru** |
| `ingredient[].itemCodeableConcept` (KFA BZA, prefiks 91) | `item_kfa_ingredients.kfa_bza` | **Baru** |
| `ingredient[].strength.numerator` | `item_kfa_ingredients.kekuatan_nilai` dan `kekuatan_satuan` | **Baru** |
| `ingredient[].strength.denominator` | `item_kfa_ingredients.denominator_hl7_unit_id` (kode HL7, contoh `TAB`) dan nilai 1 | **Baru** |
| `ingredient[].isActive` | `true` | Konstanta |
| `extension` MedicationType | `NC` (Non-compound) | Konstanta |
| `status` | `active` jika `barang.is_active`, selain itu `inactive` | Ada |
| `manufacturer` | Tidak dikirim | Ditunda |

Dua hal penting:
- Kode form di `form` memakai sistem `terminology.kemkes.go.id/CodeSystem/medication-form`, **bukan** kode HL7 `TAB`. Kode HL7 hanya dipakai untuk satuan di `denominator`.
- Kode di `kfa_bza` dan `kemkes_form_code` diambil dari portal KFA, bukan ditebak. Seeder `KfaMappingSeeder` yang sekarang masih berisi placeholder untuk `dosage_form_code` dan belum boleh dipakai untuk data nyata.

## 4. Perubahan data (additive)

Semua perubahan hanya menambah kolom dan tabel. Tabel `barang` tidak diubah. Migration baru dengan `down()`.

**Tabel `item_kfa_mappings`, tambah kolom:**
- `kemkes_form_code` varchar(20), nullable
- `kemkes_form_display` varchar(100), nullable

**Tabel baru `item_kfa_ingredients`:**

| Kolom | Tipe | Keterangan |
|---|---|---|
| `id` | bigint | PK |
| `barang_id` | FK ke `barang` | `restrictOnDelete`, sama seperti mapping |
| `urutan` | unsignedSmallInteger | Urutan zat aktif, unik per barang |
| `kfa_bza` | varchar(20) | Kode KFA zat aktif, prefiks 91 |
| `kfa_display` | varchar(255), nullable | Nama zat aktif |
| `kekuatan_nilai` | decimal(12,4) | Contoh 150 |
| `kekuatan_satuan` | varchar(20) | Satuan UCUM, contoh `mg` |
| `denominator_nilai` | decimal(12,4), default 1 | Biasanya 1 |
| `denominator_hl7_unit_id` | FK ke `hl7_units`, nullable | Contoh `TAB` |
| `timestamps` | | |

Unique: `(barang_id, urutan)`.

**Remote ID:** disimpan di `satusehat_ids` dengan `entity_type = 'obat'` dan `entity_id = barang.id`. Kolom `entity_type` berupa string 30 karakter, jadi tidak perlu migration enum.

## 5. Status siap kirim

Medication hanya dikirim jika:
- `kfa_poa` terisi,
- `kemkes_form_code` terisi,
- minimal satu zat aktif dengan `kfa_bza`, `kekuatan_nilai`, `kekuatan_satuan`, dan `denominator_hl7_unit_id` terisi,
- barang aktif (untuk status `active`).

Kalau belum lengkap, status ditampilkan `tidak_lengkap` beserta daftar yang kurang. Pola ini sama dengan paket pengiriman.

## 6. Alur kirim

1. **Pertama kali:** POST `Medication`. Respons `id` disimpan ke `satusehat_ids`.
2. **Sudah punya ID, data sumber berubah:** PUT `Medication/{id}`. Hash data sumber dibandingkan seperti pada paket.
3. **Timeout pada POST:** pencarian `Medication?identifier=...` dan `Medication?code=...` ditolak sandbox dengan 400 "Invalid query" (diverifikasi 21/12). Belum ada cara pencarian yang terbukti. Sampai ditemukan, item ditandai `timeout` dan **tidak di-POST ulang**. Admin memeriksa di SATUSEHAT secara manual sebelum mengirim lagi.
4. **400 atau 404:** ditandai gagal dengan pesan dari SATUSEHAT. Tidak diulang otomatis.
5. **Kirim:** tombol manual di halaman mapping, dengan izin `satusehat.kirim`. Tidak dipicu saat kunjungan.
6. Setiap panggilan dicatat ke `satusehat_logs` tanpa data identitas pasien. Medication tidak memuat data pasien, tetapi aturan ini tetap berlaku.

## 7. Izin dan pengujian

**Izin:**
- Isi form mapping: `obat.edit`.
- Lihat halaman mapping: `obat.view`.
- Kirim ke SATUSEHAT: `satusehat.kirim`.

**Pengujian:**
- Medication tidak membutuhkan pasien, jadi **bisa diuji di sandbox sekarang** tanpa NIK uji. Ini membuka jalur uji sandbox yang sebelumnya tidak tersedia untuk pengiriman kunjungan.
- Test unit: builder, status lengkap atau tidak, hash, dan urutan zat aktif.
- Test service: POST, PUT, timeout dengan pencarian, dan penolakan 400.
- Production: setelah sandbox berhasil dan disetujui pemilik, dikirim per barang.

## 8. Pertanyaan terbuka

1. **Kode medication-form Kemkes** (BSxxx). Diisi manual oleh pemilik di form mapping, dari portal KFA. Aplikasi tidak mengambil kode dari portal.
2. **Kode BZA dan kekuatan per zat aktif** untuk setiap produk. Diisi manual oleh pemilik di form mapping, dari portal KFA.
3. **Keunikan `identifier.value`.** Apakah `barang.kode` cukup unik per organisasi, atau perlu awalan. Verifikasi di sandbox.
4. **Manufacturer.** Ditunda. Sumber data akan ditentukan nanti.
5. **Verifikasi kode HL7 satuan** (`TAB`, dan sistem `v3-orderableDrugForm`) terhadap daftar resmi.
6. **Pencarian Medication setelah timeout.** `identifier` dan `code` ditolak sandbox. Perlu parameter lain yang didukung, atau keputusan untuk memakai pemeriksaan manual.

## 9. Urutan kerja

1. Migration: tambah kolom di `item_kfa_mappings` dan buat tabel `item_kfa_ingredients`.
2. Form mapping: input kode form Kemkes dan baris dinamis untuk zat aktif.
3. Builder `MedicationBuilder` dan perhitungan status siap kirim.
4. `MedicationService`: POST, PUT, pencarian setelah timeout, dan `satusehat_ids`.
5. Tombol kirim di halaman mapping dan log.
6. Test, lalu uji sandbox, lalu production dengan persetujuan.

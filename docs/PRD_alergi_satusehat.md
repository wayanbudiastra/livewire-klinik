# PRD Alergi SATUSEHAT (AllergyIntolerance)

Written for: pemilik repo dan pengembang yang mengerjakan modul SATUSEHAT dan Pemeriksaan.
Sumber: `docs/PRD_alergyintoleran.md` (contoh request Postman, tidak diubah).

## 1. Tujuan

Mengirim alergi pasien ke SATUSEHAT sebagai `AllergyIntolerance`, dengan alergi terstruktur yang dicatat dari kunjungan. Alergi yang sekarang hanya berupa teks bebas di `pasien.alergi` tidak bisa dikirim, karena SATUSEHAT membutuhkan kode.

## 1a. Contoh dari RS (alergi obat Azithromycin, diterima 21/12)

- `category`: `medication`.
- `code.coding`: sistem `http://sys-ids.kemkes.go.id/kfa`, kode `93000359` (produk KFA, prefiks 93). Ini **kode produk**, bukan zat aktif BZA.
- `code.text`: nama obat dan reaksi ditulis dalam satu teks, contoh "sempat gatal2 setelah minum Azitromicin 500mg".
- `encounter`: hanya `reference`, tanpa `display`.
- `recorder`: `Practitioner/{ihs}` dengan `display`.
- `identifier.value`: angka 10 digit (`2024011234`). Format ini tidak wajib diikuti. Lihat bagian 8.
- `recordedDate`: contoh memakai `+00:00`. Kita tetap memakai WITA `+08:00`.

## 1b. Contoh UI SIMRS yang dipakai di RS (diterima 21/12)

**Tipe alergi** (pilihan tab sebelum mencari):

| Tipe | Pencarian | Sistem kode yang kemungkinan dipakai (belum dipastikan) |
|---|---|---|
| Default (SNOMED CT) | Substansi atau produk | SNOMED CT. Produk KFA (prefiks 93) mungkin muncul di sini |
| Zat Aktif Obat | Zat aktif obat | Contoh RS (Azithromycin, dipilih dari tab ini) mengirim kode produk KFA `93000359` (prefiks 93). Dugaan awal kode 91 belum terbukti |
| Kelompok Alergi Obat | Kelompok obat, contoh: Amide type local anesthetics, Aminoglycosides, Glycopeptides, Macrolides, Polypeptides | Belum diketahui |

**Kolom per baris alergi:** Nama, Notes, Reaction Manifestation, Severity, Clinical Status, Verification Status, dan Action (hapus baris). Satu kunjungan bisa punya lebih dari satu alergi.

**Aturan simpan:** alergi hanya tersimpan atau terupdate saat SOAP disimpan oleh dokter atau perawat. Menu ini ditandai wajib diisi oleh dokter dan perawat. Artinya alergi tercatat dalam kunjungan, yang menjawab pertanyaan terbuka nomor 1 di bagian 8.

**Dampak ke rancangan:**
- Setiap baris perlu `tipe_input`, `catatan`, `manifestasi` (kode SNOMED dan teks), `severity`, dan `verifikasi`. Lihat tambahan di bagian 4.
- Kode di `code` bergantung pada tipe yang dipilih, jadi tipe perlu disimpan.
- Edit alergi setelah SOAP final mengikuti aturan revisi SOAP (CLAUDE.md §5), bukan edit langsung. Lihat bagian 8.

## 1c. Contoh pengisian SIMRS: House dust / Debu rumah (SNOMED CT, diterima 21/12)

Alergi ini dipilih dari tab Default (SNOMED CT), dengan kategori `Environment` yang ditampilkan otomatis.

**Pilihan yang muncul di UI:**

| Kolom | Pilihan di UI | Nilai FHIR yang dipakai |
|---|---|---|
| Severity | Mild, Moderate, Severe | `mild`, `moderate`, `severe`. UI menulis "Severee", ini salah ketik. Yang dipakai "Severe" |
| Clinical Status | Active, Inactive, Resolved | `active`, `inactive`, `resolved` |
| Verification Status | Unconfirmed, Presumed, Confirmed, Refuted, Entered in Error | `unconfirmed`, `presumed`, `confirmed`, `refuted`, `entered-in-error` |
| Reaction Manifestation | Ruam, Gatal-gatal, Pembengkakan (angioedema), Hidung tersumbat (rinitis alergi), Batuk atau sesak napas (asma alergi), Mata berair atau gatal (konjungtivitis alergi), Mual, muntah, atau diare, Pusing atau kelemahan, Sesak napas parah atau penurunan tekanan darah (anafilaksis), Lainnya | Kode SNOMED per pilihan belum diketahui |
| Notes | Teks bebas | `catatan` |

**Catatan dari UI:**
- **Diputuskan (21/12):** Severity, Clinical Status, dan Verification Status wajib dipilih manual, tanpa nilai default. Capture SIMRS menampilkan Mild di Severity, tetapi itu tidak dipakai sebagai default di aplikasi ini.
- Reaction Manifestation tampak sebagai pilihan tunggal. Belum jelas apakah satu alergi bisa punya lebih dari satu reaksi.
- **Diputuskan (21/12):** Clinical Status dan Verification Status wajib diisi, tanpa nilai default.

**Pemetaan ke PRD:** `tipe_input` = `default`, `kode_sistem` = `snomed`, `kategori` = `environment`, `zat_nama` = "House dust / Debu rumah". Kode SNOMED debu rumah belum diketahui, karena tidak terlihat di screenshot. Kode ini perlu dari body Postman.

## 2. Ruang lingkup

**Masuk:**
- Alergi terstruktur per pasien, dicatat dalam sebuah kunjungan.
- Kategori: `food`, `medication`, `environment`, dan `biologic`.
- Pengiriman lewat paket pasien yang sudah ada.
- Penonaktifan alergi lewat PUT dengan `clinicalStatus` `inactive`.

**Tidak masuk:**
- Hapus alergi. Data medis tidak dihapus, hanya dinonaktifkan.
- Backfill otomatis dari teks `pasien.alergi`. Setiap alergi lama harus diinput ulang oleh nakes.
- Alergi tanpa kunjungan. Lihat bagian 8.

## 3. Sumber data per field

| Field SATUSEHAT | Sumber | Keterangan |
|---|---|---|
| `identifier[0].system` | `http://sys-ids.kemkes.go.id/allergy/{Org_id}` | `Org_id` dari `organizationIdUntuk(env)` |
| `identifier[0].value` | `ALG-{pasien_alergi.id}` | Perlu dipastikan unik (lihat bagian 8) |
| `clinicalStatus` | `active` atau `inactive` dari `status_klinis` | Konstanta sistem `allergyintolerance-clinical` |
| `verificationStatus` | `confirmed` | Konstanta. Alergi dicatat nakes |
| `category[]` | `kategori` | `food`, `medication`, `environment`, atau `biologic` |
| `code.coding[0]` | `kode` dan `kode_sistem` | SNOMED untuk food dan environment. KFA produk (prefiks 93) untuk medication, sesuai contoh RS |
| `code.text` | `zat_nama` dan `reaksi` | Teks bebas untuk tampilan |
| `patient.reference` | `Patient/{ihs}` dari `satusehat_ids` (pasien) | Pasien harus sudah punya IHS |
| `encounter.reference` | `Encounter/{id}` dari `satusehat_ids` (kunjungan) | Encounter harus sudah terkirim |
| `recordedDate` | `tercatat_pada` dengan zona WITA (`+08:00`) | Pakai `SatuSehatFormat::waktu()` |
| `recorder.reference` | `Practitioner/{ihs}` dari `dicatat_oleh` | Dokter atau perawat yang mencatat, harus punya IHS |

Contoh di PRD sumber memakai `+07:00`. Klinik ini berada di WITA, jadi yang dipakai `+08:00`.

## 4. Data baru (additive)

**Tabel baru `pasien_alergi`:**

| Kolom | Tipe | Keterangan |
|---|---|---|
| `id` | bigint | PK |
| `pasien_id` | FK ke `pasien` | `restrictOnDelete` |
| `kunjungan_id` | FK ke `kunjungan`, nullable | Kunjungan tempat alergi dicatat |
| `kategori` | enum (`food`, `medication`, `environment`, `biologic`) | |
| `zat_nama` | varchar(150) | Nama zat untuk tampilan |
| `kode_sistem` | enum (`snomed`, `kfa`) | |
| `kode` | varchar(30) | Kode SNOMED atau KFA |
| `kode_display` | varchar(255), nullable | |
| `tipe_input` | enum (`default`, `zat_aktif`, `kelompok`) | Tab yang dipilih saat input |
| `catatan` | text, nullable | Kolom Notes |
| `manifestasi_kode` | varchar(30), nullable | Kode SNOMED untuk Reaction Manifestation |
| `manifestasi_display` | varchar(255), nullable | |
| `severity` | enum (`mild`, `moderate`, `severe`), wajib, tanpa default | Dipilih manual |
| `verifikasi` | enum (`confirmed`, `unconfirmed`, `presumed`, `refuted`, `entered-in-error`), wajib, tanpa default | Verification Status |
| `status_klinis` | enum (`active`, `inactive`, `resolved`), wajib, tanpa default | Tidak dihapus, hanya dinonaktifkan |
| `tercatat_pada` | datetime | Waktu dicatat, zona WITA |
| `dicatat_oleh` | FK ke `users` | |
| `timestamps` | | |

Kolom `pasien.alergi` tetap dan tidak diubah. Tampilan lama tidak berubah.

Kolom baru di `soap_note`: `alergi_status` (`ada` atau `tidak_ada`), nullable. Ini penanda "tidak ada alergi" yang tercatat eksplisit (keputusan 21/12).

Implementasi tahap 1 (21/12): `database/migrations/2026_12_24_000001_create_pasien_alergi_table.php`, `App\Models\PasienAlergi`, dan `App\Services\Pemeriksaan\AlergiService`. Belum ada halaman atau pengiriman.

**Remote ID:** `satusehat_ids` dengan `entity_type = 'alergi'` dan `entity_id = pasien_alergi.id`.

## 5. Revisi dan audit

- Alergi yang sudah terkirim tidak diedit langsung. Perubahan dilakukan dengan menonaktifkan alergi lama lalu mencatat alergi baru.
- Penonaktifan dikirim sebagai PUT dengan `clinicalStatus` `inactive`.
- Setiap create dan perubahan status dicatat ke activity log, dengan nilai sebelum dan sesudah, sesuai CLAUDE.md §5.
- Log pengiriman tidak memuat nama pasien. Payload memuat `display` nama pasien karena format SATUSEHAT memintanya, tetapi tidak boleh masuk `satusehat_logs` atau pesan error.

## 6. Alur kirim

1. Alergi dikirim lewat **paket pasien** yang sudah ada, sebagai item baru dengan urutan 40 (setelah Encounter, Condition, dan Observation).
2. Alergi hanya ikut paket kunjungan tempat ia dicatat. Syarat: Encounter kunjungan sudah terkirim, pasien dan pencatat punya IHS.
3. POST `AllergyIntolerance`. Respons `id` disimpan ke `satusehat_ids`.
4. Timeout: cari dulu dengan GET `AllergyIntolerance?patient=Patient/{ihs}` (diverifikasi 200 di sandbox). Cocokkan `identifier.value` `ALG-{id}` pada hasil. POST ulang hanya jika tidak ditemukan. Pencarian dengan `identifier` ditolak sandbox dengan 400, jadi tidak dipakai. Bentuk identifier di respons belum diverifikasi dengan data nyata.
5. 400 atau 404: ditandai gagal. Tidak diulang.
6. Penonaktifan: PUT dikirim lewat paket berikutnya dari kunjungan tempat alergi dinonaktifkan. (Keputusan ini perlu dikonfirmasi, lihat bagian 8.)

## 7. Izin dan pengujian

**Izin:**
- Catat alergi: `pemeriksaan` untuk perawat dan dokter yang sudah berhak membuka kunjungan.
- Kirim: `satusehat.kirim`.

**Pengujian:**
- Builder: kategori, kode, referensi, dan zona waktu WITA.
- Pastikan tidak ada nama pasien di log.
- Sandbox: alergi membutuhkan pasien dan Encounter, jadi **tidak bisa diuji di sandbox** sampai ada NIK uji. Sementara itu, uji pakai data sintetis di test.
- Production: satu pasien, dengan persetujuan pemilik, setelah pratinjau paket diperiksa.

## 8. Pertanyaan terbuka

1. **Alergi tanpa kunjungan.** Alergi yang diinput dari profil pasien tanpa kunjungan belum bisa dikirim karena tidak ada Encounter. Usulan: alergi wajib dicatat dalam kunjungan. Pemilik perlu menyetujui.
2. **Sumber kode SNOMED** untuk alergi makanan dan lingkungan. Aplikasi belum punya daftar ini. Usulan: master kecil berisi alergen yang sering dipakai, dengan kode dari sumber resmi.
3. **Alergi obat** memakai kode KFA produk (prefiks 93), seperti contoh Azithromycin di bagian 1a. Kode diisi manual oleh pemilik dari portal KFA. Aplikasi tidak mengambil kode dari portal.
4. **Body Postman untuk alergi lingkungan (debu rumah)** belum diterima. Dibutuhkan untuk kode SNOMED debu rumah. Screenshot UI sudah diterima (bagian 1c). Body obat (Azithromycin) sudah diterima dan dipakai sebagai contoh.
5. **Keunikan `identifier.value`.** Apakah `ALG-{id}` cukup unik per organisasi. Verifikasi.
6. **Penonaktifan lewat paket berikutnya.** Usulan ini perlu dikonfirmasi, karena penonaktifan bisa terjadi jauh setelah kunjungan asal.
7. **Wajib diisi. Diputuskan (21/12):** SOAP boleh disimpan tanpa alergi hanya jika pasien memang tidak punya alergi, dan keadaan itu harus tercatat secara eksplisit lewat pilihan "tidak ada alergi". Tidak boleh dibiarkan kosong. Usulan lokasi penanda: kolom `alergi_status` (`ada` atau `tidak_ada`) pada data SOAP. Lokasinya dicek ulang saat implementasi.
8. **Edit setelah SOAP final. Diputuskan (21/12):** lewat revisi SOAP, oleh dokter, dengan alasan, dan dicatat di activity log sesuai CLAUDE.md §5.
9. **Tipe untuk contoh Azithromycin. Dijawab (21/12):** tab Zat Aktif. Kode yang dikirim tetap produk KFA prefiks 93. Konsekuensinya, tipe Zat Aktif tidak menghasilkan kode 91 seperti dugaan awal. Pertanyaan lanjutan: apakah tab Zat Aktif di SIMRS selalu mengirim kode 93, atau ada kasus yang mengirim kode 91.
10. **Kelompok Alergi Obat. Ditunda (21/12):** sumber data kelompok belum ada. Tipe ini tidak masuk fase pertama. Fase pertama hanya mencakup tipe Default dan Zat Aktif.

## 9. Urutan kerja

1. Migration: tabel `pasien_alergi`.
2. Form input alergi terstruktur di Pemeriksaan (kategori, zat, kode, reaksi), dengan pembatasan hanya pada kunjungan yang sedang dikerjakan.
3. Audit log untuk create dan perubahan status.
4. `AllergyIntoleranceBuilder` dan item `ResourceSatuSehat` di registry dengan urutan 40.
5. Penonaktifan dan PUT.
6. Test, lalu uji dengan pasien produksi yang disetujui.

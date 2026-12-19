# PRD: Pengiriman Pemeriksaan Fisik (Observation) ke SATUSEHAT

Status: **Arah sudah disetujui. Menunggu dua hal sebelum implementasi: kode SNOMED tingkat kesadaran dan endpoint SpO2, GDS, BB, TB (bagian 8).**
Sumber: `docs/pemeriksaan_fisik.md` (6 endpoint Postman, folder "04. Hasil Pemeriksaan Fisik").

---

## 1. Latar belakang dan tujuan

Pemeriksaan fisik (tanda vital) yang dicatat perawat dikirim ke SATUSEHAT sebagai resource **Observation**, terhubung ke Encounter kunjungan yang sudah terkirim. Tujuannya:
- Mengirim tanda vital yang sudah final, per kunjungan.
- Tidak mengubah data medis yang sudah tercatat di aplikasi.
- Setiap pengiriman tercatat dan bisa dilacak, tanpa menyimpan identitas pasien di log.

---

## 2. Ruang lingkup

**Termasuk (6 endpoint dari dokumentasi):**

| No | Parameter | LOINC | Nilai | Satuan (UCUM) |
|----|-----------|-------|-------|---------------|
| 1 | TD Sistolik | 8480-6 | `valueQuantity` | mm[Hg] |
| 2 | TD Diastolik | 8462-4 | `valueQuantity` | mm[Hg] |
| 3 | Suhu tubuh | 8310-5 | `valueQuantity` | Cel |
| 4 | Denyut jantung (nadi) | 8867-4 | `valueQuantity` | {beats}/min |
| 5 | Pernapasan | 9279-1 | `valueQuantity` | /min |
| 6 | Tingkat kesadaran | 67775-7 | `valueCodeableConcept` (SNOMED) | - |

**Juga dikirim (keputusan Anda), tetapi endpoint dan kode LOINC-nya belum ada di dokumentasi:** SpO2, GDS, berat badan (BB), tinggi badan (TB). Lihat bagian 8.

---

## 3. Kondisi aplikasi saat ini (gap analysis)

| Parameter | Ada di aplikasi? | Tempat | Catatan |
|-----------|------------------|--------|---------|
| TD | Ya, tapi **satu string** | `asesmen_perawat.tekanan_darah` (contoh "108/78") | Akan dipisah menjadi dua input (lihat bagian 6). |
| Nadi | Ya | `asesmen_perawat.nadi` | Siap pakai. |
| Pernapasan | Ya | `asesmen_perawat.frekuensi_napas` | Siap pakai. |
| Suhu | Ya | `asesmen_perawat.suhu` | Siap pakai. |
| Tingkat kesadaran | **Tidak ada** | - | Perlu kolom, input, dan mapping SNOMED. |
| SpO2 | Ya | `asesmen_perawat.saturasi` | Perlu endpoint dan LOINC. |
| GDS | Ya | `asesmen_perawat.gds` | Perlu endpoint dan LOINC. |
| BB, TB | Ya | `asesmen_perawat.berat_badan`, `tinggi_badan` | Perlu endpoint dan LOINC. |
| Waktu pengukuran | Tidak perlu | - | Memakai waktu finalisasi asesmen (keputusan 3). |

**Kesimpulan gap:**
1. Tingkat kesadaran belum ada di menu. Ini perubahan menu dan perubahan data.
2. TD perlu dipisah menjadi dua nilai.
3. Waktu pengiriman memakai `finalized_at`, sehingga tidak perlu kolom waktu baru.

---

## 4. Pemetaan data yang dibutuhkan untuk pengiriman

| Field FHIR | Sumber di aplikasi | Status |
|------------|--------------------|--------|
| `subject` (Patient) | IHS pasien dari `satusehat_ids` (environment aktif) | Sudah ada |
| `encounter` | ID Encounter remote dari `satusehat_ids` (kunjungan) | Sudah ada. Encounter harus terkirim dulu. |
| `performer` (Practitioner) | **IHS perawat** yang mengisi asesmen | Sudah ada di `satusehat_ids` (entity perawat) |
| `effectiveDateTime` dan `issued` | `asesmen_perawat.finalized_at` | Sudah ada |
| `valueQuantity` / `valueCodeableConcept` | Kolom asesmen perawat | Sudah ada, kecuali kesadaran |
| `status` | `final`, karena hanya asesmen final yang dikirim | Sudah diputuskan |

---

## 5. Aturan pengiriman

1. **Urutan:** Encounter dikirim dulu. Observation hanya dikirim setelah Encounter punya ID di SATUSEHAT.
2. **Hanya asesmen final** (`is_final = true`) yang dikirim.
3. **Satu Observation per parameter per kunjungan.** Parameter yang kosong tidak dikirim, dan tidak dikirim sebagai nilai 0.
4. **Dedup:** sebelum POST ulang setelah timeout, cari dulu Observation dengan kombinasi Patient, Encounter, dan kode LOINC. Kalau ketemu, ID-nya disimpan dan POST tidak dilakukan.
5. **Revisi:** Observation yang sudah punya ID diperbarui dengan PUT, bukan dibuat ulang.
6. **Gagal permanen (400, 404):** tidak diulang, sama seperti Encounter dan Condition.
7. **Log:** hanya ringkasan (parameter, ID, status HTTP), tanpa nilai pasien dan identitas.
8. **Kirim otomatis:** mengikuti saklar yang sama dengan Encounter. Default OFF.

---

## 6. Perubahan menu pemeriksaan fisik

1. **TD dipisah menjadi dua input:** Sistolik dan Diastolik, keduanya angka. Validasi: sistolik harus lebih besar dari diastolik.
2. **Tingkat kesadaran:** dropdown dengan pilihan yang disepakati (menunggu kode SNOMED, lihat bagian 8).
3. **Catatan di bawah form:** *"Data pemeriksaan fisik ini akan dikirim ke SATUSEHAT setelah asesmen perawat difinalisasi."*
4. **Status kirim per parameter** di detail kunjungan, mengikuti tampilan Encounter dan Condition.
5. Data lama yang hanya punya `tekanan_darah` berbentuk string tidak dikirim sebagai TD, kecuali ada keputusan terpisah.

**Perubahan data:** kolom baru `tekanan_sistolik`, `tekanan_diastolik`, dan `tingkat_kesadaran`. Kolom `tekanan_darah` tetap diisi dari dua input itu untuk tampilan lama.

---

## 7. Tahapan implementasi

| Tahap | Isi | Persetujuan |
|-------|-----|-------------|
| 1 | Migration: kolom TD terpisah dan tingkat kesadaran. Tidak mengubah data lama. | Setelah bagian 8 terjawab |
| 2 | Input menu (TD dua kolom, kesadaran, catatan) dan validasinya. | Setelah tahap 1 |
| 3 | Builder Observation (tanpa HTTP), dengan unit test. | Setelah tahap 2 |
| 4 | Service pengiriman (POST, PUT, dedup), dengan `Http::fake()`. | Setelah tahap 3 |
| 5 | Job antrean dan pemicu setelah Encounter terkirim. | Setelah tahap 4 |
| 6 | Tampilan status kirim, lalu tes di production dengan satu kunjungan. | Setelah tahap 5 |

---

## 8. Yang masih menunggu

1. **Kode SNOMED tingkat kesadaran.** Anda belum punya daftar pilihan. Saya tidak akan menebak kode SNOMED. Yang dibutuhkan:
   - Daftar pilihan yang dipakai klinik, misalnya Compos mentis, Somnolen, Sopor, Koma.
   - Kode SNOMED untuk tiap pilihan, dari sumber resmi (SNOMED CT atau value set Kemkes). Dokumentasi hanya memberi satu contoh, yaitu 248234008 (Mentally alert).
2. **Endpoint SpO2, GDS, BB, TB.** Anda menjawab "ya dikirim", tetapi dokumentasi ini tidak punya endpoint-nya. Yang dibutuhkan: request Postman untuk masing-masing parameter, atau kode LOINC-nya.

---

## 9. Risiko

- **Duplikat** kalau timeout lalu dikirim ulang. Mitigasi: pencarian sebelum POST (bagian 5.4).
- **Kode kesadaran salah** akan ditolak SATUSEHAT, atau tercatat keliru. Mitigasi: kode disetujui dulu sebelum dipakai.
- **Waktu finalisasi** bisa berbeda dari waktu pengukuran, kalau asesmen difinalisasi jauh setelah diukur. Ini diterima sesuai keputusan, dan perlu diingat saat membaca data.
- **Data lama** tidak punya kolom baru. Kunjungan lama tidak dikirim tanpa keputusan terpisah.

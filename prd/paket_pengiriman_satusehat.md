# PRD: Paket Pengiriman SATUSEHAT per Kunjungan

Status: **DRAFT, menunggu persetujuan sebelum implementasi.**
Terkait: `prd/pengiriman_data_satusehat.md`, `prd/pemeriksaan_fisik_satusehat.md`.

---

## 1. Tujuan

Semua resource satu kunjungan (Encounter, diagnosa, pemeriksaan fisik, dan resource lain di kemudian hari) disiapkan dan divalidasi dulu sebagai **satu paket**. Paket ditinjau, lalu dikirim berurutan dari data yang sudah dibekukan.

Manfaat:
- Yang dikirim sama dengan yang ditinjau. Tidak ada data yang berubah di tengah jalan.
- Kalau ada data yang belum lengkap, paket tidak dibuat dan halaman menyebut apa yang kurang.
- Resource baru cukup ditambahkan sebagai satu kelas baru, tanpa mengubah alur utama.

**Di luar lingkup:** mengubah cara kirim ke API SATUSEHAT. Tetap satu request per resource (bukan Bundle transaction).

---

## 2. Alur

```
[Bangun]  → tiap builder membuat item dan memvalidasi datanya
             ├─ ada yang kurang → paket status "tidak_lengkap", tidak ada request
             └─ lengkap         → paket "siap", payload dibekukan dan di-hash
[Kirim]   → item dikirim berurutan dari payload beku
             ├─ sukses          → remote_id disimpan
             ├─ 400 / 404       → item "gagal" (permanen), item lain tetap dicoba bila tidak bergantung
             ├─ timeout         → cari dulu, POST ulang hanya jika tidak ditemukan
             └─ kuota / auth / server → hentikan, sisa item "pending"
```

---

## 3. Data

**Tabel `satusehat_paket`** (satu baris per kunjungan per environment per percobaan):

| Kolom | Keterangan |
|-------|------------|
| `kunjungan_id` | Kunjungan yang dibungkus |
| `environment` | sandbox atau production |
| `status` | `tidak_lengkap`, `siap`, `berjalan`, `selesai`, `sebagian`, `gagal` |
| `kekurangan` | Daftar yang belum lengkap (JSON), hanya saat `tidak_lengkap` |
| `hash_sumber` | Hash data sumber saat dibangun, untuk mendeteksi perubahan |
| `dibangun_at`, `dikirim_at` | Waktu |

**Tabel `satusehat_paket_item`** (satu baris per resource dalam paket):

| Kolom | Keterangan |
|-------|------------|
| `paket_id`, `urutan` | Relasi dan urutan kirim |
| `tipe` | `encounter`, `condition`, `observation`, dan tipe lain di masa depan |
| `kunci_lokal` | Kunci unik lokal, misalnya `KJN-60`, `DX-12`, `OBS-td_sistolik-45` |
| `payload` | JSON beku, dibangun saat paket dibuat |
| `status` | `pending`, `terkirim`, `sudah_ada`, `gagal`, `timeout` |
| `remote_id`, `error_msg`, `percobaan`, `dikirim_at` | Hasil kirim |

**Penyimpanan ID:** tetap memakai tabel yang sudah ada (`satusehat_ids`, `satusehat_conditions`, `satusehat_observations`). `satusehat_paket_item.remote_id` hanya salinan untuk ringkasan paket. Sumber kebenarannya tetap tabel lama, sehingga tidak ada dua sumber ID yang bisa berbeda.

Migration hanya menambah tabel. Tidak ada data lama yang diubah.

---

## 4. Komponen kode

- **`PaketBuilder`** (service): mengumpulkan semua builder terdaftar untuk satu kunjungan.
- **Interface `ResourceSatuSehat`** dengan method:
  - `tipe(): string`
  - `urutan(): int`
  - `bangun(Kunjungan $k, string $env): array` mengembalikan item, atau melempar `KekuranganData` dengan daftar yang kurang.
  - `kirim(PaketItem $item): HasilKirim`
- **Registri** berisi daftar kelas: `EncounterResource`, `ConditionResource`, `ObservationResource`. Resource baru hanya perlu ditambahkan ke daftar ini.
- **`PaketKirimService`**: mengurutkan item, mengirim, dan menangani hasil sesuai bagian 2.
- **Job** `KirimPaketJob` di queue `satusehat`. Dipakai untuk pengiriman manual dan, nanti, otomatis.

**Catatan urutan:** Encounter dikirim pertama, tanpa diagnosa. Condition dikirim setelah Encounter punya ID. Observation dikirim setelah Encounter punya ID. Encounter diperbarui dengan PUT (menyertakan diagnosa) setelah semua Condition punya ID. Ini sama seperti alur yang sudah ada.

---

## 5. Aturan

1. **Paket dibekukan.** Payload disimpan saat paket dibangun dan itulah yang dikirim.
2. **Deteksi perubahan.** Sebelum kirim, hash data sumber dibandingkan dengan `hash_sumber`. Kalau berbeda, paket ditandai `tidak_lengkap` dengan alasan "data berubah sejak dibangun", dan harus dibangun ulang.
3. **Tidak ada pengiriman ganda.** Item yang sudah `terkirim` atau `sudah_ada` dilewati. Item yang sudah punya `remote_id` di tabel sumber tidak dikirim ulang.
4. **Ketergantungan.** Item yang bergantung pada Encounter (Condition, Observation) tidak dikirim kalau Encounter gagal.
5. **Gagal permanen** (400, 404) tidak diulang otomatis. Harus diperbaiki datanya, lalu paket dibangun ulang.
6. **Log** hanya berisi ringkasan (tipe, kunci lokal, status, kode HTTP). Tidak ada nama atau NIK pasien.
7. **Kirim otomatis** tetap OFF untuk paket sampai ada persetujuan terpisah.
8. **Permission** `satusehat.kirim` untuk membangun dan mengirim.

---

## 6. Halaman Pengiriman Data

- Tombol **Bangun paket** per kunjungan. Hasilnya menampilkan daftar item dengan status "siap" atau daftar kekurangan.
- Tombol **Kirim paket** hanya aktif untuk paket `siap`. Sebelum kirim, tampilkan ringkasan: jumlah item per tipe, dan environment yang aktif.
- Tombol **Payload** per item, untuk melihat payload beku.
- Kolom status diganti dengan status paket, dengan rincian per tipe.

---

## 7. Tahapan

| Tahap | Isi | Catatan |
|-------|-----|---------|
| 1 | Migration tabel paket dan item (additive) | Tidak mengubah data lama |
| 2 | Interface, registri, dan adaptasi builder yang sudah ada (Encounter, Condition, Observation) | Builder lama tidak diubah perilakunya |
| 3 | `PaketBuilder` dan deteksi perubahan (hash), dengan test | Tanpa HTTP |
| 4 | `PaketKirimService` dan `KirimPaketJob`, dengan `Http::fake()` | Termasuk urutan dan ketergantungan |
| 5 | Halaman: tombol bangun, kirim, dan rincian status | Diuji di browser |
| 6 | Uji sandbox end-to-end, lalu production satu kunjungan dengan persetujuan | |

Pemeriksaan fisik (Observation) masuk sebagai resource pertama yang memakai registri ini. Revisi (PUT) untuk Observation menyusul sesudah tahap 4.

---

## 8. Keputusan yang masih terbuka

1. **Paket per kunjungan atau per pasien?** Usulan: per kunjungan. Sesuai dengan Encounter sebagai unit utama.
2. **Berapa banyak percobaan per paket?** Usulan: paket baru dibuat setiap kali kirim ulang setelah perbaikan data. Riwayat paket lama tetap disimpan.
3. **Apakah paket boleh dibatalkan** setelah sebagian item terkirim? Usulan: tidak. Hanya bisa ditandai, dan pembatalan di SATUSEHAT menunggu desain tersendiri.

---

## 9. Keputusan (disetujui)

1. **Paket per pasien.** Satu paket memuat semua kunjungan yang dipilih untuk satu pasien. Setiap item tetap punya `kunjungan_id`.
2. **Kirim ulang setelah perbaikan membuat paket baru.** Riwayat paket lama disimpan.
3. **Kegagalan dilaporkan dengan penyebabnya**, supaya bisa diperbaiki. Paket gagal menampilkan kode dan pesan per item.

## 10. Placeholder referensi Encounter

Payload dibekukan saat paket dibangun, tetapi ID Encounter baru ada setelah Encounter terkirim. Maka:
- Referensi `Encounter/...` pada Condition dan Observation memakai placeholder `PLACEHOLDER-ENCOUNTER`.
- Saat pengiriman, placeholder itu diganti dengan ID Encounter yang sudah tersimpan. Bagian lain payload tetap beku.
- Pengganti ini satu-satunya perubahan pada payload beku, dan dicatat di log.

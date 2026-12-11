# PRD: Input Resep dari Menu Kasir

**Nama fitur:** Resep Kasir
**Status:** FASE 1 SELESAI DIIMPLEMENTASI — non-racikan dari menu kasir
**Tanggal:** 27 November 2026
**Pemilik proses:** Klinik
**Modul terkait:** Kasir/Billing, Pemeriksaan, Farmasi, Inventory, Audit

### Status implementasi fase 1

Fase 1 sudah diimplementasikan dengan cakupan:

- tab **Resep** terpisah dari **Obat Langsung**;
- input resep non-racikan dari billing yang belum lunas;
- dokter pemberi resep otomatis mengikuti dokter pada kunjungan;
- simpan resep sebagai `menunggu` tanpa memotong stok;
- tombol **Simpan dan Konfirmasi sebagai Apoteker** untuk user dengan permission farmasi;
- stok dipotong atomik dan mutasi stok dicatat melalui service konfirmasi bersama;
- resep terkunci dimuat ulang ke billing;
- permission `resep.kasir.create` dan `resep.kasir.confirm`;
- test fitur fase 1 pada `tests/Feature/ResepKasirTest.php`.

Racikan, pemilihan dokter selain dokter kunjungan, dan Order Susulan tetap menjadi tahap lanjutan.

### Status implementasi fase 2 (fondasi data dan audit)

- Migration baru `2026_11_28_000001_add_input_audit_to_resep_table.php` menambah kolom `resep.sumber_input` (`pemeriksaan` | `kasir`, default `pemeriksaan` untuk data lama), `resep.input_oleh` (FK `users`, null on delete), `resep.input_at`, serta index `(sumber_input, input_at)`.
- Resep dari menu kasir tersimpan dengan `sumber_input = kasir`; resep dari pemeriksaan dengan `sumber_input = pemeriksaan`. Keduanya mencatat `input_oleh` dan `input_at`.
- Activity log konfirmasi mencatat `sumber_konfirmasi` (`farmasi` | `kasir`), `sumber_input`, dan `input_oleh`.
- Dokter pemberi resep tetap mengikuti dokter kunjungan (keputusan fase 2).
- Production: migration dijalankan lewat prosedur deploy (`update.sh`) setelah backup database.

### Status implementasi fase 3 (menutup celah kriteria penerimaan)

- Peringatan obat ganda (kriteria 18.6): jika obat yang sama tercatat sebagai item resep dan sebagai Obat Langsung pada kunjungan yang sama, halaman tagihan menampilkan banner peringatan di atas rincian tagihan. Peringatan tidak memblokir pembayaran; keputusan tetap di kasir.
- Test hak akses (kriteria 18.1): user tanpa `resep.kasir.create` tidak bisa menyimpan resep, dan user tanpa `resep.kasir.confirm` tidak bisa memotong stok. Ditolak sebelum ada data tersimpan.

### Perbaikan: edit/hapus resep kasir yang masih 'menunggu' (5 Desember 2026)

Setelah "Simpan Resep Menunggu" diklik, draft (`$resepCart`) di-reset dan item yang sudah tersimpan tidak pernah tampil lagi di UI manapun untuk diedit/dihapus — `InvoiceService::buildItems()` hanya mengambil resep `is_locked = true` ke Rincian Tagihan, jadi resep `menunggu` memang tidak pernah masuk ke sana. Gap ini ditutup:

- Tab Resep sekarang menampilkan seksi **"Resep Tersimpan (Menunggu Konfirmasi Apoteker)"** terpisah dari form tambah obat baru, berisi item resep `sumber_input = kasir` dan `is_locked = false` milik kunjungan yang sedang dibuka.
- Tiap item bisa diedit (qty + aturan pakai, dengan validasi stok ulang) atau dihapus. Server memvalidasi ulang `is_locked`, `sumber_input`, dan `kunjungan_id` di setiap aksi — bukan hanya menyembunyikan tombol di Blade.
- Resep yang sudah dikonfirmasi apoteker (`is_locked = true`) tidak lagi tampil di seksi ini, dan percobaan edit/hapus terhadapnya ditolak di server.
- Resep dari modul Pemeriksaan (`sumber_input = pemeriksaan`) sengaja TIDAK ditampilkan/diedit di sini — tetap lewat menu Farmasi (`ResepFarmasi.php`), konsisten dengan pemisahan wewenang kasir vs farmasi.
- Setiap edit/hapus item resep menunggu dicatat ke activity log (`activity('resep')`), sesuai aturan audit data medis.
- Test baru di `tests/Feature/ResepKasirTest.php` (7 test): tampil di daftar menunggu, edit qty/signa, edit ditolak saat stok kurang, hapus item, hapus item terakhir ikut membuang baris resep kosong, resep terkunci tidak bisa diedit/dihapus, user tanpa permission ditolak.

### Perbaikan: batalkan konfirmasi resep kasir langsung dari panel billing (5 Desember 2026)

Permintaan user: resep yang **sudah dikonfirmasi** (stok sudah terpotong, sudah masuk Rincian Tagihan) perlu bisa dibatalkan dari menu kasir sendiri, tanpa pindah ke menu Farmasi.

- Logika `batalkanKonfirmasi()` yang sebelumnya hanya ada di `ResepFarmasi.php` dipindah ke `ResepKonfirmasiService::batalkan()` (disatukan dengan `konfirmasi()`, parameter `$sumber` sama seperti sebelumnya: `'farmasi'` | `'kasir'`). `ResepFarmasi.php` kini hanya memanggil service ini — tidak ada perubahan perilaku di menu Farmasi.
- Tab Resep kasir menampilkan seksi baru **"Resep Terkonfirmasi (Sudah Masuk Tagihan)"** (di atas seksi "Menunggu"), berisi resep `sumber_input = kasir` dan `is_locked = true` milik kunjungan ybs, dengan tombol **Batalkan Konfirmasi** per resep.
- Membatalkan konfirmasi: mengembalikan stok (dengan `MutasiStok` tipe `penyesuaian_masuk`), membuka kunci resep (`is_locked = false`, `status = 'menunggu'`), lalu me-refresh invoice (`fetchTagihan()`) sehingga baris obatnya otomatis hilang dari Rincian Tagihan. Resep langsung pindah ke seksi "Menunggu" dan bisa diedit lagi di situ.
- Ditolak kalau billing sudah `lunas` (sama seperti aturan lama di Farmasi).
- Permission: `resep.kasir.confirm` (sama dengan hak konfirmasi — wajar karena ini kebalikannya, dibatasi ke role apoteker/kasir-apoteker, bukan sembarang kasir).
- Dicatat ke activity log (`activity('resep')`, aksi `batalkan_konfirmasi_resep`, `sumber_pembatalan`).
- Test baru (4): tampil di daftar terkonfirmasi (dan hilang dari menunggu), batalkan berhasil mengembalikan stok dan menghapus item dari tagihan, ditolak saat billing lunas, user tanpa permission ditolak. Total `ResepKasirTest` 20/20 lulus.

### Perbaikan: resep dari modul Pemeriksaan (dokter) juga bisa dikelola dari kasir (5 Desember 2026)

Permintaan user: setelah fitur edit/hapus/batalkan-konfirmasi di atas dicoba, user juga meminta resep yang diinput **dokter** dari modul Pemeriksaan (`sumber_input = 'pemeriksaan'`) bisa dikelola dari kasir dengan cara yang sama -- sebelumnya kedua computed (`resepMenungguItems`, `resepTerkonfirmasiList`) sengaja dibatasi hanya `sumber_input = 'kasir'`.

- Filter `sumber_input = 'kasir'` DIHAPUS dari `resepMenungguItems()` dan `resepTerkonfirmasiList()` -- sekarang menampilkan resep non-racikan APAPUN sumbernya (kasir maupun pemeriksaan) untuk kunjungan yang sedang dibuka.
- **Racikan tetap sepenuhnya dikecualikan**, konsisten dengan keputusan hold racikan di kasir ([[resep-kasir-racikan-hold]]): resep yang mengandung racikan (baik racikan murni maupun campuran dengan item biasa) TIDAK ditampilkan sama sekali di kedua seksi ini, dengan `whereDoesntHave('racikan')` di level query DAN guard ulang di server (`$resep->racikan->isNotEmpty()`) di setiap method aksi (`openEditResepItem`, `saveEditResepItem`, `hapusItemResepMenunggu`, `batalkanKonfirmasiResepKasir`) -- bukan cuma disembunyikan di daftar, supaya ID item/resep racikan tidak bisa "disusupi" langsung lewat `wire:click` yang dimodifikasi di browser.
- Resep racikan tetap sepenuhnya dikelola lewat menu Farmasi (`ResepFarmasi.php`), tidak berubah.
- Permission tidak berubah: `resep.kasir.create` (edit/hapus saat menunggu), `resep.kasir.confirm` (batalkan konfirmasi) -- yang berubah hanya cakupan resep yang TERLIHAT, bukan hak aksesnya.
- Test baru (3): resep dari Pemeriksaan tampil & bisa diedit/dihapus saat menunggu, resep dari Pemeriksaan yang sudah terkonfirmasi tampil & bisa dibatalkan, resep berisi racikan tidak tampil di manapun dan ditolak server walau ID dipaksa langsung. Total `ResepKasirTest` 23/23 lulus.

### Perbaikan: konfirmasi resep menunggu langsung dari panel billing (11 Desember 2026)

Laporan user: setelah klik **"Simpan Resep Menunggu"**, tidak ada cara mengonfirmasinya dari kasir -- tombol **"Simpan dan Konfirmasi sebagai Apoteker"** cuma berlaku untuk item baru yang masih di form (`$resepCart`), bukan untuk resep yang sudah tersimpan di seksi "Resep Tersimpan (Menunggu Konfirmasi Apoteker)". Satu-satunya jalur sebelumnya: pindah ke menu Farmasi > Resep > tab Menunggu.

- Method baru `TagihanPasien::konfirmasiResepKasirDariMenunggu(int $resepId)`: memanggil `ResepKonfirmasiService::konfirmasi()` yang sama dengan menu Farmasi (row lock + potong stok + mutasi stok dalam satu transaksi) -- tidak ada logika stok kedua yang terpisah.
- Berlaku untuk resep sumber `kasir` maupun `pemeriksaan` (konsisten dengan `resepMenungguItems()`), tapi resep berisi racikan tetap ditolak di sini -- racikan hanya dikonfirmasi lewat menu Farmasi, sama seperti `batalkanKonfirmasiResepKasir()`.
- Tombol centang hijau baru di tiap baris seksi "Resep Tersimpan", digerbang `@can('resep.kasir.confirm')` sama seperti tombol lain di seksi tersebut.
- Permission: `resep.kasir.confirm` (sama dengan konfirmasi lain, tidak ada permission baru).
- Test baru (5): konfirmasi berhasil (stok terpotong, pindah ke daftar terkonfirmasi), ditolak saat stok kurang (resep tetap menunggu), user tanpa permission ditolak, resep dari Pemeriksaan juga bisa dikonfirmasi, resep berisi racikan ditolak walau ID dipaksa langsung. Total `ResepKasirTest` 28/28 lulus.

---

## 1. Ringkasan Eksekutif

Fitur ini memungkinkan staf yang sedang bertugas sebagai kasir sekaligus apoteker untuk memasukkan resep dari menu kasir pada billing pasien yang belum lunas.

Fitur ini bukan sekadar menambahkan obat langsung ke invoice. Fitur harus membuat **resep medis** yang tetap melalui tahapan validasi dan konfirmasi farmasi sebelum masuk ke billing:

```text
Kasir memilih pasien dan billing
        ↓
Input resep non-racikan
        ↓
Pilih dokter pemberi resep
        ↓
Simpan sebagai resep menunggu
        ↓
Staff melakukan konfirmasi sebagai apoteker
        ↓
Stok dicek dan dipotong secara atomik
        ↓
Resep dikunci
        ↓
Invoice dimuat ulang dan obat resep masuk billing
        ↓
Staff memproses pembayaran sebagai kasir
```

Satu orang boleh menjalankan beberapa fungsi pada proses ini. Sistem tetap membedakan setiap tahap berdasarkan aksi, permission, user, dan timestamp supaya audit medis, farmasi, stok, serta keuangan tetap dapat ditelusuri.

Fitur **Obat Langsung** yang sudah ada tetap dipertahankan untuk obat yang memang boleh dijual tanpa resep. Fitur tersebut tidak menghasilkan data `resep` dan tidak digabung dengan fitur Resep Kasir.

---

## 2. Latar Belakang dan Masalah

### 2.1 Kondisi operasional

Klinik memiliki staf terbatas. Dalam kondisi tertentu satu staf dapat menjalankan tugas sebagai:

- perawat,
- apoteker,
- kasir.

Alur aplikasi saat ini memisahkan pembuatan resep di pemeriksaan, konfirmasi resep di farmasi, dan pembayaran di kasir. Pemisahan modul tetap benar secara tanggung jawab, tetapi alur operasional menjadi kurang praktis ketika ketiga tugas dilakukan oleh orang yang sama.

### 2.2 Kondisi sistem saat ini

1. Resep medis dibuat melalui komponen pemeriksaan [ResepObat.php](../app/Livewire/Pemeriksaan/ResepObat.php).
2. Resep memiliki `dokter_id`, `kunjungan_id`, status, serta item non-racikan/racikan.
3. Apoteker mengonfirmasi resep melalui [ResepFarmasi.php](../app/Livewire/Farmasi/ResepFarmasi.php).
4. Konfirmasi resep:
   - mengunci resep,
   - mengecek stok kembali di dalam transaksi,
   - memotong stok,
   - mencatat mutasi stok,
   - mengubah status menjadi `siap`.
5. [InvoiceService.php](../app/Services/InvoiceService.php) hanya mengambil resep yang sudah `is_locked = true` ke billing.
6. Pembayaran menolak billing yang masih memiliki resep belum dikonfirmasi.
7. Menu kasir sudah memiliki tab **Obat**, tetapi tab tersebut adalah obat langsung/non-resep melalui [BhpKasirService.php](../app/Services/Kasir/BhpKasirService.php).

### 2.3 Masalah yang ingin diselesaikan

- Staf rangkap harus berpindah konteks terlalu banyak untuk memasukkan resep, mengonfirmasi resep, lalu membayar.
- Input obat langsung tidak cukup untuk kebutuhan yang harus tercatat sebagai resep karena tidak memiliki aturan pakai dan dokter pemberi resep.
- Pembuatan resep dari kasir belum memiliki alur yang aman untuk membedakan obat langsung dan resep medis.

---

## 3. Tujuan

### 3.1 Tujuan utama

1. Memungkinkan input resep dari billing pasien yang belum lunas.
2. Memungkinkan staf apoteker yang sama mengonfirmasi resep tanpa menunggu staf lain.
3. Memastikan resep tetap memiliki dokter pemberi resep yang jelas.
4. Memastikan stok hanya dipotong melalui proses konfirmasi resep yang aman.
5. Memasukkan resep yang sudah dikunci ke billing secara otomatis.
6. Mempertahankan kemampuan staf yang sama untuk melanjutkan pembayaran sebagai kasir.
7. Menyediakan jejak audit siapa yang menginput, mengonfirmasi, dan membayar.

### 3.2 Tujuan non-fungsional

- Tidak mengubah arti resep yang sudah ada.
- Tidak mengizinkan resep masuk billing sebelum dikonfirmasi.
- Tidak mengizinkan perubahan resep atau billing setelah terkunci/lunas.
- Tidak membuat stok negatif.
- Aman terhadap klik ganda dan dua request bersamaan.
- Tetap sesuai dengan pembagian permission aplikasi.

---

## 4. Di Luar Ruang Lingkup

Hal-hal berikut tidak termasuk fase pertama:

1. Mengubah resep yang sudah terkunci.
2. Menambah resep ke billing yang sudah lunas.
3. Menghapus atau mengedit resep tanpa audit.
4. Mengganti dokter pemberi resep secara otomatis dengan user kasir/apoteker.
5. Mengizinkan kasir menetapkan diagnosis.
6. Mengizinkan kasir membuat keputusan klinis atas nama dokter.
7. Mengubah alur retur resep yang sudah ada.
8. Mengubah mekanisme Order Susulan untuk billing yang sudah lunas.
9. Mengubah harga master obat.
10. Mengubah mekanisme stok yang sudah dipakai oleh konfirmasi farmasi.
11. Resep racikan pada fase pertama.
12. Integrasi SATUSEHAT.

---

## 5. Definisi Istilah

| Istilah | Definisi |
|---|---|
| Obat Langsung | Obat yang ditambahkan dari tab Obat kasir tanpa membuat resep medis. Mekanisme ini sudah ada. |
| Resep Kasir | Resep medis non-racikan yang dimulai dari menu kasir, kemudian dikonfirmasi melalui tahap apoteker. |
| Dokter Pemberi Resep | Dokter yang bertanggung jawab atas resep. Tidak boleh otomatis diisi dengan user apoteker/kasir. |
| Input Resep | Tahap membuat atau menyimpan resep dalam status menunggu. |
| Konfirmasi Resep | Tahap apoteker memeriksa resep, mengunci resep, memotong stok, dan mencatat mutasi stok. |
| Billing Belum Lunas | Invoice dengan status `belum_bayar`; masih dapat menerima perubahan klinis sesuai aturan. |
| Billing Lunas | Invoice dengan status `lunas`; tidak boleh diubah untuk menambahkan obat baru. |
| Staf Rangkap | Satu user yang memiliki lebih dari satu role atau menjalankan lebih dari satu fungsi operasional. |

---

## 6. Aktor dan Tanggung Jawab

### 6.1 Dokter

- Menjadi dokter pemberi resep.
- Menentukan atau mengesahkan obat dan aturan pakai sesuai kebijakan klinik.
- Tidak digantikan identitasnya oleh user kasir/apoteker.

### 6.2 Perawat

- Mengisi asesmen dan tanda vital sesuai alur klinik.
- Tidak otomatis memperoleh kewenangan membuat resep hanya karena memiliki akses billing.

### 6.3 Apoteker

- Memeriksa resep.
- Memastikan obat dan jumlah dapat dipenuhi.
- Mengonfirmasi resep.
- Menyebabkan stok dipotong dan mutasi stok tercatat.
- Bertanggung jawab atas tahap farmasi.

### 6.4 Kasir

- Memilih pasien dan billing.
- Menginput resep dari menu kasir jika memiliki permission yang sesuai.
- Memproses pembayaran setelah seluruh resep pending selesai.

### 6.5 Staf rangkap

Jika satu user menjalankan beberapa fungsi, user tersebut tetap harus melakukan tahap secara berurutan:

```text
Input resep → konfirmasi sebagai apoteker → pembayaran sebagai kasir
```

Sistem tidak perlu memaksa user berbeda, tetapi setiap aksi harus dicatat sebagai aktivitas terpisah.

---

## 7. Keputusan Produk yang Direkomendasikan

### 7.1 Model kewenangan

Model yang dipakai adalah:

> Satu user boleh mengerjakan seluruh tahap jika memiliki permission yang diperlukan, tetapi sistem tidak melewati tahap resep, konfirmasi farmasi, atau pembayaran.

Dengan demikian, pemisahan tanggung jawab tetap tercermin dalam proses dan audit meskipun pelaksananya sama.

### 7.2 Sumber resep

Resep dari kasir harus memiliki salah satu sumber:

- resep dokter yang dimasukkan dari instruksi dokter;
- resep yang sebelumnya dibuat dari menu pemeriksaan tetapi belum lengkap dan dilanjutkan dari kasir.

Dokter pemberi resep wajib dipilih atau diambil dari dokter kunjungan dengan aturan yang jelas. User yang sedang login tidak boleh dijadikan dokter pemberi resep hanya karena memiliki role apoteker atau kasir.

### 7.3 Dua jalur obat harus tetap terpisah

#### Obat Langsung

```text
Tambah Komponen → Obat → pilih barang → masuk invoice
```

Dipakai untuk obat yang boleh dijual langsung tanpa resep. Tidak ada aturan pakai resep, tidak ada konfirmasi apoteker, dan tidak membuat baris pada tabel resep.

#### Resep Kasir

```text
Tambah Komponen → Resep → isi dokter, obat, jumlah, aturan pakai → konfirmasi farmasi
```

Dipakai untuk obat yang harus tercatat sebagai resep medis. Resep harus dikunci sebelum masuk invoice.

---

## 8. Alur Bisnis Detail

### 8.1 Prasyarat

1. User sudah login.
2. User memiliki akses `billing.view`.
3. User memiliki akses input resep dan/atau konfirmasi farmasi sesuai konfigurasi role.
4. Pasien dan kunjungan berhasil dipilih.
5. Invoice tersedia atau dapat dibuat.
6. Invoice berstatus `belum_bayar`.
7. Billing belum dibatalkan.
8. Kunjungan tidak dibatalkan.
9. Dokter pemberi resep dapat ditentukan.

### 8.2 Input resep non-racikan dari kasir

1. User membuka menu billing.
2. User mencari pasien berdasarkan nama atau nomor rekam medis.
3. User memilih kunjungan.
4. User membuka panel **Tambah Komponen**.
5. User memilih tab **Resep**.
6. User memilih dokter pemberi resep.
7. User mencari barang berjenis obat yang aktif.
8. Sistem menampilkan stok tersedia dan informasi harga sebagai informasi saja.
9. User memasukkan jumlah.
10. User memasukkan aturan pakai.
11. User dapat menambahkan catatan.
12. User menyimpan resep.
13. Sistem membuat atau menggunakan resep `menunggu` untuk kunjungan tersebut.
14. Sistem menambahkan item resep non-racikan.
15. Stok belum dipotong.
16. Billing belum menampilkan obat resep sampai resep dikonfirmasi.

### 8.3 Konfirmasi langsung sebagai apoteker

Untuk staf yang juga apoteker, tersedia tombol:

```text
Simpan dan Konfirmasi sebagai Apoteker
```

Tombol tersebut secara internal menjalankan dua tahap:

```text
Simpan resep → konfirmasi resep
```

Konfirmasi hanya boleh berhasil jika:

- resep masih belum terkunci;
- billing belum lunas;
- setiap item masih aktif;
- jumlah valid;
- stok mencukupi;
- tidak ada proses konfirmasi lain yang sedang mengunci resep.

### 8.4 Konfirmasi resep

Konfirmasi mengikuti mekanisme farmasi yang sudah ada:

1. Kunci baris resep dengan `lockForUpdate()`.
2. Periksa kembali `is_locked`.
3. Kunci baris barang.
4. Validasi stok terbaru.
5. Potong stok dalam transaksi.
6. Buat `MutasiStok` dengan referensi resep.
7. Isi `locked_by` dan `locked_at`.
8. Ubah `is_locked = true`.
9. Ubah status resep menjadi `siap`.
10. Commit seluruh transaksi atau rollback seluruhnya jika gagal.

### 8.5 Refresh billing

Setelah resep terkunci:

1. Sistem memuat ulang invoice.
2. `InvoiceService` mengambil item resep terkunci.
3. Harga dihitung server-side melalui `TarifResolver`.
4. Item obat masuk sebagai jenis `obat`.
5. Item racikan, jika kelak didukung, masuk sebagai jenis `racikan`.
6. Total tagihan dihitung ulang.
7. User dapat memeriksa rincian sebelum membayar.

### 8.6 Pembayaran

1. User memastikan tidak ada resep `menunggu`.
2. User memastikan TTV sudah memenuhi gate pembayaran.
3. User memilih metode pembayaran.
4. Sistem mengunci invoice sebelum mencatat pembayaran.
5. Sistem memastikan invoice belum lunas/dibatalkan.
6. Pembayaran dicatat.
7. Jurnal dan sharing fee berjalan sesuai mekanisme yang sudah ada.
8. Billing menjadi `lunas`.
9. Setelah lunas, resep dan billing tidak dapat diubah melalui jalur normal.

### 8.7 Jika billing sudah lunas

Resep baru tidak boleh ditambahkan ke billing lama. Gunakan alur **Order Susulan** yang sudah tersedia untuk kebutuhan setelah billing lunas.

---

## 9. Status dan State Machine

### 9.1 Status resep

Status resep existing tetap dipakai:

```text
menunggu → siap → diambil
```

| Status | Arti | Boleh diedit? | Stok sudah dipotong? |
|---|---|---:|---:|
| `menunggu` | Resep dibuat tetapi belum dikonfirmasi | Ya, sesuai permission dan aturan | Tidak |
| `siap` | Resep dikonfirmasi dan siap diproses/diambil | Tidak | Ya |
| `diambil` | Obat sudah diserahkan/diambil | Tidak | Ya |

`is_locked` harus konsisten dengan status resep:

- `menunggu`: `is_locked = false`;
- `siap`/`diambil`: `is_locked = true`.

### 9.2 Status permintaan tambahan

Fase pertama tidak wajib membuat tabel permintaan terpisah jika keputusan klinik mengizinkan staf apoteker memasukkan resep langsung. Jika kelak diperlukan review dokter terpisah, status permintaan dapat menggunakan:

```text
menunggu_review
→ disetujui
→ dibuat_menjadi_resep
```

atau:

```text
ditolak
```

Status permintaan tersebut tidak boleh menggantikan status resep medis.

### 9.3 Status invoice

```text
belum_bayar → lunas
          └→ dibatalkan
```

Resep kasir hanya boleh dimulai pada invoice `belum_bayar`.

---

## 10. Aturan Bisnis

### 10.1 Aturan pasien dan kunjungan

1. Resep harus terhubung ke `kunjungan_id`.
2. User tidak boleh memasukkan resep ke kunjungan pasien lain melalui manipulasi request.
3. Kunjungan dibatalkan tidak boleh menerima resep.
4. Dokter pemberi resep wajib valid dan terkait dengan kebijakan klinik.
5. Data pasien tidak boleh ditulis utuh ke log atau pesan error.

### 10.2 Aturan barang

1. Hanya barang aktif berjenis `obat` yang dapat dipilih pada Resep Kasir.
2. Barang berjenis BHP/alkes tidak boleh dimasukkan sebagai obat resep.
3. Barang tidak aktif tidak boleh disimpan meskipun ID dikirim langsung melalui request.
4. Jumlah harus bilangan bulat positif.
5. Jumlah tidak boleh nol, negatif, pecahan, atau melebihi aturan master.
6. Barang yang sama dalam resep yang sama sebaiknya digabung atau ditolak dengan pesan yang jelas.

### 10.3 Aturan aturan pakai

1. Aturan pakai disimpan pada `item_resep`.
2. Panjang dan format mengikuti validasi existing.
3. Untuk fase pertama, aturan pakai wajib diisi jika kebijakan klinik menetapkannya wajib.
4. Sistem tidak boleh mengarang aturan pakai berdasarkan nama obat.

### 10.4 Aturan dokter

1. `dokter_id` harus berasal dari dokter yang valid.
2. User apoteker/kasir tidak boleh otomatis menjadi dokter pemberi resep.
3. Jika dokter kunjungan berbeda dengan dokter yang dipilih, sistem harus menerapkan kebijakan eksplisit:
   - membatasi hanya dokter kunjungan; atau
   - mengizinkan dokter lain dengan catatan wajib.
4. Keputusan ini harus ditetapkan sebelum implementasi.

### 10.5 Aturan stok

1. Menyimpan resep menunggu tidak memotong stok.
2. Konfirmasi resep memotong stok dalam transaksi.
3. Validasi stok awal di UI hanya untuk membantu pengguna, bukan pengganti validasi server.
4. Validasi final memakai row lock.
5. Jika salah satu item stoknya kurang, seluruh konfirmasi gagal.
6. Mutasi stok wajib dibuat untuk setiap item yang berhasil dipotong.
7. Tidak boleh ada stok negatif.
8. Dua request konfirmasi bersamaan tidak boleh memotong stok dua kali.

### 10.6 Aturan billing

1. Resep terkunci masuk billing melalui `InvoiceService`.
2. Harga tidak boleh dipercaya dari browser.
3. Harga dihitung dari barang dan tipe pasien melalui `TarifResolver`.
4. Billing belum lunas dapat direfresh.
5. Billing lunas tidak boleh diubah.
6. Obat resep tidak boleh dihapus atau diubah qty-nya dari kasir setelah terkunci.
7. Jika billing sudah lunas, gunakan Order Susulan.

### 10.7 Aturan obat langsung

1. Fitur Obat Langsung tetap terpisah.
2. Obat langsung tidak membuat resep.
3. Obat langsung tidak memerlukan aturan pakai resep.
4. Obat yang sudah ada di resep harus diberi peringatan jika ditambahkan lagi sebagai obat langsung.
5. Peringatan duplikasi tidak menggantikan keputusan user, tetapi harus terlihat sebelum pembayaran.

---

## 11. Permission dan Otorisasi

### 11.1 Permission yang sudah ada

Sistem sudah memiliki permission yang berkaitan dengan resep, farmasi, billing, dan pembayaran. Implementasi harus memeriksa permission di server, bukan hanya menyembunyikan tombol.

### 11.2 Permission baru yang disarankan

Jika dibutuhkan pemisahan lebih jelas, tambahkan permission:

- `resep.kasir.create` — membuat resep dari menu kasir;
- `resep.kasir.confirm` — mengonfirmasi resep dari menu kasir sebagai apoteker.

Alternatif minimal adalah menggunakan permission existing, tetapi hal ini kurang jelas karena `resep.create` saat ini merepresentasikan pembuatan resep dari pemeriksaan.

### 11.3 Matriks akses yang disarankan

| Aksi | `billing.view` | `billing.edit` | `resep.kasir.create` | `resep.kasir.confirm` | `pembayaran.create` |
|---|---:|---:|---:|---:|---:|
| Melihat billing | Ya | - | - | - | - |
| Membuka panel Resep Kasir | Ya | Ya | Ya | - | - |
| Menyimpan resep menunggu | Ya | Ya | Ya | - | - |
| Mengonfirmasi resep | - | - | - | Ya | - |
| Membayar invoice | - | - | - | - | Ya |

Untuk staf rangkap, satu user dapat diberikan semua permission yang diperlukan. Audit tetap membedakan setiap aksi.

---

## 12. Rancangan UI/UX

### 12.1 Perubahan pada panel kasir

Panel **Tambah Komponen Tagihan** saat ini memiliki tab prosedur, peralatan, BHP, obat, laboratorium, dan radiologi. Tambahkan tab atau sub-menu:

```text
Resep
```

Jangan mengubah tab **Obat** menjadi Resep karena keduanya memiliki perilaku stok dan pencatatan yang berbeda.

### 12.2 Form Resep Kasir

Field minimal:

| Field | Wajib | Keterangan |
|---|---:|---|
| Dokter pemberi resep | Ya | Dipilih dari dokter valid sesuai kebijakan |
| Obat | Ya | Pencarian barang jenis obat aktif |
| Jumlah | Ya | Bilangan bulat positif |
| Aturan pakai | Ya/disesuaikan kebijakan | Disimpan per item resep |
| Catatan | Tidak | Catatan tambahan resep |

### 12.3 Tombol aksi

- `Simpan Resep`
- `Simpan dan Konfirmasi sebagai Apoteker`
- `Batal`
- `Muat Ulang Billing`

Tombol konfirmasi hanya tampil/berhasil jika user memiliki permission farmasi yang diperlukan.

### 12.4 Informasi yang ditampilkan

Setelah resep disimpan:

- status resep;
- dokter pemberi resep;
- jumlah item;
- status stok;
- siapa yang menginput;
- apakah resep sudah dikonfirmasi;
- apakah item sudah masuk billing.

### 12.5 Pesan kesalahan

Pesan harus spesifik dan tidak membocorkan data pasien secara berlebihan. Contoh:

- `Billing sudah lunas. Gunakan Order Susulan untuk obat tambahan.`
- `Dokter pemberi resep wajib dipilih.`
- `Barang yang dipilih bukan obat aktif.`
- `Stok obat tidak mencukupi. Tersedia: X, diminta: Y.`
- `Resep sudah dikonfirmasi oleh proses lain. Muat ulang billing.`
- `Resep berhasil dikonfirmasi dan sudah masuk ke billing.`

---

## 13. Rancangan Data dan Arsitektur

### 13.1 Pemakaian tabel existing

Fase pertama sebaiknya memakai struktur resep existing:

- `resep`;
- `item_resep`;
- `barang`;
- `billing`/`invoice`;
- `invoice_item`;
- `mutasi_stok`.

Tidak membuat tabel baru hanya untuk menampung resep kasir jika tahap input langsung sebagai apoteker sudah disetujui.

### 13.2 Informasi sumber input

Agar resep dari pemeriksaan dan resep dari kasir dapat dibedakan, pertimbangkan migration baru untuk menambahkan metadata sumber, misalnya:

```text
sumber_input: pemeriksaan | kasir
input_oleh: users.id
input_at: timestamp
```

Jika migration baru tidak disetujui pada fase pertama, informasi minimal dapat dicatat melalui activity log. Namun untuk laporan dan audit jangka panjang, kolom sumber yang terstruktur lebih mudah digunakan.

Nama kolom final harus disepakati sebelum migration dibuat dan tidak boleh mengubah migration lama.

### 13.3 Dokter pemberi resep

`resep.dokter_id` tetap menjadi dokter pemberi resep. User yang menginput disimpan terpisah melalui:

- activity log; atau
- kolom `input_oleh`/`created_by` pada migration baru.

Jangan menggunakan `dokter_id` untuk menyimpan user kasir atau apoteker.

### 13.4 Service layer

Logika bisnis sebaiknya berada di service, bukan seluruhnya di komponen Livewire. Service yang disarankan:

```text
ResepKasirService
├── daftarObat()
├── simpanDraft()
├── simpanDanKonfirmasi()
├── validasiDokter()
├── validasiBarang()
└── konfirmasiDenganStok()
```

Service harus:

- melakukan authorization tambahan bila perlu;
- membungkus perubahan resep dan stok dengan `DB::transaction()`;
- memakai row lock saat konfirmasi;
- memanggil mekanisme konfirmasi resep existing atau mengekstrak logika bersama secara hati-hati;
- tidak membuat logika stok kedua yang berbeda dari farmasi.

### 13.5 Integrasi billing

Setelah `is_locked = true`, gunakan mekanisme `InvoiceService` existing untuk mengambil item resep. Jangan membuat invoice item obat resep secara manual dari browser karena dapat menyebabkan:

- item ganda;
- harga tidak sinkron;
- invoice hilang saat refresh;
- hubungan invoice dengan resep tidak jelas.

---

## 14. Racikan

### 14.1 Keputusan fase pertama

Racikan **tidak termasuk fase pertama**.

### 14.2 Alasan

Racikan membutuhkan validasi tambahan:

- nama racikan;
- metode racikan;
- jumlah sediaan;
- bahan racikan;
- jumlah tiap bahan;
- aturan pakai;
- pemotongan stok beberapa bahan;
- perhitungan harga dari seluruh bahan;
- pencegahan race condition antar bahan.

### 14.3 Fase racikan

Racikan dapat ditambahkan setelah non-racikan stabil dengan memakai struktur existing:

- `racikan`;
- `bahan_racikan`;
- konfirmasi stok bahan melalui transaksi;
- invoice jenis `racikan`.

---

## 15. Audit dan Pelacakan

Minimal aktivitas berikut harus dapat ditelusuri:

1. Siapa membuka atau memulai input resep.
2. Siapa memilih dokter pemberi resep.
3. Siapa menambahkan/mengubah/menghapus item resep sebelum dikunci.
4. Siapa mengonfirmasi resep.
5. Waktu konfirmasi.
6. Stok sebelum dan sesudah.
7. Siapa memproses pembayaran.
8. Invoice yang menerima item resep.
9. Pembatalan atau retur setelah transaksi.

Contoh catatan audit:

```text
Sumber input       : kasir
User input         : Staff A
Dokter pemberi     : Dokter B
User konfirmasi    : Staff A
User pembayaran    : Staff A
Kunjungan          : <id internal>
Resep              : <id internal>
Invoice            : <nomor invoice>
```

Data sensitif pasien tidak boleh dimasukkan ke log aplikasi secara utuh.

---

## 16. Penanganan Kesalahan dan Concurrency

### 16.1 Stok kurang

- Konfirmasi gagal seluruhnya.
- Tidak ada sebagian stok yang dipotong.
- Resep tetap `menunggu`.
- Billing tidak menerima item resep baru.
- User menerima pesan stok yang tidak cukup.

### 16.2 Klik tombol dua kali

- Request kedua harus mendeteksi resep sudah terkunci atau item sudah ada.
- Tidak boleh membuat dua pemotongan stok.
- Tidak boleh membuat dua item billing.

### 16.3 Dua staff membuka billing yang sama

- Resep dan barang dikunci di database saat konfirmasi.
- Status invoice dicek ulang di dalam transaksi.
- Jika billing sudah lunas oleh proses lain, request resep gagal.

### 16.4 Resep disimpan tetapi konfirmasi gagal

- Resep tetap berstatus `menunggu`.
- Tidak ada stok yang berkurang.
- User dapat memperbaiki item dan mengulang konfirmasi.

### 16.5 Perubahan dokter

- Dokter pemberi resep tidak boleh berubah setelah resep terkunci.
- Sebelum terkunci, perubahan dokter harus tercatat di audit.

---

## 17. Tahapan Implementasi

### Tahap 0 — Finalisasi keputusan bisnis

**Output:** keputusan tertulis sebelum coding.

Checklist:

- [ ] Apakah dokter pemberi resep wajib dipilih atau otomatis dari dokter kunjungan?
- [ ] Apakah dokter lain di luar dokter kunjungan boleh dipilih?
- [ ] Apakah aturan pakai wajib untuk semua obat?
- [ ] Apakah tombol `Simpan dan Konfirmasi` boleh dipakai oleh staff yang sama?
- [ ] Permission apa yang diberikan ke role perawat/apoteker/kasir?
- [ ] Apakah sumber input disimpan di kolom baru atau cukup activity log?
- [ ] Apakah obat tertentu dilarang dimasukkan dari kasir?
- [ ] Apakah fase pertama hanya non-racikan?

**Gate:** tidak masuk coding sebelum keputusan ini disetujui.

### Tahap 1 — Audit teknis dan desain detail

**Output:** desain teknis final.

Aktivitas:

1. Pastikan relasi `Resep`, `ItemResep`, `Barang`, `Kunjungan`, dan `Invoice`.
2. Tentukan apakah logika konfirmasi farmasi dipakai ulang atau diekstrak menjadi service bersama.
3. Pastikan permission yang dipakai.
4. Tentukan bentuk metadata sumber input.
5. Tentukan validasi dokter dan billing.
6. Susun matrix status dan authorization.
7. Susun skenario test aman.

**Gate:** review desain sebelum migration atau perubahan kode.

### Tahap 2 — Fondasi data dan audit

**Output:** data sumber input dapat dilacak.

Aktivitas jika disetujui:

1. Buat migration baru, bukan mengedit migration lama.
2. Tambahkan metadata sumber input dan user input jika diperlukan.
3. Tambahkan model fillable/casts/relasi.
4. Pastikan `down()` migration benar.
5. Tambahkan audit event.
6. Periksa kompatibilitas MySQL production.

**Catatan:** migration harus diuji dengan database test yang sesuai, bukan database kerja production.

### Tahap 3 — Service Resep Kasir

**Output:** business logic terpusat.

Aktivitas:

1. Buat service untuk pencarian obat.
2. Validasi server-side barang dan qty.
3. Validasi dokter dan kunjungan.
4. Simpan resep menunggu.
5. Implementasikan `simpanDanKonfirmasi()` dengan transaksi.
6. Gunakan locking untuk resep dan barang.
7. Buat mutasi stok melalui mekanisme existing.
8. Pastikan kegagalan melakukan rollback menyeluruh.

### Tahap 4 — UI kasir

**Output:** tab Resep pada panel kasir.

Aktivitas:

1. Tambahkan tab Resep tanpa mengubah perilaku tab Obat Langsung.
2. Tambahkan pemilih dokter.
3. Tambahkan pencarian obat.
4. Tambahkan qty dan aturan pakai.
5. Tambahkan catatan.
6. Tambahkan tombol simpan.
7. Tambahkan tombol simpan dan konfirmasi sesuai permission.
8. Tampilkan status resep.
9. Refresh invoice setelah berhasil dikonfirmasi.
10. Tampilkan peringatan jika item obat sudah ada di resep atau obat langsung.

### Tahap 5 — Integrasi farmasi dan billing

**Output:** resep kasir mengikuti alur existing.

Aktivitas:

1. Pastikan resep menunggu tampil di antrean farmasi.
2. Pastikan resep terkunci masuk billing.
3. Pastikan resep pending memblokir pembayaran.
4. Pastikan billing lunas menutup perubahan resep.
5. Pastikan Order Susulan digunakan untuk tambahan setelah lunas.
6. Pastikan pembatalan/retur mengikuti mekanisme existing.

### Tahap 6 — Test dan review keamanan

**Output:** evidence test dan review.

Aktivitas:

1. Test authorization setiap aksi.
2. Test input barang bukan obat.
3. Test qty nol, negatif, pecahan, dan besar.
4. Test dokter invalid.
5. Test kunjungan invalid atau dibatalkan.
6. Test billing lunas.
7. Test stok kurang.
8. Test rollback jika salah satu item gagal.
9. Test klik ganda.
10. Test dua request bersamaan.
11. Test invoice refresh tidak menggandakan item.
12. Test obat langsung tetap berjalan.
13. Test pembayaran menolak resep pending.
14. Test audit user dan timestamp.

### Tahap 7 — UAT lokal/staging

**Output:** persetujuan pengguna.

Skenario UAT:

1. User perawat/apoteker/kasir yang sama memilih pasien.
2. User memasukkan satu obat non-racikan.
3. User menyimpan resep.
4. User mengonfirmasi sebagai apoteker.
5. User memuat ulang billing.
6. User memverifikasi nama obat, qty, harga, dan total.
7. User membayar sebagai kasir.
8. User memeriksa mutasi stok dan audit.
9. UAT gagal jika resep bisa masuk invoice sebelum dikunci.

### Tahap 8 — Deploy production

**Output:** fitur tersedia dengan risiko terkontrol.

Checklist:

- [ ] Backup database production.
- [ ] Review migration dan SQL production.
- [ ] Review permission dan role.
- [ ] Deploy kode dalam branch/PR yang telah direview.
- [ ] Jalankan migration baru secara terkontrol.
- [ ] Jalankan seeder permission jika memang diperlukan.
- [ ] Clear cache/config/route sesuai prosedur deploy existing.
- [ ] Verifikasi halaman kasir.
- [ ] Verifikasi halaman farmasi.
- [ ] Verifikasi stok dan audit.
- [ ] Pantau log error dan transaksi pertama.
- [ ] Siapkan rollback aplikasi dan prosedur kompensasi data.

Tidak boleh menjalankan `migrate:fresh`, `db:wipe`, atau operasi yang menghapus data production.

---

## 18. Kriteria Penerimaan

### 18.1 Akses dan authorization

- [ ] User tanpa akses billing tidak dapat membuka fitur.
- [ ] User tanpa permission input resep tidak dapat menyimpan resep dari kasir.
- [ ] User tanpa permission konfirmasi tidak dapat mengunci resep melalui request langsung.
- [ ] User tanpa permission pembayaran tidak dapat membayar invoice.

### 18.2 Input resep

- [ ] Hanya barang aktif berjenis obat yang muncul.
- [ ] Dokter pemberi resep wajib valid.
- [ ] Qty wajib bilangan bulat positif.
- [ ] Aturan pakai divalidasi sesuai keputusan bisnis.
- [ ] Resep tersimpan sebagai `menunggu` sebelum konfirmasi.
- [ ] Stok tidak berkurang saat resep hanya disimpan.

### 18.3 Konfirmasi farmasi

- [ ] Konfirmasi memotong stok di dalam transaksi.
- [ ] Mutasi stok dibuat dengan referensi resep.
- [ ] Resep berubah menjadi terkunci/siap.
- [ ] Stok kurang membatalkan seluruh proses.
- [ ] Konfirmasi ganda tidak memotong stok ganda.

### 18.4 Billing

- [ ] Resep belum terkunci tidak masuk invoice.
- [ ] Resep terkunci masuk invoice setelah refresh.
- [ ] Harga dihitung dari server.
- [ ] Invoice tidak menggandakan item saat dimuat ulang.
- [ ] Billing lunas menolak resep baru.
- [ ] Obat resep tidak dapat diubah qty melalui kasir setelah terkunci.

### 18.5 Pembayaran

- [ ] Pembayaran ditolak jika masih ada resep pending.
- [ ] Pembayaran berhasil setelah resep dikonfirmasi dan gate klinis terpenuhi.
- [ ] Pembayaran mencatat user kasir.
- [ ] Jurnal dan sharing fee existing tidak rusak.

### 18.6 Pemisahan obat langsung

- [ ] Tab Obat Langsung tetap berfungsi.
- [ ] Obat langsung tidak membuat data resep.
- [ ] Obat langsung tidak muncul sebagai resep farmasi.
- [ ] Sistem memberi peringatan untuk potensi obat ganda.

---

## 19. Risiko dan Mitigasi

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Kasir membuat resep tanpa dasar dokter | Risiko medis dan legal | Dokter pemberi resep wajib dipilih; audit sumber dan user |
| Staf yang sama dianggap melakukan semua fungsi tanpa jejak | Audit lemah | Catat setiap tahap, permission, user, dan timestamp |
| Stok terpotong dua kali | Selisih inventory | Transaction + `lockForUpdate()` + idempotency |
| Resep masuk billing sebelum farmasi | Billing dan stok tidak sinkron | `InvoiceService` hanya mengambil resep terkunci |
| Obat masuk dua kali sebagai resep dan obat langsung | Tagihan ganda | Peringatan duplikasi dan review rincian sebelum bayar |
| Billing lunas di tengah input resep | Perubahan data setelah pembayaran | Lock invoice dan cek status di dalam transaksi |
| Harga dikirim dari browser | Manipulasi nilai tagihan | Hitung harga server-side dengan `TarifResolver` |
| Permission terlalu luas | Staff dapat aksi yang tidak sesuai | Permission terpisah untuk input dan konfirmasi |
| Racikan dimasukkan terlalu cepat | Kesalahan bahan dan stok | Tunda racikan ke fase kedua |
| Perubahan migration mengganggu production | Deploy gagal | Migration baru, review SQL MySQL, backup, staging |

---

## 20. Observability dan Laporan

Setelah fitur berjalan, pantau:

1. Jumlah resep yang dibuat dari kasir.
2. Jumlah resep yang gagal dikonfirmasi karena stok.
3. Jumlah resep yang ditolak atau dibatalkan.
4. Jumlah konflik konfirmasi ganda.
5. Jumlah obat yang muncul ganda di billing.
6. Waktu rata-rata dari input sampai konfirmasi.
7. User yang paling sering melakukan input/konfirmasi/pembayaran.
8. Error pada refresh invoice.
9. Selisih mutasi stok dengan item resep.

Laporan resep sebaiknya memiliki filter sumber:

```text
Semua | Pemeriksaan | Kasir
```

Laporan tidak boleh menampilkan data lebih luas dari permission user.

---

## 21. Rencana Rollback

Jika terjadi masalah setelah deploy:

1. Nonaktifkan tombol Resep Kasir melalui feature flag atau permission.
2. Jangan menghapus data resep yang sudah tercatat.
3. Jangan mengembalikan stok manual tanpa mutasi stok.
4. Identifikasi resep yang terdampak melalui audit dan mutasi stok.
5. Gunakan mekanisme pembatalan/retur resmi.
6. Rollback kode ke versi sebelumnya jika aman.
7. Migration hanya di-rollback jika sudah dipastikan tidak ada data production yang bergantung padanya.
8. Catat kejadian dan tindakan korektif.

---

## 22. Keputusan yang Masih Harus Disetujui

Sebelum implementasi, pemilik proses perlu memutuskan:

1. Apakah fitur ini hanya untuk resep berdasarkan instruksi dokter?
2. Apakah dokter pemberi resep harus selalu dokter pada kunjungan tersebut?
3. Apakah aturan pakai wajib diisi sebelum menyimpan?
4. Apakah `Simpan dan Konfirmasi sebagai Apoteker` tersedia pada satu layar?
5. Apakah satu user boleh melakukan input dan konfirmasi tanpa jeda atau konfirmasi kedua?
6. Apakah input resep dari kasir harus memiliki permission baru?
7. Apakah sumber input disimpan sebagai kolom database atau cukup activity log pada fase pertama?
8. Apakah resep yang sudah disimpan tetapi belum dikonfirmasi boleh diedit dari kasir?
9. Apakah obat bebas harus selalu menggunakan jalur Obat Langsung?
10. Apakah fase pertama hanya non-racikan?
11. Apakah staf boleh memilih dokter selain dokter kunjungan?
12. Bagaimana prosedur jika dokter tidak tersedia untuk dipilih?
13. Apakah kebutuhan setelah billing lunas tetap menggunakan Order Susulan?

---

## 23. Rekomendasi Final

Implementasi yang paling sesuai dengan kondisi klinik adalah:

> Tambahkan tab **Resep** terpisah dari **Obat Langsung** pada menu kasir. Staf yang memiliki fungsi apoteker dapat memasukkan resep non-racikan, memilih dokter pemberi resep, lalu mengonfirmasi resep sebagai apoteker. Setelah resep terkunci dan stok dipotong, invoice dimuat ulang dan staf dapat melanjutkan pembayaran sebagai kasir.

Urutan ini memberikan fleksibilitas untuk staf rangkap tanpa menghilangkan:

- identitas dokter pemberi resep;
- validasi farmasi;
- validasi stok;
- integritas billing;
- audit user dan waktu;
- pembatasan setelah billing lunas.

**Dokumen ini menjadi PRD dan catatan implementasi fase 1. Fase berikutnya tetap memerlukan persetujuan sebelum dikerjakan.**

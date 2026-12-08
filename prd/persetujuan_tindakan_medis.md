# Product Requirements Document (PRD)
# Modul Pemeriksaan — Form Persetujuan/Penolakan Tindakan Medis (Informed Consent)

| Info | Detail |
|:-----|:-------|
| **Versi** | 1.0.0 |
| **Tanggal** | 8 Desember 2026 |
| **Status** | Fase 1–4 selesai diimplementasi — lihat catatan status di bawah. Belum dicek manual di browser (visual). |
| **Depends On** | `pemeriksaan_soap.md` (SOAP Note & diagnosa ICD-10) · `cetak_surat_pemeriksaan.md` (pola cetak surat legal yang sudah ada, acuan utama PRD ini) |
| **Tech Stack** | Laravel 12 · Livewire 3 · `barryvdh/laravel-dompdf` (sudah terpasang, tidak ada dependency baru) |
| **Dokumen referensi fisik** | `FORM PERSETUJUAN TINDAKAN.pdf` dan `FORM PENOLAKAN TINDAKAN.pdf` (form kertas Ungasan Medical yang dilampirkan user) |
| **Scope** | Satu form digital "Persetujuan/Penolakan Tindakan Medis" (informed consent), dengan status Disetujui/Ditolak, dicetak sebagai PDF A4 untuk ditandatangani tinta basah — dipicu dari tombol baru di header Medical Notes, sejajar dengan "Cetak Surat" yang sudah ada |
| **Prinsip Desain** | Meniru pola `surat_keterangan` (model generik + kolom `data` json snapshot) seadanya mungkin, bukan membangun arsitektur baru — bedanya hanya pada kebutuhan: (a) bisa diisi sebelum SOAP final, (b) perlu identitas pihak ketiga (wali/keluarga) yang bisa berbeda dari pasien, (c) tabel 10 baris "Dokumentasi Pemberian Informasi" dengan checklist, (d) **Simpan dan Cetak dua langkah terpisah** (berbeda dari `CetakSurat` yang langsung unduh PDF begitu disimpan) — lihat §4.9 & §5 |

### Status implementasi Fase 1 (8 Desember 2026)

Fase 1 (Fondasi, lihat §13) sudah diimplementasikan dengan cakupan:

- Migration `persetujuan_tindakan` (`database/migrations/2026_12_08_000001_create_persetujuan_tindakan_table.php`) sesuai skema §7.1, termasuk `dicetak_pertama_pada`/`jumlah_cetak` untuk alur Simpan/Cetak dua langkah.
- Model `App\Models\PersetujuanTindakan` + `generateNomorDokumen()` (format `PTM-YYYYMM-NNNN`, `lockForUpdate()` cegah nomor kembar).
- `App\Services\Pemeriksaan\PersetujuanTindakanService::simpan()` — validasi lengkap sesuai §6 (checklist minimal 1 baris, status wajib, nama tindakan wajib, hubungan wajib + "Lainnya" butuh teks, nama pemberi min. 2 karakter, No. KTP teks bebas tanpa validasi format, identitas pasien disalin paksa dari kunjungan kalau hubungan "Sendiri"). **Belum ada `cetak()`/`pdfOutput()`/`editDokumen()`** — sengaja ditunda ke Fase 2–4.
- Permission `persetujuan_tindakan.buat` (dokter + perawat) dan `persetujuan_tindakan.revisi` (dokter saja) di `RolePermissionSeeder.php`.
- 3 pertanyaan terbuka di §17 (checklist minimal vs wajib semua 10, format No. KTP, opsi "Lainnya") dikonfirmasi user 2026-12-08 — ketiganya sesuai asumsi default yang sudah ditulis di PRD, tidak ada perubahan skema.
- Test `tests/Feature/PersetujuanTindakanTest.php` (21 test): penyimpanan data lengkap, checklist selalu 10 baris walau input sebagian, semua validasi wajib, No. KTP bebas format, hubungan "Sendiri" vs lainnya, kunjungan dibatalkan ditolak, tanpa syarat SOAP final, tanpa batas jumlah dokumen per kunjungan, nomor dokumen tidak kembar, tanpa hard-delete.

UI (tombol di header Medical Notes, modal form, riwayat dokumen), template PDF, dan revisi menyusul di Fase 2–4 — belum dikerjakan.

### Status implementasi Fase 2 (8 Desember 2026)

Fase 2 (Template PDF, lihat §13) sudah diimplementasikan dengan cakupan:

- Template `resources/views/persetujuan-tindakan/dokumen.blade.php` — 2 halaman A4 sesuai struktur §9: halaman 1 (kop, tabel Dokumentasi Pemberian Informasi 10 baris, 4 klausul baku, judul dinamis, identitas pemberi, kalimat pernyataan + hubungan, identitas pasien tindakan), halaman 2 (paragraf penutup dinamis, tanggal/pukul, blok tanda tangan 3 kolom Saksi/Dokter/Pemberi, footer). Reuse `surat._kop` (termasuk watermark COPY). Tanpa QR code (§12.2) dan tanpa teks coret untuk opsi hubungan yang tidak dipilih — cukup opsi terpilih ditebalkan (§12.3).
- `PersetujuanTindakanService::cetak()` — increment `jumlah_cetak`, isi `dicetak_pertama_pada` kalau masih kosong, render `Pdf::loadView('persetujuan-tindakan.dokumen', ...)->setPaper('a4','portrait')->output()`, `isCopy` otomatis dari `jumlah_cetak > 1`.
- Test baru (6): cetak pertama kali mencatat `dicetak_pertama_pada` & PDF valid, cetak kedua increment `jumlah_cetak` tanpa mengubah `dicetak_pertama_pada`, render berhasil untuk status disetujui & ditolak, untuk hubungan "sendiri"/"lainnya", dan tanpa saksi. Test lama yang memverifikasi `cetak()` belum ada (kontrak Fase 1) diganti jadi memverifikasi `simpan()` tidak menyentuh kolom pencatatan cetak (kontrak yang sama, tapi relevan sekarang `cetak()` sudah dibangun). Total `PersetujuanTindakanTest` 27/27 lulus.
- PDF diverifikasi dengan generate sungguhan (lewat Tinker ke `emr_test`, data dihapus lagi setelahnya) — valid (`%PDF-1.7`, ~880KB). Tidak ada tool render-ke-gambar di lingkungan pengembangan ini untuk verifikasi visual tata letak; perlu dicek manual di browser/PDF viewer sebelum dianggap final secara visual.

Livewire component, tombol di header Medical Notes, modal form, riwayat dokumen, dan mekanisme revisi menyusul di Fase 3–4 — belum dikerjakan, belum ada apa pun yang terlihat di aplikasi (fitur ini belum bisa diakses dari UI sama sekali sampai Fase 3 selesai).

### Status implementasi Fase 3 & 4 (8 Desember 2026)

Fase 3 (UI & Trigger) dan Fase 4 (Revisi & Unduh Ulang) dikerjakan sekaligus atas permintaan user, dengan cakupan:

- `App\Livewire\Pemeriksaan\PersetujuanTindakan.php` — mirror struktur `CetakSurat.php`: `buka()` (reset form, isi default dokter & pemberi informasi dari kunjungan), `simpan()` (validasi presentasi + panggil service `simpan()`, **tanpa** unduh PDF sesuai §4.9), `updatedHubunganDenganPasien()` (auto-salin identitas pasien kunjungan saat hubungan "Sendiri" dipilih, sesuai §6.4), `mulaiEdit()`/`konfirmasiRevisi()`/`batalPromptRevisi()`/`simpanRevisi()` (pola revisi identik `CetakSurat`, dokter-only + wajib alasan). Computed `kunjungan()`, `dokterList()`, `riwayatDokumen()`.
- **Keputusan desain berbeda dari rencana awal §8.4**: tombol "Cetak" di baris Riwayat **tidak** memanggil method Livewire — dipindah jadi `<a href>` ke route `GET /pemeriksaan/persetujuan-tindakan/{id}/unduh` (route baru di `routes/web.php`, middleware `permission:persetujuan_tindakan.buat`, pola identik `pemeriksaan.surat.unduh`). Alasan: supaya PDF bisa dibuka di tab baru tanpa membebani state Livewire komponen, konsisten dengan "Unduh Ulang" di Surat Keterangan (dikonfirmasi user saat implementasi).
- `resources/views/livewire/pemeriksaan/persetujuan-tindakan.blade.php` — tombol pemicu, modal form lengkap (checklist 10 baris dengan checkbox+textarea, radio status, field identitas pemberi & pasien tindakan, field pasien tindakan terkunci/readonly saat hubungan "Sendiri"), prompt alasan revisi, daftar Riwayat Dokumen (badge status, status cetak "Belum Dicetak"/"Dicetak Nx", badge revisi, tombol Edit & link Cetak).
- `PersetujuanTindakanService::editDokumen()` — revisi dokumen: `nomor_dokumen`/`dibuat_oleh`/`dibuat_pada`/`dicetak_pertama_pada`/`jumlah_cetak` **tidak berubah**, validasi ulang penuh lewat `buildData()` yang sama (beda dari `SuratKeteranganService::editSurat()` yang cuma menimpa sebagian kolom — di sini seluruh `data` memang satu kesatuan dokumen consent). Dicatat ke `activity('persetujuan_tindakan')` dengan properti `sebelum`/`sesudah`/`alasan`.
- Komponen dipasang di header Medical Notes (`detail-pemeriksaan.blade.php`), sejajar `<livewire:pemeriksaan.cetak-surat>`, dengan kondisi status kunjungan yang sama (`dalam_pemeriksaan`/`selesai`) — dikonfirmasi user bahwa tombol harus bisa muncul sebelum dokter menyimpan SOAP Note sama sekali (konsisten dengan §4.5, tombol tidak menunggu `soapNote->is_final`).
- Test baru (14) di `tests/Feature/PersetujuanTindakanLivewireTest.php`: `buka()` mengisi default, simpan berhasil tanpa unduh PDF, validasi dasar (dokter/status/checklist via pesan `DomainException` dari service), otorisasi (`persetujuan_tindakan.buat` untuk simpan, perawat dengan permission bisa simpan), auto-salin identitas saat hubungan "Sendiri", unduh via route (mencatat `jumlah_cetak`/`dicetak_pertama_pada`, ditolak tanpa permission), revisi penuh (nomor/tanggal asli tetap, `activity_log` tercatat, jumlah_cetak tidak ikut berubah saat revisi, wajib alasan, perawat tanpa `persetujuan_tindakan.revisi` ditolak meski punya `.buat`). Total `PersetujuanTindakanTest` + `PersetujuanTindakanLivewireTest` 41/41 lulus.
- End-to-end diverifikasi lewat `Livewire::test()` + pemanggilan service `cetak()` sungguhan ke `emr_test` (data dihapus lagi setelahnya): simpan → `dicetak_pertama_pada` tetap `NULL` → cetak → `jumlah_cetak=1`, `dicetak_pertama_pada` terisi, PDF 883KB valid.
- Regresi dicek dengan `git stash` (termasuk file baru disisihkan manual) utk membuktikan 7 failure di `MasterdataAuditFixesTest`, 1 di `PemeriksaanAuditFixesTest`, dan 4 di `TtvFinalisasiTest` adalah **pre-existing** (jumlah identik dengan/tanpa perubahan Fase 3-4 ini) — tidak terkait penambahan komponen baru di header `DetailPemeriksaan`.

Fitur ini sekarang bisa diakses penuh dari UI: tombol "Persetujuan Tindakan" di header Medical Notes kunjungan berstatus `dalam_pemeriksaan`/`selesai`. **Belum dicek manual di browser** — perlu verifikasi visual tata letak modal form & PDF 2 halaman sebelum dianggap final secara visual (tidak ada tool render-ke-gambar di lingkungan pengembangan ini, lihat catatan Fase 2).

---

## Daftar Isi

1. [Ringkasan & Kondisi Existing](#1-ringkasan--kondisi-existing)
2. [Tujuan & Non-Tujuan](#2-tujuan--non-tujuan)
3. [Analisis Form Kertas Acuan](#3-analisis-form-kertas-acuan)
4. [Keputusan Produk (hasil klarifikasi dengan pemilik klinik)](#4-keputusan-produk-hasil-klarifikasi-dengan-pemilik-klinik)
5. [Alur Pengguna](#5-alur-pengguna)
6. [Aturan Bisnis & Validasi](#6-aturan-bisnis--validasi)
7. [Skema Database](#7-skema-database)
8. [Model, Service, & Komponen](#8-model-service--komponen)
9. [Template PDF — Struktur & Konten](#9-template-pdf--struktur--konten)
10. [Role & Hak Akses](#10-role--hak-akses)
11. [Audit & Integritas Data Medis](#11-audit--integritas-data-medis)
12. [Keputusan Desain & Batasan yang Disengaja](#12-keputusan-desain--batasan-yang-disengaja)
13. [Tahapan Implementasi](#13-tahapan-implementasi)
14. [Kriteria Penerimaan](#14-kriteria-penerimaan)
15. [Risiko & Mitigasi](#15-risiko--mitigasi)
16. [Out of Scope](#16-out-of-scope)
17. [Pertanyaan yang Masih Terbuka](#17-pertanyaan-yang-masih-terbuka)

---

## 1. Ringkasan & Kondisi Existing

### 1.1 Latar Belakang

Klinik saat ini menggunakan dua form kertas terpisah untuk persetujuan tindakan medis (*informed consent*) dan penolakan tindakan (*informed refusal*) — keduanya discan manual dan diunggah sebagai lampiran SOAP Note lewat kategori `persetujuan_tindakan` yang sudah ada. User meminta versi digital: dokter mengisi form terstruktur di aplikasi, lalu dicetak sebagai PDF A4 untuk ditandatangani tinta basah oleh pasien/wali, dokter, dan saksi — mengurangi kesalahan tulis tangan, memastikan semua poin "Dokumentasi Pemberian Informasi" benar-benar dicentang, dan tersimpan rapi sebagai bagian rekam medis elektronik kunjungan.

### 1.2 Kondisi Existing (audit Desember 2026)

| Area | Status | Keterangan |
|---|---|---|
| Pola cetak PDF surat legal | ✅ Ada & terpasang | `SuratKeteranganService` + `barryvdh/laravel-dompdf`, `Pdf::loadView(...)->setPaper('a4','portrait')->output()`. PRD ini meniru pola yang sama persis — model generik, kolom `data` json snapshot, `dicetak_oleh`/`dicetak_pada`, revisi in-place (bukan hard delete). |
| Upload scan manual form persetujuan | ✅ Ada | `SoapLampiran::opsiKategori()` sudah punya `'persetujuan_tindakan' => 'Surat Persetujuan Tindakan'` — jalur upload file (JPEG/PDF, maks 1MB) untuk scan form kertas yang sudah ditandatangani. **Dipertahankan berdampingan** (lihat §4.6), tidak digantikan. |
| Identitas pasien & kop surat | ✅ Ada | `_identitas-pasien.blade.php`, `_kop.blade.php`, `_ttd-dokter.blade.php` — partial Blade yang dipakai bersama semua surat, otomatis mendukung bilingual (`$surat->data['bahasa']`) kalau suatu saat dibutuhkan (fase ini: ID saja, lihat §12.4). |
| Kontak pihak lain pasien | ⚠️ Sebagian | `KontakDarurat` (nama, no HP, hubungan, alamat) menyimpan kontak darurat pasien, tapi strukturnya untuk keperluan lain (dihubungi saat darurat) — **tidak dipakai ulang** di PRD ini karena pemberi persetujuan pada satu dokumen consent sifatnya sekali-pakai per dokumen (bisa siapa saja yang hadir saat itu, belum tentu kontak darurat terdaftar pasien), bukan referensi berulang. |
| Relasi Tindakan ↔ consent | ❌ Belum ada | `master_tindakan`/`tindakan` tidak punya flag "butuh persetujuan". **Sengaja tidak ditambahkan** — lihat §4.1, keputusan user: tindakan diisi sebagai teks bebas. |
| Tanda tangan digital | ❌ Belum ada | Tidak ada library signature pad terpasang. **Sengaja tidak dibangun** — konsisten dengan keputusan yang sama di `cetak_surat_pemeriksaan.md` §11.1. |
| QR code verifikasi dokumen | ❌ Belum ada | Tidak ada library QR code di `composer.json`/`package.json`. **Sengaja tidak dibangun di fase ini** — lihat §4.3. |
| Pola multi-pihak tanda tangan (saksi) | ❌ Belum ada di mana pun | Baru pertama kali dibutuhkan di modul ini — lihat §7.1, cukup 1 kolom teks `nama_saksi`, bukan tabel terpisah (lihat §4.2). |

### 1.3 Alur Data (ringkas)

```
Kunjungan (status: dalam_pemeriksaan ATAU selesai)
        │
        ▼
Dokter/Perawat buka tombol "Persetujuan Tindakan" di header Medical Notes
        │
        ▼
Isi: dokter pelaksana, pemberi informasi, penerima informasi,
     checklist 10 baris "Dokumentasi Pemberian Informasi" (isi + centang),
     status (Disetujui/Ditolak), identitas pemberi persetujuan,
     hubungan dgn pasien, identitas pasien, nama tindakan (teks bebas),
     nama saksi (opsional)
        │
        ▼
Simpan → PersetujuanTindakan::create() → generate nomor dokumen
        │
        ▼
Render PDF A4 (dompdf) → unduh/cetak → tanda tangan tinta basah
     (pasien/wali, dokter, saksi kalau ada) secara fisik
        │
        ▼
Riwayat tersimpan di kunjungan — bisa direvisi dgn alasan wajib
     (pola sama persis SuratKeterangan::editSurat())
```

---

## 2. Tujuan & Non-Tujuan

### 2.1 Tujuan

1. Dokter/perawat bisa mengisi form persetujuan/penolakan tindakan medis secara digital, terstruktur, tanpa salah format atau lupa mengisi poin wajib.
2. Dokumen yang sudah diisi bisa dicetak sebagai PDF A4 untuk ditandatangani tinta basah, lalu discan kembali ke lampiran kalau klinik ingin menyimpan bukti tanda tangan fisik (lihat §4.6 — jalur upload lama tetap berfungsi untuk ini).
3. Riwayat semua dokumen persetujuan/penolakan per kunjungan tersimpan rapi, bisa dilihat & diunduh ulang kapan saja.
4. Dokumen yang salah isi bisa direvisi dengan jejak audit lengkap (alasan wajib, sebelum/sesudah tercatat) — bukan dihapus.

### 2.2 Non-Tujuan (lihat detail di §16)

- Tanda tangan digital (signature pad).
- QR code verifikasi keaslian dokumen.
- Keterkaitan terstruktur ke baris `tindakan` tertentu atau flag "wajib consent" per jenis tindakan.
- Multi-saksi dinamis (lebih dari 1 nama saksi per dokumen).
- Notifikasi/pengiriman otomatis ke pasien.

---

## 3. Analisis Form Kertas Acuan

Dua dokumen yang dilampirkan user — `FORM PERSETUJUAN TINDAKAN.pdf` dan `FORM PENOLAKAN TINDAKAN.pdf` (keduanya terbitan Ungasan Medical) — strukturnya **identik**, kecuali:

| Elemen | Form Persetujuan | Form Penolakan |
|---|---|---|
| Judul | "PERSETUJUAN TINDAKAN MEDIS" | "PENOLAKAN TINDAKAN MEDIS" |
| Pernyataan | "...bahwa saya memberikan: **Persetujuan**" | "...bahwa saya memberikan: **Penolakan**" |
| Field identitas pemberi | Nama, Tempat/Tgl Lahir, Jenis Kelamin, No. Telepon | Nama, Tempat/Tgl Lahir, Jenis Kelamin, **Alamat**, **Bukti diri KTP**, No. Telepon |
| Paragraf penutup | Soal ketidakpastian ilmu kedokteran ("keberhasilan tindakan... bergantung kepada izin Tuhan Yang Maha Esa") | Soal tanggung jawab penuh atas akibat **tidak dilakukannya** tindakan |

**Keputusan user (lihat §4.4)**: field identitas pemberi persetujuan **disamakan** — form digital selalu punya Nama, Tempat/Tgl Lahir, Jenis Kelamin, Alamat, No. KTP, No. Telepon, terlepas status Disetujui/Ditolak. Perbedaan yang **dipertahankan** hanyalah judul dan paragraf penutup di PDF (ditentukan dinamis dari field `status`).

Elemen yang sama di kedua form (dipertahankan di desain digital):
- Blok "Dokumentasi Pemberian Informasi": Dokter Pelaksana, Pemberi Informasi, Penerima Informasi/Pemberi Penolakan, tabel 10 baris (Diagnosis, Dasar Diagnosis, Tindakan Kedokteran, Indikasi Tindakan, Tata Cara, Tujuan, Risiko, Komplikasi, Prognosis, Alternatif & Risiko) masing-masing dengan kolom "Isi Informasi" (teks) + centang "Tanda (✓)".
- 4 klausul baku (persetujuan akses data SATUSEHAT, kewajiban Permenkes 24/2022, pernyataan dokter sudah menjelaskan jujur, pernyataan penerima sudah paham).
- Identitas pasien yang dikenai tindakan (Nama, No. RM, Tempat/Tgl Lahir, Jenis Kelamin) — **bisa berbeda** dari identitas pemberi persetujuan (relasi: Sendiri/Istri/Suami/Anak/Ibu, lihat §6.4).
- Nama tindakan medis (teks bebas, lihat §4.1).
- Blok tanda tangan: tanggal/pukul, Saksi-saksi, Dokter, Yang Memberikan Persetujuan/Penolakan.
- QR code (lihat §4.3 — tidak dibangun fase ini, ruang kosong dibiarkan atau dihilangkan dari layout).

---

## 4. Keputusan Produk (hasil klarifikasi dengan pemilik klinik)

Keputusan berikut diambil lewat sesi klarifikasi langsung dengan pemilik klinik sebelum PRD ini ditulis — dicatat di sini supaya tidak perlu ditanyakan ulang saat implementasi.

1. **Tindakan medis: teks bebas, tidak dikaitkan ke tabel `tindakan`.** Dokter mengetik nama tindakan secara manual, persis seperti form kertas. Tidak ada field baru di `master_tindakan` untuk menandai "wajib consent" — kalau nanti dibutuhkan, itu perubahan terpisah, bukan bagian PRD ini.
2. **Satu kolom saksi, bukan daftar dinamis.** Field `nama_saksi` tunggal, opsional (boleh kosong). Tidak ada tabel repeater/array untuk banyak saksi.
3. **Tanpa QR code verifikasi.** Konsisten dengan keputusan "tanpa tanda tangan digital" di modul Surat Keterangan — fitur ini bisa ditambahkan di fase mendatang tanpa mengubah struktur tabel inti (sama seperti catatan `dokter.signature_path` di `cetak_surat_pemeriksaan.md` §11.1).
4. **Satu tipe dokumen dengan status, bukan dua tipe terpisah.** Tabel/model tunggal `persetujuan_tindakan` dengan kolom `status` (`disetujui` | `ditolak`) — bukan dua tabel/tipe `surat_keterangan`-style terpisah. Judul dan paragraf penutup PDF ditentukan dinamis dari `status`, field identitas pemberi disamakan (lihat §3).
5. **Tidak mensyaratkan SOAP Note sudah final.** Berbeda dari `assertSoapFinal()` di modul Surat Keterangan — form ini bisa dibuat selama kunjungan berstatus `dalam_pemeriksaan` ATAU `selesai`, karena secara medis persetujuan/penolakan diambil **sebelum** tindakan dilakukan, sementara SOAP baru final setelah pemeriksaan (termasuk tindakannya) selesai dicatat.
6. **Trigger: tombol terpisah di header Medical Notes, sejajar "Cetak Surat".** Bukan link di dalam tab Planning SOAP Note — supaya konsisten dengan pola dropdown dokumen legal yang sudah ada di `DetailPemeriksaan`, dan tidak membebani tab Planning yang sudah padat (Treatment, Prescription Medicine, Advice, Transportation, Escort, Notes).
7. **Jalur upload scan manual (`SoapLampiran` kategori `persetujuan_tindakan`) tetap dipertahankan**, berdampingan dengan form digital baru — berguna untuk kasus form kertas fisik yang terlanjur dipakai (gawat darurat, sistem down, dll), bukan digantikan total.
8. **Permission mengikuti pola Surat Keterangan**: dokter & perawat boleh membuat (`persetujuan_tindakan.buat`), hanya dokter boleh merevisi (`persetujuan_tindakan.revisi`) — lihat §10.
9. **Simpan dan Cetak adalah dua langkah terpisah, bukan satu tombol gabungan.** Berbeda dari `CetakSurat::cetak()` (yang langsung `streamDownload` sesaat setelah disimpan) — di modul ini, klik **"Simpan"** hanya menyimpan data ke database dan menutup form (tanpa PDF). PDF baru di-generate dan diunduh lewat tombol **"Cetak"** terpisah di baris riwayat dokumen. Ini memberi kesempatan dokter/perawat meninjau ulang data yang tersimpan sebelum benar-benar mencetak ke kertas (lihat §5).

---

## 5. Alur Pengguna

### 5.1 Mengisi & Menyimpan Dokumen Baru

1. Dokter/perawat membuka halaman Detail Pemeriksaan kunjungan pasien (kunjungan berstatus `dalam_pemeriksaan` atau `selesai`).
2. Di header Medical Notes (sejajar tombol "Cetak Surat" yang sudah ada), klik tombol **"Persetujuan Tindakan"**.
3. Modal/form terbuka berisi (lihat §6 untuk validasi detail):
   - Dokter Pelaksana (dropdown, default dokter kunjungan — bisa diganti, sama seperti `dokterId` di `CetakSurat`).
   - Pemberi Informasi & Penerima Informasi (teks bebas, default nama dokter & kosong).
   - Tabel 10 baris "Dokumentasi Pemberian Informasi" — tiap baris: textarea isi + checkbox tanda.
   - Status: radio **Disetujui** / **Ditolak**.
   - Identitas pemberi persetujuan: Nama, Tempat/Tgl Lahir, Jenis Kelamin, Alamat, No. KTP, No. Telepon.
   - Hubungan dengan pasien: dropdown (Sendiri / Istri / Suami / Anak / Ibu / Lainnya — teks bebas kalau "Lainnya").
   - Identitas pasien yang dikenai tindakan: default terisi dari data pasien kunjungan (Nama, No. RM, Tempat/Tgl Lahir, Jenis Kelamin) — **tidak bisa diedit** kalau hubungan "Sendiri" (identik dengan pasien kunjungan); bisa diisi manual kalau hubungan selain "Sendiri" dan pasien yang dikenai tindakan ternyata bukan pasien terdaftar ini (jarang, tapi form kertas asli membuka kemungkinan itu — lihat §6.4).
   - Nama tindakan medis (teks bebas, wajib).
   - Nama saksi (teks bebas, opsional).
4. Klik **Simpan** → validasi server → dokumen tersimpan, nomor dokumen digenerate → modal tertutup, **tidak ada PDF yang diunduh di langkah ini**. Dokumen langsung muncul di daftar Riwayat (§5.2) dengan status "Belum Dicetak".
5. Dokter/perawat meninjau ulang isian lewat Riwayat sebelum lanjut ke langkah cetak (§5.2). Kalau ada yang perlu dikoreksi, dipakai jalur revisi (§5.3) — sama seperti dokumen yang sudah pernah dicetak, tidak ada jalur edit bebas tanpa alasan.

### 5.2 Mencetak Dokumen yang Sudah Tersimpan

1. Dokter/perawat membuka Riwayat Dokumen (collapsible, pola sama "Riwayat Surat Diterbitkan" di `CetakSurat`) — menampilkan nomor dokumen, status (Disetujui/Ditolak — badge warna beda), tanggal dibuat, siapa yang membuat, status cetak ("Belum Dicetak" / "Sudah Dicetak Nx"), dan penanda "direvisi Nx" kalau pernah direvisi.
2. Klik tombol **"Cetak"** pada baris dokumen yang dituju → PDF digenerate dari data tersimpan dan diunduh (`streamDownload`) → `dicetak_pertama_pada`/`jumlah_cetak` tercatat (lihat §7.1).
3. Dokumen dicetak di kertas, ditandatangani tinta basah oleh pasien/wali, dokter, dan saksi (kalau ada).
4. (Opsional) Hasil scan tanda tangan diunggah lewat tab Lampiran kategori "Surat Persetujuan Tindakan" — jalur existing, tidak berubah.
5. Kalau perlu cetak ulang (kertas rusak/hilang sebelum ditandatangani, atau salinan tambahan), klik **"Cetak"** lagi — PDF yang sama diunduh ulang dengan watermark **"COPY"** mulai cetakan kedua dan seterusnya (cetakan pertama tanpa watermark COPY, konsisten dengan makna "ini salinan dari yang sudah ada").

### 5.3 Merevisi Dokumen yang Sudah Disimpan

- Hanya dokter (`persetujuan_tindakan.revisi`) yang bisa.
- Klik **Edit** di baris riwayat → wajib isi alasan revisi (min. 5 karakter, pola sama `alasanRevisi` di `CetakSurat`) → form terbuka ulang dengan data lama terisi → simpan → nomor dokumen & tanggal dibuat asli **tidak berubah**, hanya isi + jejak revisi (`revised_at`, `revised_by`, `revision_count`, `revision_reason`) yang diperbarui.
- Dicatat ke `activity_log` dengan properti `sebelum`/`sesudah`/`alasan` — pola identik `SuratKeteranganService::editSurat()`.
- Berlaku sama persis baik dokumen itu sudah pernah dicetak maupun belum — tidak ada jalur koreksi bebas-alasan di PRD ini, semua perubahan setelah Simpan wajib lewat revisi beralasan.

---

## 6. Aturan Bisnis & Validasi

1. **Syarat pembuatan**: kunjungan tidak boleh berstatus `dibatalkan`. Tidak mensyaratkan SOAP final (lihat §4.5). Kalau kunjungan `dibatalkan` setelah dokumen ada, dokumen tetap tersimpan sebagai riwayat (tidak dihapus), hanya pembuatan/revisi baru yang diblokir.
2. **Tidak ada batas jumlah dokumen per kunjungan** — pasien bisa butuh beberapa persetujuan untuk tindakan berbeda dalam satu kunjungan (konsisten dengan keputusan "tanpa batas 1 surat per jenis" di `cetak_surat_pemeriksaan.md` §11.5).
3. **Validasi field wajib saat Simpan**:
   - Dokter Pelaksana wajib dipilih.
   - Minimal **1 dari 10 baris** "Dokumentasi Pemberian Informasi" wajib diisi (isi + centang) — bukan wajib semua 10, karena tidak semua tindakan perlu penjelasan semendetail itu (mis. tindakan kecil mungkin cukup "Tindakan Kedokteran" + "Risiko" saja). *(Catatan: ini interpretasi yang masuk akal secara default; kalau klinik ingin semua 10 wajib, lihat §17 poin terbuka.)*
   - Status (Disetujui/Ditolak) wajib dipilih — tidak ada default.
   - Nama pemberi persetujuan wajib diisi, minimal 2 karakter.
   - Hubungan dengan pasien wajib dipilih.
   - Nama tindakan medis wajib diisi.
   - Nama saksi: opsional, tidak divalidasi wajib.
4. **Identitas pasien vs pemberi persetujuan**: kalau hubungan = "Sendiri", sistem **memastikan** identitas pemberi persetujuan match dengan data pasien kunjungan (nama, dkk disalin otomatis, field dikunci read-only di form). Kalau hubungan selain "Sendiri" (wali/keluarga), field identitas pemberi persetujuan dan field identitas pasien yang dikenai tindakan **dua set terpisah** yang masing-masing bisa diisi bebas.
5. **Data pasien tidak boleh ditulis utuh ke log aplikasi** (sesuai `CLAUDE.md` §5) — pencatatan `activity()` memakai pola `sebelum`/`sesudah` yang sudah ada, tidak menambah logging baru di luar pola standar.

---

## 7. Skema Database

### 7.1 Tabel Baru `persetujuan_tindakan`

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| nomor_dokumen | string(30) unique | format `PTM-{YYYYMM}-{4 digit}` (lihat §8.1) |
| kunjungan_id | FK `kunjungan` | |
| dokter_id | FK `dokter` | dokter pelaksana yang tercantum di dokumen (bisa beda dari `kunjungan.dokter_id`) |
| status | enum | `disetujui`, `ditolak` |
| data | json | seluruh field form: checklist 10 baris, pemberi informasi, penerima informasi, identitas pemberi persetujuan, hubungan, identitas pasien (kalau beda dari pasien kunjungan), nama tindakan, nama saksi — lihat §8.2 untuk struktur lengkap |
| dibuat_oleh | FK `users` | |
| dibuat_pada | timestamp | |
| dicetak_pertama_pada | timestamp nullable | diisi saat tombol Cetak pertama kali diklik (§5.2) — `null` berarti "Belum Dicetak" |
| jumlah_cetak | integer default 0 | increment setiap klik Cetak — dipakai menentukan watermark COPY (cetakan ke-2 dst, lihat §5.2) |
| revised_at | timestamp nullable | |
| revised_by | FK `users` nullable | |
| revision_count | integer default 0 | |
| revision_reason | text nullable | |
| timestamps | | |

> **Kenapa satu tabel, bukan reuse `surat_keterangan`?** Walau polanya identik, mencampur tipe `persetujuan_tindakan` ke enum `surat_keterangan.tipe` akan memaksa `assertSoapFinal()`/`assertBelumDiterbitkanJikaSelesai()` di `SuratKeteranganService` menangani pengecualian khusus (lihat §4.5 — form ini justru TIDAK mensyaratkan SOAP final, kebalikan dari keempat tipe surat yang ada). Tabel & service terpisah menghindari percabangan kondisional yang membingungkan di service yang sudah ada, sekaligus menjaga `surat_keterangan` tetap murni untuk dokumen pasca-SOAP-final.

> **Tidak ada SoftDeletes** — konsisten dengan `surat_keterangan`, dokumen legal tidak pernah dihapus, hanya direvisi in-place dengan jejak audit.

### 7.2 Contoh Struktur `data` (json)

```php
[
    'pemberi_informasi'     => 'dr. Gina Maharani',
    'penerima_informasi'    => 'Ny. Siti (istri pasien)',
    'dokumentasi_informasi' => [
        ['jenis' => 'diagnosis',        'isi' => 'Apendisitis akut',                 'tanda' => true],
        ['jenis' => 'dasar_diagnosis',  'isi' => 'Nyeri perut kanan bawah, leukositosis', 'tanda' => true],
        ['jenis' => 'tindakan',         'isi' => 'Appendektomi',                     'tanda' => true],
        ['jenis' => 'indikasi',         'isi' => 'Mencegah perforasi/peritonitis',   'tanda' => true],
        ['jenis' => 'tata_cara',        'isi' => '',                                 'tanda' => false],
        ['jenis' => 'tujuan',           'isi' => 'Mengangkat usus buntu yang meradang', 'tanda' => true],
        ['jenis' => 'risiko',           'isi' => 'Infeksi luka operasi, perdarahan', 'tanda' => true],
        ['jenis' => 'komplikasi',       'isi' => '',                                 'tanda' => false],
        ['jenis' => 'prognosis',        'isi' => 'Baik bila dilakukan segera',       'tanda' => true],
        ['jenis' => 'alternatif_risiko','isi' => '',                                 'tanda' => false],
    ],
    'nama_tindakan'       => 'Appendektomi (Operasi Usus Buntu)',
    'pemberi_persetujuan' => [
        'nama' => 'Siti Aminah', 'tempat_lahir' => 'Denpasar', 'tanggal_lahir' => '1985-03-12',
        'jenis_kelamin' => 'P', 'alamat' => 'Jl. Mawar No. 5', 'no_ktp' => '5171xxxxxxxxxxxx',
        'no_telepon' => '08123456789',
    ],
    'hubungan_dengan_pasien' => 'istri', // sendiri|istri|suami|anak|ibu|lainnya
    'hubungan_lainnya'       => null,     // terisi kalau hubungan='lainnya'
    'pasien_tindakan' => [ // default = data pasien kunjungan kalau hubungan='sendiri'
        'nama' => 'Budi Santoso', 'no_rm' => 'RM-000123',
        'tempat_lahir' => 'Denpasar', 'tanggal_lahir' => '1980-01-01', 'jenis_kelamin' => 'L',
    ],
    'nama_saksi' => 'Agus Wijaya',
]
```

### 7.3 Migration Baru

- `database/migrations/{timestamp}_create_persetujuan_tindakan_table.php` — tabel di atas, index `['kunjungan_id', 'status']`, FK `dokter_id`→`dokter` (restrict/cascade sesuai konvensi existing), FK `dibuat_oleh`/`revised_by`→`users` (nullOnDelete, konsisten pola `surat_keterangan`).
- Mengikuti aturan `CLAUDE.md` §4: migration baru, bukan edit migration lama; `down()` yang benar (`dropIfExists`).

---

## 8. Model, Service, & Komponen

### 8.1 Generate Nomor Dokumen

| Format | Contoh |
|---|---|
| `PTM-{YYYYMM}-{4 digit}` | `PTM-202612-0001` |

Dibangun dengan `lockForUpdate()` di dalam `DB::transaction()`, pola identik `SuratKeterangan::generateNomor()`.

### 8.2 Model

| Model | Tabel | Catatan |
|---|---|---|
| `App\Models\PersetujuanTindakan` | `persetujuan_tindakan` | `belongsTo(Kunjungan)`, `belongsTo(Dokter)`, `belongsTo(User, 'dibuat_oleh')`, `belongsTo(User, 'revised_by')`. Cast `data` => `array`. Helper `generateNomorDokumen()` statis. |

### 8.3 Service

| Service | Tanggung Jawab |
|---|---|
| `App\Services\Pemeriksaan\PersetujuanTindakanService.php` | `simpan(Kunjungan $kunjungan, array $input, int $userId): PersetujuanTindakan` — validasi §6, build struktur `data`, generate nomor, `create()`. **Tidak merender PDF** (lihat §5.1 — Simpan & Cetak dua langkah terpisah). `editDokumen(PersetujuanTindakan $dok, array $input, int $userId, string $alasan): PersetujuanTindakan` — pola identik `SuratKeteranganService::editSurat()` (nomor_dokumen & dibuat_pada tidak berubah, catat revisi + `activity()`). `cetak(PersetujuanTindakan $dok): string` — increment `jumlah_cetak`, isi `dicetak_pertama_pada` kalau masih kosong, lalu `Pdf::loadView('persetujuan-tindakan.dokumen', [..., 'isCopy' => $dok->jumlah_cetak > 1])->setPaper('a4','portrait')->output()`. `riwayat(Kunjungan $kunjungan)` — daftar dokumen per kunjungan. |

### 8.4 Livewire Component

| Komponen | Tanggung Jawab |
|---|---|
| `App\Livewire\Pemeriksaan\PersetujuanTindakan.php` | Mirror struktur `CetakSurat.php`, dipecah dua aksi sesuai §5.1-§5.2: `buka()` (reset form + default dari kunjungan), `simpan()` (validasi + panggil service `simpan()` + tutup modal, **tanpa** `streamDownload`), `cetak(int $dokumenId)` (panggil service `cetak()` + `streamDownload`, dipanggil dari baris Riwayat, bukan dari modal form), `mulaiEdit()`/`konfirmasiRevisi()`/`batalPromptRevisi()` (pola revisi identik), computed `riwayatDokumen()`. Dirender sebagai child Livewire terpisah di `DetailPemeriksaan` (pola `wire:key` sama seperti `cetak-surat`), **bukan** di dalam `SoapNote.php` — supaya tidak tercampur dengan state form SOAP yang sudah kompleks. |

### 8.5 Route

| Route | Handler | Permission |
|---|---|---|
| `GET /pemeriksaan/persetujuan-tindakan/{persetujuanTindakan}/unduh` | Closure (pola sama `pemeriksaan.surat.unduh`) → `PersetujuanTindakanService::cetak()` — dipakai tombol **"Cetak"** di baris Riwayat (§5.2), baik cetakan pertama maupun cetak ulang berikutnya (watermark COPY otomatis menyesuaikan `jumlah_cetak`) | `persetujuan_tindakan.buat` |

### 8.6 Penempatan UI

Tombol **"Persetujuan Tindakan"** ditambahkan di header `DetailPemeriksaan` (`resources/views/livewire/pemeriksaan/detail-pemeriksaan.blade.php`), sejajar dengan komponen `<livewire:pemeriksaan.cetak-surat>` yang sudah dirender di Header Action Buttons — bukan di dalam tab Medical Notes/SOAP, dan bukan terikat kondisi status kunjungan `selesai` (karena §4.5: bisa dipakai sebelum SOAP final, selama kunjungan masih berjalan).

---

## 9. Template PDF — Struktur & Konten

File baru: `resources/views/persetujuan-tindakan/dokumen.blade.php` (folder terpisah dari `surat/`, karena ini bukan `SuratKeterangan`).

Struktur (meniru layout form kertas acuan, 2 halaman A4):

**Halaman 1:**
1. `@include('surat._kop')` — kop klinik, logo, watermark COPY kalau `isCopy` (partial dipakai ulang, sudah generik).
2. Tabel "Dokumentasi Pemberian Informasi": 3 baris header (Dokter Pelaksana, Pemberi Informasi, Penerima Informasi), lalu tabel 10 baris (kolom: No, Jenis Informasi, Isi Informasi, Tanda — centang ✓ kalau `tanda=true`, kosong kalau tidak).
3. 4 klausul baku (teks statis, sama di semua dokumen — SATUSEHAT, Permenkes 24/2022, pernyataan dokter, pernyataan penerima).
4. Judul dinamis: **"PERSETUJUAN TINDAKAN MEDIS"** atau **"PENOLAKAN TINDAKAN MEDIS"** tergantung `status`.
5. Identitas pemberi persetujuan/penolakan (Nama, Tempat/Tgl Lahir, Jenis Kelamin, Alamat, No. KTP, No. Telepon).
6. Kalimat: "...bahwa saya memberikan: **{{ status === 'disetujui' ? 'Persetujuan' : 'Penolakan' }}** untuk dilakukan tindakan medis berupa: {{ nama_tindakan }}".
7. "Terhadap diri Saya Sendiri/Istri Saya/Suami saya/Anak Saya/Ibu saya" — hubungan yang dipilih **ditebalkan/disorot**, sisanya ditampilkan apa adanya sebagai teks pilihan (meniru tampilan form kertas yang mencoret pilihan tidak relevan — lihat §12.3 untuk keputusan render-nya).
8. Identitas pasien yang dikenai tindakan (Nama, No. RM, Tempat/Tgl Lahir, Jenis Kelamin).

**Halaman 2:**
9. Paragraf penutup dinamis (beda redaksi sesuai `status`, lihat §3).
10. Baris tanggal & pukul (dari `dibuat_pada`).
11. Blok tanda tangan 3 kolom: **Saksi-saksi** | **Dokter** (nama dokter pelaksana + No. SIP) | **Yang Memberikan Persetujuan/Penolakan** (nama pemberi) — masing-masing dengan ruang kosong tinta basah, pola identik `_ttd-dokter.blade.php` (`height:55px` kosong + garis + nama).
12. **Tanpa QR code** (§4.3) — ruang yang di form kertas asli ditempati QR code dihilangkan dari layout, bukan dibiarkan kosong mengambang.
13. Footer kecil: nama klinik + nomor dokumen (pola sama semua surat).

---

## 10. Role & Hak Akses

| Permission | Deskripsi | Role |
|---|---|---|
| `persetujuan_tindakan.buat` | Membuat dokumen baru & mengunduh ulang | Dokter, Perawat |
| `persetujuan_tindakan.revisi` | Merevisi dokumen yang sudah dibuat (wajib alasan) | Dokter |

> Pola permission ini **identik** dengan `surat.cetak`/`surat.revisi` (lihat §4.8 & audit §1.2) — dokter & perawat bisa menginisiasi dokumen (perawat sering yang mendampingi pasien/keluarga saat penjelasan diberikan), tapi hanya dokter yang berwenang mengoreksi isi medis yang sudah tercatat. Didaftarkan di `database/seeders/RolePermissionSeeder.php`, dijalankan ulang via `php artisan db:seed --class=RolePermissionSeeder` (wajib di lokal **dan** production lewat `update.sh`, sesuai `CLAUDE.md` §4).

---

## 11. Audit & Integritas Data Medis

Sesuai `CLAUDE.md` §5 (data medis = dokumen legal):

1. **Tidak hard-delete** — `PersetujuanTindakan` tidak punya endpoint hapus sama sekali (identik `SuratKeterangan`). Dokumen yang salah dibuat dikoreksi lewat revisi, bukan dihapus dan dibuat ulang.
2. **Revisi wajib alasan** (min. 5 karakter), tercatat `revised_at`/`revised_by`/`revision_count`/`revision_reason` di baris yang sama — nomor dokumen dan tanggal pembuatan asli dipertahankan sebagai identitas legal yang tidak berubah.
3. **Activity log**: `activity('persetujuan_tindakan')->performedOn($dokumen)->causedBy($user)->withProperties(['sebelum' => ..., 'sesudah' => ..., 'alasan' => ...])->log('Dokumen Persetujuan Tindakan direvisi')` — dipanggil hanya saat revisi (pola identik `surat_keterangan`, penerbitan awal cukup tercatat lewat `dibuat_oleh`/`dibuat_pada`).
4. **Data pasien tidak ditulis utuh ke log** — properti `sebelum`/`sesudah` di `withProperties()` adalah snapshot `data` json yang memang disimpan di database (bukan ekstra logging ke file/console), konsisten dengan cara `SuratKeteranganService::editSurat()` sudah melakukannya.

---

## 12. Keputusan Desain & Batasan yang Disengaja

1. **Tidak ada tanda tangan digital** — sama persis alasan `cetak_surat_pemeriksaan.md` §11.1: menghindari kompleksitas upload/manajemen gambar tanda tangan dan validasi keasliannya. PDF dicetak dengan ruang kosong untuk tinta basah.
2. **Tidak ada QR code verifikasi** — fitur ini bisa ditambahkan di fase mendatang (misal `verifikasi_dokumen` sebagai modul terpisah yang melayani semua jenis dokumen legal — surat keterangan, persetujuan tindakan, dst — sekaligus) tanpa mengubah struktur tabel `persetujuan_tindakan` yang sudah ada.
3. **Pencoretan pilihan hubungan (Sendiri/Istri/Suami/Anak/Ibu) di PDF**: form kertas asli menunjukkan pilihan yang TIDAK dipilih dicoret garis (lihat "~~Perempuan~~" tercoret di salah satu contoh hasil isi form kertas yang dilampirkan). Versi digital ini **menyederhanakan** jadi menampilkan hanya opsi yang dipilih secara tebal/disorot (tanpa mencoret opsi lain) — dipilih karena lebih mudah dibaca di dompdf dan tidak mengubah makna dokumen secara substansial. *(Keputusan render teknis, bukan keputusan bisnis — boleh disesuaikan saat implementasi kalau dokter menginginkan tampilan coret-mencoret yang lebih persis meniru form asli.)*
4. **Bilingual (EN) tidak dibangun di fase ini** — berbeda dari `resume_medis`/`rujukan`/`keterangan_sehat`/`keterangan_sakit` yang semuanya sudah EN. Form persetujuan tindakan secara hukum Indonesia (Permenkes 290/2008 tentang Persetujuan Tindakan Kedokteran) lazimnya berbahasa Indonesia untuk pasien domestik; kalau klinik melayani banyak pasien WNA yang butuh versi EN, itu permintaan terpisah yang bisa ditambahkan nanti mengikuti pola `$L` array yang sudah establish di surat-surat lain.
5. **Checklist 10 baris bukan daftar dinamis** — jumlah dan jenis baris "Dokumentasi Pemberian Informasi" (Diagnosis, Dasar Diagnosis, dst) adalah **tetap** sesuai form kertas acuan, bukan master data yang bisa ditambah/dikurangi admin. Kalau klinik ingin menyesuaikan daftar ini di masa depan, itu perubahan terpisah (migration + form baru), bukan konfigurasi runtime.
6. **Tidak terkait ke `tindakan`/`master_tindakan`** — lihat §4.1. Nama tindakan di dokumen ini murni teks bebas, tidak mempengaruhi dan tidak dipengaruhi oleh baris `tindakan` yang sudah/akan dicatat di kunjungan yang sama.

---

## 13. Tahapan Implementasi

| Fase | Lingkup | Catatan |
|---|---|---|
| **Fase 1 — Fondasi** | Migration `persetujuan_tindakan`, model `PersetujuanTindakan`, `PersetujuanTindakanService` (skeleton `simpan()` + generate nomor), permission `persetujuan_tindakan.buat`/`.revisi` di `RolePermissionSeeder`, test dasar (simpan, generate nomor unik, validasi field wajib) | Tidak menyentuh `surat_keterangan`/`SoapNote` sama sekali — murni fitur baru berdiri sendiri |
| **Fase 2 — Template PDF** | `resources/views/persetujuan-tindakan/dokumen.blade.php`, reuse `_kop`/`_ttd-dokter` partial, uji render dompdf untuk status Disetujui & Ditolak | Verifikasi visual layout 2 halaman A4 mendekati form kertas acuan |
| **Fase 3 — UI & Trigger** | `PersetujuanTindakan.php` Livewire component, form modal (checklist 10 baris, identitas, hubungan), tombol di header `DetailPemeriksaan`, riwayat dokumen per kunjungan | Pola alur sama persis `CetakSurat` — banyak bisa disalin/diadaptasi langsung |
| **Fase 4 — Revisi & Unduh Ulang** | `editDokumen()`, prompt alasan revisi, route unduh ulang dengan watermark COPY, `activity_log` | Pola identik `SuratKeteranganService::editSurat()` + `CetakSurat::mulaiEdit()`/`konfirmasiRevisi()` |

**Setiap fase menunggu persetujuan terpisah sebelum dikerjakan**, sesuai pola kerja yang sudah berjalan di sesi-sesi sebelumnya untuk PRD lain di repo ini (lihat `docs/resep_kasir.md`).

---

## 14. Kriteria Penerimaan

1. Dokter/perawat bisa membuat dokumen baru dari kunjungan `dalam_pemeriksaan` tanpa SOAP Note final, dan dari kunjungan `selesai`.
2. Dokumen **tidak** bisa dibuat untuk kunjungan `dibatalkan`.
3. Minimal 1 dari 10 baris checklist wajib diisi — validasi gagal kalau semua kosong.
4. Status (Disetujui/Ditolak) wajib dipilih, menentukan judul & paragraf penutup PDF secara dinamis.
5. Klik **Simpan** menyimpan dokumen ke database dan menutup form **tanpa** mengunduh PDF apa pun — dokumen langsung muncul di Riwayat berstatus "Belum Dicetak" (`dicetak_pertama_pada` masih `null`).
6. Klik **Cetak** di baris Riwayat men-generate PDF (header `%PDF`, format A4) berisi semua data yang tersimpan, dan mengisi `dicetak_pertama_pada` + increment `jumlah_cetak` — hanya terjadi saat tombol Cetak diklik, tidak pernah otomatis.
7. Cetakan kedua dan seterusnya (klik Cetak lagi pada dokumen yang `jumlah_cetak >= 1`) menghasilkan PDF dengan watermark **"COPY"**; cetakan pertama tidak ber-watermark.
8. Nomor dokumen unik per bulan (format `PTM-YYYYMM-NNNN`), tidak kembar meski dibuat bersamaan (concurrency test, pola sama `generateNomor` surat).
9. User tanpa `persetujuan_tindakan.buat` tidak bisa menyimpan dokumen baru maupun mencetaknya (authorize ditolak).
10. User dengan `persetujuan_tindakan.buat` tapi tanpa `persetujuan_tindakan.revisi` tidak bisa membuka form edit dokumen yang sudah ada — berlaku sama baik dokumen itu sudah dicetak maupun belum.
11. Revisi mengubah isi & mencatat `revised_at`/`revised_by`/`revision_count++`/`revision_reason`, tapi **tidak** mengubah `nomor_dokumen` maupun `dibuat_pada`; `jumlah_cetak`/`dicetak_pertama_pada` juga tidak ikut berubah/reset oleh revisi.
12. Revisi tercatat ke `activity_log` dengan properti `sebelum`/`sesudah`/`alasan`.
13. Riwayat dokumen per kunjungan menampilkan semua dokumen yang pernah dibuat (termasuk yang sudah direvisi), tidak ada yang hilang/hard-deleted.
14. Jalur upload scan manual (`SoapLampiran` kategori `persetujuan_tindakan`) tetap berfungsi seperti sebelumnya, tidak terpengaruh fitur baru ini.

---

## 15. Risiko & Mitigasi

| Risiko | Mitigasi |
|---|---|
| Dokter/perawat terbiasa pakai form kertas, enggan pindah ke digital | Di luar scope teknis — keputusan adopsi operasional klinik, bukan sesuatu yang bisa dipaksakan lewat kode. Jalur upload lama tetap ada sebagai fallback (§4.7). |
| Identitas pemberi persetujuan (wali/keluarga) salah input dan tidak terverifikasi (tidak ada validasi NIK seperti modul Pasien) | Diterima sebagai risiko operasional yang sudah ada di form kertas asli juga (form kertas tidak memvalidasi KTP secara elektronik) — di luar scope PRD ini untuk menambahkan verifikasi NIK ke Dukcapil/sejenisnya. |
| Checklist 10 baris dianggap terlalu kaku untuk tindakan sederhana (mis. hanya perlu 2-3 baris) | Sudah diantisipasi di §6.3 — hanya minimal 1 baris yang wajib, bukan semua 10. |
| Nama tindakan teks bebas tidak konsisten antar dokter (typo, singkatan beda-beda) | Diterima sesuai keputusan §4.1 — kalau di masa depan dibutuhkan konsistensi/pelaporan, itu perubahan terpisah (kaitkan ke `master_tindakan`). |

---

## 16. Out of Scope

- Tanda tangan digital/elektronik terverifikasi (§12.1).
- QR code verifikasi keaslian dokumen (§12.2).
- Multi-saksi dinamis (§4.2) — hanya 1 kolom nama saksi.
- Keterkaitan terstruktur ke `tindakan`/`master_tindakan`, termasuk flag "wajib consent per jenis tindakan" (§4.1, §12.6).
- Versi Bahasa Inggris (§12.4).
- Notifikasi/pengiriman dokumen otomatis ke pasien (email/WhatsApp) — dokumen hanya diunduh sebagai PDF untuk dicetak manual, konsisten dengan semua surat lain di sistem ini.
- Validasi NIK pemberi persetujuan ke sumber eksternal (Dukcapil/SATUSEHAT) — field No. KTP murni teks bebas.
- Penggantian/penghapusan kategori upload lampiran `persetujuan_tindakan` yang sudah ada (§4.7 — dipertahankan, bukan dihapus).

---

## 17. Pertanyaan yang Masih Terbuka

Poin berikut **perlu dikonfirmasi pemilik klinik sebelum atau selama Fase 1** — belum masuk keputusan final di §4, karena tidak secara eksplisit ditanyakan di sesi klarifikasi awal:

1. **Apakah checklist "Dokumentasi Pemberian Informasi" harus WAJIB semua 10 baris, atau cukup minimal 1 seperti asumsi default di §6.3?** Ini menentukan ketatnya validasi — kalau klinik ingin kepatuhan hukum yang lebih ketat (semua 10 poin harus dijelaskan untuk tindakan apa pun), validasi perlu diperketat jadi "wajib semua 10".
2. **Apakah field "Bukti diri KTP" perlu validasi format (16 digit angka), mengikuti pola validasi NIK yang sudah ada di modul Pasien (`size:16` + regex + unique)?** Form kertas tidak menunjukkan ini, tapi konsistensi dengan modul Pasien mungkin diinginkan. *(Catatan: NIK di sini TIDAK perlu unique secara global — satu orang bisa jadi pemberi persetujuan di banyak dokumen berbeda.)*
3. **Siapa yang berwenang memutuskan hubungan "Lainnya" (di luar Sendiri/Istri/Suami/Anak/Ibu) — perlu teks bebas tambahan, atau opsi ini dihilangkan saja dan dipaksa pilih salah satu dari 5 yang baku?** PRD ini mengasumsikan teks bebas tambahan muncul kalau "Lainnya" dipilih (§7.2: `hubungan_lainnya`), tapi form kertas asli hanya menyediakan 4 pilihan tetap (Istri/Suami/Anak/Ibu) + Sendiri, tidak ada "Lainnya" eksplisit.
4. **Apakah dokumen yang sudah direvisi perlu diberi tanda khusus di PDF yang diunduh ulang** (misal watermark "REVISI KE-2" selain watermark "COPY" yang sudah ada), supaya jelas dokumen mana yang final?

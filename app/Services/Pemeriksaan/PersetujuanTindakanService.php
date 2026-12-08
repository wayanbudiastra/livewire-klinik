<?php

namespace App\Services\Pemeriksaan;

use App\Models\Klinik;
use App\Models\Kunjungan;
use App\Models\PersetujuanTindakan;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;

class PersetujuanTindakanService
{
    /** 10 baris baku "Dokumentasi Pemberian Informasi" -- lihat PRD §9 & §12.5 (bukan master data dinamis). */
    public const JENIS_DOKUMENTASI_INFORMASI = [
        'diagnosis' => 'Diagnosis (WD & DD)',
        'dasar_diagnosis' => 'Dasar Diagnosis',
        'tindakan' => 'Tindakan Kedokteran',
        'indikasi' => 'Indikasi Tindakan',
        'tata_cara' => 'Tata Cara',
        'tujuan' => 'Tujuan',
        'risiko' => 'Risiko',
        'komplikasi' => 'Komplikasi',
        'prognosis' => 'Prognosis',
        'alternatif_risiko' => 'Alternatif & Risiko',
    ];

    public const HUBUNGAN_OPSI = ['sendiri', 'istri', 'suami', 'anak', 'ibu', 'lainnya'];

    /**
     * Simpan dokumen baru (langkah "Simpan", lihat PRD §5.1) -- TIDAK
     * merender PDF sama sekali. PDF baru dibuat lewat cetak() yang dipicu
     * terpisah dari baris Riwayat (PRD §5.2, §4.9).
     *
     * @param  array{
     *     dokter_id:int, status:string,
     *     pemberi_informasi:?string, penerima_informasi:?string,
     *     dokumentasi_informasi: array<int, array{jenis:string, isi:?string, tanda:bool}>,
     *     nama_tindakan:string,
     *     pemberi_persetujuan: array{nama:string, tempat_lahir:?string, tanggal_lahir:?string, jenis_kelamin:?string, alamat:?string, no_ktp:?string, no_telepon:?string},
     *     hubungan_dengan_pasien:string, hubungan_lainnya:?string,
     *     pasien_tindakan: ?array{nama:string, no_rm:?string, tempat_lahir:?string, tanggal_lahir:?string, jenis_kelamin:?string},
     *     nama_saksi:?string,
     * }  $input
     *
     * @throws \DomainException jika validasi bisnis gagal
     */
    public function simpan(Kunjungan $kunjungan, array $input, int $userId): PersetujuanTindakan
    {
        if ($kunjungan->status === 'dibatalkan') {
            throw new \DomainException('Kunjungan ini sudah dibatalkan -- dokumen persetujuan tindakan tidak dapat dibuat.');
        }

        $data = $this->buildData($kunjungan, $input);

        // Transaksi supaya lockForUpdate di generateNomorDokumen() benar-benar
        // berlaku sampai row baru ter-insert (cegah nomor dokumen kembar saat
        // dua dokumen dibuat bersamaan) -- pola identik SuratKeteranganService::simpan().
        return DB::transaction(function () use ($kunjungan, $input, $data, $userId) {
            $dokumen = PersetujuanTindakan::create([
                'nomor_dokumen' => PersetujuanTindakan::generateNomorDokumen(),
                'kunjungan_id' => $kunjungan->id,
                'dokter_id' => (int) $input['dokter_id'],
                'status' => $data['status'],
                'data' => $data,
                'dibuat_oleh' => $userId,
                'dibuat_pada' => now(),
                // Eksplisit (bukan mengandalkan default kolom MySQL) supaya
                // instance yang di-return langsung punya nilai yang benar
                // tanpa perlu fresh()/refresh() -- tanpa ini, properti
                // jumlah_cetak pada objek in-memory tetap null walau kolom
                // DB-nya 0 (default cuma berlaku di level SQL, bukan
                // otomatis ter-reflect ke atribut Eloquent yang baru dibuat).
                'dicetak_pertama_pada' => null,
                'jumlah_cetak' => 0,
            ]);

            return $dokumen;
        });
    }

    /**
     * Susun & validasi struktur `data` json (PRD §6, §7.2). Dipisah dari
     * simpan() supaya bisa dipakai ulang oleh editDokumen() di fase
     * berikutnya tanpa duplikasi validasi.
     */
    private function buildData(Kunjungan $kunjungan, array $input): array
    {
        $status = $input['status'] ?? null;
        if (! in_array($status, ['disetujui', 'ditolak'], true)) {
            throw new \DomainException('Status (Disetujui/Ditolak) wajib dipilih.');
        }

        $dokumentasi = $this->normalisasiDokumentasiInformasi($input['dokumentasi_informasi'] ?? []);
        if (! collect($dokumentasi)->contains(fn ($d) => $d['tanda'] && trim((string) $d['isi']) !== '')) {
            throw new \DomainException('Minimal satu baris Dokumentasi Pemberian Informasi wajib diisi dan ditandai.');
        }

        $namaTindakan = trim((string) ($input['nama_tindakan'] ?? ''));
        if ($namaTindakan === '') {
            throw new \DomainException('Nama tindakan medis wajib diisi.');
        }

        $hubungan = $input['hubungan_dengan_pasien'] ?? null;
        if (! in_array($hubungan, self::HUBUNGAN_OPSI, true)) {
            throw new \DomainException('Hubungan dengan pasien wajib dipilih.');
        }

        $hubunganLainnya = null;
        if ($hubungan === 'lainnya') {
            $hubunganLainnya = trim((string) ($input['hubungan_lainnya'] ?? ''));
            if ($hubunganLainnya === '') {
                throw new \DomainException('Sebutkan hubungan "Lainnya" dengan pasien.');
            }
        }

        $pemberi = $this->normalisasiPemberiPersetujuan($input['pemberi_persetujuan'] ?? []);

        // Hubungan "sendiri" -> identitas pasien yang dikenai tindakan WAJIB
        // sama dengan pasien kunjungan (disalin dari data pasien, tidak
        // diambil dari input form -- lihat PRD §6.4, field dikunci read-only
        // di UI, tapi tetap ditegakkan ulang di sini supaya tidak bisa
        // disusupi dengan mengubah payload langsung).
        $pasienTindakan = $hubungan === 'sendiri'
            ? $this->pasienTindakanDariKunjungan($kunjungan)
            : $this->normalisasiPasienTindakan($input['pasien_tindakan'] ?? []);

        return [
            'pemberi_informasi' => trim((string) ($input['pemberi_informasi'] ?? '')) ?: null,
            'penerima_informasi' => trim((string) ($input['penerima_informasi'] ?? '')) ?: null,
            'dokumentasi_informasi' => $dokumentasi,
            'nama_tindakan' => $namaTindakan,
            'pemberi_persetujuan' => $pemberi,
            'hubungan_dengan_pasien' => $hubungan,
            'hubungan_lainnya' => $hubunganLainnya,
            'pasien_tindakan' => $pasienTindakan,
            'nama_saksi' => trim((string) ($input['nama_saksi'] ?? '')) ?: null,
            'status' => $status,
        ];
    }

    private function normalisasiDokumentasiInformasi(array $items): array
    {
        $byJenis = collect($items)->keyBy('jenis');

        return collect(self::JENIS_DOKUMENTASI_INFORMASI)
            ->map(function ($label, $jenis) use ($byJenis) {
                $row = $byJenis->get($jenis, []);

                return [
                    'jenis' => $jenis,
                    'isi' => trim((string) ($row['isi'] ?? '')) ?: null,
                    'tanda' => (bool) ($row['tanda'] ?? false),
                ];
            })
            ->values()
            ->all();
    }

    private function normalisasiPemberiPersetujuan(array $pemberi): array
    {
        $nama = trim((string) ($pemberi['nama'] ?? ''));
        if (mb_strlen($nama) < 2) {
            throw new \DomainException('Nama pemberi persetujuan/penolakan wajib diisi, minimal 2 karakter.');
        }

        return [
            'nama' => $nama,
            'tempat_lahir' => trim((string) ($pemberi['tempat_lahir'] ?? '')) ?: null,
            'tanggal_lahir' => $pemberi['tanggal_lahir'] ?? null,
            'jenis_kelamin' => in_array($pemberi['jenis_kelamin'] ?? null, ['L', 'P'], true) ? $pemberi['jenis_kelamin'] : null,
            'alamat' => trim((string) ($pemberi['alamat'] ?? '')) ?: null,
            // No. KTP sengaja teks bebas, TANPA validasi format 16 digit/unique
            // (keputusan user 2026-12-08) -- beda dari NIK pasien di modul Pasien.
            'no_ktp' => trim((string) ($pemberi['no_ktp'] ?? '')) ?: null,
            'no_telepon' => trim((string) ($pemberi['no_telepon'] ?? '')) ?: null,
        ];
    }

    private function normalisasiPasienTindakan(array $pasien): array
    {
        $nama = trim((string) ($pasien['nama'] ?? ''));
        if ($nama === '') {
            throw new \DomainException('Nama pasien yang dikenai tindakan wajib diisi.');
        }

        return [
            'nama' => $nama,
            'no_rm' => trim((string) ($pasien['no_rm'] ?? '')) ?: null,
            'tempat_lahir' => trim((string) ($pasien['tempat_lahir'] ?? '')) ?: null,
            'tanggal_lahir' => $pasien['tanggal_lahir'] ?? null,
            'jenis_kelamin' => in_array($pasien['jenis_kelamin'] ?? null, ['L', 'P'], true) ? $pasien['jenis_kelamin'] : null,
        ];
    }

    private function pasienTindakanDariKunjungan(Kunjungan $kunjungan): array
    {
        $pasien = $kunjungan->pasien;

        return [
            'nama' => $pasien?->nama,
            'no_rm' => $pasien?->nomor_rm,
            'tempat_lahir' => $pasien?->tempat_lahir,
            'tanggal_lahir' => $pasien?->tanggal_lahir?->toDateString(),
            'jenis_kelamin' => $pasien?->jenis_kelamin,
        ];
    }

    /**
     * Revisi dokumen yang sudah tersimpan (PRD §5.3) -- nomor_dokumen,
     * dibuat_oleh, dibuat_pada, dicetak_pertama_pada, jumlah_cetak TIDAK
     * berubah (identitas dokumen & riwayat cetak asli dipertahankan).
     * Seluruh isi `data` ditimpa dengan hasil validasi ulang (beda dari
     * SuratKeteranganService::editSurat() yang cuma menimpa sebagian kolom
     * -- di sini field-nya memang satu kesatuan dokumen consent, bukan
     * campuran snapshot+input seperti Rujukan/Resume Medis).
     *
     * Otorisasi (dokter-only, wajib alasan) dicek di Livewire component,
     * bukan di sini -- pola sama persis SuratKeteranganService::editSurat().
     */
    public function editDokumen(PersetujuanTindakan $dokumen, array $input, int $userId, string $alasan): PersetujuanTindakan
    {
        $kunjungan = $dokumen->kunjungan;
        $lama = $dokumen->data;

        $dataBaru = $this->buildData($kunjungan, $input);

        $dokumen->update([
            'dokter_id' => (int) $input['dokter_id'],
            'status' => $dataBaru['status'],
            'data' => $dataBaru,
            'revised_at' => now(),
            'revised_by' => $userId,
            'revision_count' => $dokumen->revision_count + 1,
            'revision_reason' => $alasan,
        ]);

        activity('persetujuan_tindakan')
            ->performedOn($dokumen)
            ->causedBy(User::find($userId))
            ->withProperties(['sebelum' => $lama, 'sesudah' => $dataBaru, 'alasan' => $alasan])
            ->log('Dokumen Persetujuan Tindakan direvisi');

        return $dokumen->fresh();
    }

    /**
     * Render PDF dari dokumen yang SUDAH tersimpan (langkah "Cetak", lihat
     * PRD §5.2) -- dipicu terpisah dari baris Riwayat, bukan sesaat setelah
     * simpan(). Increment jumlah_cetak & isi dicetak_pertama_pada (kalau
     * masih kosong) SEBELUM render, supaya watermark COPY pada cetakan
     * ke-2 dst konsisten dengan PDF yang benar-benar diunduh user.
     */
    public function cetak(PersetujuanTindakan $dokumen): string
    {
        $dokumen->jumlah_cetak = $dokumen->jumlah_cetak + 1;
        if (! $dokumen->dicetak_pertama_pada) {
            $dokumen->dicetak_pertama_pada = now();
        }
        $dokumen->save();

        $isCopy = $dokumen->jumlah_cetak > 1;

        $dokumen->loadMissing(['kunjungan.pasien', 'dokter.user']);

        return Pdf::loadView('persetujuan-tindakan.dokumen', [
            'dokumen' => $dokumen,
            'dokter' => $dokumen->dokter,
            'klinik' => Klinik::profil(),
            'isCopy' => $isCopy,
        ])->setPaper('a4', 'portrait')->output();
    }
}

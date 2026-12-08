<?php

namespace App\Livewire\Pemeriksaan;

use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\PersetujuanTindakan as PersetujuanTindakanModel;
use App\Services\Pemeriksaan\PersetujuanTindakanService;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Form Persetujuan/Penolakan Tindakan Medis (informed consent/refusal) --
 * lihat prd/persetujuan_tindakan_medis.md. Mirror struktur CetakSurat.php,
 * TAPI Simpan dan Cetak adalah dua aksi terpisah (PRD §4.9, §5.1-§5.2):
 * simpan() cuma menyimpan data & menutup modal, cetak() dipicu belakangan
 * dari baris Riwayat untuk benar-benar mengunduh PDF.
 */
class PersetujuanTindakan extends Component
{
    public int $kunjunganId;

    public bool $showModal = false;

    public ?int $dokterId = null;

    public string $status = '';

    public string $pemberiInformasi = '';

    public string $penerimaInformasi = '';

    /** @var array<int, array{jenis:string, isi:string, tanda:bool}> */
    public array $dokumentasiInformasi = [];

    public string $namaTindakan = '';

    // Pemberi persetujuan/penolakan
    public string $pemberiNama = '';

    public string $pemberiTempatLahir = '';

    public string $pemberiTanggalLahir = '';

    public string $pemberiJenisKelamin = '';

    public string $pemberiAlamat = '';

    public string $pemberiNoKtp = '';

    public string $pemberiNoTelepon = '';

    public string $hubunganDenganPasien = '';

    public string $hubunganLainnya = '';

    // Pasien yang dikenai tindakan -- dikunci (disalin dari kunjungan) kalau hubungan = sendiri
    public string $pasienNama = '';

    public string $pasienNoRm = '';

    public string $pasienTempatLahir = '';

    public string $pasienTanggalLahir = '';

    public string $pasienJenisKelamin = '';

    public string $namaSaksi = '';

    public ?string $errorMsg = null;

    // ── Revisi dokumen yang sudah tersimpan (khusus dokter, wajib alasan) ──
    public ?int $editingDokumenId = null;

    public bool $showRevisiPrompt = false;

    public string $alasanRevisi = '';

    public function mount(int $kunjunganId): void
    {
        $this->kunjunganId = $kunjunganId;
    }

    #[Computed]
    public function kunjungan(): Kunjungan
    {
        return Kunjungan::with(['pasien', 'dokter'])->findOrFail($this->kunjunganId);
    }

    #[Computed]
    public function dokterList()
    {
        return Dokter::aktifDanSipValid()->with('user:id,nama')->get();
    }

    #[Computed]
    public function riwayatDokumen()
    {
        return PersetujuanTindakanModel::where('kunjungan_id', $this->kunjunganId)
            ->with(['dokter.user', 'dibuatOleh', 'revisedBy'])
            ->orderByDesc('dibuat_pada')
            ->get();
    }

    private function kosongkanChecklist(): void
    {
        $this->dokumentasiInformasi = collect(PersetujuanTindakanService::JENIS_DOKUMENTASI_INFORMASI)
            ->map(fn ($label, $jenis) => ['jenis' => $jenis, 'isi' => '', 'tanda' => false])
            ->values()
            ->all();
    }

    public function buka(): void
    {
        // Pola sama CetakSurat::buka() -- tombolnya disembunyikan di Blade
        // lewat @can('persetujuan_tindakan.buat'), tapi method ini sendiri
        // tetap digerbang server-side.
        $this->authorize('persetujuan_tindakan.buat');

        $this->reset([
            'errorMsg', 'status', 'pemberiInformasi', 'penerimaInformasi',
            'namaTindakan', 'pemberiNama', 'pemberiTempatLahir', 'pemberiTanggalLahir',
            'pemberiJenisKelamin', 'pemberiAlamat', 'pemberiNoKtp', 'pemberiNoTelepon',
            'hubunganDenganPasien', 'hubunganLainnya',
            'pasienNama', 'pasienNoRm', 'pasienTempatLahir', 'pasienTanggalLahir', 'pasienJenisKelamin',
            'namaSaksi', 'editingDokumenId',
        ]);

        $this->kosongkanChecklist();
        $this->dokterId = $this->kunjungan->dokter_id;
        $this->pemberiInformasi = $this->kunjungan->dokter?->user?->nama ?? '';

        $this->showModal = true;
    }

    /** Hubungan "sendiri" -> identitas pasien tindakan disalin & dikunci (PRD §6.4). */
    public function updatedHubunganDenganPasien(): void
    {
        if ($this->hubunganDenganPasien === 'sendiri') {
            $pasien = $this->kunjungan->pasien;
            $this->pasienNama = $pasien?->nama ?? '';
            $this->pasienNoRm = $pasien?->nomor_rm ?? '';
            $this->pasienTempatLahir = $pasien?->tempat_lahir ?? '';
            $this->pasienTanggalLahir = $pasien?->tanggal_lahir?->toDateString() ?? '';
            $this->pasienJenisKelamin = $pasien?->jenis_kelamin ?? '';
        }
    }

    private function inputDariForm(): array
    {
        return [
            'dokter_id' => $this->dokterId,
            'status' => $this->status,
            'pemberi_informasi' => $this->pemberiInformasi,
            'penerima_informasi' => $this->penerimaInformasi,
            'dokumentasi_informasi' => $this->dokumentasiInformasi,
            'nama_tindakan' => $this->namaTindakan,
            'pemberi_persetujuan' => [
                'nama' => $this->pemberiNama,
                'tempat_lahir' => $this->pemberiTempatLahir,
                'tanggal_lahir' => $this->pemberiTanggalLahir ?: null,
                'jenis_kelamin' => $this->pemberiJenisKelamin,
                'alamat' => $this->pemberiAlamat,
                'no_ktp' => $this->pemberiNoKtp,
                'no_telepon' => $this->pemberiNoTelepon,
            ],
            'hubungan_dengan_pasien' => $this->hubunganDenganPasien,
            'hubungan_lainnya' => $this->hubunganLainnya,
            'pasien_tindakan' => [
                'nama' => $this->pasienNama,
                'no_rm' => $this->pasienNoRm,
                'tempat_lahir' => $this->pasienTempatLahir,
                'tanggal_lahir' => $this->pasienTanggalLahir ?: null,
                'jenis_kelamin' => $this->pasienJenisKelamin,
            ],
            'nama_saksi' => $this->namaSaksi,
        ];
    }

    /** Validasi presentasi (field benar-benar kosong) -- validasi bisnis lengkap tetap di service (PRD §6). */
    private function validasiDasar(): void
    {
        $this->validate([
            'dokterId' => 'required|exists:dokter,id',
            'status' => 'required|in:disetujui,ditolak',
            'namaTindakan' => 'required|string|max:255',
            'hubunganDenganPasien' => 'required|in:'.implode(',', PersetujuanTindakanService::HUBUNGAN_OPSI),
            'pemberiNama' => 'required|string|min:2|max:255',
        ], [
            'dokterId.required' => 'Dokter Pelaksana wajib dipilih.',
            'status.required' => 'Status (Disetujui/Ditolak) wajib dipilih.',
            'namaTindakan.required' => 'Nama tindakan medis wajib diisi.',
            'hubunganDenganPasien.required' => 'Hubungan dengan pasien wajib dipilih.',
            'pemberiNama.required' => 'Nama pemberi persetujuan/penolakan wajib diisi.',
            'pemberiNama.min' => 'Nama pemberi persetujuan/penolakan minimal 2 karakter.',
        ]);
    }

    /** Langkah "Simpan" (PRD §5.1) -- TIDAK mengunduh PDF. */
    public function simpan(): void
    {
        $this->authorize('persetujuan_tindakan.buat');
        $this->errorMsg = null;
        $this->validasiDasar();

        try {
            app(PersetujuanTindakanService::class)->simpan($this->kunjungan, $this->inputDariForm(), auth()->id());
        } catch (\DomainException $e) {
            $this->errorMsg = $e->getMessage();

            return;
        }

        $this->showModal = false;
        unset($this->riwayatDokumen);
        $this->dispatch('notify', type: 'success', message: 'Dokumen persetujuan tindakan berhasil disimpan. Cetak dari daftar Riwayat untuk ditandatangani.');
    }

    // Langkah "Cetak" (PRD §5.2) sengaja TIDAK lewat method Livewire di sini
    // -- tombol di blade memakai <a href> ke route
    // pemeriksaan.persetujuan-tindakan.unduh (lihat routes/web.php), pola
    // identik "Unduh Ulang" di CetakSurat/Surat Keterangan. Ini supaya PDF
    // bisa dibuka di tab baru tanpa membebani state Livewire komponen ini.

    // ── Revisi dokumen yang sudah tersimpan ──────────────────────

    public function mulaiEdit(int $dokumenId): void
    {
        $this->authorize('persetujuan_tindakan.revisi');

        $dokumen = PersetujuanTindakanModel::findOrFail($dokumenId);
        abort_unless($dokumen->kunjungan_id === $this->kunjunganId, 403);

        $this->editingDokumenId = $dokumen->id;
        $this->alasanRevisi = '';
        $this->showRevisiPrompt = true;
    }

    public function batalPromptRevisi(): void
    {
        $this->showRevisiPrompt = false;
        $this->editingDokumenId = null;
        $this->alasanRevisi = '';
    }

    /** Alasan sudah diisi -> muat data dokumen ke form yang sama dengan alur simpan baru. */
    public function konfirmasiRevisi(): void
    {
        $this->authorize('persetujuan_tindakan.revisi');

        $this->validate([
            'alasanRevisi' => 'required|string|min:5|max:500',
        ], [
            'alasanRevisi.required' => 'Alasan revisi wajib diisi.',
            'alasanRevisi.min' => 'Alasan revisi minimal 5 karakter, tuliskan yang jelas.',
        ]);

        $dokumen = PersetujuanTindakanModel::findOrFail($this->editingDokumenId);
        abort_unless($dokumen->kunjungan_id === $this->kunjunganId, 403);
        $d = $dokumen->data;

        $this->dokterId = $dokumen->dokter_id;
        $this->status = $dokumen->status;
        $this->pemberiInformasi = $d['pemberi_informasi'] ?? '';
        $this->penerimaInformasi = $d['penerima_informasi'] ?? '';
        $this->dokumentasiInformasi = $d['dokumentasi_informasi'] ?? [];
        $this->namaTindakan = $d['nama_tindakan'] ?? '';

        $pemberi = $d['pemberi_persetujuan'] ?? [];
        $this->pemberiNama = $pemberi['nama'] ?? '';
        $this->pemberiTempatLahir = $pemberi['tempat_lahir'] ?? '';
        $this->pemberiTanggalLahir = $pemberi['tanggal_lahir'] ?? '';
        $this->pemberiJenisKelamin = $pemberi['jenis_kelamin'] ?? '';
        $this->pemberiAlamat = $pemberi['alamat'] ?? '';
        $this->pemberiNoKtp = $pemberi['no_ktp'] ?? '';
        $this->pemberiNoTelepon = $pemberi['no_telepon'] ?? '';

        $this->hubunganDenganPasien = $d['hubungan_dengan_pasien'] ?? '';
        $this->hubunganLainnya = $d['hubungan_lainnya'] ?? '';

        $pasien = $d['pasien_tindakan'] ?? [];
        $this->pasienNama = $pasien['nama'] ?? '';
        $this->pasienNoRm = $pasien['no_rm'] ?? '';
        $this->pasienTempatLahir = $pasien['tempat_lahir'] ?? '';
        $this->pasienTanggalLahir = $pasien['tanggal_lahir'] ?? '';
        $this->pasienJenisKelamin = $pasien['jenis_kelamin'] ?? '';

        $this->namaSaksi = $d['nama_saksi'] ?? '';

        $this->showRevisiPrompt = false;
        $this->showModal = true;
    }

    public function batalEdit(): void
    {
        $this->showModal = false;
        $this->editingDokumenId = null;
        $this->alasanRevisi = '';
    }

    /** Simpan hasil revisi -- dipanggil dari modal yang sama (tombol berubah jadi "Simpan Revisi"). */
    public function simpanRevisi(): void
    {
        $this->authorize('persetujuan_tindakan.revisi');
        $this->errorMsg = null;
        $this->validasiDasar();

        $dokumen = PersetujuanTindakanModel::find($this->editingDokumenId);
        if (! $dokumen || $dokumen->kunjungan_id !== $this->kunjunganId) {
            $this->errorMsg = 'Dokumen tidak ditemukan.';

            return;
        }

        try {
            app(PersetujuanTindakanService::class)->editDokumen($dokumen, $this->inputDariForm(), auth()->id(), $this->alasanRevisi);
        } catch (\DomainException $e) {
            $this->errorMsg = $e->getMessage();

            return;
        }

        $this->showModal = false;
        $this->editingDokumenId = null;
        $this->alasanRevisi = '';
        unset($this->riwayatDokumen);
        $this->dispatch('notify', type: 'success', message: 'Revisi dokumen persetujuan tindakan berhasil disimpan.');
    }

    public function render()
    {
        return view('livewire.pemeriksaan.persetujuan-tindakan');
    }
}

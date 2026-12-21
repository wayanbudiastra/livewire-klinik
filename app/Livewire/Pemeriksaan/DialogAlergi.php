<?php

namespace App\Livewire\Pemeriksaan;

use App\Models\Kunjungan;
use App\Models\PasienAlergi;
use App\Services\Pemeriksaan\AlergiService;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Dialog isian alergi di SOAP (docs/PRD_alergi_satusehat.md, bagian 1b dan 1c).
 *
 * Tipe Kelompok Alergi Obat belum dibuat (ditunda, sumber datanya belum ada).
 * Kode SNOMED dan KFA diisi manual oleh pengguna.
 */
class DialogAlergi extends Component
{
    /** Pilihan Reaction Manifestation dari UI SIMRS. Kodenya belum diketahui, jadi hanya teks yang disimpan. */
    public const REAKSI = [
        'Ruam (misalnya urtikaria atau dermatitis alergi)',
        'Gatal-gatal (pruritus)',
        'Pembengkakan (angioedema)',
        'Hidung tersumbat atau berair (rinitis alergi)',
        'Batuk atau sesak napas (asma alergi)',
        'Mata berair, gatal, atau kemerahan (konjungtivitis alergi)',
        'Mual, muntah, atau diare (reaksi alergi gastrointestinal)',
        'Pusing atau kelemahan',
        'Sesak napas parah atau penurunan tekanan darah (anafilaksis)',
        'Lainnya',
    ];

    public int $kunjunganId;

    public bool $open = false;

    public string $tipe = 'default';

    public string $kategori = '';

    public string $zatNama = '';

    public string $kode = '';

    public string $kodeDisplay = '';

    public string $catatan = '';

    public string $reaksi = '';

    public string $severity = '';

    public string $statusKlinis = '';

    public string $verifikasi = '';

    /** @var array<int, string> alasan penonaktifan per id alergi */
    public array $alasanNonaktif = [];

    #[On('buka-dialog-alergi')]
    public function buka(): void
    {
        $this->open = true;
    }

    public function tutup(): void
    {
        $this->open = false;
        $this->resetFormulir();
    }

    public function pilihTipe(string $tipe): void
    {
        if (! in_array($tipe, PasienAlergi::TIPE_INPUT, true)) {
            return;
        }

        $this->tipe = $tipe;
        $this->kode = '';
        $this->kodeDisplay = '';
    }

    #[Computed]
    public function kunjungan(): Kunjungan
    {
        return Kunjungan::with('soapNote')->findOrFail($this->kunjunganId);
    }

    #[Computed]
    public function daftarAlergi()
    {
        return PasienAlergi::where('kunjungan_id', $this->kunjunganId)->orderBy('id')->get();
    }

    #[Computed]
    public function pilihanReaksi(): array
    {
        return self::REAKSI;
    }

    public function simpan(AlergiService $service): void
    {
        $this->authorize($this->kunjungan->soapNote ? 'soap.edit' : 'soap.create');

        try {
            $service->tambah($this->kunjungan, [
                'kategori' => $this->kategori,
                'tipe_input' => $this->tipe,
                'zat_nama' => $this->zatNama,
                'kode' => $this->kode,
                'kode_display' => $this->kodeDisplay,
                'catatan' => $this->catatan,
                'manifestasi_display' => $this->reaksi,
                'severity' => $this->severity,
                'status_klinis' => $this->statusKlinis,
                'verifikasi' => $this->verifikasi,
            ], auth()->user());
        } catch (InvalidArgumentException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        $this->resetFormulir();
        $this->dispatch('alergi-berubah');
        $this->dispatch('notify', type: 'success', message: 'Alergi dicatat.');
    }

    public function nonaktifkan(int $alergiId, AlergiService $service): void
    {
        $this->authorize($this->kunjungan->soapNote ? 'soap.edit' : 'soap.create');

        $alergi = PasienAlergi::where('kunjungan_id', $this->kunjunganId)->findOrFail($alergiId);

        try {
            $service->nonaktifkan($alergi, (string) ($this->alasanNonaktif[$alergiId] ?? ''), auth()->user());
        } catch (InvalidArgumentException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        unset($this->alasanNonaktif[$alergiId]);
        $this->dispatch('notify', type: 'success', message: 'Alergi dinonaktifkan.');
    }

    private function resetFormulir(): void
    {
        $this->tipe = 'default';
        $this->kategori = '';
        $this->zatNama = '';
        $this->kode = '';
        $this->kodeDisplay = '';
        $this->catatan = '';
        $this->reaksi = '';
        $this->severity = '';
        $this->statusKlinis = '';
        $this->verifikasi = '';
    }

    public function render()
    {
        return view('livewire.pemeriksaan.dialog-alergi');
    }
}

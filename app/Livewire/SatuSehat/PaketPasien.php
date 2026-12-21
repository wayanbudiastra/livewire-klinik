<?php

namespace App\Livewire\SatuSehat;

use App\Models\ConfigSatuSehat;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\SatuSehatPaket;
use App\Services\SatuSehat\Paket\PaketBuilder;
use App\Services\SatuSehat\Paket\PaketKirimService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Paket pengiriman per pasien di halaman Pengiriman Data (prd/paket_pengiriman_satusehat.md, tahap 5).
 */
class PaketPasien extends Component
{
    public string $environment = 'sandbox';

    public ?int $pasienId = null;

    /** @var list<int> */
    public array $kunjunganIds = [];

    public ?int $paketTerpilih = null;

    public function mount(): void
    {
        $this->authorize('satusehat.kirim');
        $this->environment = ConfigSatuSehat::config()->environment ?? 'sandbox';
    }

    public function updatedPasienId(): void
    {
        $this->kunjunganIds = $this->pasienId
            ? Kunjungan::query()->where('pasien_id', $this->pasienId)->where('status', 'selesai')
                ->orderBy('tanggal')->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];
    }

    #[Computed]
    public function daftarPasien(): Collection
    {
        return Pasien::query()
            ->whereIn('id', Kunjungan::query()->where('status', 'selesai')->select('pasien_id'))
            ->orderBy('nama')
            ->limit(200)
            ->get(['id', 'nama', 'nomor_rm']);
    }

    #[Computed]
    public function daftarKunjungan(): Collection
    {
        if (! $this->pasienId) {
            return collect();
        }

        return Kunjungan::query()->where('pasien_id', $this->pasienId)->where('status', 'selesai')
            ->orderBy('tanggal')->get(['id', 'tanggal', 'nomor_antrean']);
    }

    #[Computed]
    public function pakets(): Collection
    {
        return SatuSehatPaket::query()
            ->with('pasien:id,nama,nomor_rm')
            ->where('environment', $this->environment)
            ->latest('id')
            ->limit(20)
            ->get();
    }

    #[Computed]
    public function paketDetail(): ?SatuSehatPaket
    {
        return $this->paketTerpilih
            ? SatuSehatPaket::with('items')->find($this->paketTerpilih)
            : null;
    }

    public function bangunPaket(PaketBuilder $builder): void
    {
        $this->authorize('satusehat.kirim');

        $this->validate([
            'pasienId' => 'required|integer|exists:pasien,id',
            'kunjunganIds' => 'required|array|min:1',
        ], [
            'kunjunganIds.min' => 'Pilih minimal satu kunjungan selesai.',
        ]);

        $pasien = Pasien::findOrFail($this->pasienId);
        $paket = $builder->bangun($pasien, $this->environment, $this->kunjunganIds, auth()->id());

        $this->paketTerpilih = $paket->id;

        if ($paket->status === SatuSehatPaket::STATUS_TIDAK_LENGKAP) {
            $this->dispatch('notify', type: 'warning', message: 'Paket belum lengkap. Lihat daftar kekurangan.');
        } else {
            $this->dispatch('notify', type: 'success', message: 'Paket siap dikirim. Periksa rincian sebelum mengirim.');
        }
    }

    public function lihatPaket(int $paketId): void
    {
        $this->authorize('satusehat.kirim');
        $this->paketTerpilih = $paketId;
    }

    public function kirimPaket(int $paketId): void
    {
        $this->authorize('satusehat.kirim');

        $paket = SatuSehatPaket::find($paketId);
        if (! $paket || $paket->environment !== $this->environment) {
            $this->dispatch('notify', type: 'error', message: 'Paket tidak ditemukan untuk environment ini.');

            return;
        }

        if (! in_array($paket->status, [SatuSehatPaket::STATUS_SIAP, SatuSehatPaket::STATUS_SEBAGIAN], true)) {
            $this->dispatch('notify', type: 'warning', message: 'Paket ini tidak bisa dikirim. Bangun paket baru bila perlu.');

            return;
        }

        // Kirim langsung ke endpoint SATUSEHAT (tanpa antrean).
        set_time_limit(300);
        $this->paketTerpilih = $paket->id;

        try {
            $hasil = app(PaketKirimService::class)->kirim($paket);
        } catch (\RuntimeException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        $tipe = $hasil['status'] === SatuSehatPaket::STATUS_SELESAI ? 'success' : 'warning';
        $this->dispatch('notify', type: $tipe, message: 'Paket dikirim. Status: '.str_replace('_', ' ', $hasil['status']).'. Rincian ada di detail paket.');
    }

    public function render()
    {
        return view('livewire.satusehat.paket-pasien', [
            'aktif' => $this->pakets->contains(fn ($p) => $p->status === SatuSehatPaket::STATUS_BERJALAN),
        ]);
    }
}

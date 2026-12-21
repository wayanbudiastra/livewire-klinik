<?php

namespace App\Livewire\Kasir;

use App\Models\Invoice;
use App\Models\Resep;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class RiwayatPembayaran extends Component
{
    use WithPagination;

    public string $filterTanggal = '';
    public string $searchNama    = '';

    public function mount(): void
    {
        $this->authorize('billing.view');

        $this->filterTanggal = today()->format('Y-m-d');
    }

    public function updatedFilterTanggal(): void { $this->resetPage(); }
    public function updatedSearchNama(): void    { $this->resetPage(); }

    public function batalkan(int $billingId): void
    {
        $this->authorize('billing.cancel');

        $this->dispatch('openBatalkanModal',
            billingId:  $billingId,
            redirectTo: route('kasir.billing.index') . '?tab=riwayat',
        );
    }

    #[On('billingDibatalkan')]
    #[On('pembayaranBerhasil')]
    public function refreshList(): void
    {
        unset($this->invoices, $this->totalHariIni);
        $this->resetPage();
    }

    #[Computed]
    public function invoices()
    {
        return Invoice::with([
                'kunjungan.pasien',
                'kunjungan.poli',
                'kunjungan.dokter.user',
                'pembayaranSplit',
            ])
            ->whereIn('status', ['lunas', 'dibatalkan'])
            ->when(
                $this->filterTanggal,
                fn ($q) => $q->whereDate('updated_at', $this->filterTanggal)
            )
            ->when(
                $this->searchNama,
                fn ($q) => $q->whereHas(
                    'kunjungan.pasien',
                    fn ($p) => $p->where('nama', 'like', "%{$this->searchNama}%")
                                 ->orWhere('nomor_rm', 'like', "%{$this->searchNama}%")
                )
            )
            ->orderByDesc('updated_at')
            ->paginate(15);
    }

    /**
     * Kunjungan (dari halaman yang sedang tampil) yang punya resep non-racikan
     * sudah dikonfirmasi apoteker -- hanya kunjungan ini yang diberi tombol
     * "Cetak Etiket". Logika sama dengan etiket di panel Tagihan Pasien
     * (routes/web.php billing.etiket), dibuat satu query per halaman
     * supaya tidak N+1.
     *
     * @return array<int, true>  kunjungan_id => true
     */
    #[Computed]
    public function kunjunganBerEtiket(): array
    {
        $ids = $this->invoices->getCollection()->pluck('kunjungan_id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return Resep::whereIn('kunjungan_id', $ids)
            ->where('is_locked', true)
            ->whereDoesntHave('racikan')
            ->distinct()
            ->pluck('kunjungan_id')
            ->mapWithKeys(fn ($id) => [$id => true])
            ->all();
    }

    #[Computed]
    public function totalHariIni(): array
    {
        $invoices = Invoice::with('pembayaranSplit')
            ->where('status', 'lunas')
            ->when(
                $this->filterTanggal,
                fn ($q) => $q->whereDate('updated_at', $this->filterTanggal)
            )
            ->get();

        $totalTunai    = 0;
        $totalNonTunai = 0;
        $totalAsuransi = 0;

        foreach ($invoices as $inv) {
            foreach ($inv->pembayaranSplit as $p) {
                match ($p->metode) {
                    'tunai'                              => $totalTunai    += $p->jumlah,
                    'debit', 'kredit', 'transfer', 'qris',
                    'deposit'                            => $totalNonTunai += $p->jumlah,
                    'bpjs', 'asuransi'                   => $totalAsuransi += $p->jumlah,
                    default                              => $totalNonTunai += $p->jumlah,
                };
            }
        }

        return [
            'count'     => $invoices->count(),
            'tunai'     => $totalTunai,
            'non_tunai' => $totalNonTunai,
            'asuransi'  => $totalAsuransi,
            'grand'     => $totalTunai + $totalNonTunai + $totalAsuransi,
        ];
    }

    public function render()
    {
        return view('livewire.kasir.riwayat-pembayaran');
    }
}

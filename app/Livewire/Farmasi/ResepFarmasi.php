<?php

namespace App\Livewire\Farmasi;

use App\Models\Barang;
use App\Models\ItemResep;
use App\Models\Racikan;
use App\Models\Resep;
use App\Services\Farmasi\ResepKonfirmasiService;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

class ResepFarmasi extends Component
{
    use WithPagination;

    public string $search = '';

    public string $statusFilter = 'menunggu';

    // Edit item non-racikan
    public ?int $editingItemId = null;

    public int $editJumlah = 1;

    public string $editSigna = '';

    // Edit racikan header
    public ?int $editingRacikanId = null;

    public int $editJumlahSediaan = 10;

    public string $editAturanPakai = '';

    // ────────────────────────────────────────────────────────
    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function resepList()
    {
        return Resep::with([
            'kunjungan.pasien',
            'kunjungan.dokter.user:id,nama',
            'kunjungan.invoice' => fn ($q) => $q->select('billing.id', 'billing.kunjungan_id', 'billing.status'),
            'itemResep.barang',
            'racikan.bahanRacikan.barang',
            'locker:id,nama',
        ])
            ->when($this->statusFilter === 'menunggu', fn ($q) => $q->where('is_locked', false)->where('status', 'menunggu'))
            ->when($this->statusFilter === 'dikonfirmasi', fn ($q) => $q->where('is_locked', true))
            ->when($this->search, function ($q) {
                $q->whereHas('kunjungan.pasien', fn ($p) => $p->where('nama', 'like', '%'.$this->search.'%')
                    ->orWhere('nomor_rm', 'like', '%'.$this->search.'%')
                );
            })
            ->latest()
            ->paginate(10);
    }

    // ── Edit item non-racikan ────────────────────────────────
    public function openEditItem(int $itemId): void
    {
        $item = ItemResep::find($itemId);
        if (! $item) {
            return;
        }
        $this->editingItemId = $itemId;
        $this->editJumlah = $item->jumlah;
        $this->editSigna = $item->aturan_pakai ?? '';
    }

    public function saveEditItem(): void
    {
        $this->validate([
            'editJumlah' => 'required|integer|min:1',
        ]);

        $item = ItemResep::find($this->editingItemId);
        // Tombol edit memang disembunyikan di Blade kalau resep sudah
        // terkunci, tapi itu cuma proteksi UI -- hapusItem() di bawah sudah
        // benar mengecek is_locked di server, saveEditItem() ini tadinya
        // lupa. Kalau resep sudah dikonfirmasi, stok sudah dipotong sesuai
        // jumlah LAMA; mengubah jumlah di sini tanpa itu akan bikin jumlah
        // tercatat tidak nyambung lagi dengan stok yang sudah benar-benar
        // keluar.
        if (! $item || $item->resep?->is_locked) {
            return;
        }

        $barang = Barang::find($item->barang_id);
        if ($barang && $barang->stok < $this->editJumlah) {
            $this->dispatch('notify', ['type' => 'error',
                'message' => "Stok {$barang->nama} tidak mencukupi (tersisa {$barang->stok})."]);

            return;
        }

        $item->update([
            'jumlah' => $this->editJumlah,
            'aturan_pakai' => $this->editSigna ?: null,
        ]);

        $this->editingItemId = null;
        unset($this->resepList);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Item resep diperbarui.']);
    }

    public function cancelEditItem(): void
    {
        $this->editingItemId = null;
    }

    // ── Edit racikan ─────────────────────────────────────────
    public function openEditRacikan(int $racikanId): void
    {
        $r = Racikan::find($racikanId);
        if (! $r) {
            return;
        }
        $this->editingRacikanId = $racikanId;
        $this->editJumlahSediaan = $r->jumlah_sediaan;
        $this->editAturanPakai = $r->aturan_pakai ?? '';
    }

    public function saveEditRacikan(): void
    {
        $this->validate([
            'editJumlahSediaan' => 'required|integer|min:1',
        ]);

        $r = Racikan::find($this->editingRacikanId);
        // Sama seperti saveEditItem() -- is_locked wajib dicek di server,
        // bukan cuma disembunyikan tombolnya di Blade.
        if ($r && ! $r->resep?->is_locked) {
            $r->update([
                'jumlah_sediaan' => $this->editJumlahSediaan,
                'aturan_pakai' => $this->editAturanPakai ?: null,
            ]);
        }

        $this->editingRacikanId = null;
        unset($this->resepList);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Racikan diperbarui.']);
    }

    public function cancelEditRacikan(): void
    {
        $this->editingRacikanId = null;
    }

    // ── Hapus item / racikan ─────────────────────────────────
    public function hapusItem(int $itemId): void
    {
        $item = ItemResep::find($itemId);
        if (! $item || $item->resep?->is_locked) {
            return;
        }
        $item->delete();
        unset($this->resepList);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Item resep dihapus.']);
    }

    public function hapusRacikan(int $racikanId): void
    {
        $r = Racikan::find($racikanId);
        if (! $r || $r->resep?->is_locked) {
            return;
        }
        $r->delete();
        unset($this->resepList);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Racikan dihapus.']);
    }

    // ── Konfirmasi (lock) resep ──────────────────────────────
    public function konfirmasi(int $resepId): void
    {
        $this->authorize('obat.edit');

        try {
            app(ResepKonfirmasiService::class)->konfirmasi($resepId, (int) auth()->id(), 'farmasi');
        } catch (\DomainException $e) {
            $this->dispatch('notify', ['type' => 'error', 'message' => $e->getMessage()]);

            return;
        }

        unset($this->resepList);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Resep dikonfirmasi dan stok telah dipotong.']);
    }

    public function batalkanKonfirmasi(int $resepId): void
    {
        $this->authorize('obat.edit');

        try {
            app(ResepKonfirmasiService::class)->batalkan($resepId, (int) auth()->id(), 'farmasi');
        } catch (\DomainException $e) {
            $this->dispatch('notify', ['type' => 'error', 'message' => $e->getMessage()]);

            return;
        }

        unset($this->resepList);
        $this->dispatch('notify', ['type' => 'success',
            'message' => 'Konfirmasi resep dibatalkan dan stok dikembalikan.']);
    }

    public function render()
    {
        return view('livewire.farmasi.resep-farmasi');
    }
}

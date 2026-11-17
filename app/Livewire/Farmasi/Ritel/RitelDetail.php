<?php

namespace App\Livewire\Farmasi\Ritel;

use App\Models\TransaksiRitel;
use App\Services\Farmasi\ObatRitelService;
use Livewire\Component;

class RitelDetail extends Component
{
    public TransaksiRitel $transaksi;

    // Payment form fields
    public string $metodeBayar  = 'tunai';
    public string $totalBayarInput = '';
    public bool   $showPayForm  = false;

    public function mount(TransaksiRitel $transaksi): void
    {
        $this->transaksi = $transaksi->load(['items.barang', 'apoteker', 'kasir', 'pasien']);
    }

    // Aksi apoteker -- halaman ini juga dibuka utk kasir (lihat routes/web.php).
    public function batalkan(ObatRitelService $service): void
    {
        $this->authorize('obat.create');

        try {
            $service->batalkan($this->transaksi);
            $this->transaksi->refresh();
            session()->flash('success', 'Transaksi berhasil dibatalkan.');
        } catch (\DomainException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    /**
     * Pembayaran ritel WAJIB lewat kasir -- dipisah dari peran yang menyusun
     * transaksi (apoteker). Satu orang boleh memegang dua peran sekaligus
     * lewat penunjukan khusus, tapi aksi menerima uang ini tetap harus lolos
     * gate pembayaran.create, bukan menempel ke obat.view yang menggerbang
     * halaman farmasi. Tanpa ini, apoteker yang menyusun transaksi juga yang
     * menerima uangnya & menulis ke sesi kas (tidak ada segregation of duties,
     * masalah sejenis yang sudah dibereskan utk route kasir -- lihat komentar
     * audit di routes/web.php).
     */
    public function prosesBayar(ObatRitelService $service): void
    {
        $this->authorize('pembayaran.create');

        $this->validate([
            'metodeBayar'     => 'required|in:tunai,transfer,kartu,split',
            'totalBayarInput' => 'required|numeric|min:0',
        ], [
            'totalBayarInput.required' => 'Nominal bayar wajib diisi.',
            'totalBayarInput.min'      => 'Nominal bayar tidak valid.',
        ]);

        try {
            $service->prosesBayar($this->transaksi, [
                'metode_bayar' => $this->metodeBayar,
                'total_bayar'  => (float) $this->totalBayarInput,
            ], auth()->id());

            $this->transaksi->refresh();
            $this->transaksi->load(['items.barang', 'apoteker', 'kasir', 'pasien']);
            $this->showPayForm = false;
            session()->flash('success', 'Pembayaran berhasil diproses.');
        } catch (\DomainException $e) {
            $this->addError('totalBayarInput', $e->getMessage());
        }
    }

    public function serahkanObat(ObatRitelService $service): void
    {
        $this->authorize('obat.edit');

        try {
            $service->serahkanObat($this->transaksi, auth()->id());
            $this->transaksi->refresh();
            $this->transaksi->load(['items.barang', 'apoteker', 'kasir', 'pasien']);
            session()->flash('success', 'Obat berhasil diserahkan. Stok telah terpotong.');
        } catch (\DomainException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function render()
    {
        return view('livewire.farmasi.ritel.ritel-detail');
    }
}

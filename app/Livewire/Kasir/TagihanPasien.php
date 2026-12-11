<?php

namespace App\Livewire\Kasir;

use App\Models\Barang;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ItemPenunjang;
use App\Models\ItemResep;
use App\Models\Kunjungan;
use App\Models\MasterTindakan;
use App\Models\PembayaranSplit;
use App\Models\PeralatanMedis;
use App\Models\Resep;
use App\Models\SesiKas;
use App\Services\Akuntansi\BillingJurnalService;
use App\Services\Akuntansi\SharingFeeService;
use App\Services\Farmasi\ResepKasirService;
use App\Services\Farmasi\ResepKonfirmasiService;
use App\Services\Harga\TarifResolver;
use App\Services\InvoiceService;
use App\Services\Kasir\BhpKasirService;
use App\Services\Kasir\SesiKasService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Component;

class TagihanPasien extends Component
{
    // Search
    public string $searchPasien = '';

    public array $searchResults = [];

    // Selected kunjungan & invoice
    public ?int $kunjunganId = null;

    public ?int $invoiceId = null;

    // Invoice items (editable diskon dan qty)
    public array $editDiskon = [];      // [itemId => diskon_value]

    public array $editDiskonTipe = [];  // [itemId => 'nominal'|'persen']

    public array $editQty = [];         // [itemId => qty_value]

    // Add manual item form
    public bool $showManualForm = false;

    public string $manualNama = '';

    public string $manualQty = '1';

    public string $manualHarga = '';

    public string $manualSatuan = '';

    // Add komponen form
    public bool $showKomponenForm = false;

    public string $komponenTab = 'prosedur';

    public string $searchKomponen = '';

    // Input resep non-racikan dari kasir
    public array $resepCart = [];

    // Edit/hapus item resep kasir yang sudah tersimpan tapi masih 'menunggu'
    // (belum dikonfirmasi apoteker, is_locked=false). Tidak berlaku utk resep
    // dari modul Pemeriksaan (sumber_input='pemeriksaan') -- itu diedit lewat
    // menu Farmasi (ResepFarmasi.php), bukan dari sini.
    public ?int $editResepItemId = null;

    public string $editResepJumlah = '1';

    public string $editResepSigna = '';

    // Global discount
    public string $diskonGlobalNominal = '';

    public string $diskonGlobalTipe = 'nominal';  // 'nominal' | 'persen'

    // Payment
    public string $metodePembayaran = 'tunai';

    public string $jumlahTunai = '';

    public string $bankNama = '';

    public string $nomorReferensi = '';

    public string $tipeKartu = 'debit';

    public string $namaAsuransi = '';

    public string $catatanBayar = '';

    protected InvoiceService $invoiceService;

    protected SesiKasService $sesiKasService;

    public function boot(InvoiceService $invoiceService, SesiKasService $sesiKasService): void
    {
        $this->invoiceService = $invoiceService;
        $this->sesiKasService = $sesiKasService;
    }

    // Audit Priority 1: komponen ini sebelumnya cuma dilindungi middleware
    // route (yg sendirinya baru ditambahkan bareng fix ini, lihat web.php),
    // tanpa authorize() sendiri. mount() jadi lapis kedua supaya kalau
    // suatu saat komponen ini di-embed di halaman lain tanpa gate route yg
    // benar, akses tetap tertutup untuk role yg tidak punya billing.view.
    public function mount(): void
    {
        $this->authorize('billing.view');
    }

    #[Computed]
    public function activeSesi(): ?SesiKas
    {
        return $this->sesiKasService->getSesiAktif(Auth::id());
    }

    #[Computed]
    public function kunjungan(): ?Kunjungan
    {
        if (! $this->kunjunganId) {
            return null;
        }

        return Kunjungan::with('pasien', 'dokter', 'poli', 'asesmenPerawat')->find($this->kunjunganId);
    }

    #[Computed]
    public function invoice(): ?Invoice
    {
        if (! $this->invoiceId) {
            return null;
        }

        return Invoice::with('items')->find($this->invoiceId);
    }

    #[Computed]
    public function kembalian(): float
    {
        if ($this->metodePembayaran !== 'tunai') {
            return 0;
        }
        $bayar = (float) str_replace(',', '', $this->jumlahTunai);
        $sisa = $this->invoice ? (float) $this->invoice->sisa : 0;

        return max(0, $bayar - $sisa);
    }

    #[Computed]
    public function hasPendingResep(): bool
    {
        if (! $this->kunjunganId) {
            return false;
        }
        $k = Kunjungan::find($this->kunjunganId);
        if (! $k) {
            return false;
        }

        return $k->resep()->where('is_locked', false)->exists();
    }

    /** Nama obat yang tercatat sebagai resep sekaligus Obat Langsung (peringatan tagihan ganda). */
    #[Computed]
    public function obatGanda(): array
    {
        if (! $this->kunjunganId) {
            return [];
        }

        return app(ResepKasirService::class)->obatGanda($this->kunjunganId);
    }

    /**
     * Item resep yang SUDAH tersimpan di database tapi masih 'menunggu'
     * (belum dikonfirmasi apoteker) -- ditampilkan terpisah dari resepCart
     * (draft obat baru yang belum disimpan) di tab Resep, supaya kasir bisa
     * mengedit qty/signa atau menghapusnya sebelum konfirmasi.
     *
     * Mencakup resep sumber 'kasir' MAUPUN 'pemeriksaan' (permintaan user
     * 2026-12-05: resep dokter juga perlu bisa diedit/dihapus/dibatalkan
     * dari kasir, supaya tidak perlu bolak-balik ke menu Farmasi) -- TAPI
     * resep yang mengandung racikan TETAP DIKECUALIKAN SELURUHNYA (bukan
     * cuma baris racikannya), konsisten dgn keputusan hold racikan di kasir:
     * racikan hanya dikelola lewat menu Farmasi (ResepFarmasi.php).
     */
    #[Computed]
    public function resepMenungguItems(): array
    {
        if (! $this->kunjunganId) {
            return [];
        }

        return ItemResep::query()
            ->whereHas('resep', function ($q) {
                $q->where('kunjungan_id', $this->kunjunganId)
                    ->menunggu()
                    ->whereDoesntHave('racikan');
            })
            ->with('barang:id,nama,satuan,stok')
            ->orderBy('id')
            ->get()
            ->map(fn (ItemResep $item) => [
                'id' => $item->id,
                'resep_id' => $item->resep_id,
                'nama' => $item->barang?->nama ?? '(barang dihapus)',
                'satuan' => $item->barang?->satuan ?? '',
                'stok' => (int) ($item->barang?->stok ?? 0),
                'jumlah' => (int) $item->jumlah,
                'aturan_pakai' => (string) ($item->aturan_pakai ?? ''),
            ])
            ->toArray();
    }

    /**
     * Resep yang SUDAH dikonfirmasi (is_locked=true) milik kunjungan ini --
     * ditampilkan supaya kasir bisa langsung membatalkan konfirmasinya
     * (kembalikan stok, buka kunci, hilang dari Rincian Tagihan begitu
     * invoice di-refresh) tanpa harus pindah ke menu Farmasi.
     *
     * Mencakup resep sumber 'kasir' MAUPUN 'pemeriksaan' (lihat catatan di
     * resepMenungguItems() di atas) -- resep yang mengandung racikan TETAP
     * DIKECUALIKAN seluruhnya, batalkan racikan hanya lewat Farmasi.
     *
     * Dikelompokkan per resep (bukan per item) karena pembatalan konfirmasi
     * berlaku untuk satu resep sekaligus (lihat ResepKonfirmasiService::
     * batalkan()), bukan per item.
     */
    #[Computed]
    public function resepTerkonfirmasiList(): array
    {
        if (! $this->kunjunganId) {
            return [];
        }

        return Resep::query()
            ->where('kunjungan_id', $this->kunjunganId)
            ->where('is_locked', true)
            ->whereDoesntHave('racikan')
            ->with('itemResep.barang:id,nama,satuan')
            ->orderBy('id')
            ->get()
            ->map(fn ($resep) => [
                'id' => $resep->id,
                'items' => $resep->itemResep->map(fn (ItemResep $item) => [
                    'nama' => $item->barang?->nama ?? '(barang dihapus)',
                    'satuan' => $item->barang?->satuan ?? '',
                    'jumlah' => (int) $item->jumlah,
                    'aturan_pakai' => (string) ($item->aturan_pakai ?? ''),
                ])->toArray(),
            ])
            ->filter(fn ($resep) => count($resep['items']) > 0)
            ->values()
            ->toArray();
    }

    /**
     * Tanda vital sudah difinalisasi perawat? Ini gate PEMBAYARAN sejak
     * 2026-11-09 (keputusan kebijakan klinik atas permintaan user): kasir
     * tidak lagi perlu menunggu dokter memfinalisasi SOAP Note, cukup
     * perawat mengunci TTV lewat KunjunganService::finalisasiTtv().
     *
     * Kunjungan yang sudah berstatus 'selesai' tetap lolos -- status itu
     * hanya bisa dicapai lewat selesaiPemeriksaan() yang mewajibkan SOAP
     * Note final, jadi jalur lama (termasuk kunjungan lama yang TTV-nya
     * tidak pernah difinalisasi) tidak ikut terkunci.
     */
    #[Computed]
    public function ttvSudahFinal(): bool
    {
        if (! $this->kunjunganId) {
            return false;
        }

        $kunjungan = Kunjungan::with('asesmenPerawat')->find($this->kunjunganId);
        if (! $kunjungan) {
            return false;
        }

        return $kunjungan->status === 'selesai'
            || (bool) $kunjungan->asesmenPerawat?->is_final;
    }

    #[Computed]
    public function daftarHariIni(): array
    {
        return Kunjungan::with('pasien', 'dokter.user', 'poli', 'invoice')
            ->whereNotIn('status', ['dibatalkan'])
            ->whereDate('tanggal', today())
            ->whereDoesntHave('invoice', fn ($q) => $q->where('status', 'lunas'))
            ->orderByRaw("FIELD(status,'selesai','dalam_pemeriksaan','menunggu')")
            ->get()
            ->map(fn ($k) => [
                'id' => $k->id,
                'nomor_antrean' => $k->nomor_antrean,
                'pasien_nama' => $k->pasien->nama,
                'no_rm' => $k->pasien->nomor_rm,
                'poli' => $k->poli?->nama ?? '-',
                'dokter' => $k->dokter?->user?->nama ?? '-',
                'tipe' => $k->tipe_pembayaran,
                'tanggal' => $k->tanggal->format('d/m/Y'),
                'status' => $k->status,
                'invoice_status' => optional($k->invoice)->status,
            ])
            ->toArray();
    }

    // Auto-trigger search setiap kali $searchPasien berubah (live debounce)
    public function updatedSearchPasien(): void
    {
        $this->searchKunjungan();
    }

    public function searchKunjungan(): void
    {
        if (strlen($this->searchPasien) < 2) {
            $this->searchResults = [];

            return;
        }

        // Tampilkan semua kunjungan terdaftar (kecuali dibatalkan & sudah lunas)
        // dalam 30 hari terakhir, kasir bisa lihat antrian lengkap
        $this->searchResults = Kunjungan::with('pasien', 'dokter.user', 'poli', 'invoice')
            ->whereHas('pasien', function ($q) {
                $q->where('nama', 'like', "%{$this->searchPasien}%")
                    ->orWhere('nomor_rm', 'like', "%{$this->searchPasien}%");
            })
            ->whereNotIn('status', ['dibatalkan'])
            ->where('tanggal', '>=', now()->subDays(30))
            ->whereDoesntHave('invoice', fn ($q) => $q->where('status', 'lunas'))
            ->orderByDesc('tanggal')
            ->limit(10)
            ->get()
            ->map(fn ($k) => [
                'id' => $k->id,
                'nomor_antrean' => $k->nomor_antrean,
                'pasien_nama' => $k->pasien->nama,
                'no_rm' => $k->pasien->nomor_rm,
                'poli' => $k->poli?->nama ?? '-',
                'dokter' => $k->dokter?->user?->nama ?? '-',
                'tipe' => $k->tipe_pembayaran,
                'tanggal' => $k->tanggal->format('d/m/Y'),
                'status' => $k->status,
                'invoice_status' => optional($k->invoice)->status,
            ])
            ->toArray();
    }

    public function selectKunjungan(int $id): void
    {
        $this->kunjunganId = $id;
        $this->searchResults = [];
        $this->searchPasien = '';
        $this->resepCart = [];
        $this->searchKomponen = '';
        $this->editResepItemId = null;
        unset($this->kunjungan, $this->invoice, $this->hasPendingResep, $this->komponenList, $this->resepObatList, $this->resepMenungguItems, $this->resepTerkonfirmasiList);

        // Fetch tagihan jika:
        // 1. Pemeriksaan sudah selesai (status = selesai), ATAU
        // 2. Masih dalam pemeriksaan tapi sudah ada tanda vital (AsesmenPerawat)
        //    -- kasir bisa lihat/susun tagihan, tapi pembayaran tetap diblokir
        //    sampai perawat memfinalisasi TTV (lihat prosesPembayaran()).
        $kunjungan = Kunjungan::with('asesmenPerawat')->find($id);
        if ($kunjungan && $kunjungan->status !== 'dibatalkan'
            && ($kunjungan->status === 'selesai' || $kunjungan->asesmenPerawat)) {
            $this->fetchTagihan();
        }
    }

    public function fetchTagihan(): void
    {
        if (! $this->activeSesi) {
            session()->flash('error', 'Buka kas terlebih dahulu.');

            return;
        }

        $kunjungan = Kunjungan::with('asesmenPerawat')->find($this->kunjunganId);
        if (! $kunjungan) {
            return;
        }

        if ($kunjungan->status === 'dibatalkan') {
            session()->flash('error', 'Kunjungan ini sudah dibatalkan.');
            $this->kunjunganId = null;

            return;
        }

        // Kasir boleh lihat tagihan jika:
        // 1. Status selesai (SOAP sudah final), ATAU
        // 2. Masih dalam pemeriksaan tapi sudah ada tanda vital (AsesmenPerawat)
        if ($kunjungan->status !== 'selesai' && ! $kunjungan->asesmenPerawat) {
            session()->flash('error', 'Isi tanda vital terlebih dahulu sebelum dapat membuat tagihan.');
            $this->kunjunganId = null;

            return;
        }

        $invoice = $this->invoiceService->createOrRefresh($kunjungan, $this->activeSesi);

        $this->invoiceId = $invoice->id;
        $this->editDiskon = $invoice->items->pluck('diskon_nilai', 'id')
            ->map(fn ($v) => (string) ($v ?? 0))
            ->toArray();
        $this->editDiskonTipe = $invoice->items->pluck('diskon_tipe', 'id')
            ->map(fn ($v) => (string) ($v ?? 'nominal'))
            ->toArray();
        // Qty bilangan bulat tanpa desimal (lihat updateQtyItem()) -- kolom
        // qty di DB masih decimal:2, jadi (string) $v di sini bisa kembali
        // "1.00" dst kalau tidak dibulatkan dulu ke int.
        $this->editQty = $invoice->items->pluck('qty', 'id')
            ->map(fn ($v) => (string) (int) round((float) ($v ?? 1)))
            ->toArray();
        $this->diskonGlobalNominal = (string) ($invoice->diskon_global_nilai ?? $invoice->diskon_global ?? 0);
        $this->diskonGlobalTipe = (string) ($invoice->diskon_global_tipe ?? 'nominal');

        unset($this->invoice, $this->kunjungan);
    }

    public function updateDiskonItem(int $itemId): void
    {
        $this->authorize('billing.edit');

        $item = InvoiceItem::find($itemId);
        if (! $item || $item->billing->status !== 'belum_bayar') {
            return;
        }

        $tipe = (string) ($this->editDiskonTipe[$itemId] ?? 'nominal');
        $nilai = (float) ($this->editDiskon[$itemId] ?? 0);

        // Konversi nilai ke nominal Rp untuk disimpan
        $bruto = $item->harga_satuan * $item->qty;
        $diskonNominal = 0;

        if ($tipe === 'persen') {
            // Clamp persentase 0-100%
            $nilai = max(0, min(100, $nilai));
            $diskonNominal = ($bruto * $nilai) / 100;
        } else {
            // Nominal: clamp ke bruto
            $diskonNominal = min($nilai, $bruto);
        }

        $item->update([
            'diskon_tipe' => $tipe,
            'diskon_nilai' => $nilai,
            'diskon_item' => $diskonNominal,
            'subtotal' => max(0, $bruto - $diskonNominal),
        ]);

        $this->invoiceService->recalcTotal($item->billing);
        unset($this->invoice);
    }

    /**
     * Edit qty item langsung di tabel rincian tagihan.
     *
     * Diskon per-item disimpan sbg (tipe, nilai) -- bukan nominal jadi -- krn
     * bruto = harga_satuan * qty ikut berubah saat qty diedit. Jadi diskon_item
     * & subtotal WAJIB dihitung ulang di sini, pakai rumus yg sama persis dgn
     * updateDiskonItem(), supaya diskon persen tetap proporsional dan diskon
     * nominal tidak pernah melebihi bruto yg baru.
     */
    public function updateQtyItem(int $itemId): void
    {
        $this->authorize('billing.edit');

        $item = InvoiceItem::find($itemId);
        if (! $item || $item->billing->status !== 'belum_bayar') {
            return;
        }

        // Obat/racikan: qty terikat ke resep yg sudah dikunci apoteker & stok
        // yg sudah keluar -- koreksi lewat Retur Resep, bukan di kasir (sama
        // alasannya dgn tombol hapus yg disembunyikan utk jenis ini).
        if (in_array($item->jenis, ['obat', 'racikan'], true)) {
            return;
        }

        // Qty bilangan bulat minimal 1 utk semua jenis item (permintaan
        // user: tidak ada lagi pecahan di Rincian Tagihan) -- item yg
        // benar2 tidak dipakai dihapus lewat tombol hapus, bukan dgn set
        // qty 0. Kolom 'qty' masih decimal:2 di DB (tidak diubah -- lihat
        // InvoiceItem/migration), nilai yg disimpan selalu bilangan bulat
        // penuh (mis. 2.00), bukan pecahan.
        $qty = (int) round((float) ($this->editQty[$itemId] ?? 0));

        // BHP kasir: qty bulat & tidak boleh melebihi stok.
        try {
            app(BhpKasirService::class)->ubahQty($item, $qty);
        } catch (\DomainException $e) {
            $this->editQty[$itemId] = (string) (int) $item->qty;
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        if ($qty < 1) {
            // Kembalikan tampilan ke nilai tersimpan supaya input tidak
            // menyisakan angka invalid yg terlihat seolah sudah tersimpan.
            $this->editQty[$itemId] = (string) (int) $item->qty;
            $this->dispatch('notify', type: 'error', message: 'Qty minimal 1. Gunakan tombol hapus untuk membuang item.');

            return;
        }

        $bruto = $item->harga_satuan * $qty;
        $tipe = (string) ($item->diskon_tipe ?? 'nominal');
        $nilai = (float) ($item->diskon_nilai ?? 0);

        if ($tipe === 'persen') {
            $nilai = max(0, min(100, $nilai));
            $diskonNominal = ($bruto * $nilai) / 100;
        } else {
            $diskonNominal = min($nilai, $bruto);
        }

        $item->update([
            'qty' => $qty,
            'diskon_item' => $diskonNominal,
            'subtotal' => max(0, $bruto - $diskonNominal),
        ]);

        // Sinkronkan tampilan input dgn nilai yg benar2 tersimpan -- qty
        // bilangan bulat, jadi tanpa desimal (bukan number_format(...,2)
        // spt sebelumnya saat qty masih boleh pecahan).
        $this->editQty[$itemId] = (string) $qty;

        $this->invoiceService->recalcTotal($item->billing);
        unset($this->invoice);
    }

    public function applyDiskonGlobal(): void
    {
        $this->authorize('billing.edit');

        $invoice = Invoice::find($this->invoiceId);
        if (! $invoice || $invoice->status !== 'belum_bayar') {
            return;
        }

        $tipe = (string) ($this->diskonGlobalTipe ?? 'nominal');
        $nilai = max(0, (float) $this->diskonGlobalNominal);

        // Konversi nilai ke nominal Rp untuk disimpan
        $subtotalItems = $invoice->items->sum('subtotal');
        $diskonNominal = 0;

        if ($tipe === 'persen') {
            // Clamp persentase 0-100%
            $nilai = min(100, $nilai);
            $diskonNominal = ($subtotalItems * $nilai) / 100;
        } else {
            // Nominal: tidak di-clamp atas, tapi recalcTotal akan clamp total_tagihan >= 0
            $diskonNominal = $nilai;
        }

        $invoice->update([
            'diskon_global_tipe' => $tipe,
            'diskon_global_nilai' => $nilai,
            'diskon_global' => $diskonNominal,
        ]);

        $this->invoiceService->recalcTotal($invoice);
        unset($this->invoice);
    }

    public function removeItem(int $itemId): void
    {
        $this->authorize('billing.edit');

        $item = InvoiceItem::find($itemId);
        if (! $item || $item->jenis === 'obat' || $item->billing->status !== 'belum_bayar') {
            return;
        }

        $billing = $item->billing;
        // BHP kasir: hapus juga baris pemakaian_alkes, kalau tidak item muncul lagi saat tagihan dimuat ulang.
        app(BhpKasirService::class)->hapus($item);
        $item->delete();
        $this->invoiceService->recalcTotal($billing);
        unset($this->invoice, $this->komponenList, $this->obatGanda);
    }

    public function addManualItem(): void
    {
        $this->authorize('billing.edit');

        $this->validate([
            'manualNama' => 'required|string|max:255',
            'manualQty' => 'required|integer|min:1',
            'manualHarga' => 'required|numeric|min:0',
        ], [
            'manualNama.required' => 'Nama item wajib diisi.',
            'manualQty.required' => 'Qty wajib diisi.',
            'manualQty.integer' => 'Qty harus bilangan bulat.',
            'manualHarga.required' => 'Harga wajib diisi.',
        ]);

        $invoice = Invoice::find($this->invoiceId);
        if (! $invoice || $invoice->status !== 'belum_bayar') {
            return;
        }

        $subtotal = (float) $this->manualHarga * (float) $this->manualQty;

        $item = $invoice->items()->create([
            'jenis' => 'manual',
            'ref_id' => null,
            'nama_item' => $this->manualNama,
            'qty' => $this->manualQty,
            'satuan' => $this->manualSatuan ?: null,
            'harga_satuan' => $this->manualHarga,
            'diskon_item' => 0,
            'diskon_tipe' => 'nominal',
            'diskon_nilai' => 0,
            'subtotal' => $subtotal,
        ]);

        $this->editDiskon[$item->id] = '0';
        $this->editDiskonTipe[$item->id] = 'nominal';
        $this->editQty[$item->id] = (string) $this->manualQty;
        $this->invoiceService->recalcTotal($invoice);

        $this->reset(['manualNama', 'manualQty', 'manualHarga', 'manualSatuan', 'showManualForm']);
        unset($this->invoice);
    }

    public function prosesPembayaran(): void
    {
        $this->authorize('pembayaran.create');

        if (! $this->activeSesi) {
            session()->flash('error', 'Kas tidak aktif. Buka kas terlebih dahulu.');

            return;
        }

        // Tagihan boleh DISUSUN kasir sejak tanda vital terisi (lihat
        // fetchTagihan()). PEMBAYARAN menunggu tanda vital DIFINALISASI
        // perawat (atau kunjungan sudah 'selesai'). Sejak 2026-11-09 gate ini
        // tidak lagi mewajibkan SOAP Note dokter final -- keputusan kebijakan
        // klinik supaya kasir tidak terhenti saat antrean panjang.
        // Tradeoff: pasien bisa lunas sebelum dokter menulis SOAP Note.
        unset($this->ttvSudahFinal);
        if (! $this->ttvSudahFinal) {
            session()->flash('error', 'Tanda vital belum difinalisasi oleh perawat. Pembayaran baru dapat diproses setelah perawat memfinalisasi tanda vital (TTV).');

            return;
        }

        if ($this->hasPendingResep) {
            session()->flash('error', 'Masih ada resep obat yang belum dikonfirmasi apoteker. Selesaikan dulu sebelum proses pembayaran.');

            return;
        }

        $invoice = Invoice::with('items')->find($this->invoiceId);
        if (! $invoice || in_array($invoice->status, ['lunas', 'dibatalkan'])) {
            return;
        }

        $rules = ['metodePembayaran' => 'required|in:tunai,non_tunai,asuransi'];

        if ($this->metodePembayaran === 'tunai') {
            $rules['jumlahTunai'] = 'required|numeric|min:'.$invoice->sisa;
        } elseif ($this->metodePembayaran === 'non_tunai') {
            // Permintaan user: nama bank & no. kartu/referensi dibuat TIDAK
            // wajib (sebelumnya required) -- beberapa metode non-tunai
            // (mis. QRIS/e-wallet) kadang tidak punya nomor referensi yang
            // praktis dicatat kasir saat itu juga.
            $rules['bankNama'] = 'nullable|string|max:100';
            $rules['nomorReferensi'] = 'nullable|string|max:100';
        } elseif ($this->metodePembayaran === 'asuransi') {
            $rules['namaAsuransi'] = 'required|string|max:100';
        }

        $this->validate($rules, [
            'jumlahTunai.min' => 'Uang yang dibayar kurang dari total tagihan.',
            'namaAsuransi.required' => 'Nama asuransi wajib diisi.',
        ]);

        try {
            DB::transaction(function () use ($invoice) {
                // Kunci ulang & cek ulang status DI DALAM transaksi --
                // sebelumnya status "lunas/dibatalkan" cuma dicek sekali di
                // luar transaksi tanpa lock, jadi klik dobel tombol "Bayar"
                // (atau 2 request bersamaan) bisa sama-sama lolos dan
                // sama-sama mencatat pembayaran penuh utk invoice yang sama
                // (dobel bayar + jurnal & sharing fee ikut dobel).
                $invoiceLocked = Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();

                if (in_array($invoiceLocked->status, ['lunas', 'dibatalkan'], true)) {
                    throw new \DomainException('Tagihan ini sudah diproses (kemungkinan oleh transaksi lain yang berjalan bersamaan). Silakan muat ulang halaman.');
                }

                $jumlah = $invoiceLocked->sisa;

                // Map metode pembayaran ke format PembayaranSplit
                $metodeSplit = match ($this->metodePembayaran) {
                    'tunai' => 'tunai',
                    'non_tunai' => $this->tipeKartu ?? 'transfer',
                    'asuransi' => 'asuransi',
                };

                PembayaranSplit::create([
                    'billing_id' => $invoiceLocked->id,
                    'sesi_kas_id' => $this->activeSesi->id,
                    'user_id' => Auth::id(),
                    'metode' => $metodeSplit,
                    'jumlah' => $jumlah,
                    'referensi' => $this->nomorReferensi ?: null,
                    'nama_asuransi' => $this->namaAsuransi ?: null,
                    'tanggal_bayar' => now(),
                ]);

                $this->invoiceService->recalcTotal($invoiceLocked);
                $invoiceLocked->refresh();

                if ($invoiceLocked->sisa <= 0) {
                    $invoiceLocked->update(['status' => 'lunas']);

                    $invoiceFresh = $invoiceLocked->fresh(['items', 'kunjungan.dokter']);
                    app(BhpKasirService::class)->potongStokSaatLunas($invoiceFresh, (int) Auth::id());
                    app(BillingJurnalService::class)->catatPelunasan($invoiceFresh, [
                        ['metode' => $metodeSplit, 'jumlah' => $jumlah],
                    ]);
                    app(SharingFeeService::class)->catatSharingFee($invoiceFresh);
                    app(SharingFeeService::class)->catatSharingFeePerawat($invoiceFresh);
                }
            });
        } catch (\DomainException $e) {
            session()->flash('error', $e->getMessage());
            unset($this->invoice, $this->activeSesi);

            return;
        }

        $this->reset([
            'jumlahTunai', 'bankNama', 'nomorReferensi',
            'tipeKartu', 'namaAsuransi', 'catatanBayar',
        ]);
        $this->tipeKartu = 'debit';

        unset($this->invoice, $this->activeSesi, $this->kembalian, $this->hasPendingResep);
        session()->flash('success', 'Pembayaran berhasil diproses.');
        $this->dispatch('pembayaranBerhasil');
    }

    public function resetPilihan(): void
    {
        $this->reset([
            'kunjunganId', 'invoiceId', 'searchPasien',
            'editDiskon', 'editDiskonTipe', 'editQty', 'diskonGlobalNominal', 'diskonGlobalTipe',
            'metodePembayaran', 'jumlahTunai', 'bankNama',
            'nomorReferensi', 'namaAsuransi', 'catatanBayar',
            'resepCart', 'searchKomponen',
        ]);
        $this->metodePembayaran = 'tunai';
        $this->tipeKartu = 'debit';
        unset($this->kunjungan, $this->invoice, $this->kembalian, $this->hasPendingResep, $this->activeSesi);
    }

    // ── Tambah Komponen ──────────────────────────────────────────

    #[Computed]
    public function resepObatList(): array
    {
        $q = strlen($this->searchKomponen) >= 2 ? $this->searchKomponen : null;

        return Barang::where('jenis', 'obat')
            ->where('is_active', true)
            ->where('stok', '>', 0)
            ->when($q, fn ($query) => $query->where(function ($w) use ($q) {
                $w->where('nama', 'like', "%{$q}%")
                    ->orWhere('kode', 'like', "%{$q}%")
                    ->orWhere('barcode', 'like', "%{$q}%")
                    ->orWhere('nama_generik', 'like', "%{$q}%");
            }))
            ->orderBy('nama')
            ->limit(40)
            ->get(['id', 'kode', 'nama', 'satuan', 'stok'])
            ->map(fn (Barang $barang) => [
                'id' => $barang->id,
                'nama' => $barang->nama,
                'satuan' => $barang->satuan,
                'info' => "Stok {$barang->stok}",
            ])
            ->toArray();
    }

    #[Computed]
    public function komponenList(): array
    {
        $q = strlen($this->searchKomponen) >= 2 ? $this->searchKomponen : null;
        $isWna = $this->kunjungan?->pasien?->tipe_pasien === 'WNA';

        return match ($this->komponenTab) {
            'prosedur' => MasterTindakan::aktif()
                ->when($q, fn ($query) => $query->where('nama', 'like', "%{$q}%"))
                ->orderBy('nama')
                ->limit(40)
                ->get()
                ->map(fn ($i) => [
                    'id' => $i->id,
                    'nama' => $i->nama,
                    'harga' => TarifResolver::pilih(
                        (float) $i->tarif,
                        null,
                        $i->tarif_wna !== null ? (float) $i->tarif_wna : null,
                        false,
                        $isWna,
                    ),
                    'satuan' => 'tindakan',
                    'info' => $i->kategori ?? '',
                ])
                ->toArray(),

            'peralatan' => PeralatanMedis::where('is_active', true)
                ->when($q, fn ($query) => $query->where('nama', 'like', "%{$q}%")
                    ->orWhere('kode', 'like', "%{$q}%"))
                ->orderBy('nama')
                ->limit(40)
                ->get()
                ->map(fn ($i) => [
                    'id' => $i->id,
                    'nama' => $i->nama,
                    'harga' => 0,
                    'satuan' => 'penggunaan',
                    'info' => trim(($i->merk ?? '').($i->status ? ' · '.ucfirst($i->status) : '')),
                ])
                ->toArray(),

            'lab' => ItemPenunjang::aktif()->lab()
                ->when($q, fn ($query) => $query->where('nama', 'like', "%{$q}%")
                    ->orWhere('kode', 'like', "%{$q}%"))
                ->orderBy('nama')
                ->limit(40)
                ->get()
                ->map(fn ($i) => [
                    'id' => $i->id,
                    'nama' => $i->nama,
                    'harga' => TarifResolver::pilih(
                        (float) $i->tarif,
                        null,
                        $i->tarif_wna !== null ? (float) $i->tarif_wna : null,
                        false,
                        $isWna,
                    ),
                    'satuan' => 'pemeriksaan',
                    'info' => '',
                ])
                ->toArray(),

            'radiologi' => ItemPenunjang::aktif()->radiologi()
                ->when($q, fn ($query) => $query->where('nama', 'like', "%{$q}%")
                    ->orWhere('kode', 'like', "%{$q}%"))
                ->orderBy('nama')
                ->limit(40)
                ->get()
                ->map(fn ($i) => [
                    'id' => $i->id,
                    'nama' => $i->nama,
                    'harga' => TarifResolver::pilih(
                        (float) $i->tarif,
                        null,
                        $i->tarif_wna !== null ? (float) $i->tarif_wna : null,
                        false,
                        $isWna,
                    ),
                    'satuan' => 'pemeriksaan',
                    'info' => '',
                ])
                ->toArray(),

            'bhp' => app(BhpKasirService::class)->daftar($q, $isWna),
            'obat' => app(BhpKasirService::class)->daftar($q, $isWna, 40, BhpKasirService::JENIS_OBAT),
            'resep' => $this->resepObatList,

            default => [],
        };
    }

    public function switchKomponenTab(string $tab): void
    {
        $this->komponenTab = $tab;
        $this->searchKomponen = '';
        $this->resepCart = [];
        $this->editResepItemId = null;
        unset($this->komponenList, $this->resepObatList);
    }

    public function addResepObat(int $barangId): void
    {
        $this->authorize('billing.edit');
        $this->authorize('resep.kasir.create');

        if ($this->komponenTab !== 'resep') {
            return;
        }

        $barang = Barang::whereKey($barangId)
            ->where('jenis', 'obat')
            ->where('is_active', true)
            ->where('stok', '>', 0)
            ->first();

        if (! $barang) {
            $this->dispatch('notify', type: 'error', message: 'Obat tidak aktif atau stok habis.');

            return;
        }

        if (collect($this->resepCart)->contains('barang_id', $barang->id)) {
            $this->dispatch('notify', type: 'warning', message: 'Obat sudah ada di daftar resep.');

            return;
        }

        $this->resepCart[] = [
            'barang_id' => $barang->id,
            'nama' => $barang->nama,
            'satuan' => $barang->satuan,
            'stok' => (int) $barang->stok,
            'jumlah' => 1,
            'aturan_pakai' => '',
        ];

        unset($this->resepObatList);
    }

    public function removeResepObat(int $index): void
    {
        $this->authorize('billing.edit');
        $this->authorize('resep.kasir.create');
        array_splice($this->resepCart, $index, 1);
    }

    public function simpanResepKasir(): void
    {
        $this->prosesSimpanResepKasir(false);
    }

    public function simpanDanKonfirmasiResepKasir(): void
    {
        $this->prosesSimpanResepKasir(true);
    }

    private function prosesSimpanResepKasir(bool $konfirmasi): void
    {
        $this->authorize('billing.edit');
        $this->authorize('resep.kasir.create');

        if ($konfirmasi) {
            $this->authorize('resep.kasir.confirm');
        }

        $this->validate([
            'resepCart' => 'required|array|min:1',
            'resepCart.*.barang_id' => 'required|integer',
            'resepCart.*.jumlah' => 'required|integer|min:1',
            'resepCart.*.aturan_pakai' => 'required|string|max:255',
        ], [
            'resepCart.required' => 'Tambahkan minimal satu obat.',
            'resepCart.*.jumlah.required' => 'Jumlah obat wajib diisi.',
            'resepCart.*.jumlah.integer' => 'Jumlah obat harus bilangan bulat.',
            'resepCart.*.aturan_pakai.required' => 'Aturan pakai wajib diisi.',
        ]);

        $invoice = Invoice::with('kunjungan')->find($this->invoiceId);
        if (! $invoice || $invoice->status !== 'belum_bayar') {
            $this->dispatch('notify', type: 'error', message: 'Resep hanya dapat ditambahkan ke billing yang belum lunas.');

            return;
        }

        try {
            $resep = app(ResepKasirService::class)->simpan($invoice, $this->resepCart, (int) Auth::id());

            if ($konfirmasi) {
                app(ResepKonfirmasiService::class)->konfirmasi($resep->id, (int) Auth::id(), 'kasir');
                $this->fetchTagihan();
                $message = 'Resep berhasil dikonfirmasi dan masuk ke billing.';
            } else {
                $message = 'Resep berhasil disimpan dan menunggu konfirmasi apoteker.';
            }

            $this->resepCart = [];
            $this->searchKomponen = '';
            $this->showKomponenForm = false;
            unset($this->invoice, $this->komponenList, $this->resepObatList, $this->hasPendingResep, $this->obatGanda, $this->resepMenungguItems, $this->resepTerkonfirmasiList);
            $this->dispatch('notify', type: 'success', message: $message);
        } catch (\DomainException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());
        }
    }

    // ── Edit/hapus item resep kasir yang sudah tersimpan, status 'menunggu' ──

    public function openEditResepItem(int $itemId): void
    {
        $this->authorize('billing.edit');
        $this->authorize('resep.kasir.create');

        $item = ItemResep::with('resep.racikan')->find($itemId);
        if (! $item || $item->resep?->is_locked
            || $item->resep?->kunjungan_id !== $this->kunjunganId
            || $item->resep?->racikan->isNotEmpty()) {
            return;
        }

        $this->editResepItemId = $itemId;
        $this->editResepJumlah = (string) (int) $item->jumlah;
        $this->editResepSigna = (string) ($item->aturan_pakai ?? '');
    }

    public function cancelEditResepItem(): void
    {
        $this->editResepItemId = null;
    }

    public function saveEditResepItem(): void
    {
        $this->authorize('billing.edit');
        $this->authorize('resep.kasir.create');

        $this->validate([
            'editResepJumlah' => 'required|integer|min:1',
            'editResepSigna' => 'required|string|max:255',
        ], [
            'editResepJumlah.required' => 'Jumlah obat wajib diisi.',
            'editResepJumlah.integer' => 'Jumlah obat harus bilangan bulat.',
            'editResepSigna.required' => 'Aturan pakai wajib diisi.',
        ]);

        // is_locked, racikan, dan kunjungan_id WAJIB dicek ulang di sini
        // (bukan cuma saat openEditResepItem) -- antara form dibuka dan
        // disimpan, apoteker lain bisa saja sudah mengonfirmasi resep ini
        // dari menu Farmasi, yang sudah memotong stok sesuai jumlah LAMA.
        $item = ItemResep::with('resep.racikan', 'barang')->find($this->editResepItemId);
        if (! $item || $item->resep?->is_locked
            || $item->resep?->kunjungan_id !== $this->kunjunganId
            || $item->resep?->racikan->isNotEmpty()) {
            $this->editResepItemId = null;
            $this->dispatch('notify', type: 'error', message: 'Resep ini sudah dikonfirmasi apoteker dan tidak dapat diubah lagi.');
            unset($this->resepMenungguItems);

            return;
        }

        $jumlah = (int) $this->editResepJumlah;
        if ($item->barang && $item->barang->stok < $jumlah) {
            $this->dispatch('notify', type: 'error', message: "Stok {$item->barang->nama} tidak mencukupi (tersisa {$item->barang->stok}).");

            return;
        }

        $sebelum = ['jumlah' => (int) $item->jumlah, 'aturan_pakai' => $item->aturan_pakai];

        $item->update([
            'jumlah' => $jumlah,
            'aturan_pakai' => $this->editResepSigna,
        ]);

        activity('resep')
            ->performedOn($item->resep)
            ->causedBy(Auth::user())
            ->withProperties([
                'aksi' => 'edit_item_resep_kasir',
                'item_resep_id' => $item->id,
                'sebelum' => $sebelum,
                'sesudah' => ['jumlah' => $jumlah, 'aturan_pakai' => $this->editResepSigna],
            ])
            ->log('Item resep (menunggu) diedit dari kasir');

        $this->editResepItemId = null;
        unset($this->resepMenungguItems);
        $this->dispatch('notify', type: 'success', message: 'Item resep diperbarui.');
    }

    public function hapusItemResepMenunggu(int $itemId): void
    {
        $this->authorize('billing.edit');
        $this->authorize('resep.kasir.create');

        $item = ItemResep::with('resep.racikan')->find($itemId);
        if (! $item || $item->resep?->is_locked
            || $item->resep?->kunjungan_id !== $this->kunjunganId
            || $item->resep?->racikan->isNotEmpty()) {
            unset($this->resepMenungguItems);

            return;
        }

        $resep = $item->resep;
        $namaBarang = $item->barang?->nama;

        activity('resep')
            ->performedOn($resep)
            ->causedBy(Auth::user())
            ->withProperties([
                'aksi' => 'hapus_item_resep_kasir',
                'item_resep_id' => $item->id,
                'barang' => $namaBarang,
                'jumlah' => (int) $item->jumlah,
                'aturan_pakai' => $item->aturan_pakai,
            ])
            ->log('Item resep (menunggu) dihapus dari kasir');

        $item->delete();

        // Resep kosong (semua item sudah dihapus) tidak perlu dibiarkan
        // tersisa sebagai baris 'menunggu' tanpa isi -- buang sekalian,
        // supaya tidak ada resep hantu yang menghalangi hasPendingResep().
        if ($resep && $resep->itemResep()->count() === 0 && $resep->racikan()->count() === 0) {
            $resep->delete();
        }

        if ($this->editResepItemId === $itemId) {
            $this->editResepItemId = null;
        }

        unset($this->resepMenungguItems, $this->hasPendingResep);
        $this->dispatch('notify', type: 'success', message: 'Item resep dihapus.');
    }

    /**
     * Konfirmasi resep yang SUDAH tersimpan sebagai 'menunggu' (seksi
     * "Resep Tersimpan"), langsung dari panel billing -- tanpa harus
     * pindah ke menu Farmasi. Sebelum ini, satu-satunya tombol konfirmasi
     * di panel kasir ("Simpan dan Konfirmasi sebagai Apoteker") hanya
     * berlaku untuk item baru di $resepCart; resep yang sudah disimpan
     * lewat "Simpan Resep Menunggu" (termasuk dari sesi sebelumnya, atau
     * dari dokter di modul Pemeriksaan) tidak punya jalur konfirmasi
     * sama sekali di kasir -- staf harus pindah ke menu Farmasi > Resep.
     *
     * Berlaku utk resep sumber 'kasir' MAUPUN 'pemeriksaan' (konsisten dgn
     * resepMenungguItems()/batalkanKonfirmasiResepKasir()), TAPI resep
     * berisi racikan tetap ditolak di sini -- racikan hanya dikonfirmasi
     * lewat menu Farmasi, sesuai keputusan hold racikan di kasir.
     *
     * Memakai ResepKonfirmasiService::konfirmasi() yang sama dgn menu
     * Farmasi (row lock + potong stok + mutasi stok dlm satu transaksi) --
     * tidak ada logika stok kedua yang terpisah.
     */
    public function konfirmasiResepKasirDariMenunggu(int $resepId): void
    {
        $this->authorize('billing.edit');
        $this->authorize('resep.kasir.confirm');

        $resep = Resep::with('racikan')->find($resepId);
        if (! $resep || $resep->kunjungan_id !== $this->kunjunganId) {
            $this->dispatch('notify', type: 'error', message: 'Resep tidak ditemukan.');

            return;
        }

        if ($resep->racikan->isNotEmpty()) {
            $this->dispatch('notify', type: 'error', message: 'Resep berisi racikan -- konfirmasi lewat menu Farmasi.');

            return;
        }

        try {
            app(ResepKonfirmasiService::class)->konfirmasi($resepId, (int) Auth::id(), 'kasir');
        } catch (\DomainException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        $this->fetchTagihan();
        unset($this->resepTerkonfirmasiList, $this->resepMenungguItems, $this->hasPendingResep);
        $this->dispatch('notify', type: 'success', message: 'Resep dikonfirmasi, stok terpotong, dan obat masuk ke Rincian Tagihan.');
    }

    /**
     * Batalkan konfirmasi resep langsung dari panel billing, tanpa harus
     * pindah ke menu Farmasi (permintaan user). Berlaku utk resep sumber
     * 'kasir' MAUPUN 'pemeriksaan' (diperluas 2026-12-05 atas permintaan
     * user -- awalnya cuma 'kasir') -- TAPI resep berisi racikan tetap
     * ditolak di sini, racikan hanya dibatalkan lewat menu Farmasi.
     *
     * Stok dikembalikan, resep dibuka kuncinya (kembali status 'menunggu'
     * -- bisa langsung diedit lagi di seksi "Resep Tersimpan (Menunggu...)"),
     * dan invoice di-refresh supaya baris obatnya hilang dari Rincian
     * Tagihan (sesuai InvoiceService::buildItems() yang hanya mengambil
     * resep is_locked=true).
     *
     * Pakai permission resep.kasir.confirm yang sama dengan konfirmasi --
     * ini kebalikan dari aksi itu, wajar dibatasi ke hak yang sama
     * (apoteker/role kasir-apoteker), bukan sembarang kasir.
     */
    public function batalkanKonfirmasiResepKasir(int $resepId): void
    {
        $this->authorize('billing.edit');
        $this->authorize('resep.kasir.confirm');

        $resep = Resep::with('racikan')->find($resepId);
        if (! $resep || $resep->kunjungan_id !== $this->kunjunganId) {
            $this->dispatch('notify', type: 'error', message: 'Resep tidak ditemukan.');

            return;
        }

        if ($resep->racikan->isNotEmpty()) {
            $this->dispatch('notify', type: 'error', message: 'Resep berisi racikan -- batalkan konfirmasi lewat menu Farmasi.');

            return;
        }

        try {
            app(ResepKonfirmasiService::class)->batalkan($resepId, (int) Auth::id(), 'kasir');
        } catch (\DomainException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        $this->fetchTagihan();
        unset($this->resepTerkonfirmasiList, $this->resepMenungguItems, $this->hasPendingResep);
        $this->dispatch('notify', type: 'success', message: 'Konfirmasi resep dibatalkan, stok dikembalikan. Obat bisa diedit kembali di daftar menunggu.');
    }

    public function addKomponenItem(int $refId, string $nama, float $harga, string $satuan, int $qty): void
    {
        $this->authorize('billing.edit');

        $invoice = Invoice::find($this->invoiceId);
        if (! $invoice || $invoice->status !== 'belum_bayar') {
            return;
        }

        $qty = max(1, $qty);
        $subtotal = $harga * $qty;

        $jenis = match ($this->komponenTab) {
            'prosedur' => 'tindakan',
            'peralatan' => 'alkes',
            default => 'penunjang',
        };

        $item = $invoice->items()->create([
            'jenis' => $jenis,
            'ref_id' => null,
            'nama_item' => $nama,
            'qty' => $qty,
            'satuan' => $satuan,
            'harga_satuan' => $harga,
            'diskon_item' => 0,
            'diskon_tipe' => 'nominal',
            'diskon_nilai' => 0,
            'subtotal' => $subtotal,
        ]);

        $this->editDiskon[$item->id] = '0';
        $this->editDiskonTipe[$item->id] = 'nominal';
        $this->editQty[$item->id] = (string) $qty;
        $this->invoiceService->recalcTotal($invoice);
        unset($this->invoice, $this->komponenList);

        $this->dispatch('notify', type: 'success', message: "{$nama} berhasil ditambahkan ke tagihan.");
    }

    public function addBhpItem(int $barangId, int $qty): void
    {
        $this->tambahBarangKasir($barangId, $qty, BhpKasirService::JENIS_BHP);
    }

    /** Obat (non-racikan) dari panel; mekanisme sama dengan BHP, tanpa sharing fee. */
    public function addObatItem(int $barangId, int $qty): void
    {
        $this->tambahBarangKasir($barangId, $qty, BhpKasirService::JENIS_OBAT);
    }

    private function tambahBarangKasir(int $barangId, int $qty, string $jenis): void
    {
        $this->authorize('billing.edit');

        $invoice = Invoice::with('kunjungan.pasien')->find($this->invoiceId);
        if (! $invoice || $invoice->status !== 'belum_bayar') {
            return;
        }

        try {
            $item = app(BhpKasirService::class)->tambah($invoice, $barangId, max(1, $qty), (int) Auth::id(), $jenis);
        } catch (\DomainException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        $this->editDiskon[$item->id] = (string) ($item->diskon_nilai ?? 0);
        $this->editDiskonTipe[$item->id] = (string) ($item->diskon_tipe ?? 'nominal');
        // $item->qty sudah lewat cast Eloquent 'decimal:2' -- (int) round()
        // dulu spy tampil tanpa desimal (mis. "2" bukan "2.00").
        $this->editQty[$item->id] = (string) (int) round((float) $item->qty);
        unset($this->invoice, $this->komponenList, $this->obatGanda);

        $this->dispatch('notify', type: 'success', message: "{$item->nama_item} berhasil ditambahkan ke tagihan.");
    }

    public function render()
    {
        return view('livewire.kasir.tagihan-pasien');
    }
}

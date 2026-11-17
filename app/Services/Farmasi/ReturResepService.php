<?php

namespace App\Services\Farmasi;

use App\Models\Barang;
use App\Models\DepositPasien;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ItemResep;
use App\Models\MutasiStok;
use App\Models\PembayaranSplit;
use App\Models\Racikan;
use App\Models\Resep;
use App\Models\ReturResep;
use App\Models\ReturResepItem;
use App\Models\TransaksiDeposit;
use App\Services\Akuntansi\ReturResepJurnalService;
use App\Services\InvoiceService;
use App\Services\Kasir\SesiKasService;
use Illuminate\Support\Facades\DB;

class ReturResepService
{
    public function __construct(
        private InvoiceService $invoiceService,
        private ReturResepJurnalService $jurnal,
        private SesiKasService $sesiKasService,
    ) {}

    /** Validasi §4.1: resep terlock, invoice lunas, masih di hari pelunasan yang sama. */
    public function cekBolehRetur(Resep $resep): array
    {
        if (! $resep->is_locked) {
            return ['boleh' => false, 'alasan' => 'Resep belum dikonfirmasi apoteker.'];
        }

        $invoice = $resep->kunjungan?->invoice;
        if (! $invoice || $invoice->status !== 'lunas') {
            return ['boleh' => false, 'alasan' => 'Invoice kunjungan ini belum lunas.'];
        }

        $tanggalBayar = $invoice->pembayaranSplit()->latest('tanggal_bayar')->value('tanggal_bayar')
            ?? $invoice->updated_at;

        if (! $tanggalBayar || ! $tanggalBayar->isSameDay(now())) {
            return ['boleh' => false, 'alasan' => 'Retur hanya bisa dilakukan di hari yang sama dengan pelunasan invoice.'];
        }

        return ['boleh' => true, 'alasan' => null];
    }

    /** Sisa kuantitas item resep (non-racikan) yang masih bisa diretur. */
    public function hitungSisaBisaDiretur(ItemResep $item): float
    {
        $sudahDiretur = ReturResepItem::where('item_resep_id', $item->id)->sum('jumlah_retur');
        return max(0, (float) $item->jumlah - (float) $sudahDiretur);
    }

    /** Racikan diretur sebagai satu kesatuan (lihat PRD §9.6) -- true kalau belum pernah diretur. */
    public function racikanBisaDiretur(Racikan $racikan): bool
    {
        return ! ReturResepItem::where('racikan_id', $racikan->id)->exists();
    }

    /**
     * Proses retur resep one-shot (lihat PRD §4.2).
     *
     * @param array{resep_id:int,alasan:string,catatan:?string,metode_pengembalian:string,
     *              items: array<int,array{item_resep_id:?int,racikan_id:?int,barang_id:int,jumlah_retur:float,harga_satuan:float}>} $data
     */
    public function proses(array $data, int $userId): ReturResep
    {
        $resep = Resep::with(['kunjungan.invoice', 'itemResep.barang', 'racikan.bahanRacikan.barang'])
            ->findOrFail($data['resep_id']);

        $cek = $this->cekBolehRetur($resep);
        if (! $cek['boleh']) {
            throw new \DomainException($cek['alasan']);
        }

        $items = $data['items'] ?? [];
        if (empty($items)) {
            throw new \DomainException('Pilih minimal satu item untuk diretur.');
        }

        $invoice = $resep->kunjungan->invoice;
        $metode  = $data['metode_pengembalian'];

        $sesiKas = null;
        if (in_array($metode, ['tunai', 'bank'], true)) {
            $sesiKas = $this->sesiKasService->getSesiAktif($userId);
            if (! $sesiKas) {
                throw new \DomainException('Buka sesi kas terlebih dahulu untuk mengembalikan dana tunai/bank.');
            }
        }

        $normalized = $this->normalisasiItems($resep, $items);

        return DB::transaction(function () use ($resep, $normalized, $invoice, $metode, $sesiKas, $data, $userId) {
            $retur = ReturResep::create([
                'nomor_retur'          => ReturResep::generateNomorRetur(),
                'resep_id'             => $resep->id,
                'kunjungan_id'         => $resep->kunjungan_id,
                'billing_id'           => $invoice->id,
                'tanggal_retur'        => now()->toDateString(),
                'alasan'               => $data['alasan'],
                'catatan'              => $data['catatan'] ?? null,
                'metode_pengembalian'  => $metode,
                'sesi_kas_id'          => $sesiKas?->id,
                'diproses_oleh'        => $userId,
            ]);

            $totalNilai = 0;

            foreach ($normalized as $row) {
                $barang   = Barang::lockForUpdate()->findOrFail($row['barang_id']);
                $jumlah   = (float) $row['jumlah_retur'];
                $subtotal = $jumlah * (float) $row['harga_satuan'];
                $totalNilai += $subtotal;

                $stokSebelum = $barang->stok;
                $barang->increment('stok', $jumlah);

                MutasiStok::create([
                    'barang_id'      => $barang->id,
                    'user_id'        => $userId,
                    'tipe'           => 'retur_resep',
                    'jumlah'         => $jumlah,
                    'stok_sebelum'   => $stokSebelum,
                    'stok_sesudah'   => $stokSebelum + $jumlah,
                    'hpr_sebelum'    => $barang->harga_pokok,
                    'hpr_sesudah'    => $barang->harga_pokok,
                    'referensi_tipe' => 'retur_resep',
                    'referensi_id'   => $retur->id,
                    'keterangan'     => "Retur {$retur->nomor_retur}: {$barang->nama} ({$retur->alasan})",
                ]);

                $retur->items()->create([
                    'item_resep_id' => $row['item_resep_id'] ?? null,
                    'racikan_id'    => $row['racikan_id'] ?? null,
                    'barang_id'     => $barang->id,
                    'jumlah_retur'  => $jumlah,
                    'harga_satuan'  => $row['harga_satuan'],
                    'subtotal'      => $subtotal,
                ]);

                $this->kurangiInvoiceItem($invoice, $row, $jumlah);
            }

            $retur->update(['total_nilai_retur' => $totalNilai]);

            $this->invoiceService->recalcTotal($invoice);

            $this->prosesPengembalianDana($retur, $invoice, $metode, $sesiKas, $userId);

            $this->invoiceService->recalcTotal($invoice);

            $this->jurnal->catatRetur($retur->fresh('items'));

            activity('farmasi')
                ->performedOn($retur)
                ->causedBy(auth()->user())
                ->withProperties(['nomor_retur' => $retur->nomor_retur, 'total_nilai_retur' => $totalNilai])
                ->log('Retur resep diproses');

            return $retur->fresh(['items.barang']);
        });
    }

    /**
     * Bangun ULANG tiap baris retur dari data server, JANGAN percaya kiriman klien.
     *
     * $itemRows/$racikanRows di ReturResepForm adalah properti publik Livewire
     * tanpa #[Locked] -- jadi barang_id & harga_satuan yang dikirim ke sini bisa
     * diubah dari browser. Karena harga_satuan itulah yang jadi nominal UANG yang
     * dikembalikan ke pasien (lihat prosesPengembalianDana()), menerimanya apa
     * adanya berarti refund bisa dibesarkan sesuka penyerang, dan barang_id yang
     * ditukar bikin stok barang lain ikut bertambah.
     *
     * #[Locked] BUKAN solusi di sini: jumlah_retur memang harus bisa diisi user
     * lewat wire:model. Yang dilakukan: hanya jumlah_retur (& pilihan racikan)
     * yang diambil dari klien, sisanya diturunkan ulang dari relasi resep.
     *
     * Sekaligus menutup lubang di validasi lama: loop verifikasi sisa-qty cuma
     * jalan kalau item_resep_id ATAU racikan_id terisi, sehingga baris dengan
     * KEDUANYA null lolos tanpa dicek sama sekali.
     *
     * Harga diambil dari invoice_item kunjungan ini (harga yang BENAR-BENAR
     * dibayar pasien, sudah lewat TarifResolver BPJS/WNA), bukan harga_jual
     * master barang terkini -- master harga bisa sudah berubah sejak invoice
     * terbit, dan yang direfund harus sebesar yang dibayar.
     */
    private function normalisasiItems(Resep $resep, array $items): array
    {
        $invoiceId = $resep->kunjungan->invoice->id;
        $hasil     = [];

        foreach ($items as $row) {
            $itemResepId = ! empty($row['item_resep_id']) ? (int) $row['item_resep_id'] : null;
            $racikanId   = ! empty($row['racikan_id']) ? (int) $row['racikan_id'] : null;

            if ($itemResepId === null && $racikanId === null) {
                throw new \DomainException('Baris retur tidak valid: tidak merujuk item resep maupun racikan.');
            }
            if ($itemResepId !== null && $racikanId !== null) {
                throw new \DomainException('Baris retur tidak valid: merujuk item resep dan racikan sekaligus.');
            }

            if ($itemResepId !== null) {
                // Item WAJIB milik resep yang sedang diretur -- cegah menyelipkan
                // item_resep_id dari resep/pasien lain.
                $itemResep = $resep->itemResep->firstWhere('id', $itemResepId);
                if (! $itemResep) {
                    throw new \DomainException('Item resep tidak ditemukan pada resep ini.');
                }

                $jumlah = (float) ($row['jumlah_retur'] ?? 0);
                if ($jumlah <= 0) {
                    throw new \DomainException("Jumlah retur {$itemResep->barang->nama} harus lebih dari 0.");
                }

                $sisa = $this->hitungSisaBisaDiretur($itemResep);
                if ($jumlah > $sisa) {
                    throw new \DomainException("Jumlah retur {$itemResep->barang->nama} melebihi sisa yang bisa diretur ({$sisa}).");
                }

                $hasil[] = [
                    'item_resep_id' => $itemResep->id,
                    'racikan_id'    => null,
                    'barang_id'     => $itemResep->barang_id,
                    'jumlah_retur'  => $jumlah,
                    'harga_satuan'  => $this->hargaDariInvoice($invoiceId, 'obat', $itemResep->id)
                        ?? (float) $itemResep->barang->harga_jual,
                ];
                continue;
            }

            $racikan = $resep->racikan->firstWhere('id', $racikanId);
            if (! $racikan) {
                throw new \DomainException('Racikan tidak ditemukan pada resep ini.');
            }
            if (! $this->racikanBisaDiretur($racikan)) {
                throw new \DomainException("Racikan {$racikan->nama_racikan} sudah pernah diretur sebelumnya.");
            }

            // Racikan diretur sebagai satu kesatuan (PRD §9.6): qty selalu 1 dan
            // stok yang dikembalikan diwakili bahan pertama, mengikuti perilaku
            // yang sudah ada sebelumnya.
            $bahanPertama = $racikan->bahanRacikan->first();
            if (! $bahanPertama) {
                throw new \DomainException("Racikan {$racikan->nama_racikan} tidak punya bahan -- tidak bisa diretur.");
            }

            $hasil[] = [
                'item_resep_id' => null,
                'racikan_id'    => $racikan->id,
                'barang_id'     => $bahanPertama->barang_id,
                'jumlah_retur'  => 1.0,
                'harga_satuan'  => $this->hargaDariInvoice($invoiceId, 'racikan', $racikan->id)
                    ?? (float) $racikan->bahanRacikan->sum(fn ($b) => (float) $b->barang->harga_jual * (float) $b->jumlah),
            ];
        }

        if (empty($hasil)) {
            throw new \DomainException('Pilih minimal satu item untuk diretur.');
        }

        return $hasil;
    }

    /** Harga satuan yang benar-benar ditagihkan ke pasien untuk baris invoice ini. */
    private function hargaDariInvoice(int $invoiceId, string $jenis, int $refId): ?float
    {
        $harga = InvoiceItem::where('billing_id', $invoiceId)
            ->where('jenis', $jenis)
            ->where('ref_id', $refId)
            ->value('harga_satuan');

        return $harga !== null ? (float) $harga : null;
    }

    /** Kurangi/hapus invoice_item terkait sesuai jumlah yang diretur. */
    private function kurangiInvoiceItem(Invoice $invoice, array $row, float $jumlahRetur): void
    {
        if (! empty($row['racikan_id'])) {
            // Racikan diretur sebagai satu kesatuan -- hapus baris invoice_item-nya.
            InvoiceItem::where('billing_id', $invoice->id)
                ->where('jenis', 'racikan')
                ->where('ref_id', $row['racikan_id'])
                ->delete();
            return;
        }

        $invoiceItem = InvoiceItem::where('billing_id', $invoice->id)
            ->where('jenis', 'obat')
            ->where('ref_id', $row['item_resep_id'])
            ->first();

        if (! $invoiceItem) return;

        $qtyBaru = (float) $invoiceItem->qty - $jumlahRetur;

        if ($qtyBaru <= 0) {
            $invoiceItem->delete();
            return;
        }

        // Diskon persen harus dihitung ULANG dari bruto qty yg baru -- kalau
        // tidak, nominal diskon lama (yg dihitung dari qty penuh) ikut terbawah
        // ke qty yg lebih kecil. Mis. 10 tablet diskon 10% = Rp 1.704; setelah
        // diretur jadi 5 tablet, diskonnya harus Rp 852, bukan tetap Rp 1.704.
        //
        // Diskon nominal (Rp) sengaja TIDAK diproporsionalkan: kasir memasukkan
        // angka rupiah tertentu secara sadar, jd dipertahankan apa adanya --
        // cuma di-clamp ke bruto baru supaya subtotal tidak pernah negatif.
        $brutoBaru = $qtyBaru * (float) $invoiceItem->harga_satuan;

        if ($invoiceItem->diskon_tipe === 'persen') {
            $diskonBaru = ($brutoBaru * (float) $invoiceItem->diskon_nilai) / 100;
        } else {
            $diskonBaru = min((float) $invoiceItem->diskon_item, $brutoBaru);
        }

        $invoiceItem->update([
            'qty'         => $qtyBaru,
            'diskon_item' => $diskonBaru,
            'subtotal'    => max(0, $brutoBaru - $diskonBaru),
        ]);
    }

    private function prosesPengembalianDana(ReturResep $retur, Invoice $invoice, string $metode, $sesiKas, int $userId): void
    {
        if ($metode === 'deposit') {
            $pasien = $retur->kunjungan->pasien;

            $deposit = DepositPasien::firstOrCreate(
                ['pasien_id' => $pasien->id],
                ['saldo' => 0, 'total_topup' => 0, 'total_terpakai' => 0]
            );

            $saldoSebelum = (float) $deposit->saldo;
            $deposit->increment('saldo', (float) $retur->total_nilai_retur);

            TransaksiDeposit::create([
                'pasien_id'       => $pasien->id,
                'user_id'         => $userId,
                'nomor_transaksi' => $this->generateNomorTransaksiDeposit(),
                'tipe'            => 'koreksi',
                'jumlah'          => $retur->total_nilai_retur,
                'saldo_sebelum'   => $saldoSebelum,
                'saldo_sesudah'   => $saldoSebelum + (float) $retur->total_nilai_retur,
                'referensi_tipe'  => 'retur_resep',
                'referensi_id'    => $retur->id,
                'keterangan'      => "Konversi retur resep {$retur->nomor_retur} ke saldo deposit",
            ]);

            return;
        }

        // Tunai / Bank — baris pembayaran_split negatif, otomatis ikut rekap sesi kas.
        PembayaranSplit::create([
            'billing_id'    => $invoice->id,
            'sesi_kas_id'   => $sesiKas?->id,
            'user_id'       => $userId,
            'metode'        => $metode === 'bank' ? 'transfer' : 'tunai',
            'jumlah'        => -1 * (float) $retur->total_nilai_retur,
            'referensi'     => "retur_resep:{$retur->id}",
            'tanggal_bayar' => now(),
        ]);
    }

    /**
     * Sebelumnya nomor_transaksi dihitung dari TransaksiDeposit::count()+1
     * -- itu hitungan GLOBAL sepanjang masa (bukan per hari sesuai format
     * "TD-Ymd-XXXX"-nya sendiri), jadi urutannya salah begitu lewat hari
     * pertama pemakaian, DAN tanpa lock sama sekali (rawan dapat nomor sama
     * kalau 2 retur metode deposit diproses bersamaan). Diperbaiki: hitung
     * dari nomor_transaksi hari ini SAJA (sesuai prefix), dengan
     * lockForUpdate() -- aman karena dipanggil dari dalam DB::transaction()
     * di proses() di atas.
     */
    private function generateNomorTransaksiDeposit(): string
    {
        $prefix = 'TD-' . now()->format('Ymd') . '-';
        $last   = TransaksiDeposit::where('nomor_transaksi', 'like', $prefix . '%')
            ->orderByDesc('nomor_transaksi')
            ->lockForUpdate()
            ->value('nomor_transaksi');
        $seq    = $last ? (int) substr($last, -4) + 1 : 1;

        return $prefix . str_pad($seq, 4, '0', STR_PAD_LEFT);
    }
}

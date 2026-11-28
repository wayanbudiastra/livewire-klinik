<?php

namespace App\Services\Farmasi;

use App\Models\Barang;
use App\Models\Invoice;
use App\Models\ItemResep;
use App\Models\PemakaianAlkes;
use App\Models\Resep;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ResepKasirService
{
    /**
     * Simpan resep non-racikan dari billing yang belum lunas.
     * Stok baru dipotong saat resep dikonfirmasi oleh apoteker.
     *
     * @param  array<int, array{barang_id:int, jumlah:int, aturan_pakai:?string}>  $items
     */
    public function simpan(Invoice $invoice, array $items, int $userId): Resep
    {
        return DB::transaction(function () use ($invoice, $items, $userId) {
            $invoiceLocked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($invoiceLocked->status !== 'belum_bayar') {
                throw new \DomainException('Resep hanya dapat ditambahkan ke billing yang belum lunas.');
            }

            $kunjungan = $invoiceLocked->kunjungan()->lockForUpdate()->first();
            if (! $kunjungan || $kunjungan->status === 'dibatalkan') {
                throw new \DomainException('Kunjungan tidak valid atau sudah dibatalkan.');
            }

            if (! $kunjungan->dokter_id) {
                throw new \DomainException('Kunjungan belum memiliki dokter pemberi resep.');
            }

            $resep = Resep::where('kunjungan_id', $kunjungan->id)
                ->where('is_locked', false)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (! $resep) {
                $resep = Resep::create([
                    'kunjungan_id' => $kunjungan->id,
                    'dokter_id' => $kunjungan->dokter_id,
                    'status' => 'menunggu',
                    'sumber_input' => 'kasir',
                    'input_oleh' => $userId,
                    'input_at' => now(),
                ]);
            }

            $existingBarangIds = $resep->itemResep()->pluck('barang_id')->all();

            foreach ($items as $item) {
                $barangId = (int) ($item['barang_id'] ?? 0);
                $jumlah = (int) ($item['jumlah'] ?? 0);
                $signa = trim((string) ($item['aturan_pakai'] ?? ''));

                if ($jumlah < 1) {
                    throw new \DomainException('Jumlah obat harus bilangan bulat minimal 1.');
                }

                if ($signa === '' || mb_strlen($signa) > 255) {
                    throw new \DomainException('Aturan pakai wajib diisi maksimal 255 karakter.');
                }

                if (in_array($barangId, $existingBarangIds, true)) {
                    throw new \DomainException('Obat yang sama sudah ada di resep menunggu.');
                }

                $barang = Barang::whereKey($barangId)
                    ->where('jenis', 'obat')
                    ->where('is_active', true)
                    ->first();

                if (! $barang) {
                    throw new \DomainException('Barang yang dipilih bukan obat aktif.');
                }

                ItemResep::create([
                    'resep_id' => $resep->id,
                    'barang_id' => $barang->id,
                    'jumlah' => $jumlah,
                    'aturan_pakai' => $signa,
                ]);

                $existingBarangIds[] = $barang->id;
            }

            activity('resep')
                ->performedOn($resep)
                ->causedBy(User::findOrFail($userId))
                ->withProperties([
                    'aksi' => 'input_resep',
                    'sumber' => 'kasir',
                    'kunjungan_id' => $kunjungan->id,
                    'jumlah_item' => count($items),
                ])
                ->log('Resep non-racikan diinput dari kasir');

            return $resep->fresh(['itemResep.barang']);
        });
    }

    /**
     * Nama obat yang tercatat dua kali pada kunjungan yang sama: sebagai item resep
     * dan sebagai Obat Langsung kasir (pemakaian_alkes sumber 'kasir'). Hanya untuk
     * peringatan, tidak memblokir, karena keputusan tetap di tangan kasir.
     *
     * @return array<int, string>
     */
    public function obatGanda(int $kunjunganId): array
    {
        $dariResep = ItemResep::whereHas('resep', fn ($q) => $q->where('kunjungan_id', $kunjunganId))
            ->pluck('barang_id');

        if ($dariResep->isEmpty()) {
            return [];
        }

        $dariObatLangsung = PemakaianAlkes::where('kunjungan_id', $kunjunganId)
            ->where('sumber', 'kasir')
            ->pluck('barang_id');

        $ganda = $dariResep->intersect($dariObatLangsung)->unique()->values();

        if ($ganda->isEmpty()) {
            return [];
        }

        return Barang::whereIn('id', $ganda)
            ->where('jenis', 'obat')
            ->orderBy('nama')
            ->pluck('nama')
            ->all();
    }
}

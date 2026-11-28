<?php

namespace App\Services\Farmasi;

use App\Models\Barang;
use App\Models\Invoice;
use App\Models\MutasiStok;
use App\Models\Resep;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ResepKonfirmasiService
{
    /**
     * Kunci resep, potong stok, dan catat mutasi secara atomik.
     *
     * @throws \DomainException jika resep tidak dapat dikonfirmasi.
     */
    public function konfirmasi(int $resepId, int $userId, string $sumber = 'farmasi'): Resep
    {
        if (! in_array($sumber, ['farmasi', 'kasir'], true)) {
            throw new \InvalidArgumentException('Sumber konfirmasi resep tidak valid.');
        }

        return DB::transaction(function () use ($resepId, $userId, $sumber) {
            $resep = Resep::whereKey($resepId)->first();

            if (! $resep) {
                throw new \DomainException('Resep sudah dikonfirmasi atau tidak ditemukan.');
            }

            $invoice = Invoice::where('kunjungan_id', $resep->kunjungan_id)
                ->whereNotIn('status', ['dibatalkan'])
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($invoice?->status === 'lunas') {
                throw new \DomainException('Billing pasien sudah lunas. Resep tidak dapat dikonfirmasi dari kunjungan ini.');
            }

            $resep = Resep::whereKey($resepId)->lockForUpdate()->first();

            if (! $resep || $resep->is_locked) {
                throw new \DomainException('Resep sudah dikonfirmasi atau tidak ditemukan.');
            }

            $resep->load(['itemResep', 'racikan.bahanRacikan']);

            if ($sumber === 'kasir' && $resep->racikan->isNotEmpty()) {
                throw new \DomainException('Resep racikan belum termasuk fase Resep Kasir. Konfirmasi melalui modul Farmasi.');
            }

            if ($resep->itemResep->isEmpty() && $resep->racikan->isEmpty()) {
                throw new \DomainException('Resep tidak memiliki item.');
            }

            foreach ($resep->itemResep as $item) {
                if (! $item->barang_id) {
                    continue;
                }

                $barang = Barang::pastikanCukup($item->barang_id, (float) $item->jumlah);
                $stokSebelum = $barang->stok;
                $barang->decrement('stok', $item->jumlah);

                MutasiStok::create([
                    'barang_id' => $barang->id,
                    'user_id' => $userId,
                    'tipe' => 'keluar_resep',
                    'jumlah' => $item->jumlah,
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSebelum - $item->jumlah,
                    'hpr_sebelum' => $barang->harga_pokok,
                    'hpr_sesudah' => $barang->harga_pokok,
                    'referensi_tipe' => 'resep',
                    'referensi_id' => $resep->id,
                    'keterangan' => "Resep #{$resep->id}: {$barang->nama}",
                ]);
            }

            foreach ($resep->racikan as $racikan) {
                foreach ($racikan->bahanRacikan as $bahan) {
                    if (! $bahan->barang_id) {
                        continue;
                    }

                    $barang = Barang::pastikanCukup($bahan->barang_id, (float) $bahan->jumlah);
                    $stokSebelum = $barang->stok;
                    $barang->decrement('stok', $bahan->jumlah);

                    MutasiStok::create([
                        'barang_id' => $barang->id,
                        'user_id' => $userId,
                        'tipe' => 'keluar_resep',
                        'jumlah' => $bahan->jumlah,
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSebelum - $bahan->jumlah,
                        'hpr_sebelum' => $barang->harga_pokok,
                        'hpr_sesudah' => $barang->harga_pokok,
                        'referensi_tipe' => 'resep',
                        'referensi_id' => $resep->id,
                        'keterangan' => "Resep #{$resep->id} (racikan {$racikan->nama_racikan}): {$barang->nama}",
                    ]);
                }
            }

            $resep->update([
                'is_locked' => true,
                'locked_by' => $userId,
                'locked_at' => now(),
                'status' => 'siap',
            ]);

            activity('resep')
                ->performedOn($resep)
                ->causedBy(User::findOrFail($userId))
                ->withProperties([
                    'aksi' => 'konfirmasi_resep',
                    'sumber_konfirmasi' => $sumber,
                    'sumber_input' => $resep->sumber_input,
                    'input_oleh' => $resep->input_oleh,
                    'kunjungan_id' => $resep->kunjungan_id,
                ])
                ->log('Resep dikonfirmasi dan stok dipotong');

            return $resep->fresh(['itemResep', 'racikan.bahanRacikan']);
        });
    }
}

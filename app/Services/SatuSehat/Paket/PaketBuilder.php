<?php

namespace App\Services\SatuSehat\Paket;

use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\SatuSehatPaket;
use App\Models\SatuSehatPaketItem;
use Illuminate\Support\Facades\DB;

/**
 * Membangun paket pengiriman untuk satu pasien (prd/paket_pengiriman_satusehat.md, tahap 3).
 *
 * Tidak ada HTTP. Semua item dibangun dan divalidasi dulu. Kalau ada yang kurang,
 * paket disimpan dengan status tidak_lengkap dan tidak punya item.
 */
final class PaketBuilder
{
    public function __construct(private readonly PaketResourceRegistry $registry) {}

    /**
     * @param  list<int>  $kunjunganIds
     */
    public function bangun(Pasien $pasien, string $environment, array $kunjunganIds, ?int $dibuatOleh = null): SatuSehatPaket
    {
        $kunjungan = Kunjungan::query()
            ->where('pasien_id', $pasien->id)
            ->whereIn('id', $kunjunganIds)
            ->where('status', 'selesai')
            ->orderBy('tanggal')
            ->orderBy('id')
            ->get();

        $kekurangan = [];
        $items = $this->kumpulkanItem($kunjungan->all(), $environment, $kekurangan);

        foreach (array_diff($kunjunganIds, $kunjungan->pluck('id')->all()) as $idHilang) {
            $kekurangan[] = [
                'kunjungan_id' => (int) $idHilang,
                'tipe' => 'kunjungan',
                'daftar' => ['Kunjungan tidak ditemukan, bukan milik pasien ini, atau belum selesai.'],
            ];
        }

        return DB::transaction(function () use ($pasien, $environment, $items, $kekurangan, $dibuatOleh) {
            $paket = SatuSehatPaket::create([
                'pasien_id' => $pasien->id,
                'environment' => $environment,
                'status' => $kekurangan ? SatuSehatPaket::STATUS_TIDAK_LENGKAP : SatuSehatPaket::STATUS_SIAP,
                'kekurangan' => $kekurangan ?: null,
                'hash_sumber' => $kekurangan ? null : $this->hash($items),
                'dibuat_oleh' => $dibuatOleh,
                'dibangun_at' => now(),
            ]);

            if (! $kekurangan) {
                foreach ($items as $urutan => $item) {
                    SatuSehatPaketItem::create([
                        'paket_id' => $paket->id,
                        'kunjungan_id' => $item['kunjungan_id'],
                        'urutan' => $urutan + 1,
                        'tipe' => $item['tipe'],
                        'kunci_lokal' => $item['kunci_lokal'],
                        'payload' => $item['payload'],
                        'status' => SatuSehatPaketItem::STATUS_PENDING,
                    ]);
                }
            }

            return $paket;
        });
    }

    /**
     * Membangun ulang item dari data sumber, lalu membandingkan hash-nya dengan paket.
     * Dipakai sebelum kirim untuk memastikan data belum berubah sejak paket dibangun.
     *
     * @return array{sama: bool, kekurangan: list<array<string, mixed>>}
     */
    public function periksaPerubahan(SatuSehatPaket $paket): array
    {
        $kunjunganIds = $paket->items()->pluck('kunjungan_id')->unique()->filter()->values()->all();
        $kunjungan = Kunjungan::query()->whereIn('id', $kunjunganIds)->orderBy('tanggal')->orderBy('id')->get();

        $kekurangan = [];
        $items = $this->kumpulkanItem($kunjungan->all(), $paket->environment, $kekurangan);

        if ($kekurangan) {
            return ['sama' => false, 'kekurangan' => $kekurangan];
        }

        if ($this->hash($items) !== $paket->hash_sumber) {
            return ['sama' => false, 'kekurangan' => [[
                'kunjungan_id' => null,
                'tipe' => 'paket',
                'daftar' => ['Data sumber berubah sejak paket dibangun. Bangun paket ulang sebelum mengirim.'],
            ]]];
        }

        return ['sama' => true, 'kekurangan' => []];
    }

    /**
     * Mengumpulkan item semua resource untuk kunjungan terpilih, diurutkan per tipe lalu per kunjungan.
     * Dengan urutan ini, semua Encounter dikirim sebelum Observation.
     *
     * @param  list<Kunjungan>  $kunjungan
     * @param  list<array<string, mixed>>  $kekurangan  diisi jika ada data yang belum lengkap
     * @return list<array{kunjungan_id: int, tipe: string, kunci_lokal: string, payload: array<string, mixed>}>
     */
    private function kumpulkanItem(array $kunjungan, string $environment, array &$kekurangan): array
    {
        $items = [];
        $resource = $this->registry->semua();

        foreach ($resource as $r) {
            foreach ($kunjungan as $posisi => $k) {
                try {
                    foreach ($r->bangun($k, $environment) as $item) {
                        $items[] = [
                            'urutan_tipe' => $r->urutan(),
                            'urutan_kunjungan' => $posisi,
                            'kunjungan_id' => $k->id,
                            'tipe' => $r->tipe(),
                            'kunci_lokal' => $item['kunci_lokal'],
                            'payload' => $item['payload'],
                        ];
                    }
                } catch (KekuranganData $e) {
                    $kekurangan[] = [
                        'kunjungan_id' => $k->id,
                        'tipe' => $r->tipe(),
                        'daftar' => $e->daftar(),
                    ];
                }
            }
        }

        usort($items, fn ($a, $b) => [$a['urutan_tipe'], $a['urutan_kunjungan']] <=> [$b['urutan_tipe'], $b['urutan_kunjungan']]);

        return array_map(fn ($i) => [
            'kunjungan_id' => $i['kunjungan_id'],
            'tipe' => $i['tipe'],
            'kunci_lokal' => $i['kunci_lokal'],
            'payload' => $i['payload'],
        ], $items);
    }

    /** @param list<array<string, mixed>> $items */
    private function hash(array $items): string
    {
        return hash('sha256', json_encode(array_map(
            fn ($i) => [$i['tipe'], $i['kunci_lokal'], $i['payload']],
            $items,
        ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}

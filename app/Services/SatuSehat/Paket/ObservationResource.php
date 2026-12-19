<?php

namespace App\Services\SatuSehat\Paket;

use App\Models\AsesmenPerawat;
use App\Models\Kunjungan;
use App\Models\SatuSehatId;
use App\Services\SatuSehat\ObservationBuilder;
use App\Services\SatuSehat\ObservationService;
use InvalidArgumentException;

/**
 * Pemeriksaan fisik (Observation) dari asesmen final. Satu item per parameter yang terisi.
 * Referensi Encounter memakai placeholder, diganti dengan ID Encounter saat pengiriman.
 */
final class ObservationResource implements ResourceSatuSehat
{
    public function __construct(private readonly ObservationService $observasi) {}

    public function tipe(): string
    {
        return 'observation';
    }

    public function urutan(): int
    {
        return 30;
    }

    public function bangun(Kunjungan $kunjungan, string $environment): array
    {
        $asesmen = AsesmenPerawat::where('kunjungan_id', $kunjungan->id)->first();
        if (! $asesmen || ! $asesmen->is_final || ! $asesmen->finalized_at) {
            throw new KekuranganData(['Asesmen perawat belum difinalisasi.']);
        }

        $pasienIhs = SatuSehatId::untuk(SatuSehatId::ENTITY_PASIEN, $kunjungan->pasien_id, $environment)?->remote_id;
        $perawatIhs = $asesmen->perawat_id
            ? SatuSehatId::untuk(SatuSehatId::ENTITY_PERAWAT, $asesmen->perawat_id, $environment)?->remote_id
            : null;

        $kurang = [];
        if (! $pasienIhs) {
            $kurang[] = 'IHS pasien belum tersedia untuk environment ini.';
        }
        if (! $perawatIhs) {
            $kurang[] = 'IHS perawat yang mengisi asesmen belum tersedia.';
        }
        if ($kurang) {
            throw new KekuranganData($kurang);
        }

        $item = [];
        foreach (ObservationBuilder::PARAMETER as $kode => $_) {
            $nilai = $this->observasi->nilaiUntuk($asesmen, $kode);
            if ($nilai === null) {
                continue;
            }

            try {
                $payload = ObservationBuilder::build([
                    'parameter' => $kode,
                    'nilai' => $nilai,
                    'patient_ihs' => $pasienIhs,
                    'encounter_id' => ResourceSatuSehat::PLACEHOLDER_ENCOUNTER,
                    'performer_ihs' => $perawatIhs,
                    'waktu' => $asesmen->finalized_at,
                ]);
            } catch (InvalidArgumentException $e) {
                throw new KekuranganData([$e->getMessage()]);
            }

            $item[] = [
                'kunci_lokal' => 'OBS-'.$kode.'-'.$kunjungan->id,
                'kunjungan_id' => $kunjungan->id,
                'payload' => $payload,
            ];
        }

        return $item;
    }
}

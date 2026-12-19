<?php

namespace App\Services\SatuSehat\Paket;

use App\Models\Kunjungan;
use App\Services\SatuSehat\EncounterBuilder;
use App\Services\SatuSehat\PengirimanKunjunganService;
use InvalidArgumentException;
use RuntimeException;

/** Encounter kunjungan. Dikirim pertama, tanpa diagnosa (diagnosa masuk lewat PUT setelah Condition). */
final class EncounterResource implements ResourceSatuSehat
{
    public function __construct(private readonly PengirimanKunjunganService $pengiriman) {}

    public function tipe(): string
    {
        return 'encounter';
    }

    public function urutan(): int
    {
        return 10;
    }

    public function bangun(Kunjungan $kunjungan, string $environment): array
    {
        $kurang = $this->pengiriman->prasyarat($kunjungan, $environment);
        if ($kurang) {
            throw new KekuranganData($kurang);
        }

        try {
            $payload = EncounterBuilder::build($this->pengiriman->encounterInput($kunjungan, $environment));
        } catch (InvalidArgumentException|RuntimeException $e) {
            throw new KekuranganData([$e->getMessage()]);
        }

        return [[
            'kunci_lokal' => 'KJN-'.$kunjungan->id,
            'kunjungan_id' => $kunjungan->id,
            'payload' => $payload,
        ]];
    }
}

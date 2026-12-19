<?php

namespace App\Services\SatuSehat\Paket;

use Illuminate\Contracts\Container\Container;

/**
 * Daftar resource yang ikut dalam paket. Tambah resource baru di sini.
 */
final class PaketResourceRegistry
{
    /** @var list<class-string<ResourceSatuSehat>> */
    private const KELAS = [
        EncounterResource::class,
        ConditionResource::class,
        ObservationResource::class,
    ];

    public function __construct(private readonly Container $container) {}

    /** @return list<ResourceSatuSehat> diurutkan sesuai urutan kirim */
    public function semua(): array
    {
        $resource = array_map(fn (string $kelas) => $this->container->make($kelas), self::KELAS);
        usort($resource, fn (ResourceSatuSehat $a, ResourceSatuSehat $b) => $a->urutan() <=> $b->urutan());

        return $resource;
    }
}

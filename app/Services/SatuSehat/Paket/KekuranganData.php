<?php

namespace App\Services\SatuSehat\Paket;

use RuntimeException;

/**
 * Dilempar oleh resource saat data belum lengkap. Paket tidak dibuat, dan daftarnya
 * ditampilkan di halaman supaya bisa diperbaiki.
 */
final class KekuranganData extends RuntimeException
{
    /** @param list<string> $daftar */
    public function __construct(private readonly array $daftar)
    {
        parent::__construct('Data belum lengkap: '.implode('; ', $daftar));
    }

    /** @return list<string> */
    public function daftar(): array
    {
        return $this->daftar;
    }
}

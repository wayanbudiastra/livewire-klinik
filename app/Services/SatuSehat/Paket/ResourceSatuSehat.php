<?php

namespace App\Services\SatuSehat\Paket;

use App\Models\Kunjungan;

/**
 * Satu jenis resource di dalam paket pasien (prd/paket_pengiriman_satusehat.md, bagian 4).
 *
 * Resource baru cukup mengimplementasikan interface ini, lalu didaftarkan di PaketResourceRegistry.
 */
interface ResourceSatuSehat
{
    /** Placeholder referensi Encounter, diganti dengan ID Encounter saat pengiriman. */
    public const PLACEHOLDER_ENCOUNTER = 'PLACEHOLDER-ENCOUNTER';

    /** Nama tipe, misalnya "encounter" atau "observation". */
    public function tipe(): string;

    /** Urutan kirim. Angka lebih kecil dikirim lebih dulu. */
    public function urutan(): int;

    /**
     * Membangun item untuk satu kunjungan. Dipanggil saat paket dibangun, tanpa request HTTP.
     *
     * @return list<array{kunci_lokal: string, kunjungan_id: int, payload: array<string, mixed>}>
     *
     * @throws KekuranganData jika data belum lengkap
     */
    public function bangun(Kunjungan $kunjungan, string $environment): array;
}

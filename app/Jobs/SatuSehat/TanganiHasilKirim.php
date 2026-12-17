<?php

namespace App\Jobs\SatuSehat;

use App\Models\ConfigSatuSehat;
use RuntimeException;

/**
 * Aturan retry & berhenti untuk job pengiriman SATUSEHAT (tahap 4, lihat
 * prd/pengiriman_data_satusehat.md §4.4).
 *
 * - ok                         -> selesai.
 * - rate_limit (429)           -> tunda 15 menit, tidak dihitung sebagai kegagalan data.
 * - validasi (400/422)         -> gagal permanen, tidak diulang (format data salah).
 * - tidak_ditemukan (404)      -> gagal permanen (resource sudah tidak ada di server).
 * - timeout, server, auth, dll -> throw, sehingga queue mengulang dengan backoff.
 */
trait TanganiHasilKirim
{
    /** Detik tunda saat kena rate limit. */
    private const TUNDA_RATE_LIMIT = 900;

    /** @param  array{ok: bool, kategori: string, pesan: ?string}  $hasil */
    protected function tanganiHasil(array $hasil): void
    {
        if ($hasil['ok']) {
            return;
        }

        $pesan = $hasil['pesan'] ?? 'Pengiriman ke SATUSEHAT gagal.';

        match ($hasil['kategori']) {
            'rate_limit' => $this->release(self::TUNDA_RATE_LIMIT),
            'validasi', 'tidak_ditemukan' => $this->fail(new RuntimeException($pesan)),
            default => throw new RuntimeException($pesan),
        };
    }

    /**
     * Pemeriksaan sebelum kerja job. false = lewati tanpa error (pengiriman
     * otomatis sedang OFF). Konfigurasi yang tidak cocok dengan job gagal
     * permanen, supaya tidak terus diulang.
     */
    protected function siapJalan(): bool
    {
        $cfg = ConfigSatuSehat::config();

        if (! $cfg->is_active) {
            $this->fail(new RuntimeException('Integrasi SATUSEHAT tidak aktif.'));

            return false;
        }

        if ($cfg->environment !== $this->environment) {
            $this->fail(new RuntimeException('Environment aktif berubah sejak job dijadwalkan.'));

            return false;
        }

        // Kirim otomatis OFF: lewati. Pengiriman manual (tombol) tetap jalan.
        if (! $this->manual && ! $cfg->kirim_otomatis) {
            return false;
        }

        return true;
    }
}

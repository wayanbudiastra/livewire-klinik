<?php

namespace App\Jobs\SatuSehat;

use App\Models\Kunjungan;
use App\Services\SatuSehat\EncounterService;
use App\Services\SatuSehat\PengirimanKunjunganService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use InvalidArgumentException;
use RuntimeException;

/**
 * Langkah 1 rantai pengiriman: POST Encounter tanpa diagnosa (Mode B,
 * prd/pengiriman_data_satusehat.md §4.3). Diagnosa dikirim belakangan lewat
 * SelesaikanEncounterJob, setelah Condition punya ID.
 */
class KirimEncounterJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, TanganiHasilKirim;

    public int $tries = 5;

    /** Detik tunggu sebelum percobaan ke-2, 3, 4, 5. */
    public array $backoff = [60, 300, 900, 3600];

    public int $timeout = 60;

    public function __construct(
        public int $kunjunganId,
        public string $environment,
        public bool $manual = false,
    ) {
        $this->onQueue('satusehat');
    }

    public function handle(PengirimanKunjunganService $pengiriman, EncounterService $encounter): void
    {
        if (! $this->siapJalan()) {
            return;
        }

        $kunjungan = Kunjungan::find($this->kunjunganId);
        if (! $kunjungan) {
            return;
        }

        $kurang = $pengiriman->prasyarat($kunjungan, $this->environment);
        if ($kurang) {
            $pengiriman->tandaiBlokir($kunjungan, $this->environment, $kurang);
            // Gagal permanen supaya rantai berhenti dan tidak mengulang sia-sia.
            $this->fail(new RuntimeException('Belum bisa dikirim: '.implode(', ', $kurang)));

            return;
        }

        try {
            $input = $pengiriman->encounterInput($kunjungan, $this->environment, denganDiagnosis: false);
            $hasil = $encounter->kirim($kunjungan->id, $input, $this->environment);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->fail($e);

            return;
        }

        $this->tanganiHasil($hasil);
    }
}

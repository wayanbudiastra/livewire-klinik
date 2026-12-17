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
 * Langkah terakhir rantai: PUT Encounter dengan diagnosis[] yang merujuk ID
 * Condition (prd/pengiriman_data_satusehat.md §4.3, urutan wajib). Juga dipakai
 * saat revisi diagnosa setelah Encounter terkirim.
 */
class SelesaikanEncounterJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, TanganiHasilKirim;

    public int $tries = 5;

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

        try {
            // Encounter harus sudah ada di server sebelum diagnosisnya diperbarui.
            $pengiriman->encounterRemoteId($kunjungan, $this->environment);

            $input = $pengiriman->encounterInput($kunjungan, $this->environment, denganDiagnosis: true);
            $hasil = $encounter->kirim($kunjungan->id, $input, $this->environment);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->fail($e);

            return;
        }

        $this->tanganiHasil($hasil);
    }
}

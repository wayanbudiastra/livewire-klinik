<?php

namespace App\Jobs\SatuSehat;

use App\Models\Kunjungan;
use App\Models\SatuSehatCondition;
use App\Models\SatuSehatId;
use App\Services\SatuSehat\ConditionService;
use App\Services\SatuSehat\PengirimanKunjunganService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use InvalidArgumentException;
use RuntimeException;

/**
 * Kirim satu Condition (diagnosa). Butuh ID Encounter yang sudah terkirim;
 * kalau belum, job melempar exception supaya diulang dengan backoff.
 */
class KirimConditionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, TanganiHasilKirim;

    public int $tries = 5;

    public array $backoff = [60, 300, 900, 3600];

    public int $timeout = 60;

    public function __construct(
        public int $conditionId,
        public string $environment,
        public bool $manual = false,
    ) {
        $this->onQueue('satusehat');
    }

    public function handle(PengirimanKunjunganService $pengiriman, ConditionService $condition): void
    {
        if (! $this->siapJalan()) {
            return;
        }

        $dx = SatuSehatCondition::find($this->conditionId);
        if (! $dx) {
            return;
        }

        // Sudah berhasil atau sudah ditandai untuk koreksi manual: tidak perlu dikirim.
        if (in_array($dx->status, [SatuSehatId::STATUS_SENT, SatuSehatId::STATUS_PERLU_KOREKSI], true)) {
            return;
        }

        $kunjungan = Kunjungan::find($dx->kunjungan_id);
        if (! $kunjungan) {
            return;
        }

        // Encounter belum ada: transient, diulang dengan backoff.
        $encounterId = $pengiriman->encounterRemoteId($kunjungan, $this->environment);

        try {
            $input = $pengiriman->conditionInput($dx, $kunjungan, $this->environment, $encounterId);
            $hasil = $condition->kirim($dx, $input, $this->environment);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->fail($e);

            return;
        }

        $this->tanganiHasil($hasil);
    }
}

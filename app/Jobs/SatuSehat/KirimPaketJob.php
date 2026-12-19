<?php

namespace App\Jobs\SatuSehat;

use App\Models\SatuSehatPaket;
use App\Services\SatuSehat\Paket\PaketKirimService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Mengirim paket SATUSEHAT di queue "satusehat". Pengiriman yang terhenti karena kuota,
 * autentikasi, atau server dicoba lagi dengan jeda. Gagal permanen tidak diulang.
 */
class KirimPaketJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [300, 900];

    public function __construct(public readonly int $paketId)
    {
        $this->onQueue('satusehat');
    }

    public function handle(PaketKirimService $pengirim): void
    {
        $paket = SatuSehatPaket::with('items')->find($this->paketId);
        if (! $paket) {
            return;
        }

        $pengirim->kirim($paket);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu resource di dalam paket SATUSEHAT. Payload disimpan beku saat paket dibangun.
 */
class SatuSehatPaketItem extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_TERKIRIM = 'terkirim';

    public const STATUS_SUDAH_ADA = 'sudah_ada';

    public const STATUS_GAGAL = 'gagal';

    public const STATUS_TIMEOUT = 'timeout';

    protected $table = 'satusehat_paket_item';

    protected $fillable = [
        'paket_id', 'kunjungan_id', 'urutan', 'tipe', 'kunci_lokal', 'payload',
        'status', 'remote_id', 'error_msg', 'percobaan', 'dikirim_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'dikirim_at' => 'datetime',
            'urutan' => 'integer',
            'percobaan' => 'integer',
        ];
    }

    public function paket(): BelongsTo
    {
        return $this->belongsTo(SatuSehatPaket::class, 'paket_id');
    }
}

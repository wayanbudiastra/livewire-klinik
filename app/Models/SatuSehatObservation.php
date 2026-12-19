<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Status pengiriman satu parameter pemeriksaan fisik ke SATUSEHAT
 * (satu baris per asesmen, per kode LOINC, per environment).
 */
class SatuSehatObservation extends Model
{
    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_TIMEOUT = 'timeout';

    protected $table = 'satusehat_observations';

    protected $fillable = [
        'asesmen_perawat_id', 'kode', 'environment', 'remote_id',
        'status', 'error_msg', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'asesmen_perawat_id' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    public function asesmen(): BelongsTo
    {
        return $this->belongsTo(AsesmenPerawat::class, 'asesmen_perawat_id');
    }
}

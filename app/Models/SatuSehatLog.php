<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Audit setiap request ke SATUSEHAT (lihat migration 2026_12_18_000002).
 *
 * request_ringkas & response_ringkas TIDAK boleh berisi identitas pasien
 * (CLAUDE.md §5). Pembatasan ini dijaga oleh service pengirim, bukan model.
 * Tabel ini tidak punya updated_at.
 */
class SatuSehatLog extends Model
{
    protected $table = 'satusehat_logs';

    public const UPDATED_AT = null;

    protected $fillable = [
        'environment', 'resource_type', 'local_type', 'local_id', 'method',
        'endpoint', 'request_ringkas', 'response_code', 'response_ringkas', 'attempt',
    ];

    protected function casts(): array
    {
        return [
            'request_ringkas' => 'array',
            'response_ringkas' => 'array',
            'created_at' => 'datetime',
        ];
    }
}

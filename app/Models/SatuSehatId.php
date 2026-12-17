<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ID remote SATUSEHAT per environment (lihat migration
 * 2026_12_18_000001_create_satusehat_ids_table). Satu baris = satu entitas
 * lokal di satu environment.
 */
class SatuSehatId extends Model
{
    protected $table = 'satusehat_ids';

    public const ENTITY_PASIEN = 'pasien';

    public const ENTITY_DOKTER = 'dokter';

    public const ENTITY_PERAWAT = 'perawat';

    public const ENTITY_POLI = 'poli';

    public const ENTITY_KUNJUNGAN = 'kunjungan';

    public const ENTITY_TYPES = [
        self::ENTITY_PASIEN, self::ENTITY_DOKTER, self::ENTITY_PERAWAT,
        self::ENTITY_POLI, self::ENTITY_KUNJUNGAN,
    ];

    public const ENVIRONMENTS = ['sandbox', 'production'];

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    /** Request terkirim tapi respons tidak diterima -- server mungkin sudah menyimpan. Wajib cek identifier sebelum POST ulang. */
    public const STATUS_TIMEOUT = 'timeout';

    public const STATUS_BLOCKED_MASTER = 'blocked_master';

    public const STATUS_PERLU_KOREKSI = 'perlu_koreksi';

    protected $fillable = [
        'entity_type', 'entity_id', 'environment', 'remote_id',
        'status', 'synced_at', 'error_msg',
    ];

    protected function casts(): array
    {
        return [
            'entity_id' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    /** ID remote untuk satu entitas di satu environment, atau null. */
    public static function untuk(string $entityType, int $entityId, string $environment): ?self
    {
        return static::query()
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->where('environment', $environment)
            ->first();
    }
}

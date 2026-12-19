<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Paket pengiriman SATUSEHAT untuk satu pasien dan satu environment
 * (prd/paket_pengiriman_satusehat.md). Kirim ulang setelah perbaikan membuat paket baru.
 */
class SatuSehatPaket extends Model
{
    public const STATUS_TIDAK_LENGKAP = 'tidak_lengkap';

    public const STATUS_SIAP = 'siap';

    public const STATUS_BERJALAN = 'berjalan';

    public const STATUS_SELESAI = 'selesai';

    public const STATUS_SEBAGIAN = 'sebagian';

    public const STATUS_GAGAL = 'gagal';

    protected $table = 'satusehat_paket';

    protected $fillable = [
        'pasien_id', 'environment', 'status', 'kekurangan', 'hash_sumber',
        'dibuat_oleh', 'dibangun_at', 'dikirim_at',
    ];

    protected function casts(): array
    {
        return [
            'kekurangan' => 'array',
            'dibangun_at' => 'datetime',
            'dikirim_at' => 'datetime',
        ];
    }

    public function pasien(): BelongsTo
    {
        return $this->belongsTo(Pasien::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SatuSehatPaketItem::class, 'paket_id')->orderBy('urutan');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Alergi terstruktur pasien. Tidak dihapus: perubahan dilakukan dengan menonaktifkan.
 */
class PasienAlergi extends Model
{
    protected $table = 'pasien_alergi';

    public const KATEGORI = ['food', 'medication', 'environment', 'biologic'];

    public const TIPE_INPUT = ['default', 'zat_aktif'];

    public const SEVERITY = ['mild', 'moderate', 'severe'];

    public const STATUS_KLINIS = ['active', 'inactive', 'resolved'];

    public const VERIFIKASI = ['unconfirmed', 'presumed', 'confirmed', 'refuted', 'entered-in-error'];

    protected $fillable = [
        'pasien_id', 'kunjungan_id', 'kategori', 'tipe_input', 'zat_nama', 'kode_sistem', 'kode',
        'kode_display', 'manifestasi_kode', 'manifestasi_display', 'catatan', 'severity',
        'status_klinis', 'verifikasi', 'tercatat_pada', 'dicatat_oleh',
    ];

    protected function casts(): array
    {
        return [
            'tercatat_pada' => 'datetime',
        ];
    }

    public function pasien(): BelongsTo
    {
        return $this->belongsTo(Pasien::class);
    }

    public function kunjungan(): BelongsTo
    {
        return $this->belongsTo(Kunjungan::class);
    }

    public function pencatat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dicatat_oleh');
    }
}

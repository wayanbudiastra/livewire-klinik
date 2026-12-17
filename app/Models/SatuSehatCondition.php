<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Condition SATUSEHAT per diagnosa ICD-10 (lihat migration
 * 2026_12_18_000002). Diagnosa asalnya di soap_note.icd_codes (JSON).
 * Baris tidak di-hard-delete.
 */
class SatuSehatCondition extends Model
{
    protected $table = 'satusehat_conditions';

    protected $fillable = [
        'kunjungan_id', 'soap_note_id', 'environment', 'kode_icd10',
        'nama_diagnosis', 'is_primary', 'rank', 'remote_id',
        'status', 'error_msg', 'dikirim_pada',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'rank' => 'integer',
            'dikirim_pada' => 'datetime',
        ];
    }

    public function kunjungan()
    {
        return $this->belongsTo(Kunjungan::class);
    }
}

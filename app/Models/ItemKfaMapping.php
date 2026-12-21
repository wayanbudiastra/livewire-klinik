<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Atribut KFA satu barang (relasi 1:1 ke barang). Tabel barang tidak diubah.
 */
class ItemKfaMapping extends Model
{
    public const STATUS_UNMAPPED = 'unmapped';

    public const STATUS_MAPPED = 'mapped';

    public const STATUS_NEED_REVIEW = 'need_review';

    public const STATUS_NOT_APPLICABLE = 'not_applicable';

    protected $table = 'item_kfa_mappings';

    protected $fillable = [
        'barang_id', 'kfa_bza', 'kfa_pov', 'kfa_poa', 'kfa_poak', 'kfa_display',
        'dosage_form_code', 'dosage_form_name', 'route_code', 'route_name',
        'hl7_unit_id', 'infocom_code', 'status', 'is_overridden', 'verified_at', 'mapped_by',
    ];

    protected function casts(): array
    {
        return [
            'is_overridden' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    public function barang(): BelongsTo
    {
        return $this->belongsTo(Barang::class);
    }

    public function hl7Unit(): BelongsTo
    {
        return $this->belongsTo(Hl7Unit::class);
    }
}

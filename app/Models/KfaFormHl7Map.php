<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pemetaan bentuk sediaan KFA ke Satuan HL7. Dipakai untuk mengisi Satuan HL7 otomatis. */
class KfaFormHl7Map extends Model
{
    protected $table = 'kfa_form_hl7_maps';

    protected $fillable = ['dosage_form_code', 'dosage_form_name', 'hl7_unit_id'];

    public function hl7Unit(): BelongsTo
    {
        return $this->belongsTo(Hl7Unit::class);
    }
}

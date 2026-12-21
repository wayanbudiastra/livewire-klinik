<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Satuan HL7 (v3-orderableDrugForm), dipakai untuk doseQuantity dan dispenseRequest.quantity. */
class Hl7Unit extends Model
{
    protected $table = 'hl7_units';

    protected $fillable = ['code', 'display', 'system', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}

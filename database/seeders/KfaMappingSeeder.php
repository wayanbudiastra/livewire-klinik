<?php

namespace Database\Seeders;

use App\Models\Hl7Unit;
use App\Models\KfaFormHl7Map;
use Illuminate\Database\Seeder;

/**
 * Seed awal Satuan HL7 dan pemetaan bentuk sediaan (PRD Mapping KFA, bagian seed).
 *
 * Kode HL7 di sini harus dicocokkan dengan daftar resmi v3-orderableDrugForm sebelum
 * dipakai di production. Seeder ini aman dijalankan berulang (firstOrCreate).
 */
class KfaMappingSeeder extends Seeder
{
    /** @var array<string, string> code => display */
    private const UNIT = [
        'TAB' => 'Tablet', 'CAP' => 'Capsule', 'SYRUP' => 'Syrup', 'SUSP' => 'Suspension',
        'DROP' => 'Drops', 'OINT' => 'Ointment', 'CRM' => 'Cream', 'GEL' => 'Gel',
        'SUPP' => 'Suppository', 'INJ' => 'Injection', 'PWD' => 'Powder', 'AERO' => 'Aerosol',
        'FOAM' => 'Foam',
    ];

    /** @var array<string, string> nama bentuk sediaan KFA => kode HL7 */
    private const FORM_KE_HL7 = [
        'Tablet' => 'TAB', 'Tablet Salut Selaput' => 'TAB', 'Kaplet' => 'TAB',
        'Kapsul' => 'CAP',
        'Sirup' => 'SYRUP',
        'Suspensi' => 'SUSP', 'Sirup Kering' => 'SUSP',
        'Tetes Oral' => 'DROP', 'Tetes Mata' => 'DROP', 'Tetes Telinga' => 'DROP',
        'Salep' => 'OINT',
        'Krim' => 'CRM',
        'Gel' => 'GEL',
        'Suppositoria' => 'SUPP',
        'Injeksi' => 'INJ', 'Infus' => 'INJ',
        'Serbuk' => 'PWD',
        'Aerosol' => 'AERO',
        'Aerosol Foam' => 'FOAM',
    ];

    public function run(): void
    {
        $unit = [];
        foreach (self::UNIT as $code => $display) {
            $unit[$code] = Hl7Unit::firstOrCreate(
                ['code' => $code],
                ['display' => $display, 'system' => 'http://terminology.hl7.org/CodeSystem/v3-orderableDrugForm', 'is_active' => true],
            );
        }

        foreach (self::FORM_KE_HL7 as $nama => $kodeHl7) {
            KfaFormHl7Map::firstOrCreate(
                ['dosage_form_code' => strtolower(str_replace(' ', '-', $nama))],
                ['dosage_form_name' => $nama, 'hl7_unit_id' => $unit[$kodeHl7]->id],
            );
        }
    }
}

<?php

namespace App\Services\SatuSehat;

use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Membangun resource Observation (tanda vital) sesuai docs/pemeriksaan_fisik.md.
 *
 * Tahap 1 hanya mencakup parameter yang sudah punya endpoint di dokumentasi:
 * TD sistolik & diastolik, suhu, nadi, pernapasan, berat badan, tinggi badan.
 * Tingkat kesadaran, SpO2, GDS, dan luas permukaan tubuh ada di tahap 2.
 *
 * Tidak melakukan HTTP dan tidak membaca database.
 */
final class ObservationBuilder
{
    /**
     * Kode LOINC dan satuan per parameter. Nilai diambil persis dari contoh
     * di dokumentasi Postman.
     *
     * @var array<string, array{loinc: string, display: string, unit: string, code: string, desimal: ?int}>
     */
    public const PARAMETER = [
        'td_sistolik' => ['loinc' => '8480-6', 'display' => 'Systolic blood pressure', 'unit' => 'mm[Hg]', 'code' => 'mm[Hg]', 'desimal' => 0],
        'td_diastolik' => ['loinc' => '8462-4', 'display' => 'Diastolic blood pressure', 'unit' => 'mm[Hg]', 'code' => 'mm[Hg]', 'desimal' => 0],
        'suhu' => ['loinc' => '8310-5', 'display' => 'Body temperature', 'unit' => 'Cel', 'code' => 'Cel', 'desimal' => 1],
        'nadi' => ['loinc' => '8867-4', 'display' => 'Heart rate', 'unit' => '{beats}/min', 'code' => '{beats}/min', 'desimal' => 0],
        'pernapasan' => ['loinc' => '9279-1', 'display' => 'Respiratory rate', 'unit' => 'breaths/min', 'code' => '/min', 'desimal' => 0],
        'berat_badan' => ['loinc' => '29463-7', 'display' => 'Body weight', 'unit' => 'kg', 'code' => 'kg', 'desimal' => 1],
        'tinggi_badan' => ['loinc' => '8302-2', 'display' => 'Body height', 'unit' => 'cm', 'code' => 'cm', 'desimal' => 1],
    ];

    /**
     * @param array{
     *     parameter: string,
     *     nilai: int|float|string,
     *     patient_ihs: string,
     *     encounter_id: string,
     *     performer_ihs: string,
     *     waktu: CarbonInterface|string,
     * } $d
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException jika parameter tidak dikenal atau data tidak lengkap
     */
    public static function build(array $d): array
    {
        $parameter = (string) ($d['parameter'] ?? '');
        if (! isset(self::PARAMETER[$parameter])) {
            throw new InvalidArgumentException("Parameter pemeriksaan fisik '{$parameter}' tidak dikenal.");
        }
        $spek = self::PARAMETER[$parameter];

        $patientIhs = SatuSehatFormat::idValid($d['patient_ihs'] ?? null, 'IHS pasien');
        $encounterId = SatuSehatFormat::idValid($d['encounter_id'] ?? null, 'ID Encounter');
        $performerIhs = SatuSehatFormat::idValid($d['performer_ihs'] ?? null, 'IHS perawat');

        if (! isset($d['nilai']) || ! is_numeric($d['nilai'])) {
            throw new InvalidArgumentException("Nilai '{$parameter}' harus berupa angka.");
        }

        $nilai = (float) $d['nilai'];
        $nilai = $spek['desimal'] === null ? $nilai : round($nilai, $spek['desimal']);
        if ($spek['desimal'] === 0) {
            $nilai = (int) $nilai;
        }

        $waktu = SatuSehatFormat::waktu($d['waktu'] ?? null);

        return [
            'resourceType' => 'Observation',
            'status' => 'final',
            'category' => [[
                'coding' => [[
                    'system' => 'http://terminology.hl7.org/CodeSystem/observation-category',
                    'code' => 'vital-signs',
                    'display' => 'Vital Signs',
                ]],
            ]],
            'code' => [
                'coding' => [[
                    'system' => 'http://loinc.org',
                    'code' => $spek['loinc'],
                    'display' => $spek['display'],
                ]],
            ],
            // Nama pasien tidak dikirim (sama seperti Encounter dan Condition).
            'subject' => ['reference' => "Patient/{$patientIhs}"],
            'encounter' => ['reference' => "Encounter/{$encounterId}"],
            'effectiveDateTime' => $waktu,
            'issued' => $waktu,
            'performer' => [['reference' => "Practitioner/{$performerIhs}"]],
            'valueQuantity' => [
                'value' => $nilai,
                'unit' => $spek['unit'],
                'system' => 'http://unitsofmeasure.org',
                'code' => $spek['code'],
            ],
        ];
    }
}

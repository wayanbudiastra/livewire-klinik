<?php

namespace App\Services\SatuSehat;

use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Susun array FHIR Condition untuk satu diagnosa ICD-10 -- TANPA HTTP, TANPA
 * database (prd/pengiriman_data_satusehat.md §4.2, §4.3).
 *
 * Satu payload = satu kode ICD-10 (sesuai dokumen persiapan). Diagnosa utama
 * vs sekunder tidak dibedakan di Condition, melainkan di Encounter.diagnosis[].rank.
 */
final class ConditionBuilder
{
    /**
     * @param array{
     *     org_id: string,
     *     org_code: string,
     *     local_id: string,
     *     patient_ihs: string,
     *     encounter_id: string,
     *     kode: string,
     *     nama?: ?string,
     *     dicatat: CarbonInterface|string,
     * } $d
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException jika data tidak lengkap atau kode ICD-10 tidak valid
     */
    public static function build(array $d): array
    {
        $orgId = SatuSehatFormat::idValid($d['org_id'] ?? null, 'Organization ID');
        $orgKode = SatuSehatFormat::kodeOrganisasi($d['org_code'] ?? null);
        $localId = trim((string) ($d['local_id'] ?? ''));
        if ($localId === '') {
            throw new InvalidArgumentException('Identifier lokal Condition wajib diisi.');
        }

        $patientIhs = SatuSehatFormat::idValid($d['patient_ihs'] ?? null, 'IHS pasien');
        $encounterId = SatuSehatFormat::idValid($d['encounter_id'] ?? null, 'ID Encounter');
        $kode = SatuSehatFormat::kodeIcd10($d['kode'] ?? null);
        $dicatat = SatuSehatFormat::waktu($d['dicatat'] ?? null);

        $coding = [
            'system' => 'http://hl7.org/fhir/sid/icd-10',
            'code' => $kode,
        ];

        // Display hanya dikirim kalau ada (lihat catatan master ICD-10 di
        // dokumen persiapan: nama_en di data lokal masih kosong).
        $nama = trim((string) ($d['nama'] ?? ''));
        if ($nama !== '') {
            $coding['display'] = $nama;
        }

        return [
            'resourceType' => 'Condition',
            'identifier' => [[
                'system' => "http://sys-ids.kemkes.go.id/condition/{$orgKode}",
                'value' => $localId,
            ]],
            'clinicalStatus' => ['coding' => [[
                'system' => 'http://terminology.hl7.org/CodeSystem/condition-clinical',
                'code' => 'active',
                'display' => 'Active',
            ]]],
            'category' => [['coding' => [[
                'system' => 'http://terminology.hl7.org/CodeSystem/condition-category',
                'code' => 'encounter-diagnosis',
                'display' => 'Encounter Diagnosis',
            ]]]],
            'code' => ['coding' => [$coding]],
            // Sengaja tanpa display nama pasien (lihat EncounterBuilder).
            'subject' => ['reference' => "Patient/{$patientIhs}"],
            'encounter' => ['reference' => "Encounter/{$encounterId}"],
            'onsetDateTime' => $dicatat,
            'recordedDate' => $dicatat,
        ];
    }
}

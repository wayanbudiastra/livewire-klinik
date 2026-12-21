<?php

namespace App\Services\SatuSehat;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Susun array FHIR Encounter untuk SATUSEHAT -- TANPA HTTP, TANPA database
 * (prd/pengiriman_data_satusehat.md §4.2, §4.3).
 *
 * Urutan kirim (koreksi 21 Des 2026, lihat PRD): POST Encounter berstatus
 * `arrived` tanpa diagnosa, lalu Condition, lalu PUT Encounter `finished` dengan
 * diagnosis[] dan statusHistory lengkap. SATUSEHAT menolak `finished` tanpa
 * diagnosis (RuleNumber 10457), jadi status ditentukan oleh ada tidaknya diagnosa.
 *
 * Builder hanya menerima nilai yang sudah diselesaikan (ID, waktu, kode).
 * Pengambilan dari model (IHS dari satusehat_ids, waktu dari kunjungan)
 * dilakukan pemanggilnya, supaya builder ini bisa diuji tanpa database.
 *
 * Identitas pasien TIDAK dikirim sebagai display (nama). Subject hanya
 * berisi referensi IHS. Ini lebih ketat daripada dokumen persiapan.
 */
final class EncounterBuilder
{
    /**
     * @param array{
     *     org_id: string,
     *     org_code: string,
     *     local_id: string,
     *     patient_ihs: string,
     *     practitioner_ihs: string,
     *     practitioner_nama?: ?string,
     *     location_id: string,
     *     location_nama?: ?string,
     *     mulai: CarbonInterface|string,
     *     dipanggil?: CarbonInterface|string|null,
     *     selesai: CarbonInterface|string,
     *     diagnosis?: array<int, array{condition_id: string, rank: int, nama?: ?string}>,
     * } $d
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException jika data tidak lengkap atau urutan waktu salah
     */
    public static function build(array $d): array
    {
        // Satu Organization ID dipakai untuk identifier sys-ids dan serviceProvider (sesuai template Postman).
        $orgId = SatuSehatFormat::idValid($d['org_id'] ?? null, 'Organization ID');
        $localId = trim((string) ($d['local_id'] ?? ''));
        if ($localId === '') {
            throw new InvalidArgumentException('Identifier lokal Encounter wajib diisi.');
        }

        $patientIhs = SatuSehatFormat::idValid($d['patient_ihs'] ?? null, 'IHS pasien');
        $practitionerIhs = SatuSehatFormat::idValid($d['practitioner_ihs'] ?? null, 'IHS dokter');
        $locationId = SatuSehatFormat::idValid($d['location_id'] ?? null, 'Location ID poli');

        $mulai = $d['mulai'] ?? null;
        $selesai = $d['selesai'] ?? null;
        $dipanggil = $d['dipanggil'] ?? null;

        // Finished hanya boleh dengan diagnosa (SATUSEHAT 10457). Tanpa diagnosa, Encounter dikirim arrived.
        $finished = ! empty($d['diagnosis']);

        if ($mulai === null) {
            throw new InvalidArgumentException('Waktu kedatangan wajib diisi.');
        }
        if ($finished && $selesai === null) {
            throw new InvalidArgumentException('Waktu selesai wajib diisi untuk Encounter finished.');
        }

        $mulaiStr = SatuSehatFormat::waktu($mulai);
        $selesaiStr = $selesai !== null ? SatuSehatFormat::waktu($selesai) : null;
        $dipanggilStr = $dipanggil !== null ? SatuSehatFormat::waktu($dipanggil) : null;

        // Urutan waktu harus benar: kedatangan <= dipanggil <= selesai (jika selesai sudah ada).
        if ($selesaiStr !== null && Carbon::parse($mulaiStr)->gt(Carbon::parse($selesaiStr))) {
            throw new InvalidArgumentException('Waktu kedatangan melewati waktu selesai.');
        }
        if ($selesaiStr !== null && $dipanggilStr !== null && Carbon::parse($dipanggilStr)->gt(Carbon::parse($selesaiStr))) {
            throw new InvalidArgumentException('Waktu dipanggil melewati waktu selesai.');
        }
        if ($dipanggilStr !== null && Carbon::parse($dipanggilStr)->lt(Carbon::parse($mulaiStr))) {
            throw new InvalidArgumentException('Waktu dipanggil sebelum waktu kedatangan.');
        }

        $encounter = [
            'resourceType' => 'Encounter',
            'identifier' => [[
                'system' => "http://sys-ids.kemkes.go.id/encounter/{$orgId}",
                'value' => $localId,
            ]],
            'status' => $finished ? 'finished' : 'arrived',
            'class' => [
                'system' => SatuSehatFormat::SISTEM_KODE_ENCOUNTER_AMB,
                'code' => 'AMB',
                'display' => 'ambulatory',
            ],
            'serviceType' => ['coding' => [[
                'system' => 'http://snomed.info/sct',
                'code' => '419192003',
                'display' => 'Internal medicine',
            ]]],
            // Sengaja tanpa display: nama pasien tidak dikirim (lihat docblock).
            'subject' => ['reference' => "Patient/{$patientIhs}"],
            'participant' => [[
                'type' => [['coding' => [[
                    'system' => 'http://terminology.hl7.org/CodeSystem/v3-ParticipationType',
                    'code' => 'ATND',
                    'display' => 'attender',
                ]]]],
                'individual' => array_filter([
                    'reference' => "Practitioner/{$practitionerIhs}",
                    'display' => self::teksOpsional($d['practitioner_nama'] ?? null),
                ], fn ($v) => $v !== null),
            ]],
            'period' => array_filter([
                'start' => $mulaiStr,
                'end' => $selesaiStr,
            ], fn ($v) => $v !== null),
            'location' => [[
                'location' => array_filter([
                    'reference' => "Location/{$locationId}",
                    'display' => self::teksOpsional($d['location_nama'] ?? null),
                ], fn ($v) => $v !== null),
                'extension' => [self::kelasLayanan()],
            ]],
            'statusHistory' => $finished
                ? self::statusHistory($mulaiStr, $dipanggilStr, $selesaiStr)
                : [['status' => 'arrived', 'period' => ['start' => $mulaiStr]]],
            'serviceProvider' => ['reference' => "Organization/{$orgId}"],
            'extension' => self::extensionEncounter($d['healthcare_service_id'] ?? null),
        ];

        if ($finished) {
            $encounter['diagnosis'] = self::diagnosis($d['diagnosis']);
        }

        return $encounter;
    }

    /**
     * Tahap statusHistory. Kalau pasien tidak pernah dipanggil (waktu_panggil
     * kosong), tahap in-progress dilewati dan arrived langsung ke finished.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function statusHistory(string $mulai, ?string $dipanggil, string $selesai): array
    {
        if ($dipanggil === null) {
            return [
                ['status' => 'arrived', 'period' => ['start' => $mulai, 'end' => $selesai]],
                ['status' => 'finished', 'period' => ['start' => $selesai, 'end' => $selesai]],
            ];
        }

        return [
            ['status' => 'arrived', 'period' => ['start' => $mulai, 'end' => $dipanggil]],
            ['status' => 'in-progress', 'period' => ['start' => $dipanggil, 'end' => $selesai]],
            ['status' => 'finished', 'period' => ['start' => $selesai, 'end' => $selesai]],
        ];
    }

    /**
     * @param  array<int, array{condition_id: string, rank: int, nama?: ?string}>  $diagnosis
     * @return array<int, array<string, mixed>>
     */
    private static function diagnosis(array $diagnosis): array
    {
        $hasil = [];

        foreach ($diagnosis as $dx) {
            $conditionId = SatuSehatFormat::idValid($dx['condition_id'] ?? null, 'ID Condition');
            $rank = (int) ($dx['rank'] ?? 0);

            if ($rank < 1) {
                throw new InvalidArgumentException('Rank diagnosis harus mulai dari 1.');
            }

            $item = [
                'condition' => array_filter([
                    'reference' => "Condition/{$conditionId}",
                    'display' => self::teksOpsional($dx['nama'] ?? null),
                ], fn ($v) => $v !== null),
                'use' => ['coding' => [[
                    'system' => 'http://terminology.hl7.org/CodeSystem/diagnosis-role',
                    'code' => 'DD',
                    'display' => 'Discharge diagnosis',
                ]]],
                'rank' => $rank,
            ];

            $hasil[] = $item;
        }

        return $hasil;
    }

    /**
     * Kelas layanan rawat jalan, sesuai template Postman "Encounter - Kunjungan Baru".
     *
     * @return array<string, mixed>
     */
    private static function kelasLayanan(): array
    {
        return [
            'url' => 'https://fhir.kemkes.go.id/r4/StructureDefinition/ServiceClass',
            'extension' => [
                ['url' => 'value', 'valueCodeableConcept' => ['coding' => [[
                    'system' => 'http://terminology.kemkes.go.id/CodeSystem/locationServiceClass-Outpatient',
                    'code' => 'reguler',
                    'display' => 'Kelas Reguler',
                ]]]],
                ['url' => 'upgradeClassIndicator', 'valueCodeableConcept' => ['coding' => [[
                    'system' => 'http://terminology.kemkes.go.id/CodeSystem/locationUpgradeClass',
                    'code' => 'kelas-tetap',
                    'display' => 'Kelas Tetap Perawatan',
                ]]]],
            ],
        ];
    }

    /**
     * Extension level Encounter, sesuai template Postman. Nilai EncounterTo* mengikuti template
     * (returning/new). HealthcareService hanya dikirim kalau ID-nya sudah diisi.
     *
     * @return list<array<string, mixed>>
     */
    private static function extensionEncounter(?string $healthcareServiceId): array
    {
        $extension = [
            ['url' => 'https://fhir.kemkes.go.id/r4/StructureDefinition/EncounterToFacility', 'valueCode' => 'returning'],
            ['url' => 'https://fhir.kemkes.go.id/r4/StructureDefinition/EncounterToSpecialty', 'valueCode' => 'new'],
            ['url' => 'https://fhir.kemkes.go.id/r4/StructureDefinition/EncounterToEpisode', 'valueCode' => 'new'],
        ];

        $hs = trim((string) $healthcareServiceId);
        if ($hs !== '') {
            $extension[] = [
                'url' => 'https://fhir.kemkes.go.id/r4/StructureDefinition/HealthcareService',
                'valueReference' => ['reference' => "HealthcareService/{$hs}"],
            ];
        }

        return $extension;
    }

    private static function teksOpsional(?string $teks): ?string
    {
        $teks = trim((string) $teks);

        return $teks === '' ? null : $teks;
    }
}

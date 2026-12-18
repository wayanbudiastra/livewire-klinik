<?php

namespace App\Services\SatuSehat;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Susun array FHIR Encounter untuk SATUSEHAT -- TANPA HTTP, TANPA database
 * (prd/pengiriman_data_satusehat.md §4.2, §4.3).
 *
 * Hanya Mode B (keputusan 17 Des 2026): Encounter dikirim sekali saat
 * pemeriksaan selesai, langsung dengan status `finished` dan statusHistory
 * lengkap. Mode A (arrived/in-progress real-time) belum dibuat.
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
        $orgId = SatuSehatFormat::idValid($d['org_id'] ?? null, 'Organization ID');
        $orgKode = SatuSehatFormat::kodeOrganisasi($d['org_code'] ?? null);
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

        if ($mulai === null || $selesai === null) {
            throw new InvalidArgumentException('Waktu kedatangan dan waktu selesai wajib diisi.');
        }

        $mulaiStr = SatuSehatFormat::waktu($mulai);
        $selesaiStr = SatuSehatFormat::waktu($selesai);
        $dipanggilStr = $dipanggil !== null ? SatuSehatFormat::waktu($dipanggil) : null;

        // Urutan waktu harus benar: kedatangan <= dipanggil <= selesai.
        if (Carbon::parse($mulaiStr)->gt(Carbon::parse($selesaiStr))) {
            throw new InvalidArgumentException('Waktu kedatangan melewati waktu selesai.');
        }
        if ($dipanggilStr !== null && Carbon::parse($dipanggilStr)->gt(Carbon::parse($selesaiStr))) {
            throw new InvalidArgumentException('Waktu dipanggil melewati waktu selesai.');
        }
        if ($dipanggilStr !== null && Carbon::parse($dipanggilStr)->lt(Carbon::parse($mulaiStr))) {
            throw new InvalidArgumentException('Waktu dipanggil sebelum waktu kedatangan.');
        }

        $encounter = [
            'resourceType' => 'Encounter',
            'identifier' => [[
                'system' => "http://sys-ids.kemkes.go.id/encounter/{$orgKode}",
                'value' => $localId,
            ]],
            'status' => 'finished',
            'class' => [
                'system' => SatuSehatFormat::SISTEM_KODE_ENCOUNTER_AMB,
                'code' => 'AMB',
                'display' => 'ambulatory',
            ],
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
            'period' => [
                'start' => $mulaiStr,
                'end' => $selesaiStr,
            ],
            'location' => [[
                'location' => array_filter([
                    'reference' => "Location/{$locationId}",
                    'display' => self::teksOpsional($d['location_nama'] ?? null),
                ], fn ($v) => $v !== null),
            ]],
            'statusHistory' => self::statusHistory($mulaiStr, $dipanggilStr, $selesaiStr),
            'serviceProvider' => ['reference' => "Organization/{$orgId}"],
        ];

        if (! empty($d['diagnosis'])) {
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

    private static function teksOpsional(?string $teks): ?string
    {
        $teks = trim((string) $teks);

        return $teks === '' ? null : $teks;
    }
}

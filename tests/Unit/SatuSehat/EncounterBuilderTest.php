<?php

namespace Tests\Unit\SatuSehat;

use App\Services\SatuSehat\EncounterBuilder;
use Carbon\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Tahap 2 -- EncounterBuilder (Mode B, status finished). Murni tanpa HTTP
 * dan database (prd/pengiriman_data_satusehat.md §4.2, §5 tahap 2).
 */
class EncounterBuilderTest extends TestCase
{
    private const ORG = '11111111-2222-3333-4444-555555555555';

    private const KODE = '10000005';

    /** Data dasar yang valid; tiap test menimpa field yang diuji. */
    private function dataValid(array $override = []): array
    {
        return array_merge([
            'org_id' => self::ORG,
            'org_code' => self::KODE,
            'local_id' => 'KJN-101',
            'patient_ihs' => 'P00933565390',
            'practitioner_ihs' => 'N10000001',
            'practitioner_nama' => 'dr. Contoh Dokter',
            'location_id' => '5000001',
            'location_nama' => 'Poli Umum',
            // 08:00 WITA = 00:00 UTC
            'mulai' => Carbon::parse('2026-12-17 00:00:00', 'UTC'),
            'dipanggil' => Carbon::parse('2026-12-17 00:10:00', 'UTC'),
            'selesai' => Carbon::parse('2026-12-17 00:30:00', 'UTC'),
        ], $override);
    }

    /** Diagnosa minimal untuk Encounter finished (SATUSEHAT 10457). */
    private function dx(): array
    {
        return [['condition_id' => 'C-1', 'rank' => 1]];
    }

    public function test_struktur_dasar_encounter_finished_dengan_identifier_organisasi(): void
    {
        $enc = EncounterBuilder::build($this->dataValid(['diagnosis' => $this->dx()]));

        $this->assertSame('Encounter', $enc['resourceType']);
        $this->assertSame('finished', $enc['status']);
        // Identifier dan serviceProvider memakai Organization ID yang sama (sesuai template Postman).
        $this->assertSame('http://sys-ids.kemkes.go.id/encounter/'.self::ORG, $enc['identifier'][0]['system']);
        $this->assertSame('Organization/'.self::ORG, $enc['serviceProvider']['reference']);
        $this->assertSame('KJN-101', $enc['identifier'][0]['value']);
        $this->assertSame('AMB', $enc['class']['code']);
        $this->assertSame('Organization/'.self::ORG, $enc['serviceProvider']['reference']);
    }

    public function test_waktu_selalu_dikirim_dengan_offset_wita_plus_08(): void
    {
        $enc = EncounterBuilder::build($this->dataValid());

        // Input UTC 00:00 harus keluar sebagai 08:00 WITA.
        $this->assertSame('2026-12-17T08:00:00+08:00', $enc['period']['start']);
        $this->assertSame('2026-12-17T08:30:00+08:00', $enc['period']['end']);
    }

    public function test_status_history_lengkap_tiga_tahap_saat_pasien_pernah_dipanggil(): void
    {
        $enc = EncounterBuilder::build($this->dataValid(['diagnosis' => $this->dx()]));

        $this->assertCount(3, $enc['statusHistory']);
        $this->assertSame('arrived', $enc['statusHistory'][0]['status']);
        $this->assertSame('2026-12-17T08:00:00+08:00', $enc['statusHistory'][0]['period']['start']);
        $this->assertSame('2026-12-17T08:10:00+08:00', $enc['statusHistory'][0]['period']['end']);

        $this->assertSame('in-progress', $enc['statusHistory'][1]['status']);
        $this->assertSame('2026-12-17T08:10:00+08:00', $enc['statusHistory'][1]['period']['start']);
        $this->assertSame('2026-12-17T08:30:00+08:00', $enc['statusHistory'][1]['period']['end']);

        $this->assertSame('finished', $enc['statusHistory'][2]['status']);
        $this->assertSame('2026-12-17T08:30:00+08:00', $enc['statusHistory'][2]['period']['start']);
    }

    public function test_status_history_dilewati_in_progress_jika_belum_pernah_dipanggil(): void
    {
        $enc = EncounterBuilder::build($this->dataValid(['dipanggil' => null, 'diagnosis' => $this->dx()]));

        $this->assertCount(2, $enc['statusHistory']);
        $this->assertSame(['arrived', 'finished'], array_column($enc['statusHistory'], 'status'));
        $this->assertSame('2026-12-17T08:30:00+08:00', $enc['statusHistory'][0]['period']['end']);
    }

    public function test_subject_hanya_referensi_ihs_tanpa_nama_pasien(): void
    {
        $enc = EncounterBuilder::build($this->dataValid());

        $this->assertSame(['reference' => 'Patient/P00933565390'], $enc['subject']);
    }

    public function test_display_nakes_dan_poli_hanya_dikirim_jika_ada(): void
    {
        $lengkap = EncounterBuilder::build($this->dataValid());
        $this->assertSame('dr. Contoh Dokter', $lengkap['participant'][0]['individual']['display']);
        $this->assertSame('Poli Umum', $lengkap['location'][0]['location']['display']);

        $tanpaNama = EncounterBuilder::build($this->dataValid([
            'practitioner_nama' => null, 'location_nama' => '',
        ]));
        $this->assertArrayNotHasKey('display', $tanpaNama['participant'][0]['individual']);
        $this->assertArrayNotHasKey('display', $tanpaNama['location'][0]['location']);
    }

    public function test_diagnosis_ditambahkan_dengan_peran_dd_dan_rank_jika_diberikan(): void
    {
        $enc = EncounterBuilder::build($this->dataValid([
            'diagnosis' => [
                ['condition_id' => 'C-1', 'rank' => 1, 'nama' => 'Acute upper respiratory infection'],
                ['condition_id' => 'C-2', 'rank' => 2],
            ],
        ]));

        $this->assertCount(2, $enc['diagnosis']);
        $this->assertSame('Condition/C-1', $enc['diagnosis'][0]['condition']['reference']);
        $this->assertSame('DD', $enc['diagnosis'][0]['use']['coding'][0]['code']);
        $this->assertSame(1, $enc['diagnosis'][0]['rank']);
        $this->assertSame(2, $enc['diagnosis'][1]['rank']);
        $this->assertArrayNotHasKey('display', $enc['diagnosis'][1]['condition']);
    }

    public function test_tanpa_diagnosis_encounter_dikirim_arrived_tanpa_diagnosis_dan_tanpa_selesai(): void
    {
        // POST awal Encounter berstatus arrived. Diagnosis dan finished dikirim lewat PUT
        // setelah Condition punya ID (koreksi 21 Des 2026: finished tanpa diagnosis ditolak).
        $enc = EncounterBuilder::build($this->dataValid(['selesai' => null]));

        $this->assertSame('arrived', $enc['status']);
        $this->assertArrayNotHasKey('diagnosis', $enc);
        $this->assertArrayNotHasKey('end', $enc['period']);
        $this->assertSame(['arrived'], array_column($enc['statusHistory'], 'status'));
    }

    public function test_menolak_organisasi_yang_tidak_valid(): void
    {
        $this->expectException(InvalidArgumentException::class);

        EncounterBuilder::build($this->dataValid(['org_id' => 'ORG ID DENGAN SPASI']));
    }

    public function test_memuat_field_template_postman_service_type_kelas_dan_extension(): void
    {
        $enc = EncounterBuilder::build($this->dataValid());

        $this->assertSame('419192003', $enc['serviceType']['coding'][0]['code']);
        $this->assertSame('reguler', $enc['location'][0]['extension'][0]['extension'][0]['valueCodeableConcept']['coding'][0]['code']);
        $this->assertSame('kelas-tetap', $enc['location'][0]['extension'][0]['extension'][1]['valueCodeableConcept']['coding'][0]['code']);

        $urls = array_column($enc['extension'], 'url');
        $this->assertContains('https://fhir.kemkes.go.id/r4/StructureDefinition/EncounterToFacility', $urls);
        $this->assertContains('https://fhir.kemkes.go.id/r4/StructureDefinition/EncounterToSpecialty', $urls);
        $this->assertContains('https://fhir.kemkes.go.id/r4/StructureDefinition/EncounterToEpisode', $urls);
        // HealthcareService belum dikonfigurasi, jadi extension-nya belum dikirim.
        $this->assertNotContains('https://fhir.kemkes.go.id/r4/StructureDefinition/HealthcareService', $urls);
    }

    public function test_extension_healthcare_service_dikirim_jika_id_diisi(): void
    {
        $enc = EncounterBuilder::build($this->dataValid(['healthcare_service_id' => 'HS-123']));

        $hs = collect($enc['extension'])->firstWhere('url', 'https://fhir.kemkes.go.id/r4/StructureDefinition/HealthcareService');
        $this->assertSame('HealthcareService/HS-123', $hs['valueReference']['reference']);
    }

    public function test_menolak_ihs_pasien_kosong(): void
    {
        $this->expectException(InvalidArgumentException::class);

        EncounterBuilder::build($this->dataValid(['patient_ihs' => '']));
    }

    public function test_menolak_selesai_sebelum_kedatangan(): void
    {
        $this->expectException(InvalidArgumentException::class);

        EncounterBuilder::build($this->dataValid([
            'mulai' => Carbon::parse('2026-12-17 01:00:00', 'UTC'),
            'selesai' => Carbon::parse('2026-12-17 00:30:00', 'UTC'),
        ]));
    }

    public function test_menolak_dipanggil_sebelum_kedatangan(): void
    {
        $this->expectException(InvalidArgumentException::class);

        EncounterBuilder::build($this->dataValid([
            'dipanggil' => Carbon::parse('2026-12-16 23:00:00', 'UTC'),
        ]));
    }

    public function test_menolak_rank_diagnosis_nol(): void
    {
        $this->expectException(InvalidArgumentException::class);

        EncounterBuilder::build($this->dataValid([
            'diagnosis' => [['condition_id' => 'C-1', 'rank' => 0]],
        ]));
    }

    public function test_menolak_waktu_selesai_kosong_untuk_encounter_finished(): void
    {
        $this->expectException(InvalidArgumentException::class);

        EncounterBuilder::build($this->dataValid(['selesai' => null, 'diagnosis' => $this->dx()]));
    }
}

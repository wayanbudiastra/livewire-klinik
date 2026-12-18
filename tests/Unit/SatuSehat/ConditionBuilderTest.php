<?php

namespace Tests\Unit\SatuSehat;

use App\Services\SatuSehat\ConditionBuilder;
use App\Services\SatuSehat\SatuSehatFormat;
use Carbon\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Tahap 2 -- ConditionBuilder (satu diagnosa ICD-10 per payload). Murni tanpa
 * HTTP dan database (prd/pengiriman_data_satusehat.md §4.2, §5 tahap 2).
 */
class ConditionBuilderTest extends TestCase
{
    private const ORG = '11111111-2222-3333-4444-555555555555';

    private const KODE = '10000005';

    private function dataValid(array $override = []): array
    {
        return array_merge([
            'org_id' => self::ORG,
            'org_code' => self::KODE,
            'local_id' => 'DX-9001',
            'patient_ihs' => 'P00933565390',
            'encounter_id' => 'E-7788',
            'kode' => 'J06.9',
            'nama' => 'Acute upper respiratory infection, unspecified',
            // 08:20 WITA = 00:20 UTC
            'dicatat' => Carbon::parse('2026-12-17 00:20:00', 'UTC'),
        ], $override);
    }

    public function test_struktur_condition_sesuai_dokumen_persiapan(): void
    {
        $cond = ConditionBuilder::build($this->dataValid());

        $this->assertSame('Condition', $cond['resourceType']);
        $this->assertSame('http://sys-ids.kemkes.go.id/condition/'.self::KODE, $cond['identifier'][0]['system']);
        $this->assertSame('DX-9001', $cond['identifier'][0]['value']);
        $this->assertSame('active', $cond['clinicalStatus']['coding'][0]['code']);
        $this->assertSame('encounter-diagnosis', $cond['category'][0]['coding'][0]['code']);
        $this->assertSame('Patient/P00933565390', $cond['subject']['reference']);
        $this->assertSame('Encounter/E-7788', $cond['encounter']['reference']);
    }

    public function test_kode_icd10_memakai_sistem_who_dengan_titik(): void
    {
        $cond = ConditionBuilder::build($this->dataValid());

        $this->assertSame('http://hl7.org/fhir/sid/icd-10', $cond['code']['coding'][0]['system']);
        $this->assertSame('J06.9', $cond['code']['coding'][0]['code']);
        $this->assertSame('Acute upper respiratory infection, unspecified', $cond['code']['coding'][0]['display']);
    }

    public function test_display_dihilangkan_jika_nama_tidak_ada(): void
    {
        // Data lokal masih belum punya nama_en, jadi display sering kosong.
        $cond = ConditionBuilder::build($this->dataValid(['nama' => null]));

        $this->assertArrayNotHasKey('display', $cond['code']['coding'][0]);
        $this->assertSame('J06.9', $cond['code']['coding'][0]['code']);
    }

    public function test_onset_dan_recorded_date_memakai_offset_wita(): void
    {
        $cond = ConditionBuilder::build($this->dataValid());

        $this->assertSame('2026-12-17T08:20:00+08:00', $cond['onsetDateTime']);
        $this->assertSame('2026-12-17T08:20:00+08:00', $cond['recordedDate']);
    }

    public function test_kode_kategori_tanpa_titik_tetap_diterima(): void
    {
        // 13 kode di master lokal tidak punya subkode (contoh: A90).
        $cond = ConditionBuilder::build($this->dataValid(['kode' => 'A90']));

        $this->assertSame('A90', $cond['code']['coding'][0]['code']);
    }

    public function test_kode_huruf_kecil_dinormalisasi_ke_huruf_besar(): void
    {
        $cond = ConditionBuilder::build($this->dataValid(['kode' => 'j06.9']));

        $this->assertSame('J06.9', $cond['code']['coding'][0]['code']);
    }

    public function test_menolak_kode_icd10_yang_tidak_berbentuk_icd10(): void
    {
        foreach (['', '12345', 'J', 'J06.', 'hello world'] as $kode) {
            try {
                ConditionBuilder::build($this->dataValid(['kode' => $kode]));
                $this->fail("Kode \"{$kode}\" seharusnya ditolak");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_menolak_encounter_id_kosong(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ConditionBuilder::build($this->dataValid(['encounter_id' => '']));
    }

    public function test_menolak_waktu_dicatat_kosong(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ConditionBuilder::build($this->dataValid(['dicatat' => null]));
    }

    public function test_objek_tanggal_membawa_zonanya_sendiri_dan_string_dianggap_wita(): void
    {
        // Objek UTC 00:20 = 08:20 WITA.
        $dariObjek = SatuSehatFormat::waktu(Carbon::parse('2026-12-17 00:20:00', 'UTC'));
        $this->assertSame('2026-12-17T08:20:00+08:00', $dariObjek);

        // String tanpa offset dibaca sebagai WITA, jadi 08:20 tetap 08:20.
        $dariString = SatuSehatFormat::waktu('2026-12-17 08:20:00');
        $this->assertSame('2026-12-17T08:20:00+08:00', $dariString);
    }
}

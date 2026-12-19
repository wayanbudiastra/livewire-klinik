<?php

namespace Tests\Unit\SatuSehat;

use App\Services\SatuSehat\ObservationBuilder;
use Carbon\Carbon;
use InvalidArgumentException;
use Tests\TestCase;

class ObservationBuilderTest extends TestCase
{
    private function dataValid(array $override = []): array
    {
        return array_merge([
            'parameter' => 'td_sistolik',
            'nilai' => 133,
            'patient_ihs' => 'P00933565390',
            'encounter_id' => 'ENC-1',
            'performer_ihs' => 'N10000001',
            // 19 Des 2026 08:20 WITA = 00:20 UTC
            'waktu' => Carbon::parse('2026-12-19 08:20:00', 'Asia/Makassar'),
        ], $override);
    }

    public function test_td_sistolik_memakai_kode_loinc_dan_satuan_dari_dokumentasi(): void
    {
        $obs = ObservationBuilder::build($this->dataValid());

        $this->assertSame('Observation', $obs['resourceType']);
        $this->assertSame('final', $obs['status']);
        $this->assertSame('vital-signs', $obs['category'][0]['coding'][0]['code']);
        $this->assertSame('8480-6', $obs['code']['coding'][0]['code']);
        $this->assertSame(133, $obs['valueQuantity']['value']);
        $this->assertSame('mm[Hg]', $obs['valueQuantity']['unit']);
        $this->assertSame('mm[Hg]', $obs['valueQuantity']['code']);
    }

    public function test_setiap_parameter_tahap_1_punya_kode_loinc_yang_benar(): void
    {
        $harapan = [
            'td_sistolik' => '8480-6', 'td_diastolik' => '8462-4', 'suhu' => '8310-5',
            'nadi' => '8867-4', 'pernapasan' => '9279-1', 'berat_badan' => '29463-7', 'tinggi_badan' => '8302-2',
        ];

        foreach ($harapan as $parameter => $loinc) {
            $obs = ObservationBuilder::build($this->dataValid(['parameter' => $parameter, 'nilai' => 1]));
            $this->assertSame($loinc, $obs['code']['coding'][0]['code'], $parameter);
        }
    }

    public function test_suhu_dibulatkan_satu_desimal_dan_memakai_satuan_celsius(): void
    {
        $obs = ObservationBuilder::build($this->dataValid(['parameter' => 'suhu', 'nilai' => '38.84']));

        $this->assertSame(38.8, $obs['valueQuantity']['value']);
        $this->assertSame('Cel', $obs['valueQuantity']['unit']);
    }

    public function test_tinggi_badan_tidak_dibulatkan_ke_bilangan_bulat(): void
    {
        $obs = ObservationBuilder::build($this->dataValid(['parameter' => 'tinggi_badan', 'nilai' => 145.5]));

        $this->assertSame(145.5, $obs['valueQuantity']['value']);
        $this->assertSame('cm', $obs['valueQuantity']['unit']);
    }

    public function test_pernapasan_memakai_satuan_sesuai_dokumentasi(): void
    {
        $obs = ObservationBuilder::build($this->dataValid(['parameter' => 'pernapasan', 'nilai' => 22]));

        $this->assertSame('breaths/min', $obs['valueQuantity']['unit']);
        $this->assertSame('/min', $obs['valueQuantity']['code']);
    }

    public function test_waktu_memakai_offset_wita_dari_waktu_finalisasi(): void
    {
        $obs = ObservationBuilder::build($this->dataValid());

        $this->assertSame('2026-12-19T08:20:00+08:00', $obs['effectiveDateTime']);
        $this->assertSame($obs['effectiveDateTime'], $obs['issued']);
    }

    public function test_referensi_patient_encounter_dan_performer_terisi(): void
    {
        $obs = ObservationBuilder::build($this->dataValid());

        $this->assertSame('Patient/P00933565390', $obs['subject']['reference']);
        $this->assertSame('Encounter/ENC-1', $obs['encounter']['reference']);
        $this->assertSame('Practitioner/N10000001', $obs['performer'][0]['reference']);
    }

    public function test_nama_pasien_tidak_ikut_dikirim(): void
    {
        $obs = ObservationBuilder::build($this->dataValid());

        $this->assertArrayNotHasKey('display', $obs['subject']);
    }

    public function test_menolak_parameter_yang_belum_ada_di_tahap_1(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ObservationBuilder::build($this->dataValid(['parameter' => 'spo2']));
    }

    public function test_menolak_nilai_yang_bukan_angka(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ObservationBuilder::build($this->dataValid(['nilai' => 'tinggi']));
    }

    public function test_menolak_encounter_tanpa_id(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ObservationBuilder::build($this->dataValid(['encounter_id' => '']));
    }
}

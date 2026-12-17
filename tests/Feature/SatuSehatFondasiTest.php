<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\SatuSehatCondition;
use App\Models\SatuSehatId;
use App\Models\SatuSehatLog;
use App\Models\SoapNote;
use App\Models\User;
use App\Services\KunjunganService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Tahap 1 (fondasi data) pengiriman SATUSEHAT -- lihat
 * prd/pengiriman_data_satusehat.md §4.1, §4.6.
 *
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class SatuSehatFondasiTest extends TestCase
{
    use DatabaseTransactions;

    private function buatKunjungan(bool $soapFinal = true): Kunjungan
    {
        $dokterUser = User::create([
            'nama' => 'Dr. Fondasi '.uniqid(), 'email' => 'dokter-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $dokterUser->assignRole('dokter');
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);

        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(), 'nama' => 'Pasien Fondasi', 'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'alamat' => 'Jl. Test', 'telepon' => '08123',
        ]);

        $kunjungan = Kunjungan::create([
            'nomor_antrean' => 'A-'.uniqid(), 'pasien_id' => $pasien->id, 'dokter_id' => $dokter->id,
            'status' => 'dalam_pemeriksaan', 'tanggal' => now(),
        ]);

        SoapNote::create([
            'kunjungan_id' => $kunjungan->id,
            'icd_codes' => [['kode' => 'A09', 'nama' => 'Diarrhoea', 'is_primary' => true]],
            'is_final' => $soapFinal,
        ]);

        $this->actingAs($dokterUser);

        return $kunjungan;
    }

    // ── satusehat_ids: ID per environment ────────────────────────

    public function test_satusehat_ids_menolak_duplikat_entitas_di_environment_yang_sama(): void
    {
        SatuSehatId::create([
            'entity_type' => SatuSehatId::ENTITY_PASIEN, 'entity_id' => 1,
            'environment' => 'sandbox', 'remote_id' => 'SBX-1', 'status' => 'ditemukan',
        ]);

        $this->expectException(QueryException::class);

        SatuSehatId::create([
            'entity_type' => SatuSehatId::ENTITY_PASIEN, 'entity_id' => 1,
            'environment' => 'sandbox', 'remote_id' => 'SBX-2', 'status' => 'ditemukan',
        ]);
    }

    public function test_satusehat_ids_boleh_satu_entitas_punya_id_di_sandbox_dan_production(): void
    {
        SatuSehatId::create([
            'entity_type' => SatuSehatId::ENTITY_PASIEN, 'entity_id' => 7,
            'environment' => 'sandbox', 'remote_id' => 'SBX-7', 'status' => 'ditemukan',
        ]);
        SatuSehatId::create([
            'entity_type' => SatuSehatId::ENTITY_PASIEN, 'entity_id' => 7,
            'environment' => 'production', 'remote_id' => 'PRD-7', 'status' => 'ditemukan',
        ]);

        $this->assertSame('SBX-7', SatuSehatId::untuk(SatuSehatId::ENTITY_PASIEN, 7, 'sandbox')->remote_id);
        $this->assertSame('PRD-7', SatuSehatId::untuk(SatuSehatId::ENTITY_PASIEN, 7, 'production')->remote_id);
    }

    public function test_untuk_mengembalikan_null_jika_belum_ada_di_environment_itu(): void
    {
        SatuSehatId::create([
            'entity_type' => SatuSehatId::ENTITY_DOKTER, 'entity_id' => 3,
            'environment' => 'sandbox', 'remote_id' => 'SBX-D3', 'status' => 'ditemukan',
        ]);

        // ID sandbox tidak boleh terbaca sebagai ID production.
        $this->assertNull(SatuSehatId::untuk(SatuSehatId::ENTITY_DOKTER, 3, 'production'));
    }

    // ── satusehat_conditions & satusehat_logs ────────────────────

    public function test_tabel_condition_dan_log_punya_kolom_yang_dibutuhkan(): void
    {
        foreach (['kunjungan_id', 'soap_note_id', 'environment', 'kode_icd10', 'is_primary', 'rank', 'remote_id', 'status', 'dikirim_pada'] as $kolom) {
            $this->assertTrue(Schema::hasColumn('satusehat_conditions', $kolom), "satusehat_conditions.{$kolom} hilang");
        }
        foreach (['environment', 'resource_type', 'local_type', 'local_id', 'method', 'endpoint', 'request_ringkas', 'response_code', 'response_ringkas', 'attempt'] as $kolom) {
            $this->assertTrue(Schema::hasColumn('satusehat_logs', $kolom), "satusehat_logs.{$kolom} hilang");
        }
    }

    public function test_condition_tidak_bisa_hilang_karena_hapus_kunjungan(): void
    {
        $kunjungan = $this->buatKunjungan();
        SatuSehatCondition::create([
            'kunjungan_id' => $kunjungan->id, 'environment' => 'sandbox',
            'kode_icd10' => 'A09', 'is_primary' => true, 'rank' => 1, 'status' => 'pending',
        ]);

        // Dokumen medis tidak di-hard-delete: FK restrictOnDelete.
        $this->expectException(QueryException::class);
        $kunjungan->delete();
    }

    public function test_log_bisa_dicatat_tanpa_updated_at(): void
    {
        $log = SatuSehatLog::create([
            'environment' => 'sandbox', 'resource_type' => 'Encounter', 'local_type' => 'kunjungan',
            'local_id' => 1, 'method' => 'POST', 'endpoint' => '/Encounter',
            'request_ringkas' => ['status' => 'finished'], 'response_code' => 201, 'attempt' => 1,
        ]);

        $this->assertNotNull($log->fresh()->created_at);
        $this->assertNull($log->fresh()->getAttribute('updated_at'));
    }

    // ── kunjungan.completed_at ───────────────────────────────────

    public function test_selesai_pemeriksaan_mengisi_completed_at(): void
    {
        $kunjungan = $this->buatKunjungan(soapFinal: true);
        $this->assertNull($kunjungan->completed_at);

        app(KunjunganService::class)->selesaiPemeriksaan($kunjungan->id);

        $kunjungan->refresh();
        $this->assertSame('selesai', $kunjungan->status);
        $this->assertNotNull($kunjungan->completed_at);
    }

    public function test_selesai_pemeriksaan_yang_ditolak_tidak_mengisi_completed_at(): void
    {
        $kunjungan = $this->buatKunjungan(soapFinal: false);

        try {
            app(KunjunganService::class)->selesaiPemeriksaan($kunjungan->id);
            $this->fail('Seharusnya ditolak karena SOAP belum final');
        } catch (ValidationException) {
            // diharapkan
        }

        $this->assertNull($kunjungan->fresh()->completed_at);
    }

    // ── permission satusehat.kirim ───────────────────────────────

    public function test_permission_satusehat_kirim_hanya_untuk_admin(): void
    {
        $this->assertTrue(Role::findByName('admin')->hasPermissionTo('satusehat.kirim'));
        $this->assertFalse(Role::findByName('dokter')->hasPermissionTo('satusehat.kirim'));
        $this->assertFalse(Role::findByName('perawat')->hasPermissionTo('satusehat.kirim'));
        $this->assertFalse(Role::findByName('kasir')->hasPermissionTo('satusehat.kirim'));
    }
}

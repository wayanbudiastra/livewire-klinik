<?php

namespace Tests\Feature;

use App\Models\AsesmenPerawat;
use App\Models\ConfigSatuSehat;
use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Perawat;
use App\Models\Poli;
use App\Models\SatuSehatId;
use App\Models\User;
use App\Services\SatuSehat\Paket\ConditionResource;
use App\Services\SatuSehat\Paket\EncounterResource;
use App\Services\SatuSehat\Paket\KekuranganData;
use App\Services\SatuSehat\Paket\ObservationResource;
use App\Services\SatuSehat\Paket\PaketResourceRegistry;
use App\Services\SatuSehat\Paket\ResourceSatuSehat;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Tahap 2 paket pengiriman: registri resource dan adapter Encounter serta Observation.
 * Tidak ada HTTP. Yang diuji adalah pembangunan item dan kekurangan data.
 */
class PaketResourceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        ConfigSatuSehat::query()->delete();
        $cfg = new ConfigSatuSehat;
        $cfg->id = 1;
        $cfg->is_active = true;
        $cfg->environment = 'sandbox';
        $cfg->organization_id_sandbox = '11111111-2222-3333-4444-555555555555';
        $cfg->sandbox_client_id = 'client-id-uji';
        $cfg->sandbox_client_secret = 'client-secret-uji';
        $cfg->save();
        ConfigSatuSehat::clearCache();
    }

    private function kunjungan(bool $denganIhs): Kunjungan
    {
        $dokterUser = User::create([
            'nama' => 'Dr. Uji '.uniqid(), 'email' => 'dokter-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);
        $poli = Poli::create(['nama' => 'Poli Umum', 'kode' => 'PU-'.uniqid(), 'is_active' => true]);
        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(), 'nama' => 'Pasien Uji', 'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'alamat' => 'Jl. Uji', 'telepon' => '08123',
        ]);
        $kunjungan = Kunjungan::create([
            'nomor_antrean' => 'A-'.uniqid(), 'pasien_id' => $pasien->id, 'dokter_id' => $dokter->id,
            'poli_id' => $poli->id, 'status' => 'selesai', 'tanggal' => Carbon::parse('2026-12-19 00:00:00', 'UTC'),
            'waktu_panggil' => Carbon::parse('2026-12-19 00:10:00', 'UTC'),
            'completed_at' => Carbon::parse('2026-12-19 00:30:00', 'UTC'),
        ]);

        if ($denganIhs) {
            SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_PASIEN, 'entity_id' => $pasien->id, 'environment' => 'sandbox', 'remote_id' => 'P00000000001', 'status' => 'ditemukan']);
            SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_DOKTER, 'entity_id' => $dokter->id, 'environment' => 'sandbox', 'remote_id' => 'N10000001', 'status' => 'ditemukan']);
        }

        return $kunjungan;
    }

    public function test_registri_mengurutkan_encounter_sebelum_observation(): void
    {
        $semua = app(PaketResourceRegistry::class)->semua();

        $this->assertInstanceOf(EncounterResource::class, $semua[0]);
        $this->assertInstanceOf(ConditionResource::class, $semua[1]);
        $this->assertInstanceOf(ObservationResource::class, $semua[2]);
        $this->assertSame(['encounter', 'condition', 'observation'], array_map(fn (ResourceSatuSehat $r) => $r->tipe(), $semua));
    }

    public function test_encounter_menolak_jika_prasyarat_belum_terpenuhi(): void
    {
        $kunjungan = $this->kunjungan(denganIhs: false);

        $this->expectException(KekuranganData::class);
        app(EncounterResource::class)->bangun($kunjungan, 'sandbox');
    }

    public function test_observation_menolak_jika_asesmen_belum_final(): void
    {
        $kunjungan = $this->kunjungan(denganIhs: true);
        AsesmenPerawat::create(['kunjungan_id' => $kunjungan->id, 'nadi' => 80, 'is_final' => false]);

        $this->expectException(KekuranganData::class);
        app(ObservationResource::class)->bangun($kunjungan, 'sandbox');
    }

    public function test_observation_membangun_item_per_parameter_dengan_placeholder_encounter(): void
    {
        $kunjungan = $this->kunjungan(denganIhs: true);
        $perawatUser = User::create([
            'nama' => 'Ns Uji', 'email' => 'perawat-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $perawat = Perawat::create([
            'user_id' => $perawatUser->id,
            'nip' => str_pad((string) random_int(1, 999999999999999999), 18, '0', STR_PAD_LEFT),
            'nik' => str_pad((string) random_int(1, 9999999999999999), 16, '0', STR_PAD_LEFT),
        ]);
        SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_PERAWAT, 'entity_id' => $perawat->id, 'environment' => 'sandbox', 'remote_id' => 'N20000002', 'status' => 'ditemukan']);

        AsesmenPerawat::create([
            'kunjungan_id' => $kunjungan->id, 'perawat_id' => $perawat->id,
            'tekanan_sistolik' => 120, 'tekanan_diastolik' => 80, 'nadi' => 80,
            'is_final' => true, 'finalized_at' => Carbon::parse('2026-12-19 00:25:00', 'UTC'),
        ]);

        $item = app(ObservationResource::class)->bangun($kunjungan, 'sandbox');

        $this->assertCount(3, $item);
        $this->assertSame('OBS-td_sistolik-'.$kunjungan->id, $item[0]['kunci_lokal']);
        $this->assertSame('Encounter/'.ResourceSatuSehat::PLACEHOLDER_ENCOUNTER, $item[0]['payload']['encounter']['reference']);
        $this->assertSame('Patient/P00000000001', $item[0]['payload']['subject']['reference']);
    }
}

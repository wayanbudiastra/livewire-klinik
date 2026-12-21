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
use App\Models\SatuSehatPaket;
use App\Models\SatuSehatPaketItem;
use App\Models\SoapNote;
use App\Models\User;
use App\Services\SatuSehat\Paket\PaketBuilder;
use App\Services\SatuSehat\Paket\PaketKirimService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Tahap 3 (pembangun paket) dan tahap 4 (pengirim paket). Semua HTTP dipalsukan.
 */
class PaketPengirimanTest extends TestCase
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
        $cfg->organization_code_sandbox = '10000005';
        $cfg->sandbox_client_id = 'client-id-uji';
        $cfg->sandbox_client_secret = 'client-secret-uji';
        $cfg->save();
        ConfigSatuSehat::clearCache();
    }

    /** Pasien, dokter, perawat, poli, kunjungan selesai, asesmen final. IHS lengkap kecuali bila dinonaktifkan. */
    private function kunjungan(bool $denganIhsPasien = true): Kunjungan
    {
        $dokterUser = User::create([
            'nama' => 'Dr. Uji '.uniqid(), 'email' => 'dokter-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);

        $perawatUser = User::create([
            'nama' => 'Ns Uji '.uniqid(), 'email' => 'perawat-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $perawat = Perawat::create([
            'user_id' => $perawatUser->id,
            'nip' => str_pad((string) random_int(1, 999999999999999999), 18, '0', STR_PAD_LEFT),
            'nik' => str_pad((string) random_int(1, 9999999999999999), 16, '0', STR_PAD_LEFT),
        ]);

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

        if ($denganIhsPasien) {
            SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_PASIEN, 'entity_id' => $pasien->id, 'environment' => 'sandbox', 'remote_id' => 'P00000000001', 'status' => 'ditemukan']);
        }
        SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_DOKTER, 'entity_id' => $dokter->id, 'environment' => 'sandbox', 'remote_id' => 'N10000001', 'status' => 'ditemukan']);
        SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_PERAWAT, 'entity_id' => $perawat->id, 'environment' => 'sandbox', 'remote_id' => 'N20000002', 'status' => 'ditemukan']);
        SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_POLI, 'entity_id' => $poli->id, 'environment' => 'sandbox', 'remote_id' => '5000001', 'status' => 'ditemukan']);

        AsesmenPerawat::create([
            'kunjungan_id' => $kunjungan->id, 'perawat_id' => $perawat->id,
            'tekanan_sistolik' => 120, 'tekanan_diastolik' => 80, 'nadi' => 80,
            'is_final' => true, 'finalized_at' => Carbon::parse('2026-12-19 00:25:00', 'UTC'),
        ]);

        // Encounter finished wajib punya diagnosa (SATUSEHAT 10457), jadi SOAP fixture memuat satu kode.
        SoapNote::create([
            'kunjungan_id' => $kunjungan->id,
            'icd_codes' => [['kode' => 'J06.9', 'nama' => 'ISPA', 'is_primary' => true]],
            'is_final' => true, 'finalized_at' => Carbon::parse('2026-12-19 00:25:00', 'UTC'),
        ]);

        return $kunjungan;
    }

    private function bangunPaket(Kunjungan $k): SatuSehatPaket
    {
        return app(PaketBuilder::class)->bangun($k->pasien, 'sandbox', [$k->id]);
    }

    public function test_paket_lengkap_berstatus_siap_dengan_item_berurutan(): void
    {
        $k = $this->kunjungan();

        $paket = $this->bangunPaket($k);

        $this->assertSame(SatuSehatPaket::STATUS_SIAP, $paket->status);
        $this->assertNotEmpty($paket->hash_sumber);
        $this->assertSame('encounter', $paket->items->first()->tipe);
        // Fixture punya diagnosa, jadi Condition ikut masuk di antara Encounter dan Observation.
        $this->assertSame(['encounter', 'condition', 'observation'], $paket->items->pluck('tipe')->unique()->values()->all());
        $this->assertSame(1, $paket->items->where('tipe', 'encounter')->count());
    }

    public function test_paket_tidak_lengkap_jika_ihs_pasien_belum_ada(): void
    {
        $k = $this->kunjungan(denganIhsPasien: false);

        $paket = $this->bangunPaket($k);

        $this->assertSame(SatuSehatPaket::STATUS_TIDAK_LENGKAP, $paket->status);
        $this->assertNotEmpty($paket->kekurangan);
        $this->assertCount(0, $paket->items);
    }

    public function test_perubahan_data_setelah_paket_dibangun_terdeteksi(): void
    {
        $k = $this->kunjungan();
        $paket = $this->bangunPaket($k);

        $this->assertTrue(app(PaketBuilder::class)->periksaPerubahan($paket)['sama']);

        AsesmenPerawat::where('kunjungan_id', $k->id)->update(['nadi' => 95]);

        $hasil = app(PaketBuilder::class)->periksaPerubahan($paket);
        $this->assertFalse($hasil['sama']);
        $this->assertStringContainsString('berubah', $hasil['kekurangan'][0]['daftar'][0]);
    }

    public function test_kirim_paket_mengganti_placeholder_dengan_id_encounter(): void
    {
        $k = $this->kunjungan();
        $paket = $this->bangunPaket($k);

        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Encounter' => Http::response(['resourceType' => 'Encounter', 'id' => 'ENC-NEW'], 201),
            '*/fhir-r4/v1/Encounter/*' => Http::response(['resourceType' => 'Encounter', 'id' => 'ENC-NEW'], 200),
            '*/fhir-r4/v1/Condition' => Http::response(['resourceType' => 'Condition', 'id' => 'COND-1'], 201),
            '*/fhir-r4/v1/Observation' => Http::sequence()
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-1'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-2'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-3'], 201),
        ]);

        $hasil = app(PaketKirimService::class)->kirim($paket);

        $this->assertSame(SatuSehatPaket::STATUS_SELESAI, $hasil['status']);
        $this->assertSame('ENC-NEW', SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'sandbox')->remote_id);

        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/Observation')
            && data_get($req->data(), 'encounter.reference') === 'Encounter/ENC-NEW');
    }

    public function test_item_yang_sudah_ada_tidak_dikirim_ulang(): void
    {
        $k = $this->kunjungan();
        SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_KUNJUNGAN, 'entity_id' => $k->id, 'environment' => 'sandbox', 'remote_id' => 'ENC-SUDAH', 'status' => 'sent']);
        $paket = $this->bangunPaket($k);

        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Observation' => Http::response(['resourceType' => 'Observation', 'id' => 'OBS-X'], 201),
        ]);

        app(PaketKirimService::class)->kirim($paket);

        $this->assertSame(0, collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/Encounter'))->count());
        $this->assertSame('sudah_ada', $paket->items->where('tipe', 'encounter')->first()->fresh()->status);
    }

    public function test_gagal_400_pada_satu_observation_membuat_paket_sebagian(): void
    {
        $k = $this->kunjungan();
        $paket = $this->bangunPaket($k);

        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Encounter' => Http::response(['resourceType' => 'Encounter', 'id' => 'ENC-NEW'], 201),
            '*/fhir-r4/v1/Encounter/*' => Http::response(['resourceType' => 'Encounter', 'id' => 'ENC-NEW'], 200),
            '*/fhir-r4/v1/Condition' => Http::response(['resourceType' => 'Condition', 'id' => 'COND-1'], 201),
            '*/fhir-r4/v1/Observation' => Http::sequence()
                ->push(['resourceType' => 'OperationOutcome'], 400)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-2'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-3'], 201),
        ]);

        $hasil = app(PaketKirimService::class)->kirim($paket);

        $this->assertSame(SatuSehatPaket::STATUS_SEBAGIAN, $hasil['status']);
        $gagal = $paket->items()->where('status', SatuSehatPaketItem::STATUS_GAGAL)->first();
        $this->assertNotNull($gagal);
        $this->assertStringContainsString('[validasi]', $gagal->error_msg);
    }

    public function test_paket_yang_sudah_berubah_tidak_dikirim(): void
    {
        $k = $this->kunjungan();
        $paket = $this->bangunPaket($k);
        AsesmenPerawat::where('kunjungan_id', $k->id)->update(['nadi' => 99]);
        Http::fake();

        $this->expectException(RuntimeException::class);
        try {
            app(PaketKirimService::class)->kirim($paket);
        } finally {
            Http::assertNothingSent();
        }
    }
}

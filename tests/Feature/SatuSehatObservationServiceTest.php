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
use App\Models\SatuSehatObservation;
use App\Models\User;
use App\Services\SatuSehat\ObservationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class SatuSehatObservationServiceTest extends TestCase
{
    use DatabaseTransactions;

    private const ORG = '11111111-2222-3333-4444-555555555555';

    protected function setUp(): void
    {
        parent::setUp();

        ConfigSatuSehat::query()->delete();
        $cfg = new ConfigSatuSehat;
        $cfg->id = 1;
        $cfg->is_active = true;
        $cfg->environment = 'sandbox';
        $cfg->organization_id_sandbox = self::ORG;
        $cfg->sandbox_client_id = 'client-id-uji';
        $cfg->sandbox_client_secret = 'client-secret-uji';
        $cfg->save();
        ConfigSatuSehat::clearCache();

        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
        ]);
    }

    /** Kunjungan selesai, perawat, dan asesmen final lengkap. Encounter dan IHS sudah ada. */
    private function siapkanAsesmen(bool $final = true, bool $encounterAda = true): AsesmenPerawat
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

        SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_PASIEN, 'entity_id' => $pasien->id, 'environment' => 'sandbox', 'remote_id' => 'P00000000001', 'status' => 'ditemukan']);
        SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_PERAWAT, 'entity_id' => $perawat->id, 'environment' => 'sandbox', 'remote_id' => 'N20000002', 'status' => 'ditemukan']);
        if ($encounterAda) {
            SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_KUNJUNGAN, 'entity_id' => $kunjungan->id, 'environment' => 'sandbox', 'remote_id' => 'ENC-1', 'status' => SatuSehatId::STATUS_SENT]);
        }

        return AsesmenPerawat::create([
            'kunjungan_id' => $kunjungan->id,
            'perawat_id' => $perawat->id,
            'tekanan_darah' => '120/80',
            'tekanan_sistolik' => 120,
            'tekanan_diastolik' => 80,
            'nadi' => 80,
            'suhu' => 36.5,
            'frekuensi_napas' => 20,
            'berat_badan' => 50,
            'tinggi_badan' => 160,
            'is_final' => $final,
            'finalized_at' => $final ? Carbon::parse('2026-12-19 00:25:00', 'UTC') : null,
        ]);
    }

    private function jumlahPost(): int
    {
        return collect(Http::recorded())
            ->filter(fn ($pasangan) => $pasangan[0]->method() === 'POST' && str_ends_with($pasangan[0]->url(), '/Observation'))
            ->count();
    }

    private function fakeSemuaSukses(): void
    {
        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Observation' => Http::sequence()
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-1'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-2'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-3'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-4'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-5'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-6'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-7'], 201),
        ]);
    }

    public function test_mengirim_tujuh_parameter_dan_menyimpan_idnya(): void
    {
        $asesmen = $this->siapkanAsesmen();
        $this->fakeSemuaSukses();

        $hasil = app(ObservationService::class)->kirimAsesmen($asesmen, 'sandbox');

        $this->assertTrue($hasil['ok']);
        $this->assertSame(7, $this->jumlahPost());
        $this->assertSame(7, SatuSehatObservation::where('asesmen_perawat_id', $asesmen->id)->where('status', 'sent')->count());
        $this->assertSame('OBS-1', SatuSehatObservation::where('kode', 'td_sistolik')->value('remote_id'));
    }

    public function test_pengiriman_ulang_tidak_membuat_observation_ganda(): void
    {
        $asesmen = $this->siapkanAsesmen();
        $this->fakeSemuaSukses();

        app(ObservationService::class)->kirimAsesmen($asesmen, 'sandbox');
        $hasilKedua = app(ObservationService::class)->kirimAsesmen($asesmen, 'sandbox');

        $this->assertTrue($hasilKedua['ok']);
        $this->assertSame(7, $this->jumlahPost());
    }

    public function test_parameter_kosong_tidak_dikirim(): void
    {
        $asesmen = $this->siapkanAsesmen();
        $asesmen->update(['saturasi' => null, 'suhu' => null]);
        $this->fakeSemuaSukses();

        app(ObservationService::class)->kirimAsesmen($asesmen->fresh(), 'sandbox');

        $this->assertSame(6, $this->jumlahPost());
        $this->assertFalse(SatuSehatObservation::where('kode', 'suhu')->exists());
    }

    public function test_menolak_asesmen_yang_belum_final(): void
    {
        $asesmen = $this->siapkanAsesmen(final: false);
        Http::fake();

        $this->expectException(RuntimeException::class);
        try {
            app(ObservationService::class)->kirimAsesmen($asesmen, 'sandbox');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_menolak_jika_encounter_belum_terkirim(): void
    {
        $asesmen = $this->siapkanAsesmen(encounterAda: false);
        Http::fake();

        $this->expectException(RuntimeException::class);
        try {
            app(ObservationService::class)->kirimAsesmen($asesmen, 'sandbox');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_gagal_400_pada_satu_parameter_tidak_menghentikan_yang_lain(): void
    {
        $asesmen = $this->siapkanAsesmen();
        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Observation' => Http::sequence()
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-1'], 201)
                ->push(['resourceType' => 'OperationOutcome'], 400)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-3'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-4'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-5'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-6'], 201)
                ->push(['resourceType' => 'Observation', 'id' => 'OBS-7'], 201),
        ]);

        $hasil = app(ObservationService::class)->kirimAsesmen($asesmen, 'sandbox');

        $this->assertFalse($hasil['ok']);
        $this->assertSame('gagal', $hasil['parameter']['td_diastolik']['status']);
        $this->assertSame('terkirim', $hasil['parameter']['suhu']['status']);
        $this->assertSame(7, $this->jumlahPost());
        $this->assertSame('failed', SatuSehatObservation::where('kode', 'td_diastolik')->value('status'));
    }
}

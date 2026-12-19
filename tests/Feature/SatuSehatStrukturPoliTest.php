<?php

namespace Tests\Feature;

use App\Models\ConfigSatuSehat;
use App\Models\Poli;
use App\Models\SatuSehatId;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SatuSehatStrukturPoliTest extends TestCase
{
    use DatabaseTransactions;

    private const ORG = '11111111-2222-3333-4444-555555555555';

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        ConfigSatuSehat::query()->delete();
        $cfg = new ConfigSatuSehat;
        $cfg->id = 1;
        $cfg->is_active = true;
        $cfg->environment = 'sandbox';
        $cfg->organization_id_sandbox = self::ORG;
        $cfg->organization_id_production = self::ORG;
        $cfg->sandbox_client_id = 'client-id-uji';
        $cfg->sandbox_client_secret = 'client-secret-uji';
        $cfg->prod_client_id = 'client-id-prod-uji';
        $cfg->prod_client_secret = 'client-secret-prod-uji';
        $cfg->save();
        ConfigSatuSehat::clearCache();

        Poli::firstOrCreate(['kode' => 'UMUM'], ['nama' => 'Poli Umum', 'is_active' => true]);

        $this->file = tempnam(sys_get_temp_dir(), 'struktur-');
        file_put_contents($this->file, json_encode([
            'poli_kode' => 'UMUM',
            'nama_ukp' => 'UKP, Kefarmasian, Laboratorium',
            'nama_poli' => 'Poli Umum',
            'nama_ruang' => 'Ruang Poli Umum',
            'email' => 'klinik@example.test',
            'alamat' => 'Jl. Contoh No. 1',
            'kota' => 'Kab. Badung',
            'kecamatan' => 'Kuta Selatan',
            'provinsi' => 'Bali',
            'kode_provinsi' => '51',
            'kode_kota' => '5103',
            'kode_kecamatan' => '510305',
            'kode_desa' => '5103052002',
        ]));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function fakeSukses(): void
    {
        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Organization' => Http::sequence()
                ->push(['resourceType' => 'Organization', 'id' => 'UKP-1'], 201)
                ->push(['resourceType' => 'Organization', 'id' => 'POLI-1'], 201),
            '*/fhir-r4/v1/Location' => Http::response(['resourceType' => 'Location', 'id' => 'LOK-1'], 201),
        ]);
    }

    private function jumlahPost(string $akhiran): int
    {
        return collect(Http::recorded())
            ->filter(fn ($pasangan) => $pasangan[0]->method() === 'POST' && str_ends_with($pasangan[0]->url(), $akhiran))
            ->count();
    }

    public function test_dry_run_hanya_menampilkan_body_tanpa_request(): void
    {
        Http::fake();

        $this->artisan('satusehat:buat-struktur-poli', [
            '--environment' => 'sandbox', '--file' => $this->file, '--dry-run' => true,
        ])->expectsOutputToContain('DRY RUN')
            ->assertExitCode(0);

        Http::assertNothingSent();
    }

    public function test_menolak_jika_environment_tidak_sama_dengan_setup(): void
    {
        Http::fake();

        $this->artisan('satusehat:buat-struktur-poli', [
            '--environment' => 'production', '--file' => $this->file,
        ])->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_dibatalkan_jika_konfirmasi_tidak_sesuai(): void
    {
        Http::fake();

        $this->artisan('satusehat:buat-struktur-poli', [
            '--environment' => 'sandbox', '--file' => $this->file,
        ])->expectsQuestion('Ketik SANDBOX untuk melanjutkan', 'salah')
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_membuat_ukp_poli_dan_location_berurutan_lalu_menyimpan_idnya(): void
    {
        $this->fakeSukses();

        $this->artisan('satusehat:buat-struktur-poli', [
            '--environment' => 'sandbox', '--file' => $this->file,
        ])->expectsQuestion('Ketik SANDBOX untuk melanjutkan', 'SANDBOX')
            ->assertExitCode(0);

        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/Organization')
            && data_get($req->data(), 'partOf.reference') === 'Organization/'.self::ORG);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/Organization')
            && data_get($req->data(), 'partOf.reference') === 'Organization/UKP-1');
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/Location')
            && data_get($req->data(), 'managingOrganization.reference') === 'Organization/POLI-1');

        $cfg = ConfigSatuSehat::config();
        $this->assertSame(['ukp' => 'UKP-1', 'poli_org' => 'POLI-1'], $cfg->strukturUntuk('sandbox'));

        $poli = Poli::where('kode', 'UMUM')->first();
        $this->assertSame('LOK-1', SatuSehatId::untuk(SatuSehatId::ENTITY_POLI, $poli->id, 'sandbox')->remote_id);
    }

    public function test_dijalankan_ulang_tidak_membuat_ulang_yang_sudah_ada(): void
    {
        $this->fakeSukses();
        $args = ['--environment' => 'sandbox', '--file' => $this->file];

        $this->artisan('satusehat:buat-struktur-poli', $args)
            ->expectsQuestion('Ketik SANDBOX untuk melanjutkan', 'SANDBOX')->assertExitCode(0);
        $this->artisan('satusehat:buat-struktur-poli', $args)
            ->expectsQuestion('Ketik SANDBOX untuk melanjutkan', 'SANDBOX')->assertExitCode(0);

        $this->assertSame(2, $this->jumlahPost('/Organization'));
        $this->assertSame(1, $this->jumlahPost('/Location'));
    }

    public function test_gagal_di_tengah_lalu_dilanjutkan_dari_langkah_yang_gagal(): void
    {
        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Organization' => Http::sequence()
                ->push(['resourceType' => 'Organization', 'id' => 'UKP-1'], 201)
                ->push(['resourceType' => 'OperationOutcome'], 400)
                ->push(['resourceType' => 'Organization', 'id' => 'POLI-1'], 201),
            '*/fhir-r4/v1/Location' => Http::response(['resourceType' => 'Location', 'id' => 'LOK-1'], 201),
        ]);
        $args = ['--environment' => 'sandbox', '--file' => $this->file];

        // Run pertama: UKP berhasil, Poli gagal, Location tidak dicoba.
        $this->artisan('satusehat:buat-struktur-poli', $args)
            ->expectsQuestion('Ketik SANDBOX untuk melanjutkan', 'SANDBOX')->assertExitCode(1);

        $this->assertSame(['ukp' => 'UKP-1'], ConfigSatuSehat::config()->strukturUntuk('sandbox'));
        $this->assertSame(0, $this->jumlahPost('/Location'));

        // Run kedua: UKP dilewati, Poli dan Location dibuat.
        $this->artisan('satusehat:buat-struktur-poli', $args)
            ->expectsQuestion('Ketik SANDBOX untuk melanjutkan', 'SANDBOX')->assertExitCode(0);

        $this->assertSame(3, $this->jumlahPost('/Organization'));
        $this->assertSame(1, $this->jumlahPost('/Location'));
        $this->assertSame(['ukp' => 'UKP-1', 'poli_org' => 'POLI-1'], ConfigSatuSehat::config()->strukturUntuk('sandbox'));
    }

    public function test_menolak_file_data_yang_tidak_lengkap(): void
    {
        Http::fake();
        file_put_contents($this->file, json_encode(['poli_kode' => 'UMUM']));

        $this->artisan('satusehat:buat-struktur-poli', [
            '--environment' => 'sandbox', '--file' => $this->file, '--dry-run' => true,
        ])->assertExitCode(1);

        Http::assertNothingSent();
    }
}

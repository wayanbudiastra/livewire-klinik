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
use App\Models\SatuSehatLog;
use App\Models\SatuSehatPaket;
use App\Models\SatuSehatPaketItem;
use App\Models\SoapNote;
use App\Models\User;
use App\Services\SatuSehat\Paket\PaketBuilder;
use App\Services\SatuSehat\Paket\PaketKirimService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Lanjutan pengirim paket: item gagal tidak diulang, timeout dicari dulu, dan Condition
 * bergantung pada Encounter.
 */
class PaketPengirimanLanjutanTest extends TestCase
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

    private function kunjungan(bool $dengandiagnosa = true): Kunjungan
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
        SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_DOKTER, 'entity_id' => $dokter->id, 'environment' => 'sandbox', 'remote_id' => 'N10000001', 'status' => 'ditemukan']);
        SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_PERAWAT, 'entity_id' => $perawat->id, 'environment' => 'sandbox', 'remote_id' => 'N20000002', 'status' => 'ditemukan']);
        SatuSehatId::create(['entity_type' => SatuSehatId::ENTITY_POLI, 'entity_id' => $poli->id, 'environment' => 'sandbox', 'remote_id' => '5000001', 'status' => 'ditemukan']);

        AsesmenPerawat::create([
            'kunjungan_id' => $kunjungan->id, 'perawat_id' => $perawat->id,
            'tekanan_sistolik' => 120, 'tekanan_diastolik' => 80, 'nadi' => 80,
            'is_final' => true, 'finalized_at' => Carbon::parse('2026-12-19 00:25:00', 'UTC'),
        ]);

        if ($dengandiagnosa) {
            SoapNote::create([
                'kunjungan_id' => $kunjungan->id,
                'icd_codes' => [
                    ['kode' => 'J06.9', 'nama' => 'ISPA', 'is_primary' => true],
                    ['kode' => 'R50.9', 'nama' => 'Demam', 'is_primary' => false],
                ],
                'is_final' => true,
                'finalized_at' => Carbon::parse('2026-12-19 00:25:00', 'UTC'),
            ]);
        }

        return $kunjungan;
    }

    private function bangun(Kunjungan $k): SatuSehatPaket
    {
        return app(PaketBuilder::class)->bangun($k->pasien, 'sandbox', [$k->id]);
    }

    private function jumlahPost(string $akhiran): int
    {
        return collect(Http::recorded())
            ->filter(fn ($p) => $p[0]->method() === 'POST' && str_ends_with($p[0]->url(), $akhiran))
            ->count();
    }

    public function test_kirim_ulang_tidak_mengulang_item_yang_gagal(): void
    {
        $k = $this->kunjungan();
        $paket = $this->bangun($k);

        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Encounter' => Http::response(['id' => 'ENC-NEW'], 201),
            '*/fhir-r4/v1/Observation' => Http::sequence()
                ->push(['resourceType' => 'OperationOutcome'], 400)
                ->push(['id' => 'OBS-2'], 201)
                ->push(['id' => 'OBS-3'], 201),
        ]);

        $pertama = app(PaketKirimService::class)->kirim($paket);
        $this->assertSame(SatuSehatPaket::STATUS_SEBAGIAN, $pertama['status']);
        $postPertama = $this->jumlahPost('/Observation');

        app(PaketKirimService::class)->kirim($paket->fresh('items'));

        $this->assertSame($postPertama, $this->jumlahPost('/Observation'), 'item gagal tidak boleh dikirim ulang');
    }

    public function test_timeout_dicari_dulu_dan_tidak_dikirim_ulang_jika_sudah_ada(): void
    {
        $k = $this->kunjungan();
        $paket = $this->bangun($k);

        $postObservation = 0;
        Http::fake(function (Request $req) use (&$postObservation) {
            if (str_contains($req->url(), '/accesstoken')) {
                return Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200);
            }
            if (str_contains($req->url(), '/Encounter') && $req->method() === 'POST') {
                return Http::response(['id' => 'ENC-NEW'], 201);
            }
            if (str_contains($req->url(), '/Observation') && $req->method() === 'GET') {
                return Http::response(['resourceType' => 'Bundle', 'total' => 1, 'entry' => [['resource' => ['id' => 'OBS-ADA']]]], 200);
            }
            if (str_contains($req->url(), '/Observation') && $req->method() === 'POST') {
                $postObservation++;
                if ($postObservation === 1) {
                    throw new ConnectionException('koneksi terputus');
                }

                return Http::response(['id' => 'OBS-'.$postObservation], 201);
            }

            return Http::response([], 404);
        });

        app(PaketKirimService::class)->kirim($paket);
        $timeout = $paket->items()->where('status', SatuSehatPaketItem::STATUS_TIMEOUT)->first();
        $this->assertNotNull($timeout, 'item pertama harus timeout');

        // Kirim ulang: pencarian menemukan data yang sudah ada, jadi POST tidak dilakukan lagi.
        app(PaketKirimService::class)->kirim($paket->fresh('items'));

        // 1 POST timeout + 2 POST untuk item lain. Item timeout tidak di-POST ulang.
        $this->assertSame(3, $postObservation, 'POST ulang tidak boleh dilakukan untuk item yang sudah ada di server');
        $this->assertSame('OBS-ADA', $timeout->fresh()->remote_id);
    }

    public function test_condition_dikirim_setelah_encounter_dan_membawa_id_encounter(): void
    {
        $k = $this->kunjungan(dengandiagnosa: true);
        $paket = $this->bangun($k);

        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Encounter' => Http::response(['id' => 'ENC-NEW'], 201),
            '*/fhir-r4/v1/Condition' => Http::sequence()
                ->push(['id' => 'DX-1'], 201)
                ->push(['id' => 'DX-2'], 201),
            '*/fhir-r4/v1/Observation' => Http::response(['id' => 'OBS-X'], 201),
        ]);

        app(PaketKirimService::class)->kirim($paket);

        $this->assertSame(2, $this->jumlahPost('/Condition'));
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/Condition')
            && data_get($req->data(), 'subject.reference') === 'Patient/P00000000001'
            && data_get($req->data(), 'encounter.reference') === 'Encounter/ENC-NEW');
    }

    public function test_observation_gagal_jika_encounter_gagal_dan_tidak_dikirim(): void
    {
        $k = $this->kunjungan();
        $paket = $this->bangun($k);

        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Encounter' => Http::response(['resourceType' => 'OperationOutcome'], 400),
            '*/fhir-r4/v1/Observation' => Http::response(['id' => 'OBS-X'], 201),
        ]);

        $hasil = app(PaketKirimService::class)->kirim($paket);

        $this->assertSame(0, $this->jumlahPost('/Observation'));
        $this->assertSame(SatuSehatPaket::STATUS_GAGAL, $hasil['status']);
        $this->assertStringContainsString('gagal dikirim', $paket->items()->where('tipe', 'observation')->first()->error_msg);
    }

    public function test_encounter_di_put_dengan_diagnosa_setelah_condition_dan_tidak_diulang(): void
    {
        $k = $this->kunjungan(dengandiagnosa: true);
        $paket = $this->bangun($k);

        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Encounter' => Http::response(['id' => 'ENC-NEW'], 201),
            '*/fhir-r4/v1/Encounter/ENC-NEW' => Http::response(['id' => 'ENC-NEW'], 200),
            '*/fhir-r4/v1/Condition' => Http::sequence()->push(['id' => 'DX-1'], 201)->push(['id' => 'DX-2'], 201),
            '*/fhir-r4/v1/Observation' => Http::sequence()->push(['resourceType' => 'OperationOutcome'], 400)->push(['id' => 'OBS-2'], 201)->push(['id' => 'OBS-3'], 201),
        ]);

        $pertama = app(PaketKirimService::class)->kirim($paket);
        $this->assertSame(SatuSehatPaket::STATUS_SEBAGIAN, $pertama['status']);

        $this->assertSame(1, collect(Http::recorded())->filter(fn ($p) => $p[0]->method() === 'PUT')->count());
        Http::assertSent(fn ($req) => $req->method() === 'PUT'
            && str_ends_with($req->url(), '/Encounter/ENC-NEW')
            && data_get($req->data(), 'id') === 'ENC-NEW'
            && count(data_get($req->data(), 'diagnosis', [])) === 2);

        // Kirim ulang: PUT tidak diulang karena sudah tercatat sebagai item terkirim.
        app(PaketKirimService::class)->kirim($paket->fresh('items'));

        $this->assertSame(1, collect(Http::recorded())->filter(fn ($p) => $p[0]->method() === 'PUT')->count());
    }

    public function test_ringkasan_dan_setiap_panggilan_tercatat_di_log_tanpa_data_pasien(): void
    {
        $k = $this->kunjungan();
        $paket = $this->bangun($k);

        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Encounter' => Http::response(['id' => 'ENC-NEW'], 201),
            '*/fhir-r4/v1/Condition' => Http::response(['id' => 'COND-1'], 201),
            '*/fhir-r4/v1/Encounter/*' => Http::response(['id' => 'ENC-NEW'], 200),
            '*/fhir-r4/v1/Observation' => Http::sequence()
                ->push(['id' => 'OBS-1'], 201)->push(['id' => 'OBS-2'], 201)->push(['id' => 'OBS-3'], 201),
        ]);

        app(PaketKirimService::class)->kirim($paket);

        $this->assertSame(1, SatuSehatLog::where('resource_type', 'paket')->where('local_id', $paket->id)->count());
        $this->assertGreaterThanOrEqual(4, SatuSehatLog::where('local_type', 'satusehat_paket_item')->count());

        $isi = json_encode(SatuSehatLog::all()->toArray());
        $this->assertStringNotContainsString('Pasien Uji', $isi);
        $this->assertStringNotContainsString('P00000000001', $isi);
    }

    public function test_put_timeout_dicek_dulu_dan_tidak_diulang_jika_diagnosa_sudah_tersambung(): void
    {
        $k = $this->kunjungan(dengandiagnosa: true);
        $paket = $this->bangun($k);

        $put = 0;
        $dx = 0;
        Http::fake(function (Request $req) use (&$put, &$dx) {
            if (str_contains($req->url(), '/accesstoken')) {
                return Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200);
            }
            if ($req->method() === 'POST' && str_ends_with($req->url(), '/Encounter')) {
                return Http::response(['id' => 'ENC-NEW'], 201);
            }
            if ($req->method() === 'POST' && str_ends_with($req->url(), '/Condition')) {
                return Http::response(['id' => 'DX-'.(++$dx)], 201);
            }
            if ($req->method() === 'POST' && str_ends_with($req->url(), '/Observation')) {
                return Http::response(['id' => 'OBS-X'], 201);
            }
            if ($req->method() === 'PUT') {
                $put++;
                if ($put === 1) {
                    throw new ConnectionException('koneksi terputus');
                }

                return Http::response(['id' => 'ENC-NEW'], 200);
            }
            if ($req->method() === 'GET' && str_ends_with($req->url(), '/Encounter/ENC-NEW')) {
                return Http::response([
                    'id' => 'ENC-NEW',
                    'diagnosis' => [['condition' => ['reference' => 'Condition/DX-1']], ['condition' => ['reference' => 'Condition/DX-2']]],
                ], 200);
            }

            return Http::response([], 404);
        });

        $pertama = app(PaketKirimService::class)->kirim($paket);
        $this->assertSame(SatuSehatPaket::STATUS_SEBAGIAN, $pertama['status']);

        app(PaketKirimService::class)->kirim($paket->fresh('items'));

        $this->assertSame(1, $put, 'PUT tidak boleh diulang jika diagnosa sudah tersambung di server');
        $this->assertSame(
            SatuSehatPaketItem::STATUS_SUDAH_ADA,
            $paket->items()->where('tipe', 'encounter_diagnosis')->value('status'),
        );
    }
}

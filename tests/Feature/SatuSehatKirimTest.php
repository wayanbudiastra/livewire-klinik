<?php

namespace Tests\Feature;

use App\Models\ConfigSatuSehat;
use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\SatuSehatCondition;
use App\Models\SatuSehatId;
use App\Models\SatuSehatLog;
use App\Models\SoapNote;
use App\Models\User;
use App\Services\SatuSehat\ConditionService;
use App\Services\SatuSehat\EncounterService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Tahap 3 -- client & service pengiriman Encounter/Condition. Semua HTTP
 * dipalsukan dengan Http::fake(); tidak ada panggilan ke SATUSEHAT sungguhan.
 * (prd/pengiriman_data_satusehat.md §4.4, §8)
 *
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class SatuSehatKirimTest extends TestCase
{
    use DatabaseTransactions;

    private const ORG = '11111111-2222-3333-4444-555555555555';

    private const TOKEN_URL = '*/accesstoken*';

    private const ENC_URL = '*/fhir-r4/v1/Encounter*';

    private const COND_URL = '*/fhir-r4/v1/Condition*';

    private function aktifkanSatuSehat(string $environment = 'sandbox', bool $aktif = true): void
    {
        ConfigSatuSehat::query()->delete();

        $cfg = new ConfigSatuSehat;
        $cfg->id = 1;
        $cfg->is_active = $aktif;
        $cfg->environment = $environment;
        $cfg->sandbox_client_id = 'client-id-uji';
        $cfg->sandbox_client_secret = 'client-secret-uji';
        $cfg->prod_client_id = 'client-id-prod-uji';
        $cfg->prod_client_secret = 'client-secret-prod-uji';
        $cfg->save();

        ConfigSatuSehat::clearCache();
    }

    private function buatKunjungan(): array
    {
        $dokterUser = User::create([
            'nama' => 'Dr. Kirim '.uniqid(), 'email' => 'dokter-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $dokterUser->assignRole('dokter');
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);

        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(), 'nama' => 'Pasien Rahasia', 'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'alamat' => 'Jl. Rahasia', 'telepon' => '08123',
        ]);

        $kunjungan = Kunjungan::create([
            'nomor_antrean' => 'A-'.uniqid(), 'pasien_id' => $pasien->id, 'dokter_id' => $dokter->id,
            'status' => 'selesai', 'tanggal' => now(),
        ]);

        SoapNote::create([
            'kunjungan_id' => $kunjungan->id,
            'icd_codes' => [['kode' => 'J06.9', 'nama' => 'ISPA', 'is_primary' => true]],
            'is_final' => true,
        ]);

        return compact('kunjungan', 'pasien');
    }

    /** Input builder Encounter yang valid. */
    private function inputEncounter(int $kunjunganId, array $override = []): array
    {
        return array_merge([
            'org_id' => self::ORG,
            'org_code' => '10000005',
            'local_id' => 'KJN-'.$kunjunganId,
            'patient_ihs' => 'P00000000001',
            'practitioner_ihs' => 'N10000001',
            'practitioner_nama' => 'dr. Contoh',
            'location_id' => '5000001',
            'location_nama' => 'Poli Umum',
            'mulai' => Carbon::parse('2026-12-17 00:00:00', 'UTC'),
            'dipanggil' => Carbon::parse('2026-12-17 00:10:00', 'UTC'),
            'selesai' => Carbon::parse('2026-12-17 00:30:00', 'UTC'),
        ], $override);
    }

    private function inputCondition(string $localId, array $override = []): array
    {
        return array_merge([
            'org_id' => self::ORG,
            'org_code' => '10000005',
            'local_id' => $localId,
            'patient_ihs' => 'P00000000001',
            'encounter_id' => 'E-7788',
            'kode' => 'J06.9',
            'nama' => null,
            'dicatat' => Carbon::parse('2026-12-17 00:20:00', 'UTC'),
        ], $override);
    }

    private function tokenOk(): array
    {
        return [self::TOKEN_URL => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200)];
    }

    private function buatCondition(int $kunjunganId, array $override = []): SatuSehatCondition
    {
        return SatuSehatCondition::create(array_merge([
            'kunjungan_id' => $kunjunganId, 'environment' => 'sandbox',
            'kode_icd10' => 'J06.9', 'is_primary' => true, 'rank' => 1, 'status' => 'pending',
        ], $override));
    }

    // ── Encounter ───────────────────────────────────────────────

    public function test_encounter_pertama_dikirim_dengan_post_dan_id_disimpan_per_environment(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();

        Http::fake($this->tokenOk() + [
            self::ENC_URL => Http::response(['resourceType' => 'Encounter', 'id' => 'ENC-SBX-1'], 201),
        ]);

        $hasil = app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'sandbox');

        $this->assertTrue($hasil['ok']);
        $this->assertSame('ENC-SBX-1', $hasil['remote_id']);

        $catatan = SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'sandbox');
        $this->assertSame('ENC-SBX-1', $catatan->remote_id);
        $this->assertSame(SatuSehatId::STATUS_SENT, $catatan->status);
        $this->assertNull(SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'production'));

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/Encounter')
            && ! str_contains($r->url(), 'identifier'));
    }

    public function test_body_encounter_tidak_memuat_nama_pasien(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k, 'pasien' => $p] = $this->buatKunjungan();

        Http::fake($this->tokenOk() + [
            self::ENC_URL => Http::response(['id' => 'ENC-1'], 201),
        ]);

        app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'sandbox');

        Http::assertSent(function (Request $r) use ($p) {
            return ! str_contains($r->body(), $p->nama)
                && ! str_contains($r->body(), 'Pasien Rahasia');
        });
    }

    public function test_encounter_yang_sudah_punya_id_dikirim_dengan_put_bukan_post(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();

        SatuSehatId::create([
            'entity_type' => SatuSehatId::ENTITY_KUNJUNGAN, 'entity_id' => $k->id,
            'environment' => 'sandbox', 'remote_id' => 'ENC-EXISTING', 'status' => SatuSehatId::STATUS_SENT,
        ]);

        Http::fake($this->tokenOk() + [
            self::ENC_URL => Http::response(['id' => 'ENC-EXISTING'], 200),
        ]);

        $hasil = app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'sandbox');

        $this->assertTrue($hasil['ok']);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/Encounter/ENC-EXISTING'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/Encounter'));
    }

    public function test_encounter_400_ditandai_failed_dan_tidak_diulang_otomatis(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();

        Http::fake($this->tokenOk() + [
            self::ENC_URL => Http::response([
                'resourceType' => 'OperationOutcome',
                'issue' => [['severity' => 'error', 'code' => 'invalid', 'details' => ['text' => 'Format waktu salah']]],
            ], 400),
        ]);

        $hasil = app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'sandbox');

        $this->assertFalse($hasil['ok']);
        $this->assertSame('validasi', $hasil['kategori']);
        $this->assertSame(SatuSehatId::STATUS_FAILED, SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'sandbox')->status);
        Http::assertSentCount(2); // 1x token + 1x POST, tidak ada retry
    }

    public function test_429_ditandai_rate_limit_dan_tidak_diulang(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();

        Http::fake($this->tokenOk() + [
            self::ENC_URL => Http::response(['resourceType' => 'OperationOutcome'], 429),
        ]);

        $hasil = app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'sandbox');

        $this->assertSame('rate_limit', $hasil['kategori']);
        $this->assertSame(SatuSehatId::STATUS_FAILED, SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'sandbox')->status);
        Http::assertSentCount(2);
    }

    public function test_401_memicu_refresh_token_sekali_lalu_berhasil(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();

        Http::fake([
            self::TOKEN_URL => Http::sequence()
                ->push(['access_token' => 'token-lama', 'expires_in' => 3600], 200)
                ->push(['access_token' => 'token-baru', 'expires_in' => 3600], 200),
            self::ENC_URL => Http::sequence()
                ->push(['resourceType' => 'OperationOutcome'], 401)
                ->push(['id' => 'ENC-SETELAH-REFRESH'], 201),
        ]);

        $hasil = app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'sandbox');

        $this->assertTrue($hasil['ok']);
        $this->assertSame('ENC-SETELAH-REFRESH', $hasil['remote_id']);
    }

    public function test_timeout_lalu_server_ternyata_sudah_menyimpan_memakai_id_yang_ditemukan(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();

        // Satu Http::fake dengan fase: fase pertama POST timeout, fase kedua
        // pencarian menemukan Encounter lalu PUT. (Http::fake kedua tidak
        // menggantikan stub pertama di Laravel, jadi satu closure berfase dipakai.)
        $fase = 'pertama';

        Http::fake(function (Request $r) use (&$fase) {
            if (str_contains($r->url(), 'accesstoken')) {
                return Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200);
            }

            if ($fase === 'pertama') {
                // Request sampai ke server, tapi respons tidak diterima.
                throw new ConnectionException('timeout');
            }

            if ($r->method() === 'GET') {
                return Http::response(['total' => 1, 'entry' => [['resource' => ['id' => 'ENC-YANG-SUDAH-ADA']]]], 200);
            }

            return Http::response(['id' => 'ENC-YANG-SUDAH-ADA'], 200);
        });

        $pertama = app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'sandbox');
        $this->assertSame('timeout', $pertama['kategori']);
        $this->assertSame(SatuSehatId::STATUS_TIMEOUT, SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'sandbox')->status);

        // Percobaan kedua: pencarian identifier menemukan Encounter yang ternyata sudah ada.
        $fase = 'kedua';

        $kedua = app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'sandbox');

        $this->assertTrue($kedua['ok']);
        $this->assertSame('ENC-YANG-SUDAH-ADA', $kedua['remote_id']);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), 'identifier='));
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/Encounter/ENC-YANG-SUDAH-ADA'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/Encounter'));
    }

    public function test_timeout_lalu_pencarian_tidak_menemukan_maka_post_baru(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();

        SatuSehatId::create([
            'entity_type' => SatuSehatId::ENTITY_KUNJUNGAN, 'entity_id' => $k->id,
            'environment' => 'sandbox', 'status' => SatuSehatId::STATUS_TIMEOUT,
        ]);

        Http::fake($this->tokenOk() + [
            self::ENC_URL => Http::sequence()
                ->push(['total' => 0, 'entry' => []], 200)
                ->push(['id' => 'ENC-BARU'], 201),
        ]);

        $hasil = app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'sandbox');

        $this->assertSame('ENC-BARU', $hasil['remote_id']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_pencarian_gagal_tidak_memicu_post_agar_tidak_ganda(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();

        SatuSehatId::create([
            'entity_type' => SatuSehatId::ENTITY_KUNJUNGAN, 'entity_id' => $k->id,
            'environment' => 'sandbox', 'status' => SatuSehatId::STATUS_TIMEOUT,
        ]);

        Http::fake($this->tokenOk() + [
            self::ENC_URL => Http::response(['resourceType' => 'OperationOutcome'], 500),
        ]);

        $hasil = app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'sandbox');

        $this->assertFalse($hasil['ok']);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/Encounter'));
    }

    public function test_builder_menolak_data_salah_sebelum_ada_request(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();

        Http::fake($this->tokenOk());

        $this->expectException(InvalidArgumentException::class);

        try {
            app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id, ['patient_ihs' => '']), 'sandbox');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_log_encounter_hanya_berisi_ringkasan_tanpa_identitas(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k, 'pasien' => $p] = $this->buatKunjungan();

        Http::fake($this->tokenOk() + [
            self::ENC_URL => Http::response(['id' => 'ENC-LOG'], 201),
        ]);

        app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'sandbox');

        $log = SatuSehatLog::where('resource_type', 'Encounter')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame('sandbox', $log->environment);
        $this->assertStringNotContainsString($p->nama, json_encode($log->request_ringkas));
        $this->assertStringNotContainsString($p->nama, json_encode($log->response_ringkas));
        $this->assertArrayNotHasKey('subject', $log->request_ringkas);
        $this->assertArrayNotHasKey('nama', $log->request_ringkas);
    }

    // ── Penjaga environment ─────────────────────────────────────

    public function test_tidak_mengirim_jika_integrasi_tidak_aktif(): void
    {
        $this->aktifkanSatuSehat('sandbox', aktif: false);
        ['kunjungan' => $k] = $this->buatKunjungan();

        Http::fake($this->tokenOk());

        $this->expectException(\RuntimeException::class);

        try {
            app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'sandbox');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_tidak_mengirim_ke_environment_yang_tidak_aktif(): void
    {
        // Konfigurasi aktif di sandbox. Permintaan untuk production harus ditolak
        // tanpa ada request sama sekali.
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();

        Http::fake($this->tokenOk());

        $this->expectException(\RuntimeException::class);

        try {
            app(EncounterService::class)->kirim($k->id, $this->inputEncounter($k->id), 'production');
        } finally {
            Http::assertNothingSent();
        }
    }

    // ── Condition ───────────────────────────────────────────────

    public function test_condition_pertama_dikirim_dengan_post_dan_id_disimpan_di_baris_diagnosa(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();
        $dx = $this->buatCondition($k->id);

        Http::fake($this->tokenOk() + [
            self::COND_URL => Http::response(['id' => 'COND-1'], 201),
        ]);

        $hasil = app(ConditionService::class)->kirim($dx, $this->inputCondition('DX-'.$dx->id), 'sandbox');

        $this->assertTrue($hasil['ok']);
        $dx->refresh();
        $this->assertSame('COND-1', $dx->remote_id);
        $this->assertSame(SatuSehatId::STATUS_SENT, $dx->status);
        $this->assertNotNull($dx->dikirim_pada);
    }

    public function test_condition_yang_sudah_punya_id_dikirim_dengan_put(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();
        $dx = $this->buatCondition($k->id, ['remote_id' => 'COND-OLD', 'status' => SatuSehatId::STATUS_SENT]);

        Http::fake($this->tokenOk() + [
            self::COND_URL => Http::response(['id' => 'COND-OLD'], 200),
        ]);

        app(ConditionService::class)->kirim($dx, $this->inputCondition('DX-'.$dx->id, ['kode' => 'J06.9']), 'sandbox');

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/Condition/COND-OLD'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/Condition'));
    }

    public function test_condition_milik_environment_lain_ditolak_tanpa_request(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();
        $dx = $this->buatCondition($k->id, ['environment' => 'production']);

        Http::fake($this->tokenOk());

        $this->expectException(\RuntimeException::class);

        try {
            app(ConditionService::class)->kirim($dx, $this->inputCondition('DX-'.$dx->id), 'sandbox');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_condition_gagal_ditandai_dengan_pesan_dan_status(): void
    {
        $this->aktifkanSatuSehat('sandbox');
        ['kunjungan' => $k] = $this->buatKunjungan();
        $dx = $this->buatCondition($k->id);

        Http::fake($this->tokenOk() + [
            self::COND_URL => Http::response([
                'resourceType' => 'OperationOutcome',
                'issue' => [['code' => 'invalid', 'details' => ['text' => 'Kode ICD-10 tidak dikenal']]],
            ], 400),
        ]);

        $hasil = app(ConditionService::class)->kirim($dx, $this->inputCondition('DX-'.$dx->id), 'sandbox');

        $this->assertSame('validasi', $hasil['kategori']);
        $dx->refresh();
        $this->assertSame(SatuSehatId::STATUS_FAILED, $dx->status);
        $this->assertSame('Kode ICD-10 tidak dikenal', $dx->error_msg);
    }
}

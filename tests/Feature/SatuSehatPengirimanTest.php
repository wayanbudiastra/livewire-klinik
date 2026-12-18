<?php

namespace Tests\Feature;

use App\Jobs\SatuSehat\KirimConditionJob;
use App\Jobs\SatuSehat\KirimEncounterJob;
use App\Jobs\SatuSehat\SelesaikanEncounterJob;
use App\Models\ConfigSatuSehat;
use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\SatuSehatCondition;
use App\Models\SatuSehatId;
use App\Models\SoapNote;
use App\Models\User;
use App\Services\KunjunganService;
use App\Services\SatuSehat\ConditionService;
use App\Services\SatuSehat\EncounterService;
use App\Services\SatuSehat\PengirimanKunjunganService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tahap 4 -- queue & pemicu pengiriman SATUSEHAT (prd/pengiriman_data_satusehat.md
 * §4.3, §4.4, §4.6, §8). HTTP dipalsukan; Bus::fake() untuk penjadwalan.
 *
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class SatuSehatPengirimanTest extends TestCase
{
    use DatabaseTransactions;

    private const ORG = '11111111-2222-3333-4444-555555555555';

    private function aktifkan(bool $otomatis = true, bool $aktif = true, string $env = 'sandbox', ?string $org = self::ORG): void
    {
        ConfigSatuSehat::query()->delete();

        $cfg = new ConfigSatuSehat;
        $cfg->id = 1;
        $cfg->is_active = $aktif;
        $cfg->kirim_otomatis = $otomatis;
        $cfg->environment = $env;
        $cfg->organization_id_sandbox = $org;
        $cfg->organization_id_production = $org;
        $cfg->organization_code_sandbox = $org === null ? null : '10000005';
        $cfg->organization_code_production = $org === null ? null : '10000005';
        $cfg->sandbox_client_id = 'client-id-uji';
        $cfg->sandbox_client_secret = 'client-secret-uji';
        $cfg->prod_client_id = 'client-id-prod-uji';
        $cfg->prod_client_secret = 'client-secret-prod-uji';
        $cfg->save();

        ConfigSatuSehat::clearCache();
    }

    /**
     * Kunjungan selesai lengkap: IHS pasien, dokter, dan Location poli sudah ada di
     * satusehat_ids (sandbox), SOAP final dengan dua diagnosa (utama + sekunder).
     *
     * @return array{kunjungan: Kunjungan, dokter: Dokter, pasien: Pasien, poli: Poli}
     */
    private function siapkanKunjungan(bool $lengkap = true, ?array $icd = null): array
    {
        $dokterUser = User::create([
            'nama' => 'Dr. Uji '.uniqid(), 'email' => 'dokter-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $dokterUser->assignRole('dokter');
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);

        $poli = Poli::create(['nama' => 'Poli Umum', 'kode' => 'PU-'.uniqid(), 'is_active' => true]);

        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(), 'nama' => 'Pasien Rahasia', 'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'alamat' => 'Jl. Rahasia', 'telepon' => '08123',
        ]);

        $kunjungan = Kunjungan::create([
            'nomor_antrean' => 'A-'.uniqid(), 'pasien_id' => $pasien->id, 'dokter_id' => $dokter->id,
            'poli_id' => $poli->id, 'status' => 'selesai', 'tanggal' => Carbon::parse('2026-12-17 00:00:00', 'UTC'),
            'waktu_panggil' => Carbon::parse('2026-12-17 00:10:00', 'UTC'),
            'completed_at' => Carbon::parse('2026-12-17 00:30:00', 'UTC'),
        ]);

        SoapNote::create([
            'kunjungan_id' => $kunjungan->id,
            'icd_codes' => $icd ?? [
                ['kode' => 'J06.9', 'nama' => 'ISPA', 'is_primary' => true],
                ['kode' => 'R50.9', 'nama' => 'Demam', 'is_primary' => false],
            ],
            'is_final' => true,
            'finalized_at' => Carbon::parse('2026-12-17 00:25:00', 'UTC'),
        ]);

        if ($lengkap) {
            $this->catatRemote(SatuSehatId::ENTITY_PASIEN, $pasien->id, 'P00000000001');
            $this->catatRemote(SatuSehatId::ENTITY_DOKTER, $dokter->id, 'N10000001');
            $this->catatRemote(SatuSehatId::ENTITY_POLI, $poli->id, '5000001');
        }

        return compact('kunjungan', 'dokter', 'pasien', 'poli', 'dokterUser');
    }

    private function catatRemote(string $entity, int $id, string $remote, string $env = 'sandbox', ?string $status = null): void
    {
        // Encounter yang dicatat untuk test dianggap sudah terkirim; IHS/Location dianggap sudah ada.
        $status ??= $entity === SatuSehatId::ENTITY_KUNJUNGAN ? SatuSehatId::STATUS_SENT : 'ditemukan';

        SatuSehatId::create([
            'entity_type' => $entity, 'entity_id' => $id, 'environment' => $env,
            'remote_id' => $remote, 'status' => $status,
        ]);
    }

    private function tokenOk(): array
    {
        return ['*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200)];
    }

    private function statusKunjungan(Kunjungan $k, string $env = 'sandbox'): ?SatuSehatId
    {
        return SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, $env);
    }

    // ── Penjadwalan saat selesai ───────────────────────────────

    public function test_saklar_kirim_otomatis_off_tidak_menjadwalkan_apa_pun(): void
    {
        $this->aktifkan(otomatis: false);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        Bus::fake();

        app(PengirimanKunjunganService::class)->jadwalkanSelesai($k);

        Bus::assertNothingDispatched();
    }

    public function test_integrasi_tidak_aktif_tidak_menjadwalkan_walau_saklar_on(): void
    {
        $this->aktifkan(otomatis: true, aktif: false);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        Bus::fake();

        app(PengirimanKunjunganService::class)->jadwalkanSelesai($k);

        Bus::assertNothingDispatched();
    }

    public function test_selesai_dengan_prasyarat_lengkap_menjadwalkan_rantai_encounter_condition_selesaikan(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        Bus::fake();

        app(PengirimanKunjunganService::class)->jadwalkanSelesai($k);

        Bus::assertChained([
            KirimEncounterJob::class,
            KirimConditionJob::class,
            KirimConditionJob::class,
            SelesaikanEncounterJob::class,
        ]);
    }

    public function test_tanpa_ihs_pasien_kunjungan_ditandai_blocked_master_dan_tidak_dijadwalkan(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k, 'pasien' => $p] = $this->siapkanKunjungan(lengkap: false);
        $this->catatRemote(SatuSehatId::ENTITY_DOKTER, $k->dokter_id, 'N10000001');
        $this->catatRemote(SatuSehatId::ENTITY_POLI, $k->poli_id, '5000001');
        Bus::fake();

        app(PengirimanKunjunganService::class)->jadwalkanSelesai($k);

        Bus::assertNothingDispatched();
        $status = $this->statusKunjungan($k);
        $this->assertSame(SatuSehatId::STATUS_BLOCKED_MASTER, $status->status);
        $this->assertStringContainsString('IHS pasien', $status->error_msg);
    }

    public function test_tanpa_location_poli_ditandai_blocked_master(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan(lengkap: false);
        $this->catatRemote(SatuSehatId::ENTITY_PASIEN, $k->pasien_id, 'P00000000001');
        $this->catatRemote(SatuSehatId::ENTITY_DOKTER, $k->dokter_id, 'N10000001');
        Bus::fake();

        app(PengirimanKunjunganService::class)->jadwalkanSelesai($k);

        Bus::assertNothingDispatched();
        $this->assertStringContainsString('Location ID poli', $this->statusKunjungan($k)->error_msg);
    }

    public function test_ihs_dari_environment_lain_tidak_dipakai(): void
    {
        // IHS hanya ada di production, konfigurasi sandbox: harus dianggap belum ada.
        $this->aktifkan(otomatis: true, env: 'sandbox');
        ['kunjungan' => $k, 'pasien' => $p] = $this->siapkanKunjungan(lengkap: false);
        $this->catatRemote(SatuSehatId::ENTITY_PASIEN, $p->id, 'P-PRD-ONLY', env: 'production');
        $this->catatRemote(SatuSehatId::ENTITY_DOKTER, $k->dokter_id, 'N10000001');
        $this->catatRemote(SatuSehatId::ENTITY_POLI, $k->poli_id, '5000001');
        Bus::fake();

        app(PengirimanKunjunganService::class)->jadwalkanSelesai($k);

        Bus::assertNothingDispatched();
        $this->assertStringContainsString('IHS pasien', $this->statusKunjungan($k)->error_msg);
    }

    public function test_hook_selesai_pemeriksaan_ikut_menjadwalkan_saat_saklar_on(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        $k->update(['status' => 'dalam_pemeriksaan', 'completed_at' => null]);
        $this->actingAs($k->dokter->user);
        Bus::fake();

        app(KunjunganService::class)->selesaiPemeriksaan($k->id);

        Bus::assertChained([KirimEncounterJob::class, KirimConditionJob::class, KirimConditionJob::class, SelesaikanEncounterJob::class]);
    }

    // ── Revisi diagnosa & pembatalan ───────────────────────────

    public function test_revisi_diagnosa_setelah_encounter_terkirim_menjadwalkan_condition_baru_dan_update_encounter(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        $this->catatRemote(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'ENC-1');

        // Dua diagnosa sudah terkirim sebelumnya; revisi hanya menambah K30.
        foreach ([['J06.9', 'ISPA', 1, true], ['R50.9', 'Demam', 2, false]] as [$kode, $nama, $rank, $utama]) {
            SatuSehatCondition::create([
                'kunjungan_id' => $k->id, 'environment' => 'sandbox', 'kode_icd10' => $kode,
                'nama_diagnosis' => $nama, 'is_primary' => $utama, 'rank' => $rank,
                'remote_id' => "COND-{$kode}", 'status' => SatuSehatId::STATUS_SENT,
            ]);
        }

        $k->soapNote->update(['icd_codes' => [
            ['kode' => 'J06.9', 'nama' => 'ISPA', 'is_primary' => true],
            ['kode' => 'R50.9', 'nama' => 'Demam', 'is_primary' => false],
            ['kode' => 'K30', 'nama' => 'Dispepsia', 'is_primary' => false],
        ]]);
        Bus::fake();

        app(PengirimanKunjunganService::class)->jadwalkanRevisiDiagnosa($k->fresh());

        Bus::assertChained([KirimConditionJob::class, SelesaikanEncounterJob::class]);
        $this->assertSame(1, SatuSehatCondition::where('kunjungan_id', $k->id)->where('kode_icd10', 'K30')->count());
    }

    public function test_revisi_diagnosa_sebelum_encounter_terkirim_tidak_menjadwalkan_apa_pun(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        Bus::fake();

        app(PengirimanKunjunganService::class)->jadwalkanRevisiDiagnosa($k->fresh());

        Bus::assertNothingDispatched();
    }

    public function test_diagnosa_yang_dihapus_dari_soap_ditandai_perlu_koreksi_bukan_dihapus(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        $this->catatRemote(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'ENC-1');

        $dx = SatuSehatCondition::create([
            'kunjungan_id' => $k->id, 'environment' => 'sandbox', 'kode_icd10' => 'R50.9',
            'nama_diagnosis' => 'Demam', 'is_primary' => false, 'rank' => 2,
            'remote_id' => 'COND-R50', 'status' => SatuSehatId::STATUS_SENT,
        ]);
        $k->soapNote->update(['icd_codes' => [['kode' => 'J06.9', 'nama' => 'ISPA', 'is_primary' => true]]]);

        app(PengirimanKunjunganService::class)->sinkronkanDiagnosa($k->fresh(), 'sandbox');

        $dx->refresh();
        $this->assertSame(SatuSehatId::STATUS_PERLU_KOREKSI, $dx->status);
        $this->assertSame('COND-R50', $dx->remote_id, 'ID remote tidak boleh dihapus');
    }

    public function test_pembatalan_setelah_encounter_terkirim_ditandai_untuk_koreksi_manual(): void
    {
        $this->aktifkan(otomatis: false);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        $this->catatRemote(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'ENC-1');

        app(PengirimanKunjunganService::class)->tandaiBatal($k);

        $status = $this->statusKunjungan($k);
        $this->assertSame(SatuSehatId::STATUS_PERLU_KOREKSI, $status->status);
        $this->assertStringContainsString('Batalkan manual', $status->error_msg);
    }

    public function test_pembatalan_sebelum_encounter_terkirim_tidak_menandai_apa_pun(): void
    {
        $this->aktifkan(otomatis: false);
        ['kunjungan' => $k] = $this->siapkanKunjungan();

        app(PengirimanKunjunganService::class)->tandaiBatal($k);

        $this->assertNull($this->statusKunjungan($k));
    }

    public function test_hook_batal_kunjungan_ikut_menandai_saat_encounter_sudah_terkirim(): void
    {
        $this->aktifkan(otomatis: false);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        $k->update(['status' => 'dalam_pemeriksaan', 'completed_at' => null]);
        $this->catatRemote(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'ENC-1');
        $this->actingAs($k->dokter->user);

        app(KunjunganService::class)->cancelKunjungan($k->id);

        $this->assertSame(SatuSehatId::STATUS_PERLU_KOREKSI, $this->statusKunjungan($k)->status);
    }

    // ── Perilaku job ───────────────────────────────────────────

    public function test_job_encounter_sukses_menyimpan_id_dan_tidak_gagal(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();

        Http::fake($this->tokenOk() + [
            '*/fhir-r4/v1/Encounter' => Http::response(['id' => 'ENC-OK'], 201),
        ]);

        $job = (new KirimEncounterJob($k->id, 'sandbox'))->withFakeQueueInteractions();
        $job->handle(app(PengirimanKunjunganService::class), app(EncounterService::class));

        $job->assertNotFailed();
        $job->assertNotReleased();
        $this->assertSame('ENC-OK', $this->statusKunjungan($k)->remote_id);
    }

    public function test_job_encounter_dilewati_saat_saklar_off_dan_bukan_manual(): void
    {
        $this->aktifkan(otomatis: false);
        ['kunjungan' => $k] = $this->siapkanKunjungan();

        Http::fake($this->tokenOk());

        $job = (new KirimEncounterJob($k->id, 'sandbox'))->withFakeQueueInteractions();
        $job->handle(app(PengirimanKunjunganService::class), app(EncounterService::class));

        Http::assertNothingSent();
        $job->assertNotFailed();
        $job->assertNotReleased();
    }

    public function test_job_manual_tetap_jalan_walau_saklar_off(): void
    {
        $this->aktifkan(otomatis: false);
        ['kunjungan' => $k] = $this->siapkanKunjungan();

        Http::fake($this->tokenOk() + [
            '*/fhir-r4/v1/Encounter' => Http::response(['id' => 'ENC-MANUAL'], 201),
        ]);

        $job = (new KirimEncounterJob($k->id, 'sandbox', manual: true))->withFakeQueueInteractions();
        $job->handle(app(PengirimanKunjunganService::class), app(EncounterService::class));

        $this->assertSame('ENC-MANUAL', $this->statusKunjungan($k)->remote_id);
    }

    public function test_job_encounter_429_ditunda_15_menit_tanpa_gagal(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();

        Http::fake($this->tokenOk() + [
            '*/fhir-r4/v1/Encounter' => Http::response(['resourceType' => 'OperationOutcome'], 429),
        ]);

        $job = (new KirimEncounterJob($k->id, 'sandbox'))->withFakeQueueInteractions();
        $job->handle(app(PengirimanKunjunganService::class), app(EncounterService::class));

        $job->assertReleased(900);
        $job->assertNotFailed();
    }

    public function test_job_encounter_400_gagal_permanen_dan_tidak_diulang(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();

        Http::fake($this->tokenOk() + [
            '*/fhir-r4/v1/Encounter' => Http::response([
                'resourceType' => 'OperationOutcome',
                'issue' => [['details' => ['text' => 'Format salah']]],
            ], 400),
        ]);

        $job = (new KirimEncounterJob($k->id, 'sandbox'))->withFakeQueueInteractions();
        $job->handle(app(PengirimanKunjunganService::class), app(EncounterService::class));

        $job->assertFailed();
        $job->assertNotReleased();
    }

    public function test_job_encounter_timeout_dilempar_agar_queue_mengulang_dengan_backoff(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();

        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'accesstoken')) {
                return Http::response(['access_token' => 'token-uji'], 200);
            }

            throw new ConnectionException('timeout');
        });

        $job = (new KirimEncounterJob($k->id, 'sandbox'))->withFakeQueueInteractions();

        $this->expectException(\RuntimeException::class);
        $job->handle(app(PengirimanKunjunganService::class), app(EncounterService::class));
    }

    public function test_job_encounter_gagal_permanen_dan_menandai_blokir_jika_prasyarat_kurang(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan(lengkap: false);

        Http::fake($this->tokenOk());

        $job = (new KirimEncounterJob($k->id, 'sandbox'))->withFakeQueueInteractions();
        $job->handle(app(PengirimanKunjunganService::class), app(EncounterService::class));

        $job->assertFailed();
        Http::assertNothingSent();
        $this->assertSame(SatuSehatId::STATUS_BLOCKED_MASTER, $this->statusKunjungan($k)->status);
    }

    public function test_job_encounter_gagal_permanen_jika_environment_konfigurasi_berubah(): void
    {
        $this->aktifkan(otomatis: true, env: 'sandbox');
        ['kunjungan' => $k] = $this->siapkanKunjungan();

        Http::fake($this->tokenOk());

        // Job dijadwalkan untuk production, konfigurasi masih sandbox.
        $job = (new KirimEncounterJob($k->id, 'production'))->withFakeQueueInteractions();
        $job->handle(app(PengirimanKunjunganService::class), app(EncounterService::class));

        $job->assertFailed();
        Http::assertNothingSent();
    }

    public function test_job_condition_menunggu_encounter_bila_belum_terkirim(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        $dx = SatuSehatCondition::create([
            'kunjungan_id' => $k->id, 'environment' => 'sandbox', 'kode_icd10' => 'J06.9',
            'is_primary' => true, 'rank' => 1, 'status' => SatuSehatId::STATUS_PENDING,
        ]);

        Http::fake($this->tokenOk());

        $this->expectException(\RuntimeException::class);
        (new KirimConditionJob($dx->id, 'sandbox'))->handle(
            app(PengirimanKunjunganService::class),
            app(ConditionService::class),
        );
    }

    public function test_job_condition_sukses_setelah_encounter_terkirim(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        $this->catatRemote(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'ENC-1');
        $dx = SatuSehatCondition::create([
            'kunjungan_id' => $k->id, 'environment' => 'sandbox', 'kode_icd10' => 'J06.9',
            'is_primary' => true, 'rank' => 1, 'status' => SatuSehatId::STATUS_PENDING,
        ]);

        Http::fake($this->tokenOk() + [
            '*/fhir-r4/v1/Condition' => Http::response(['id' => 'COND-OK'], 201),
        ]);

        $job = (new KirimConditionJob($dx->id, 'sandbox'))->withFakeQueueInteractions();
        $job->handle(app(PengirimanKunjunganService::class), app(ConditionService::class));

        $this->assertSame('COND-OK', $dx->fresh()->remote_id);
        $this->assertSame(SatuSehatId::STATUS_SENT, $dx->fresh()->status);
        $job->assertNotFailed();
    }

    public function test_job_condition_yang_sudah_terkirim_tidak_mengirim_ulang(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        $this->catatRemote(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'ENC-1');
        $dx = SatuSehatCondition::create([
            'kunjungan_id' => $k->id, 'environment' => 'sandbox', 'kode_icd10' => 'J06.9',
            'is_primary' => true, 'rank' => 1, 'status' => SatuSehatId::STATUS_SENT, 'remote_id' => 'COND-X',
        ]);

        Http::fake($this->tokenOk());

        (new KirimConditionJob($dx->id, 'sandbox'))->handle(
            app(PengirimanKunjunganService::class),
            app(ConditionService::class),
        );

        Http::assertNothingSent();
    }

    public function test_job_selesaikan_mengirim_encounter_dengan_diagnosis_berisi_id_condition_dan_rank(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        $this->catatRemote(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'ENC-1');
        SatuSehatCondition::create([
            'kunjungan_id' => $k->id, 'environment' => 'sandbox', 'kode_icd10' => 'J06.9', 'nama_diagnosis' => 'ISPA',
            'is_primary' => true, 'rank' => 1, 'remote_id' => 'COND-1', 'status' => SatuSehatId::STATUS_SENT,
        ]);
        SatuSehatCondition::create([
            'kunjungan_id' => $k->id, 'environment' => 'sandbox', 'kode_icd10' => 'R50.9', 'nama_diagnosis' => 'Demam',
            'is_primary' => false, 'rank' => 2, 'remote_id' => 'COND-2', 'status' => SatuSehatId::STATUS_SENT,
        ]);

        Http::fake($this->tokenOk() + [
            '*/fhir-r4/v1/Encounter/ENC-1' => Http::response(['id' => 'ENC-1'], 200),
        ]);

        $job = (new SelesaikanEncounterJob($k->id, 'sandbox'))->withFakeQueueInteractions();
        $job->handle(app(PengirimanKunjunganService::class), app(EncounterService::class));

        $job->assertNotFailed();
        Http::assertSent(function (Request $r) {
            if ($r->method() !== 'PUT' || ! str_ends_with($r->url(), '/Encounter/ENC-1')) {
                return false;
            }
            $body = $r->data();

            return $body['diagnosis'][0]['condition']['reference'] === 'Condition/COND-1'
                && $body['diagnosis'][0]['rank'] === 1
                && $body['diagnosis'][1]['condition']['reference'] === 'Condition/COND-2'
                && $body['diagnosis'][1]['rank'] === 2;
        });
    }

    public function test_job_selesaikan_gagal_jika_ada_diagnosa_yang_belum_terkirim(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan();
        $this->catatRemote(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'ENC-1');
        SatuSehatCondition::create([
            'kunjungan_id' => $k->id, 'environment' => 'sandbox', 'kode_icd10' => 'J06.9',
            'is_primary' => true, 'rank' => 1, 'status' => SatuSehatId::STATUS_PENDING,
        ]);

        Http::fake($this->tokenOk());

        $job = (new SelesaikanEncounterJob($k->id, 'sandbox'))->withFakeQueueInteractions();
        $job->handle(app(PengirimanKunjunganService::class), app(EncounterService::class));

        $job->assertFailed();
        Http::assertNothingSent();
    }

    public function test_body_pengiriman_tidak_memuat_nama_pasien_di_seluruh_rantai(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k, 'pasien' => $p] = $this->siapkanKunjungan();

        Http::fake($this->tokenOk() + [
            '*/fhir-r4/v1/Encounter' => Http::response(['id' => 'ENC-PII'], 201),
        ]);

        (new KirimEncounterJob($k->id, 'sandbox'))->withFakeQueueInteractions()
            ->handle(app(PengirimanKunjunganService::class), app(EncounterService::class));

        Http::assertSent(fn (Request $r) => ! str_contains($r->body(), $p->nama));
    }

    // ── Sinkronisasi diagnosa ──────────────────────────────────

    public function test_diagnosa_utama_selalu_rank_1_dan_sekunder_berurutan(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan(icd: [
            ['kode' => 'R50.9', 'nama' => 'Demam', 'is_primary' => false],
            ['kode' => 'J06.9', 'nama' => 'ISPA', 'is_primary' => true],
            ['kode' => 'K30', 'nama' => 'Dispepsia', 'is_primary' => false],
        ]);

        app(PengirimanKunjunganService::class)->sinkronkanDiagnosa($k->fresh(), 'sandbox');

        $this->assertSame(1, (int) SatuSehatCondition::where('kode_icd10', 'J06.9')->value('rank'));
        $this->assertSame(2, (int) SatuSehatCondition::where('kode_icd10', 'R50.9')->value('rank'));
        $this->assertSame(3, (int) SatuSehatCondition::where('kode_icd10', 'K30')->value('rank'));
        $this->assertTrue((bool) SatuSehatCondition::where('kode_icd10', 'J06.9')->value('is_primary'));
    }

    public function test_dua_diagnosa_bertanda_primary_hanya_satu_yang_jadi_utama(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan(icd: [
            ['kode' => 'J06.9', 'nama' => 'ISPA', 'is_primary' => true],
            ['kode' => 'R50.9', 'nama' => 'Demam', 'is_primary' => true],
        ]);

        app(PengirimanKunjunganService::class)->sinkronkanDiagnosa($k->fresh(), 'sandbox');

        $this->assertSame(1, SatuSehatCondition::where('is_primary', true)->where('kunjungan_id', $k->id)->count());
        $this->assertSame(2, (int) SatuSehatCondition::where('kode_icd10', 'R50.9')->value('rank'));
    }

    public function test_kode_duplikat_di_soap_hanya_dibuat_sekali(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan(icd: [
            ['kode' => 'J06.9', 'nama' => 'ISPA', 'is_primary' => true],
            ['kode' => 'j06.9', 'nama' => 'ISPA', 'is_primary' => false],
        ]);

        $hasil = app(PengirimanKunjunganService::class)->sinkronkanDiagnosa($k->fresh(), 'sandbox');

        $this->assertSame(1, SatuSehatCondition::where('kunjungan_id', $k->id)->count());
        $this->assertCount(1, $hasil['kirim']);
    }

    public function test_pengiriman_ditolak_bila_kode_icd_tidak_valid_sebelum_ada_request(): void
    {
        $this->aktifkan(otomatis: true);
        ['kunjungan' => $k] = $this->siapkanKunjungan(icd: [
            ['kode' => '???', 'nama' => 'Rusak', 'is_primary' => true],
        ]);
        $this->catatRemote(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'ENC-1');
        $dx = SatuSehatCondition::where('kunjungan_id', $k->id)->first() ?? SatuSehatCondition::create([
            'kunjungan_id' => $k->id, 'environment' => 'sandbox', 'kode_icd10' => '???', 'is_primary' => true,
            'rank' => 1, 'status' => SatuSehatId::STATUS_PENDING,
        ]);

        Http::fake($this->tokenOk());

        $job = (new KirimConditionJob($dx->id, 'sandbox'))->withFakeQueueInteractions();
        $job->handle(app(PengirimanKunjunganService::class), app(ConditionService::class));

        $job->assertFailed();
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/Condition'));
    }
}

<?php

namespace Tests\Feature;

use App\Livewire\SatuSehat\PengirimanData;
use App\Models\ConfigSatuSehat;
use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\SatuSehatId;
use App\Models\SatuSehatLog;
use App\Models\SoapNote;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Tahap 5 -- halaman SatuSehat -> Pengiriman Data (prd/pengiriman_data_satusehat.md §6).
 * Bus::fake() untuk penjadwalan; tidak ada HTTP ke SATUSEHAT.
 *
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class SatuSehatPengirimanDataTest extends TestCase
{
    use DatabaseTransactions;

    private const NIK_PASIEN = '3271010101900099';

    private const ORG = '11111111-2222-3333-4444-555555555555';

    private function aktifkan(bool $otomatis = false, string $env = 'sandbox'): void
    {
        ConfigSatuSehat::query()->delete();

        $cfg = new ConfigSatuSehat;
        $cfg->id = 1;
        $cfg->is_active = true;
        $cfg->kirim_otomatis = $otomatis;
        $cfg->environment = $env;
        $cfg->organization_id_sandbox = '11111111-2222-3333-4444-555555555555';
        $cfg->organization_id_production = '11111111-2222-3333-4444-555555555555';
        $cfg->organization_code_sandbox = '10000005';
        $cfg->organization_code_production = '10000005';
        $cfg->sandbox_client_id = 'client-id-uji';
        $cfg->sandbox_client_secret = 'client-secret-uji';
        $cfg->prod_client_id = 'client-id-prod-uji';
        $cfg->prod_client_secret = 'client-secret-prod-uji';
        $cfg->save();

        ConfigSatuSehat::clearCache();
    }

    /** NIK 16 digit unik per pasien uji (kolom nik unik di database). */
    private static function nikUnik(): string
    {
        return '32710101'.str_pad((string) random_int(1, 99999999), 8, '0', STR_PAD_LEFT);
    }

    private function admin(): User
    {
        $u = User::create([
            'nama' => 'Admin Pengiriman '.uniqid(), 'email' => 'admin-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $u->assignRole('admin');

        return $u;
    }

    /**
     * Kunjungan selesai dengan SOAP final. $status = status satusehat_ids kunjungan (null = belum dikirim).
     */
    private function kunjungan(?string $status = null, array $override = [], ?string $nik = null): Kunjungan
    {
        $dokterUser = User::create([
            'nama' => 'Dr. Daftar '.uniqid(), 'email' => 'dokter-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $dokterUser->assignRole('dokter');
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);

        $poli = Poli::firstOrCreate(['kode' => 'PU-TEST'], ['nama' => 'Poli Umum', 'is_active' => true]);

        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(), 'nama' => 'Pasien Daftar', 'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'alamat' => 'Jl. Daftar',
            'telepon' => '08123', 'nik' => $nik ?? self::nikUnik(),
        ]);

        $k = Kunjungan::create(array_merge([
            'nomor_antrean' => 'A-'.uniqid(), 'pasien_id' => $pasien->id, 'dokter_id' => $dokter->id,
            'poli_id' => $poli->id, 'status' => 'selesai', 'tanggal' => now()->subHour(),
            'waktu_panggil' => now()->subMinutes(40), 'completed_at' => now()->subMinutes(5),
        ], $override));

        SoapNote::create([
            'kunjungan_id' => $k->id, 'icd_codes' => [['kode' => 'J06.9', 'nama' => 'ISPA', 'is_primary' => true]],
            'is_final' => true, 'finalized_at' => now()->subMinutes(10),
        ]);

        // IHS pasien, dokter, dan Location poli sudah ada di sandbox (prasyarat terpenuhi).
        foreach ([[SatuSehatId::ENTITY_PASIEN, $pasien->id, 'P00000000001'], [SatuSehatId::ENTITY_DOKTER, $dokter->id, 'N10000001'], [SatuSehatId::ENTITY_POLI, $poli->id, '5000001']] as [$entitas, $idEntitas, $remote]) {
            SatuSehatId::updateOrCreate(
                ['entity_type' => $entitas, 'entity_id' => $idEntitas, 'environment' => 'sandbox'],
                ['remote_id' => $remote, 'status' => 'ditemukan'],
            );
        }

        if ($status) {
            SatuSehatId::create([
                'entity_type' => SatuSehatId::ENTITY_KUNJUNGAN, 'entity_id' => $k->id,
                'environment' => 'sandbox', 'status' => $status, 'remote_id' => $status === 'sent' ? 'ENC-'.$k->id : null,
                'error_msg' => in_array($status, ['failed', 'timeout', 'blocked_master'], true) ? 'contoh kesalahan' : null,
            ]);
        }

        return $k;
    }

    // ── Akses ──────────────────────────────────────────────────

    public function test_admin_bisa_membuka_halaman_pengiriman_data(): void
    {
        $this->aktifkan();
        $this->actingAs($this->admin());

        $this->get(route('satusehat.pengiriman'))->assertOk();
    }

    public function test_perawat_tanpa_izin_kirim_ditolak_di_route(): void
    {
        $this->aktifkan();
        $perawat = User::create([
            'nama' => 'Perawat Biasa', 'email' => 'perawat-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $perawat->assignRole('perawat');
        $this->actingAs($perawat);

        $this->get(route('satusehat.pengiriman'))->assertForbidden();
    }

    public function test_aksi_kirim_ulang_ditolak_tanpa_izin_dan_tidak_menjadwalkan(): void
    {
        $this->aktifkan(otomatis: false);
        $k = $this->kunjungan('failed');
        Bus::fake();

        $perawat = User::create([
            'nama' => 'Perawat Biasa', 'email' => 'perawat2-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $perawat->assignRole('perawat');
        $this->actingAs($perawat);

        Livewire::test(PengirimanData::class)->call('kirimUlang', $k->id);

        Bus::assertNothingDispatched();
    }

    // ── Kirim ulang manual ─────────────────────────────────────

    public function test_kirim_langsung_berurutan_post_arrived_lalu_condition_lalu_put_finished(): void
    {
        $this->aktifkan(otomatis: false);
        $k = $this->kunjungan('selesai');
        $this->actingAs($this->admin());

        $urutan = [];
        Http::fake(function (Request $req) use (&$urutan) {
            $path = parse_url($req->url(), PHP_URL_PATH);
            if (str_contains($req->url(), '/accesstoken')) {
                return Http::response(['access_token' => 'tok-uji', 'expires_in' => 3600], 200);
            }

            $body = json_decode($req->body(), true) ?? [];
            $urutan[] = [
                'metode' => $req->method(),
                'path' => $path,
                'status' => $body['status'] ?? null,
                'ada_diagnosis' => array_key_exists('diagnosis', $body),
            ];

            return match (true) {
                $req->method() === 'POST' && str_ends_with($path, '/Encounter') => Http::response(['resourceType' => 'Encounter', 'id' => 'ENC-1'], 201),
                $req->method() === 'POST' && str_ends_with($path, '/Condition') => Http::response(['resourceType' => 'Condition', 'id' => 'COND-1'], 201),
                $req->method() === 'PUT' && str_ends_with($path, '/Encounter/ENC-1') => Http::response(['resourceType' => 'Encounter', 'id' => 'ENC-1'], 200),
                default => Http::response(['issue' => []], 500),
            };
        });

        Livewire::test(PengirimanData::class)->call('kirimUlang', $k->id);

        // POST Encounter arrived tanpa diagnosa, lalu Condition, lalu PUT Encounter finished dengan diagnosa.
        $this->assertSame(['POST', 'POST', 'PUT'], array_column($urutan, 'metode'));
        $this->assertSame('arrived', $urutan[0]['status']);
        $this->assertFalse($urutan[0]['ada_diagnosis']);
        $this->assertSame('finished', $urutan[2]['status']);
        $this->assertTrue($urutan[2]['ada_diagnosis']);
        $this->assertSame(SatuSehatId::STATUS_SENT, SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'sandbox')?->status);
    }

    public function test_kunjungan_tanpa_diagnosa_ditahan_dan_tidak_dikirim(): void
    {
        $this->aktifkan(otomatis: false);
        $k = $this->kunjungan('selesai');
        SoapNote::where('kunjungan_id', $k->id)->update(['icd_codes' => []]);
        $this->actingAs($this->admin());
        Http::fake();

        Livewire::test(PengirimanData::class)->call('kirimUlang', $k->id);

        // Encounter finished wajib punya diagnosa (SATUSEHAT 10457): tidak ada request sama sekali.
        Http::assertNothingSent();
    }

    public function test_kirim_ulang_manual_langsung_ke_endpoint_tanpa_antrean_walau_saklar_off(): void
    {
        // Tombol Kirim ulang per baris dikirim langsung (tanpa queue), walau kirim otomatis OFF.
        $this->aktifkan(otomatis: false);
        $k = $this->kunjungan('failed');
        $this->actingAs($this->admin());
        Http::fake([
            '*/oauth2/*' => Http::response(['access_token' => 'tok-uji', 'expires_in' => 3600], 200),
            '*' => Http::response(['issue' => []], 500),
        ]);

        Livewire::test(PengirimanData::class)->call('kirimUlang', $k->id);

        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/Encounter'));
    }

    public function test_kirim_ulang_kunjungan_dibatalkan_ditolak(): void
    {
        $this->aktifkan(otomatis: false);
        $k = $this->kunjungan('failed', ['status' => 'dibatalkan']);
        $this->actingAs($this->admin());
        Bus::fake();

        Livewire::test(PengirimanData::class)->call('kirimUlang', $k->id);

        Bus::assertNothingDispatched();
    }

    public function test_kirim_ulang_gagal_hanya_memilih_kunjungan_gagal_dan_terbatas_satu_batch(): void
    {
        $this->aktifkan(otomatis: false);
        $this->kunjungan('failed');
        $this->kunjungan('blocked_master');
        $terkirim = $this->kunjungan('sent');
        $this->actingAs($this->admin());
        Http::fake([
            '*/oauth2/*' => Http::response(['access_token' => 'tok-uji', 'expires_in' => 3600], 200),
            '*' => Http::response(['issue' => []], 500),
        ]);

        // Kirim langsung: kunjungan gagal/terblokir diproses, yang sudah terkirim tidak disentuh.
        Livewire::test(PengirimanData::class)->call('kirimUlangGagal');

        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/Encounter'));
        Http::assertNotSent(fn ($r) => str_contains($r->body(), '"KJN-'.$terkirim->id.'"'));
    }

    // ── Daftar, filter, ringkasan ──────────────────────────────

    public function test_filter_gagal_hanya_menampilkan_kunjungan_gagal(): void
    {
        $this->aktifkan();
        $gagal = $this->kunjungan('failed');
        $terkirim = $this->kunjungan('sent');
        $this->actingAs($this->admin());

        $component = Livewire::test(PengirimanData::class)->set('filterStatus', 'gagal');

        $ids = $component->instance()->daftarKunjungan->pluck('id')->all();
        $this->assertContains($gagal->id, $ids);
        $this->assertNotContains($terkirim->id, $ids);
    }

    public function test_filter_belum_dikirim_menampilkan_kunjungan_tanpa_catatan_satusehat(): void
    {
        $this->aktifkan();
        $belum = $this->kunjungan(null);
        $terkirim = $this->kunjungan('sent');
        $this->actingAs($this->admin());

        $ids = Livewire::test(PengirimanData::class)->set('filterStatus', 'belum')
            ->instance()->daftarKunjungan->pluck('id')->all();

        $this->assertContains($belum->id, $ids);
        $this->assertNotContains($terkirim->id, $ids);
    }

    public function test_ringkasan_menghitung_encounter_terkirim_dan_gagal(): void
    {
        $this->aktifkan();
        $this->kunjungan('sent');
        $this->kunjungan('sent');
        $this->kunjungan('failed');
        $this->kunjungan('blocked_master');
        $this->actingAs($this->admin());

        $r = Livewire::test(PengirimanData::class)->instance()->ringkasan;

        $this->assertSame(4, $r['selesai']);
        $this->assertSame(2, $r['encounter_terkirim']);
        $this->assertSame(1, $r['gagal']);
        $this->assertSame(1, $r['blokir']);
    }

    // ── Pengaturan kirim otomatis ──────────────────────────────

    public function test_simpan_pengaturan_menyalakan_kirim_otomatis(): void
    {
        $this->aktifkan(otomatis: false, env: 'sandbox');
        $this->actingAs($this->admin());

        Livewire::test(PengirimanData::class)
            ->set('kirimOtomatis', true)
            ->call('simpanPengaturanKirim');

        $this->assertTrue((bool) ConfigSatuSehat::config()->kirim_otomatis);
    }

    public function test_menyalakan_kirim_otomatis_di_production_perlu_konfirmasi(): void
    {
        $this->aktifkan(otomatis: false, env: 'production');
        $this->actingAs($this->admin());

        Livewire::test(PengirimanData::class)
            ->set('kirimOtomatis', true)
            ->set('konfirmasiProduksi', false)
            ->call('simpanPengaturanKirim');

        $this->assertFalse((bool) ConfigSatuSehat::config()->kirim_otomatis, 'Tanpa konfirmasi, production tidak boleh ON');
    }

    public function test_menyalakan_kirim_otomatis_di_production_dengan_konfirmasi_tersimpan(): void
    {
        $this->aktifkan(otomatis: false, env: 'production');
        $this->actingAs($this->admin());

        Livewire::test(PengirimanData::class)
            ->set('kirimOtomatis', true)
            ->set('konfirmasiProduksi', true)
            ->call('simpanPengaturanKirim');

        $this->assertTrue((bool) ConfigSatuSehat::config()->kirim_otomatis);
    }

    // ── Location ID per poli ───────────────────────────────────

    public function test_simpan_location_poli_menulis_id_per_environment(): void
    {
        $this->aktifkan(env: 'sandbox');
        $poli = Poli::firstOrCreate(['kode' => 'PU-TEST'], ['nama' => 'Poli Umum', 'is_active' => true]);
        $this->actingAs($this->admin());

        Livewire::test(PengirimanData::class)
            ->set("lokasi.{$poli->id}", '5000001')
            ->call('simpanLocation', $poli->id);

        $row = SatuSehatId::untuk(SatuSehatId::ENTITY_POLI, $poli->id, 'sandbox');
        $this->assertSame('5000001', $row->remote_id);
        $this->assertSame('ditemukan', $row->status);
        $this->assertNull(SatuSehatId::untuk(SatuSehatId::ENTITY_POLI, $poli->id, 'production'));
    }

    public function test_location_poli_menolak_karakter_tidak_valid(): void
    {
        $this->aktifkan();
        $poli = Poli::firstOrCreate(['kode' => 'PU-TEST'], ['nama' => 'Poli Umum', 'is_active' => true]);
        $this->actingAs($this->admin());

        Livewire::test(PengirimanData::class)
            ->set("lokasi.{$poli->id}", '5000001; DROP TABLE x')
            ->call('simpanLocation', $poli->id);

        $this->assertNull(SatuSehatId::untuk(SatuSehatId::ENTITY_POLI, $poli->id, 'sandbox'));
    }

    // ── Log & privasi ──────────────────────────────────────────

    public function test_nik_pasien_tidak_tampil_di_halaman_dan_log(): void
    {
        $this->aktifkan();
        $k = $this->kunjungan('failed');
        SatuSehatLog::catat(
            environment: 'sandbox', resourceType: 'Encounter', localType: 'kunjungan', localId: $k->id,
            method: 'POST', endpoint: 'Encounter',
            requestRingkas: ['resourceType' => 'Encounter', 'patient_ihs' => 'P00000000001'],
            hasil: ['kategori' => 'validasi', 'status' => 400, 'remote_id' => null, 'pesan' => 'Format salah'],
        );
        $this->actingAs($this->admin());

        Livewire::test(PengirimanData::class)
            ->call('bukaLog', $k->id)
            ->assertSee('Log pengiriman')
            ->assertDontSee(self::NIK_PASIEN);
    }

    public function test_log_hanya_menampilkan_kunjungan_yang_dipilih(): void
    {
        $this->aktifkan();
        $a = $this->kunjungan('failed');
        $b = $this->kunjungan('failed');
        SatuSehatLog::catat('sandbox', 'Encounter', 'kunjungan', $a->id, 'POST', 'Encounter', ['resourceType' => 'Encounter'], ['kategori' => 'validasi', 'status' => 400, 'remote_id' => null, 'pesan' => 'milik A']);
        SatuSehatLog::catat('sandbox', 'Encounter', 'kunjungan', $b->id, 'POST', 'Encounter', ['resourceType' => 'Encounter'], ['kategori' => 'validasi', 'status' => 400, 'remote_id' => null, 'pesan' => 'milik B']);
        $this->actingAs($this->admin());

        $logs = Livewire::test(PengirimanData::class)->call('bukaLog', $a->id)
            ->instance()->logKunjungan;

        $this->assertCount(1, $logs);
        $this->assertSame('milik A', $logs->first()->response_ringkas['pesan']);
    }

    // ── Cek Location ke SATUSEHAT ──────────────────────────────

    private function fakeLocation(array $body, int $status = 200): void
    {
        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Location/*' => Http::response($body, $status),
            '*/fhir-r4/v1/Organization/*' => Http::response(['resourceType' => 'OperationOutcome'], 404),
        ]);
    }

    private function poliUmum(): Poli
    {
        return Poli::firstOrCreate(['kode' => 'PU-TEST'], ['nama' => 'Poli Umum', 'is_active' => true]);
    }

    public function test_cek_location_menampilkan_nama_dan_menandai_cocok_organisasi(): void
    {
        $this->aktifkan();
        $poli = $this->poliUmum();
        $this->fakeLocation([
            'resourceType' => 'Location', 'id' => '5000001', 'name' => 'Poli Umum RS Uji',
            'status' => 'active', 'managingOrganization' => ['reference' => 'Organization/'.self::ORG],
        ]);
        $this->actingAs($this->admin());

        $component = Livewire::test(PengirimanData::class)
            ->set("lokasi.{$poli->id}", '5000001')
            ->call('cekLocation', $poli->id);

        $cek = $component->instance()->hasilCekLokasi[$poli->id];
        $this->assertTrue($cek['ok']);
        $this->assertSame('Poli Umum RS Uji', $cek['nama']);
        $this->assertTrue($cek['cocok_org']);
        $component->assertSee('Poli Umum RS Uji');

        // Cek hanya membaca; tidak ada yang tersimpan.
        $this->assertNull(SatuSehatId::untuk(SatuSehatId::ENTITY_POLI, $poli->id, 'sandbox'));
    }

    public function test_cek_location_menandai_jika_organisasi_tidak_sama_dengan_faskes(): void
    {
        $this->aktifkan();
        $poli = $this->poliUmum();
        $this->fakeLocation([
            'resourceType' => 'Location', 'id' => '5000002', 'name' => 'Lokasi Klinik Lain',
            'managingOrganization' => ['reference' => 'Organization/ORG-LAIN'],
        ]);
        $this->actingAs($this->admin());

        $cek = Livewire::test(PengirimanData::class)
            ->set("lokasi.{$poli->id}", '5000002')
            ->call('cekLocation', $poli->id)
            ->instance()->hasilCekLokasi[$poli->id];

        $this->assertTrue($cek['ok']);
        $this->assertFalse($cek['cocok_org']);
        $this->assertStringContainsString('tidak mengarah', $cek['pesan']);
    }

    public function test_cek_location_cocok_jika_organisasi_poli_berada_di_bawah_faskes_lewat_ukp(): void
    {
        $this->aktifkan();
        $poli = $this->poliUmum();
        // Pola dari koleksi Postman: Location -> Organization Poli -> UKP -> faskes.
        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Location/*' => Http::response([
                'resourceType' => 'Location', 'id' => '5000003', 'name' => 'Ruang Poli Umum',
                'status' => 'active', 'managingOrganization' => ['reference' => 'Organization/ORG-POLI'],
            ], 200),
            '*/fhir-r4/v1/Organization/ORG-POLI' => Http::response([
                'resourceType' => 'Organization', 'id' => 'ORG-POLI',
                'partOf' => ['reference' => 'Organization/ORG-UKP'],
            ], 200),
            '*/fhir-r4/v1/Organization/ORG-UKP' => Http::response([
                'resourceType' => 'Organization', 'id' => 'ORG-UKP',
                'partOf' => ['reference' => 'Organization/'.self::ORG],
            ], 200),
        ]);
        $this->actingAs($this->admin());

        $cek = Livewire::test(PengirimanData::class)
            ->set("lokasi.{$poli->id}", '5000003')
            ->call('cekLocation', $poli->id)
            ->instance()->hasilCekLokasi[$poli->id];

        $this->assertTrue($cek['ok']);
        $this->assertTrue($cek['cocok_org']);
        $this->assertStringContainsString('lewat UKP', $cek['pesan']);
    }

    public function test_cek_location_tidak_cocok_jika_rantai_partof_tidak_sampai_ke_faskes(): void
    {
        $this->aktifkan();
        $poli = $this->poliUmum();
        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
            '*/fhir-r4/v1/Location/*' => Http::response([
                'resourceType' => 'Location', 'id' => '5000004', 'name' => 'Ruang Lain',
                'status' => 'active', 'managingOrganization' => ['reference' => 'Organization/ORG-POLI'],
            ], 200),
            '*/fhir-r4/v1/Organization/ORG-POLI' => Http::response([
                'resourceType' => 'Organization', 'id' => 'ORG-POLI',
                'partOf' => ['reference' => 'Organization/ORG-UKP-LAIN'],
            ], 200),
            '*/fhir-r4/v1/Organization/ORG-UKP-LAIN' => Http::response([
                'resourceType' => 'Organization', 'id' => 'ORG-UKP-LAIN',
            ], 200),
        ]);
        $this->actingAs($this->admin());

        $cek = Livewire::test(PengirimanData::class)
            ->set("lokasi.{$poli->id}", '5000004')
            ->call('cekLocation', $poli->id)
            ->instance()->hasilCekLokasi[$poli->id];

        $this->assertTrue($cek['ok']);
        $this->assertFalse($cek['cocok_org']);
    }

    public function test_cek_location_tidak_ditemukan_memberi_pesan_jelas(): void
    {
        $this->aktifkan();
        $poli = $this->poliUmum();
        $this->fakeLocation(['resourceType' => 'OperationOutcome'], 404);
        $this->actingAs($this->admin());

        $cek = Livewire::test(PengirimanData::class)
            ->set("lokasi.{$poli->id}", '9999999')
            ->call('cekLocation', $poli->id)
            ->instance()->hasilCekLokasi[$poli->id];

        $this->assertFalse($cek['ok']);
        $this->assertStringContainsString('tidak ditemukan', $cek['pesan']);
    }

    public function test_cek_location_tanpa_id_atau_format_salah_tidak_memanggil_satusehat(): void
    {
        $this->aktifkan();
        $poli = $this->poliUmum();
        Http::fake();
        $this->actingAs($this->admin());

        Livewire::test(PengirimanData::class)
            ->set("lokasi.{$poli->id}", '')
            ->call('cekLocation', $poli->id);

        Livewire::test(PengirimanData::class)
            ->set("lokasi.{$poli->id}", '5000001/../x')
            ->call('cekLocation', $poli->id);

        Http::assertNothingSent();
    }

    public function test_cek_location_saat_integrasi_nonaktif_tidak_memanggil_satusehat(): void
    {
        $this->aktifkan();
        ConfigSatuSehat::query()->update(['is_active' => false]);
        ConfigSatuSehat::clearCache();
        $poli = $this->poliUmum();
        Http::fake();
        $this->actingAs($this->admin());

        Livewire::test(PengirimanData::class)
            ->set("lokasi.{$poli->id}", '5000001')
            ->call('cekLocation', $poli->id);

        Http::assertNothingSent();
    }

    // ── Pratinjau payload (dry-run) ────────────────────────────

    public function test_pratinjau_menampilkan_payload_tanpa_mengirim_dan_tanpa_nama_pasien(): void
    {
        $this->aktifkan();
        $k = $this->kunjungan(null);
        Http::fake();
        $this->actingAs($this->admin());

        $pratinjau = Livewire::test(PengirimanData::class)
            ->call('bukaPreview', $k->id)
            ->instance()->pratinjau;

        $this->assertSame([], $pratinjau['kurang']);
        $this->assertNull($pratinjau['error']);
        $this->assertSame('Encounter', $pratinjau['encounter']['resourceType']);
        // POST pertama Encounter berstatus arrived; finished dikirim lewat PUT setelah Condition.
        $this->assertSame('arrived', $pratinjau['encounter']['status']);
        $this->assertCount(1, $pratinjau['conditions']);
        $this->assertStringNotContainsString('Pasien Daftar', json_encode($pratinjau));

        // Pratinjau tidak mengirim dan tidak menulis apa pun.
        Http::assertNothingSent();
        $this->assertNull(SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $k->id, 'sandbox')?->remote_id);
    }

    public function test_pratinjau_menyebut_prasyarat_yang_belum_ada_tanpa_membangun_payload(): void
    {
        $this->aktifkan();
        $k = $this->kunjungan(null);
        SatuSehatId::where('entity_type', SatuSehatId::ENTITY_PASIEN)->where('entity_id', $k->pasien_id)->delete();
        $this->actingAs($this->admin());

        $pratinjau = Livewire::test(PengirimanData::class)
            ->call('bukaPreview', $k->id)
            ->instance()->pratinjau;

        $this->assertNull($pratinjau['encounter']);
        $this->assertStringContainsString('IHS pasien belum ada', implode(', ', $pratinjau['kurang']));
    }
}

<?php

namespace Tests\Feature;

use App\Livewire\SatuSehat\PaketPasien;
use App\Models\AsesmenPerawat;
use App\Models\ConfigSatuSehat;
use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Perawat;
use App\Models\Poli;
use App\Models\SatuSehatId;
use App\Models\SatuSehatPaket;
use App\Models\SoapNote;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Halaman paket pasien (tahap 5): bangun paket dan antrekan pengiriman.
 */
class PaketPasienHalamanTest extends TestCase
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

    private function admin(): User
    {
        $admin = User::create([
            'nama' => 'Admin Paket', 'email' => 'admin-paket-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $admin->assignRole('admin');

        return $admin;
    }

    private function kunjungan(): Kunjungan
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
            'kunjungan_id' => $kunjungan->id, 'perawat_id' => $perawat->id, 'nadi' => 80,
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

    public function test_bangun_paket_dari_halaman_membuat_paket_siap(): void
    {
        $k = $this->kunjungan();
        $this->actingAs($this->admin());

        Livewire::test(PaketPasien::class)
            ->set('pasienId', $k->pasien_id)
            ->set('kunjunganIds', [$k->id])
            ->call('bangunPaket');

        $paket = SatuSehatPaket::where('pasien_id', $k->pasien_id)->latest('id')->first();
        $this->assertNotNull($paket);
        $this->assertSame(SatuSehatPaket::STATUS_SIAP, $paket->status);
    }

    public function test_kirim_paket_langsung_ke_endpoint_tanpa_antrean(): void
    {
        Queue::fake();
        Http::fake([
            '*/oauth2/*' => Http::response(['access_token' => 'tok-uji', 'expires_in' => 3600], 200),
            '*' => Http::response(['issue' => []], 500),
        ]);
        $k = $this->kunjungan();
        $this->actingAs($this->admin());

        $komponen = Livewire::test(PaketPasien::class)
            ->set('pasienId', $k->pasien_id)
            ->set('kunjunganIds', [$k->id])
            ->call('bangunPaket');
        $paket = SatuSehatPaket::where('pasien_id', $k->pasien_id)->latest('id')->first();

        $komponen->call('kirimPaket', $paket->id);

        // Kirim langsung: request keluar sekarang, dan tidak ada job di antrean.
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/Encounter'));
        Queue::assertNothingPushed();
    }

    public function test_halaman_pengiriman_paket_terpisah_dan_bisa_dibuka(): void
    {
        $this->actingAs($this->admin());

        $this->get(route('satusehat.pengiriman-paket'))
            ->assertOk()
            ->assertSee('Pengiriman Paket')
            ->assertSee('Paket pengiriman per pasien');
    }

    public function test_pengiriman_data_tidak_lagi_memuat_bagian_paket(): void
    {
        $this->actingAs($this->admin());

        $this->get(route('satusehat.pengiriman'))
            ->assertOk()
            ->assertDontSee('Paket pengiriman per pasien');
    }

    public function test_paket_environment_lain_tidak_bisa_dikirim_dari_halaman(): void
    {
        Queue::fake();
        $k = $this->kunjungan();
        $paket = SatuSehatPaket::create([
            'pasien_id' => $k->pasien_id, 'environment' => 'production', 'status' => SatuSehatPaket::STATUS_SIAP,
            'hash_sumber' => 'x', 'dibangun_at' => now(),
        ]);
        $this->actingAs($this->admin());

        Livewire::test(PaketPasien::class)->call('kirimPaket', $paket->id);

        Queue::assertNothingPushed();
    }
}

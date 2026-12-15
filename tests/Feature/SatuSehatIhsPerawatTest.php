<?php

namespace Tests\Feature;

use App\Livewire\Pengaturan\User\UserTable;
use App\Models\ConfigSatuSehat;
use App\Models\Perawat;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Fetch IHS Perawat (via Pengaturan > User, filter role Perawat) --
 * UserTable::fetchIhsSatu()/fetchIhsSemua() sudah diimplementasikan
 * sebelumnya (pola identik DokterTable), TAPI belum pernah ada test
 * sama sekali untuk alur ini. File ini mengisi gap tersebut, mengikuti
 * pola SatuSehatIhsPasienTest.php & SatuSehatIhsValidasiTest.php.
 *
 * Http::fake() di semua test -- TIDAK memanggil server SatuSehat
 * sungguhan. Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class SatuSehatIhsPerawatTest extends TestCase
{
    use DatabaseTransactions;

    private function aktifkanSatuSehat(): void
    {
        // ConfigSatuSehat::config() mencari baris id=1 secara spesifik --
        // lihat catatan yang sama di SatuSehatIhsValidasiTest.
        ConfigSatuSehat::query()->delete();

        $cfg = new ConfigSatuSehat;
        $cfg->id = 1;
        $cfg->is_active = true;
        $cfg->environment = 'sandbox';
        $cfg->sandbox_client_id = 'client-id-uji';
        $cfg->sandbox_client_secret = 'client-secret-uji';
        $cfg->save();

        ConfigSatuSehat::clearCache();
    }

    private function buatAdmin(): User
    {
        $admin = User::create([
            'nama' => 'Admin Test '.uniqid(), 'email' => 'admin-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $admin->assignRole('admin');

        return $admin;
    }

    private function buatPerawat(?string $nik = null): array
    {
        $perawatUser = User::create([
            'nama' => 'Perawat Test '.uniqid(), 'email' => 'perawat-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $perawatUser->assignRole('perawat');
        $perawat = Perawat::create(['user_id' => $perawatUser->id, 'nik' => $nik]);

        return compact('perawatUser', 'perawat');
    }

    private function fakeToken(): array
    {
        return ['*/accesstoken*' => Http::response(['access_token' => 'token-palsu-uji'], 200)];
    }

    public function test_fetch_ihs_perawat_satu_berhasil_dan_mengirim_identifier_nik(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();
        ['perawat' => $perawat] = $this->buatPerawat('3271010101900001');

        Http::fake($this->fakeToken() + [
            '*/Practitioner*' => Http::response(['total' => 1, 'entry' => [['resource' => ['id' => 'N001']]]], 200),
        ]);

        $this->actingAs($admin);

        Livewire::test(UserTable::class)
            ->set('filterRole', 'perawat')
            ->call('fetchIhsSatu', $perawat->user_id);

        $perawat->refresh();
        $this->assertSame('ditemukan', $perawat->ihs_status);
        $this->assertSame('N001', $perawat->ihs_id);

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), '/Practitioner')) {
                return false;
            }

            $query = [];
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return str_contains($query['identifier'] ?? '', 'id/nik|3271010101900001');
        });
    }

    public function test_fetch_ihs_perawat_tidak_ditemukan_dispatch_warning_bukan_error(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();
        ['perawat' => $perawat] = $this->buatPerawat('3271010101900099');

        Http::fake($this->fakeToken() + [
            '*/Practitioner*' => Http::response(['total' => 0, 'entry' => []], 200),
        ]);

        $this->actingAs($admin);

        $component = Livewire::test(UserTable::class)
            ->set('filterRole', 'perawat')
            ->call('fetchIhsSatu', $perawat->user_id);

        $this->assertSame('tidak_ditemukan', $perawat->fresh()->ihs_status);

        $component->assertDispatched('notify', function (string $name, array $params) {
            return ($params['type'] ?? null) === 'warning';
        });
    }

    public function test_fetch_ihs_perawat_error_sungguhan_tetap_dispatch_error(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();
        ['perawat' => $perawat] = $this->buatPerawat('3271010101900097');

        Http::fake($this->fakeToken() + [
            '*/Practitioner*' => Http::response(['resourceType' => 'OperationOutcome'], 500),
        ]);

        $this->actingAs($admin);

        $component = Livewire::test(UserTable::class)
            ->set('filterRole', 'perawat')
            ->call('fetchIhsSatu', $perawat->user_id);

        $this->assertSame('error', $perawat->fresh()->ihs_status);

        $component->assertDispatched('notify', function (string $name, array $params) {
            return ($params['type'] ?? null) === 'error';
        });
    }

    public function test_fetch_ihs_perawat_tanpa_nik_tidak_memanggil_satusehat(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();
        ['perawat' => $perawat] = $this->buatPerawat(null);

        Http::fake($this->fakeToken() + [
            '*/Practitioner*' => Http::response(['total' => 1, 'entry' => [['resource' => ['id' => 'TIDAK-BOLEH-TERPANGGIL']]]], 200),
        ]);

        $this->actingAs($admin);

        Livewire::test(UserTable::class)
            ->set('filterRole', 'perawat')
            ->call('fetchIhsSatu', $perawat->user_id);

        $this->assertNull($perawat->fresh()->ihs_status);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/Practitioner'));
    }

    public function test_fetch_ihs_perawat_tanpa_profil_perawat_tidak_memanggil_satusehat(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();

        // User dengan role perawat TAPI belum pernah ada row Perawat sama
        // sekali (belum pernah diisi NIK lewat UserForm) -- harus ditangani
        // dengan pesan yang jelas, bukan error fatal (findOrFail dsb).
        $perawatUser = User::create([
            'nama' => 'Perawat Belum Setup', 'email' => 'perawat-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $perawatUser->assignRole('perawat');

        Http::fake($this->fakeToken() + [
            '*/Practitioner*' => Http::response(['total' => 1, 'entry' => [['resource' => ['id' => 'TIDAK-BOLEH-TERPANGGIL']]]], 200),
        ]);

        $this->actingAs($admin);

        $component = Livewire::test(UserTable::class)
            ->set('filterRole', 'perawat')
            ->call('fetchIhsSatu', $perawatUser->id);

        $component->assertDispatched('notify', function (string $name, array $params) {
            return ($params['type'] ?? null) === 'error';
        });
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/Practitioner'));
    }

    public function test_fetch_ihs_semua_perawat_hanya_memproses_yang_punya_nik_dan_belum_ditemukan(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();

        ['perawat' => $perawatA] = $this->buatPerawat('3271010101900001');
        ['perawat' => $perawatB] = $this->buatPerawat(null); // tanpa NIK -- harus dilewati
        ['perawat' => $perawatC] = $this->buatPerawat('3271010101900003');
        $perawatC->update(['ihs_status' => 'ditemukan', 'ihs_id' => 'SUDAH-ADA']); // sudah ditemukan -- harus dilewati

        Http::fake($this->fakeToken() + [
            '*/Practitioner*' => Http::response(['total' => 1, 'entry' => [['resource' => ['id' => 'N-BARU']]]], 200),
        ]);

        $this->actingAs($admin);

        $component = Livewire::test(UserTable::class)
            ->set('filterRole', 'perawat')
            ->call('fetchIhsSemua');

        $this->assertSame(1, $component->get('ihsTotal'), 'Cuma perawatA yang punya NIK & belum ditemukan');
        $this->assertSame('ditemukan', $perawatA->fresh()->ihs_status);
        $this->assertNull($perawatB->fresh()->ihs_status);
        $this->assertSame('SUDAH-ADA', $perawatC->fresh()->ihs_id, 'Tidak boleh ikut tertimpa ulang');
    }

    public function test_tombol_fetch_ihs_hanya_tampil_saat_filter_role_perawat(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();
        $this->actingAs($admin);

        Livewire::test(UserTable::class)
            ->set('filterRole', '')
            ->assertDontSee('Ambil Semua IHS Perawat');

        Livewire::test(UserTable::class)
            ->set('filterRole', 'perawat')
            ->assertSee('Ambil Semua IHS Perawat');
    }
}

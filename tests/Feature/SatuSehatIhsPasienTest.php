<?php

namespace Tests\Feature;

use App\Livewire\Pasien\PasienIhsCard;
use App\Livewire\Pasien\PasienTable;
use App\Models\ConfigSatuSehat;
use App\Models\Pasien;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Review alur IHS Pasien setelah perbaikan format OAuth2 terbukti berhasil
 * di production (lihat SatuSehatOAuthRequestFormatTest) dan verifikasi
 * manual Postman bahwa endpoint Patient hanya butuh 'identifier' (NIK),
 * parameter 'name' pada dokumentasi resmi ternyata opsional.
 *
 * Satu bug nyata ditemukan & diperbaiki di sini (sama polanya dgn Dokter/
 * Perawat): status 'tidak_ditemukan' (NIK valid tapi belum terdaftar di
 * SatuSehat -- BUKAN kegagalan sistem) sebelumnya selalu didispatch sbg
 * notify type:'error' (merah), padahal badge statusnya sendiri sudah benar
 * ditampilkan warna amber/kuning. Sekarang 'tidak_ditemukan' -> 'warning'.
 *
 * Http::fake() di semua test -- TIDAK memanggil server SatuSehat sungguhan.
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class SatuSehatIhsPasienTest extends TestCase
{
    use DatabaseTransactions;

    private function aktifkanSatuSehat(): void
    {
        // ConfigSatuSehat::config() mencari baris id=1 secara spesifik --
        // lihat catatan yang sama di SatuSehatIhsValidasiTest.
        ConfigSatuSehat::query()->delete();

        $cfg = new ConfigSatuSehat();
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
            'nama' => 'Admin Test ' . uniqid(),
            'email' => 'admin-' . uniqid() . '@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $admin->assignRole('admin');

        return $admin;
    }

    private function buatPasien(string $nik, string $tipePasien = 'WNI'): Pasien
    {
        return Pasien::create([
            'nomor_rm' => 'RM-' . uniqid(),
            'nama' => 'Pasien Test ' . uniqid(),
            'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
            'alamat' => 'Jl. Test',
            'telepon' => '08123',
            'tipe_pasien' => $tipePasien,
            'nik' => $tipePasien === 'WNI' ? $nik : null,
            'no_paspor' => $tipePasien === 'WNA' ? $nik : null,
        ]);
    }

    private function fakeToken(): array
    {
        return ['*/accesstoken*' => Http::response(['access_token' => 'token-palsu-uji'], 200)];
    }

    public function test_fetch_ihs_pasien_mengirim_identifier_nik_tanpa_parameter_name(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();
        $pasien = $this->buatPasien('3271010101900001');

        Http::fake($this->fakeToken() + [
            '*/Patient*' => Http::response(['total' => 1, 'entry' => [['resource' => ['id' => 'P02029560389']]]], 200),
        ]);

        $this->actingAs($admin);

        Livewire::test(PasienTable::class)->call('fetchIhsSatu', $pasien->id);

        $pasien->refresh();
        $this->assertSame('ditemukan', $pasien->ihs_status);
        $this->assertSame('P02029560389', $pasien->ihs_id);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request) {
            if (! str_contains($request->url(), '/Patient')) {
                return false;
            }

            $query = [];
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return str_contains($query['identifier'] ?? '', 'id/nik|3271010101900001')
                && ! array_key_exists('name', $query);
        });
    }

    public function test_fetch_ihs_pasien_wna_pakai_identifier_paspor(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();
        $pasien = $this->buatPasien('A1234567', 'WNA');

        Http::fake($this->fakeToken() + [
            '*/Patient*' => Http::response(['total' => 1, 'entry' => [['resource' => ['id' => 'P-WNA-001']]]], 200),
        ]);

        $this->actingAs($admin);

        Livewire::test(PasienTable::class)->call('fetchIhsSatu', $pasien->id);

        $this->assertSame('ditemukan', $pasien->fresh()->ihs_status);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request) {
            if (! str_contains($request->url(), '/Patient')) {
                return false;
            }

            $query = [];
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return str_contains($query['identifier'] ?? '', 'id/paspor|A1234567');
        });
    }

    public function test_fetch_ihs_pasien_tidak_ditemukan_dispatch_warning_bukan_error(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();
        $pasien = $this->buatPasien('3271010101900099');

        Http::fake($this->fakeToken() + [
            '*/Patient*' => Http::response(['total' => 0, 'entry' => []], 200),
        ]);

        $this->actingAs($admin);

        $component = Livewire::test(PasienTable::class)->call('fetchIhsSatu', $pasien->id);

        $this->assertSame('tidak_ditemukan', $pasien->fresh()->ihs_status);

        $component->assertDispatched('notify', function (string $name, array $params) {
            return ($params['type'] ?? null) === 'warning';
        });
    }

    public function test_fetch_ihs_pasien_card_tidak_ditemukan_dispatch_warning_bukan_error(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();
        $pasien = $this->buatPasien('3271010101900098');

        Http::fake($this->fakeToken() + [
            '*/Patient*' => Http::response(['total' => 0, 'entry' => []], 200),
        ]);

        $this->actingAs($admin);

        $component = Livewire::test(PasienIhsCard::class, ['pasienId' => $pasien->id])
            ->call('fetchIhs');

        $component->assertDispatched('notify', function (string $name, array $params) {
            return ($params['type'] ?? null) === 'warning';
        });
    }

    public function test_fetch_ihs_pasien_error_sungguhan_tetap_dispatch_error(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();
        $pasien = $this->buatPasien('3271010101900097');

        Http::fake($this->fakeToken() + [
            '*/Patient*' => Http::response(['resourceType' => 'OperationOutcome'], 500),
        ]);

        $this->actingAs($admin);

        $component = Livewire::test(PasienTable::class)->call('fetchIhsSatu', $pasien->id);

        $this->assertSame('error', $pasien->fresh()->ihs_status);

        $component->assertDispatched('notify', function (string $name, array $params) {
            return ($params['type'] ?? null) === 'error';
        });
    }

    public function test_fetch_ihs_pasien_tanpa_identifier_tidak_memanggil_satusehat(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();

        // WNI tanpa NIK terisi (lolos lewat update langsung -- form input
        // sungguhan mewajibkan NIK utk WNI, tapi service perlu tetap aman
        // kalau dipanggil terhadap data lama/tidak lengkap).
        $pasien = $this->buatPasien('3271010101900096');
        $pasien->update(['nik' => null]);

        Http::fake($this->fakeToken() + [
            '*/Patient*' => Http::response(['total' => 1, 'entry' => [['resource' => ['id' => 'TIDAK-BOLEH-TERPANGGIL']]]], 200),
        ]);

        $this->actingAs($admin);

        Livewire::test(PasienTable::class)->call('fetchIhsSatu', $pasien->id);

        $this->assertSame('error', $pasien->fresh()->ihs_status);
        $this->assertSame('NIK belum diisi.', $pasien->fresh()->ihs_error_msg);

        Http::assertNotSent(fn (\Illuminate\Http\Client\Request $request) => str_contains($request->url(), '/Patient'));
    }
}

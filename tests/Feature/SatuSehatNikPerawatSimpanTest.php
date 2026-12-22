<?php

namespace Tests\Feature;

use App\Livewire\Pengaturan\User\UserForm;
use App\Models\ConfigSatuSehat;
use App\Models\Perawat;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Alur "NIK diisi belakangan": perawat dibuat tanpa NIK, lalu saat EDIT
 * NIK diisi, IHS-nya harus langsung diambil dari SATUSEHAT (tanpa perlu
 * klik tombol di tabel). Juga: NIK berubah -> IHS lama dikosongkan, NIK
 * dengan spasi di-trim, dan penyimpanan NIK tidak gagal walau IHS gagal.
 *
 * Http::fake() di semua test -- TIDAK memanggil SATUSEHAT sungguhan.
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class SatuSehatNikPerawatSimpanTest extends TestCase
{
    use DatabaseTransactions;

    private function aktifkanSatuSehat(bool $aktif = true): void
    {
        ConfigSatuSehat::query()->delete();

        $cfg = new ConfigSatuSehat;
        $cfg->id = 1;
        $cfg->is_active = $aktif;
        $cfg->environment = 'sandbox';
        $cfg->sandbox_client_id = 'client-id-uji';
        $cfg->sandbox_client_secret = 'client-secret-uji';
        $cfg->save();

        ConfigSatuSehat::clearCache();
    }

    private function buatAdmin(): User
    {
        Role::findOrCreate('admin', 'web');
        Permission::findOrCreate('user.edit', 'web');

        $admin = User::create([
            'nama' => 'Admin NIK '.uniqid(), 'email' => 'admin-nik-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $admin->assignRole('admin');
        $admin->givePermissionTo('user.edit');

        return $admin;
    }

    /** Perawat yang dibuat seperti alur create awal: role perawat, NIK belum diisi. */
    private function buatPerawatTanpaNik(): User
    {
        Role::findOrCreate('perawat', 'web');

        $user = User::create([
            'nama' => 'Perawat NIK '.uniqid(), 'email' => 'perawat-nik-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $user->assignRole('perawat');
        Perawat::create(['user_id' => $user->id, 'nik' => null]);

        return $user;
    }

    private function fakeToken(): array
    {
        return ['*/accesstoken*' => Http::response(['access_token' => 'token-palsu-uji'], 200)];
    }

    private function fakePractitioner(?string $ihsId): array
    {
        $respon = $ihsId
            ? ['total' => 1, 'entry' => [['resource' => ['id' => $ihsId]]]]
            : ['total' => 0, 'entry' => []];

        return ['*/Practitioner*' => Http::response($respon, 200)];
    }

    /** Ambil NIK yang benar-benar dikirim ke endpoint Practitioner. */
    private function nikYangDikirim(Request $request): ?string
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $identifier = $query['identifier'] ?? '';

        return str_contains($identifier, 'id/nik|')
            ? explode('|', $identifier, 2)[1]
            : null;
    }

    public function test_nik_diisi_saat_edit_langsung_mengambil_ihs_tanpa_klik_tombol(): void
    {
        $this->aktifkanSatuSehat();
        $this->actingAs($this->buatAdmin());
        $user = $this->buatPerawatTanpaNik();

        Http::fake($this->fakeToken() + $this->fakePractitioner('N777'));

        Livewire::test(UserForm::class)
            ->call('openEdit', $user->id)
            ->set('nikPerawat', '3271010101900002')
            ->call('save')
            ->assertHasNoErrors();

        $perawat = Perawat::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('3271010101900002', $perawat->nik);
        $this->assertSame('ditemukan', $perawat->ihs_status);
        $this->assertSame('N777', $perawat->ihs_id);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/Practitioner')
            && $this->nikYangDikirim($r) === '3271010101900002');
    }

    public function test_nik_berubah_mengosongkan_ihs_lama_lalu_mencari_ulang(): void
    {
        $this->aktifkanSatuSehat();
        $this->actingAs($this->buatAdmin());
        $user = $this->buatPerawatTanpaNik();

        // Kondisi awal: NIK lama sudah pernah ditemukan IHS-nya.
        Perawat::where('user_id', $user->id)->update([
            'nik' => '3271010101900001', 'ihs_id' => 'IHS-LAMA', 'ihs_status' => 'ditemukan',
        ]);

        Http::fake($this->fakeToken() + $this->fakePractitioner('IHS-BARU'));

        Livewire::test(UserForm::class)
            ->call('openEdit', $user->id)
            ->set('nikPerawat', '3271010101900009')
            ->call('save')
            ->assertHasNoErrors();

        $perawat = Perawat::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('3271010101900009', $perawat->nik);
        $this->assertSame('IHS-BARU', $perawat->ihs_id, 'IHS lama tidak boleh tertinggal');
        $this->assertSame('ditemukan', $perawat->ihs_status);
    }

    public function test_ihs_tidak_ditemukan_tidak_membatalkan_penyimpanan_nik(): void
    {
        $this->aktifkanSatuSehat();
        $this->actingAs($this->buatAdmin());
        $user = $this->buatPerawatTanpaNik();

        Http::fake($this->fakeToken() + $this->fakePractitioner(null));

        Livewire::test(UserForm::class)
            ->call('openEdit', $user->id)
            ->set('nikPerawat', '3271010101900005')
            ->call('save')
            ->assertHasNoErrors();

        $perawat = Perawat::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('3271010101900005', $perawat->nik, 'NIK tetap tersimpan walau IHS tidak ditemukan');
        $this->assertSame('tidak_ditemukan', $perawat->ihs_status);
        $this->assertNull($perawat->ihs_id);
    }

    public function test_satusehat_belum_aktif_hanya_menyimpan_nik_tanpa_memanggil_api(): void
    {
        $this->aktifkanSatuSehat(false);
        $this->actingAs($this->buatAdmin());
        $user = $this->buatPerawatTanpaNik();

        Http::fake();

        Livewire::test(UserForm::class)
            ->call('openEdit', $user->id)
            ->set('nikPerawat', '3271010101900006')
            ->call('save')
            ->assertHasNoErrors();

        $perawat = Perawat::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('3271010101900006', $perawat->nik);
        $this->assertNull($perawat->ihs_status);
        Http::assertNothingSent();
    }

    public function test_nik_dengan_spasi_di_trim_sebelum_dicari_ke_satusehat(): void
    {
        $this->aktifkanSatuSehat();
        $this->actingAs($this->buatAdmin());
        $user = $this->buatPerawatTanpaNik();

        Http::fake($this->fakeToken() + $this->fakePractitioner('N888'));

        Livewire::test(UserForm::class)
            ->call('openEdit', $user->id)
            ->set('nikPerawat', ' 3271010101900003 ')
            ->call('save')
            ->assertHasNoErrors();

        $perawat = Perawat::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('3271010101900003', $perawat->nik);
        $this->assertSame('N888', $perawat->ihs_id);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/Practitioner')
            && $this->nikYangDikirim($r) === '3271010101900003');
    }
}

<?php

namespace Tests\Feature;

use App\Livewire\Pengaturan\Masterdata\PoliForm;
use App\Livewire\Pengaturan\Masterdata\PoliTable;
use App\Models\Poli;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * CRUD master data Poli (Pengaturan > Master Data Klinis > tab Poli).
 *
 * - Poli TIDAK dihapus permanen: hanya dinonaktifkan (is_active=false).
 * - Kode unik & disimpan kapital (validasi dilakukan SETELAH normalisasi,
 *   jadi "abc1" dan "ABC1" dianggap sama).
 * - Permission: masterdata.view (lihat), masterdata.create (tambah),
 *   masterdata.edit (ubah & aktif/nonaktif) -- sudah ada, tidak ada baru.
 *
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class PoliMasterdataTest extends TestCase
{
    use DatabaseTransactions;

    private function userDenganPermission(array $permissions): User
    {
        foreach ($permissions as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        $user = User::create([
            'nama' => 'Poli Test ' . uniqid(),
            'email' => 'poli-' . uniqid() . '@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function adminPoli(): User
    {
        return $this->userDenganPermission(['masterdata.view', 'masterdata.create', 'masterdata.edit']);
    }

    private function kodeUnik(string $prefix = 'T'): string
    {
        return $prefix . substr(uniqid(), -8);
    }

    public function test_tambah_poli_menyimpan_kode_kapital_dan_aktif_secara_default(): void
    {
        $this->actingAs($this->adminPoli());
        $kode = $this->kodeUnik();

        Livewire::test(PoliForm::class)
            ->call('openCreate')
            ->set('kode', strtolower($kode))
            ->set('nama', 'Poli Umum Uji')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('poli', [
            'kode' => strtoupper($kode),
            'nama' => 'Poli Umum Uji',
            'is_active' => true,
        ]);
    }

    public function test_kode_duplikat_ditolak(): void
    {
        $this->actingAs($this->adminPoli());
        $kode = $this->kodeUnik();
        Poli::create(['kode' => $kode, 'nama' => 'Poli Asli', 'is_active' => true]);

        Livewire::test(PoliForm::class)
            ->call('openCreate')
            ->set('kode', $kode)
            ->set('nama', 'Poli Kembar')
            ->call('save')
            ->assertHasErrors(['kode']);

        $this->assertSame(1, Poli::where('kode', $kode)->count());
    }

    public function test_kode_dibandingkan_tanpa_memandang_huruf_besar_kecil(): void
    {
        $this->actingAs($this->adminPoli());
        $kode = $this->kodeUnik();
        Poli::create(['kode' => strtoupper($kode), 'nama' => 'Poli Asli', 'is_active' => true]);

        Livewire::test(PoliForm::class)
            ->call('openCreate')
            ->set('kode', strtolower($kode))
            ->set('nama', 'Poli Kembar Huruf Kecil')
            ->call('save')
            ->assertHasErrors(['kode']);

        $this->assertSame(1, Poli::whereRaw('UPPER(kode) = ?', [strtoupper($kode)])->count());
    }

    public function test_edit_tidak_menganggap_kode_sendiri_sebagai_duplikat(): void
    {
        $this->actingAs($this->adminPoli());
        $poli = Poli::create(['kode' => $this->kodeUnik(), 'nama' => 'Poli Lama', 'is_active' => true]);

        Livewire::test(PoliForm::class)
            ->call('openEdit', $poli->id)
            ->set('nama', 'Poli Baru Diganti')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('poli', ['id' => $poli->id, 'nama' => 'Poli Baru Diganti', 'kode' => $poli->kode]);
    }

    public function test_nama_terlalu_pendek_ditolak(): void
    {
        $this->actingAs($this->adminPoli());

        Livewire::test(PoliForm::class)
            ->call('openCreate')
            ->set('kode', $this->kodeUnik())
            ->set('nama', 'AB')
            ->call('save')
            ->assertHasErrors(['nama']);
    }

    public function test_toggle_aktif_menonaktifkan_lalu_mengaktifkan_kembali(): void
    {
        $this->actingAs($this->adminPoli());
        $poli = Poli::create(['kode' => $this->kodeUnik(), 'nama' => 'Poli Toggle', 'is_active' => true]);

        $component = Livewire::test(PoliTable::class);

        $component->call('toggleAktif', $poli->id);
        $this->assertFalse($poli->fresh()->is_active, 'Harus nonaktif setelah toggle pertama');

        $component->call('toggleAktif', $poli->id);
        $this->assertTrue($poli->fresh()->is_active, 'Harus aktif lagi setelah toggle kedua');

        // Poli tidak pernah dihapus permanen oleh toggle.
        $this->assertDatabaseHas('poli', ['id' => $poli->id]);
    }

    public function test_user_tanpa_masterdata_create_tidak_bisa_menambah_poli(): void
    {
        $perawat = $this->userDenganPermission(['masterdata.view']);
        $this->actingAs($perawat);
        $kode = $this->kodeUnik();

        Livewire::test(PoliForm::class)
            ->set('kode', $kode)
            ->set('nama', 'Poli Tidak Berhak')
            ->call('save');

        $this->assertDatabaseMissing('poli', ['kode' => $kode]);
    }

    public function test_user_tanpa_masterdata_edit_tidak_bisa_nonaktifkan_poli(): void
    {
        $viewer = $this->userDenganPermission(['masterdata.view']);
        $this->actingAs($viewer);
        $poli = Poli::create(['kode' => $this->kodeUnik(), 'nama' => 'Poli Dilindungi', 'is_active' => true]);

        Livewire::test(PoliTable::class)->call('toggleAktif', $poli->id);

        $this->assertTrue($poli->fresh()->is_active, 'User tanpa masterdata.edit tidak boleh mengubah status');
    }

    public function test_halaman_master_data_klinis_default_ke_tab_poli(): void
    {
        $admin = $this->adminPoli();
        $this->actingAs($admin);

        $this->get('/pengaturan/masterdata')
            ->assertOk()
            ->assertSee('Tambah Poli');
    }

    public function test_tabel_menampilkan_poli_dan_filter_aktif_bekerja(): void
    {
        $this->actingAs($this->adminPoli());
        $aktif    = Poli::create(['kode' => $this->kodeUnik('A'), 'nama' => 'Poli Aktif Uji', 'is_active' => true]);
        $nonaktif = Poli::create(['kode' => $this->kodeUnik('N'), 'nama' => 'Poli Nonaktif Uji', 'is_active' => false]);

        Livewire::test(PoliTable::class)
            ->set('filterAktif', '1')
            ->assertSee($aktif->nama)
            ->assertDontSee($nonaktif->nama);
    }
}

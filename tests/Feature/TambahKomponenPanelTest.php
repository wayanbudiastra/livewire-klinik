<?php

namespace Tests\Feature;

use App\Livewire\Kasir\TagihanPasien;
use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\SesiKas;
use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Tombol "Tambah Komponen" di Rincian Tagihan harus membuka panel komponen
 * (prosedur/peralatan/BHP/obat/resep/lab/radiologi). Test ini memastikan
 * panel benar-benar merender saat showKomponenForm = true, untuk setiap tab.
 *
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class TambahKomponenPanelTest extends TestCase
{
    use DatabaseTransactions;

    private User $staff;

    private Kunjungan $kunjungan;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['billing.view', 'billing.create', 'billing.edit'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->staff = User::create([
            'nama' => 'Staff Panel Komponen '.uniqid(),
            'email' => 'panel-komponen-'.uniqid().'@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $this->staff->givePermissionTo(['billing.view', 'billing.create', 'billing.edit']);

        SesiKas::create([
            'user_id' => $this->staff->id,
            'tanggal' => now()->toDateString(),
            'dibuka_pada' => now(),
            'saldo_awal' => 0,
            'status' => 'buka',
        ]);

        $dokterUser = User::create([
            'nama' => 'Dokter Panel '.uniqid(),
            'email' => 'dokter-panel-'.uniqid().'@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);
        $poli = Poli::create(['nama' => 'Poli Panel '.uniqid(), 'kode' => 'PP'.rand(1000, 9999), 'is_active' => true]);
        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(),
            'nama' => 'Pasien Panel Uji',
            'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
            'alamat' => 'Alamat uji',
            'telepon' => '08123',
        ]);

        $this->kunjungan = Kunjungan::create([
            'nomor_antrean' => 'P-'.rand(100, 999),
            'pasien_id' => $pasien->id,
            'dokter_id' => $dokter->id,
            'poli_id' => $poli->id,
            'tanggal' => now(),
            'status' => 'selesai',
        ]);

        $this->actingAs($this->staff);
        app(InvoiceService::class)->createOrRefresh(
            $this->kunjungan,
            SesiKas::where('user_id', $this->staff->id)->firstOrFail(),
        );
    }

    public function test_tombol_tambah_komponen_membuka_panel_untuk_tab_default(): void
    {
        Livewire::test(TagihanPasien::class)
            ->call('selectKunjungan', $this->kunjungan->id)
            ->set('showKomponenForm', true)
            ->assertSee('Tambah Komponen Tagihan')
            ->assertSee('Prosedur');
    }

    public function test_panel_komponen_bisa_dibuka_untuk_setiap_tab(): void
    {
        $tabs = ['prosedur', 'peralatan', 'bhp', 'obat', 'resep', 'lab', 'radiologi'];

        foreach ($tabs as $tab) {
            Livewire::test(TagihanPasien::class)
                ->call('selectKunjungan', $this->kunjungan->id)
                ->set('showKomponenForm', true)
                ->call('switchKomponenTab', $tab)
                ->assertSee('Tambah Komponen Tagihan');
        }
    }
}

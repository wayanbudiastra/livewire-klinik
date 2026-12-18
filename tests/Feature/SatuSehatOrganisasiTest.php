<?php

namespace Tests\Feature;

use App\Livewire\Pengaturan\ConfigSatuSehat as ConfigSatuSehatPage;
use App\Models\ConfigSatuSehat;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Organization ID dipisah per environment (prd/pengiriman_data_satusehat.md §3a).
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class SatuSehatOrganisasiTest extends TestCase
{
    use DatabaseTransactions;

    private const MIGRATION = 'database/migrations/2026_12_19_000001_split_organization_id_per_environment.php';

    /** Baris config ditulis mentah, tanpa model (simulasi data sebelum migration). */
    private function tulisMentah(string $environment, ?string $orgLama): void
    {
        DB::table('config_satusehat')->delete();
        DB::table('config_satusehat')->insert([
            'id' => 1, 'is_active' => 0, 'environment' => $environment,
            'organization_id' => $orgLama, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * DDL (ALTER TABLE) di MySQL tidak ikut di-rollback oleh DatabaseTransactions.
     * Setelah test migration, skema dikembalikan ke kondisi setelah pemisahan.
     */
    protected function tearDown(): void
    {
        if (! Schema::hasColumn('config_satusehat', 'organization_id_sandbox')) {
            $this->jalankanMigration('up');
        }

        parent::tearDown();
    }

    /** Mulai dari skema sebelum pemisahan: kolom baru dibuang dulu kalau sudah ada. */
    private function kembalikanKeAwal(): void
    {
        if (Schema::hasColumn('config_satusehat', 'organization_id_sandbox')) {
            $this->jalankanMigration('down');
        }
    }

    private function jalankanMigration(string $arah): void
    {
        $migration = require base_path(self::MIGRATION);
        $migration->{$arah}();
    }

    public function test_migration_menyalin_org_lama_ke_kolom_environment_yang_aktif_sandbox(): void
    {
        $this->kembalikanKeAwal();
        $this->tulisMentah('sandbox', 'ORG-LAMA');

        $this->jalankanMigration('up');

        $cfg = DB::table('config_satusehat')->where('id', 1)->first();
        $this->assertSame('ORG-LAMA', $cfg->organization_id_sandbox);
        $this->assertNull($cfg->organization_id_production);
    }

    public function test_migration_menyalin_org_lama_ke_kolom_production_jika_environment_production(): void
    {
        $this->kembalikanKeAwal();
        $this->tulisMentah('production', 'ORG-PRD');

        $this->jalankanMigration('up');

        $cfg = DB::table('config_satusehat')->where('id', 1)->first();
        $this->assertSame('ORG-PRD', $cfg->organization_id_production);
        $this->assertNull($cfg->organization_id_sandbox);
    }

    public function test_down_mengembalikan_org_ke_kolom_lama(): void
    {
        $this->kembalikanKeAwal();
        $this->tulisMentah('sandbox', 'ORG-BALIK');
        $this->jalankanMigration('up');

        $this->jalankanMigration('down');

        $this->assertSame('ORG-BALIK', DB::table('config_satusehat')->where('id', 1)->value('organization_id'));
        $this->assertFalse(Schema::hasColumn('config_satusehat', 'organization_id_sandbox'));
    }

    public function test_organization_id_dipilih_sesuai_environment(): void
    {
        ConfigSatuSehat::query()->delete();
        $cfg = new ConfigSatuSehat;
        $cfg->id = 1;
        $cfg->environment = 'sandbox';
        $cfg->organization_id_sandbox = 'ORG-SBX';
        $cfg->organization_id_production = 'ORG-PRD';
        $cfg->save();

        $this->assertSame('ORG-SBX', ConfigSatuSehat::config()->organizationIdUntuk('sandbox'));
        $this->assertSame('ORG-PRD', ConfigSatuSehat::config()->organizationIdUntuk('production'));
    }

    public function test_organization_id_kosong_dibaca_sebagai_belum_diisi(): void
    {
        ConfigSatuSehat::query()->delete();
        $cfg = new ConfigSatuSehat;
        $cfg->id = 1;
        $cfg->environment = 'sandbox';
        $cfg->organization_id_sandbox = 'ORG-SBX';
        $cfg->organization_id_production = '   ';
        $cfg->save();

        $this->assertNull(ConfigSatuSehat::config()->organizationIdUntuk('production'));
    }

    public function test_halaman_setup_menyimpan_org_sandbox_dan_production_terpisah(): void
    {
        $admin = User::create([
            'nama' => 'Admin Org', 'email' => 'admin-org-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $admin->assignRole('admin');
        $this->actingAs($admin);

        // Komponen menyimpan dengan updateOrCreate(['id' => 1]); di database test baris id=1 harus ada dulu.
        ConfigSatuSehat::query()->delete();
        $baris = new ConfigSatuSehat;
        $baris->id = 1;
        $baris->environment = 'sandbox';
        $baris->save();

        Livewire::test(ConfigSatuSehatPage::class)
            ->set('orgSandbox', 'SBX-ORG-1')
            ->set('orgProduction', 'PRD-ORG-1')
            ->call('simpan');

        $cfg = ConfigSatuSehat::config();
        $this->assertSame('SBX-ORG-1', $cfg->organizationIdUntuk('sandbox'));
        $this->assertSame('PRD-ORG-1', $cfg->organizationIdUntuk('production'));
    }

    public function test_kode_organisasi_disimpan_terpisah_per_environment(): void
    {
        $admin = User::create([
            'nama' => 'Admin Kode', 'email' => 'admin-kode-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $admin->assignRole('admin');
        $this->actingAs($admin);

        ConfigSatuSehat::query()->delete();
        $baris = new ConfigSatuSehat;
        $baris->id = 1;
        $baris->environment = 'sandbox';
        $baris->save();

        Livewire::test(ConfigSatuSehatPage::class)
            ->set('kodeSandbox', '10000005')
            ->set('kodeProduction', '20000007')
            ->call('simpan');

        $cfg = ConfigSatuSehat::config();
        $this->assertSame('10000005', $cfg->kodeOrganisasiUntuk('sandbox'));
        $this->assertSame('20000007', $cfg->kodeOrganisasiUntuk('production'));
        // Kode angka dan UUID disimpan di kolom berbeda.
        $this->assertNotSame($cfg->organizationIdUntuk('sandbox'), $cfg->kodeOrganisasiUntuk('sandbox'));
    }

    public function test_kode_organisasi_menolak_selain_angka_dan_boleh_dikosongkan(): void
    {
        $admin = User::create([
            'nama' => 'Admin Kode 2', 'email' => 'admin-kode2-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $admin->assignRole('admin');
        $this->actingAs($admin);

        ConfigSatuSehat::query()->delete();
        $baris = new ConfigSatuSehat;
        $baris->id = 1;
        $baris->environment = 'sandbox';
        $baris->save();

        Livewire::test(ConfigSatuSehatPage::class)
            ->set('kodeSandbox', '1000-0005')
            ->call('simpan')
            ->assertHasErrors(['kodeSandbox']);

        $this->assertNull(ConfigSatuSehat::config()->kodeOrganisasiUntuk('sandbox'));

        // Kosong diperbolehkan (belum diisi), tidak menimbulkan error validasi.
        Livewire::test(ConfigSatuSehatPage::class)
            ->set('kodeSandbox', '')
            ->call('simpan')
            ->assertHasNoErrors(['kodeSandbox']);
    }
}

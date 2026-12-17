<?php

namespace Tests\Feature;

use App\Models\ConfigSatuSehat;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Client secret SATUSEHAT harus terenkripsi di database (cast 'encrypted')
 * dan migration 2026_12_17_000001 harus aman untuk data lama (plaintext).
 *
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class SatuSehatSecretEncryptionTest extends TestCase
{
    use DatabaseTransactions;

    private const MIGRATION = 'database/migrations/2026_12_17_000001_encrypt_config_satusehat_secrets.php';

    /** Baris id=1 ditulis mentah ke DB, tanpa lewat model (simulasi data lama). */
    private function tulisMentah(?string $sandbox, ?string $prod): void
    {
        DB::table('config_satusehat')->delete();
        DB::table('config_satusehat')->insert([
            'id' => 1,
            'is_active' => 0,
            'environment' => 'sandbox',
            'sandbox_client_secret' => $sandbox,
            'prod_client_secret' => $prod,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function jalankanMigration(string $arah): void
    {
        $migration = require base_path(self::MIGRATION);
        $migration->{$arah}();
    }

    public function test_secret_disimpan_terenkripsi_di_database_tapi_dibaca_plaintext_lewat_model(): void
    {
        ConfigSatuSehat::query()->delete();

        $cfg = new ConfigSatuSehat;
        $cfg->id = 1;
        $cfg->environment = 'sandbox';
        $cfg->sandbox_client_id = 'client-id-uji';
        $cfg->sandbox_client_secret = 'rahasia-sandbox-uji';
        $cfg->prod_client_secret = 'rahasia-prod-uji';
        $cfg->save();
        ConfigSatuSehat::clearCache();

        $mentah = DB::table('config_satusehat')->where('id', 1)->first();
        $this->assertNotSame('rahasia-sandbox-uji', $mentah->sandbox_client_secret, 'Di database tidak boleh plaintext');
        $this->assertNotSame('rahasia-prod-uji', $mentah->prod_client_secret, 'Di database tidak boleh plaintext');
        $this->assertSame('rahasia-sandbox-uji', Crypt::decryptString($mentah->sandbox_client_secret));

        $dibaca = ConfigSatuSehat::config();
        $this->assertSame('rahasia-sandbox-uji', $dibaca->getClientSecret());
    }

    public function test_migration_mengenkripsi_data_lama_yang_masih_plaintext(): void
    {
        $this->tulisMentah('rahasia-lama-sandbox', 'rahasia-lama-prod');

        $this->jalankanMigration('up');

        $mentah = DB::table('config_satusehat')->where('id', 1)->first();
        $this->assertSame('rahasia-lama-sandbox', Crypt::decryptString($mentah->sandbox_client_secret));
        $this->assertSame('rahasia-lama-prod', Crypt::decryptString($mentah->prod_client_secret));

        // Setelah migration, model harus bisa membaca nilai yang sama.
        ConfigSatuSehat::clearCache();
        $this->assertSame('rahasia-lama-sandbox', ConfigSatuSehat::config()->sandbox_client_secret);
    }

    public function test_migration_aman_dijalankan_dua_kali_tanpa_enkripsi_ganda(): void
    {
        $this->tulisMentah('rahasia-idempoten', null);

        $this->jalankanMigration('up');
        $setelahPertama = DB::table('config_satusehat')->where('id', 1)->value('sandbox_client_secret');

        $this->jalankanMigration('up');
        $setelahKedua = DB::table('config_satusehat')->where('id', 1)->value('sandbox_client_secret');

        $this->assertSame($setelahPertama, $setelahKedua, 'Nilai yang sudah terenkripsi tidak boleh dienkripsi ulang');
        $this->assertSame('rahasia-idempoten', Crypt::decryptString($setelahKedua));
    }

    public function test_migration_membiarkan_kolom_kosong_apa_adanya(): void
    {
        $this->tulisMentah(null, null);

        $this->jalankanMigration('up');

        $mentah = DB::table('config_satusehat')->where('id', 1)->first();
        $this->assertNull($mentah->sandbox_client_secret);
        $this->assertNull($mentah->prod_client_secret);
    }

    public function test_down_mengembalikan_secret_ke_plaintext(): void
    {
        $this->tulisMentah('rahasia-rollback', 'rahasia-rollback-prod');
        $this->jalankanMigration('up');

        $this->jalankanMigration('down');

        $mentah = DB::table('config_satusehat')->where('id', 1)->first();
        $this->assertSame('rahasia-rollback', $mentah->sandbox_client_secret);
        $this->assertSame('rahasia-rollback-prod', $mentah->prod_client_secret);
    }
}

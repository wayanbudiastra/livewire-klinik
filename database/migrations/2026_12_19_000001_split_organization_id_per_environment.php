<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Organization ID dipisah per environment (prd/pengiriman_data_satusehat.md §3a).
 *
 * Sebelumnya config_satusehat.organization_id dipakai untuk sandbox dan
 * production sekaligus. Nilai lama disalin ke kolom environment yang sedang
 * aktif (config.environment). Kolom organization_id lama TIDAK dihapus di sini,
 * supaya rollback aman. Kode baru tidak lagi membacanya.
 *
 * Environment yang belum diisi (mis. production di server yang sebelumnya
 * sandbox) harus diisi manual di Setup IHS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('config_satusehat', function (Blueprint $table) {
            $table->string('organization_id_sandbox', 36)->nullable()->after('organization_id');
            $table->string('organization_id_production', 36)->nullable()->after('organization_id_sandbox');
        });

        $cfg = DB::table('config_satusehat')->where('id', 1)->first();

        if ($cfg && $cfg->organization_id) {
            $kolom = $cfg->environment === 'production' ? 'organization_id_production' : 'organization_id_sandbox';

            DB::table('config_satusehat')->where('id', 1)->update([$kolom => $cfg->organization_id]);
        }
    }

    public function down(): void
    {
        $cfg = DB::table('config_satusehat')->where('id', 1)->first();

        if ($cfg) {
            $nilai = $cfg->environment === 'production'
                ? ($cfg->organization_id_production ?? $cfg->organization_id_sandbox)
                : ($cfg->organization_id_sandbox ?? $cfg->organization_id_production);

            DB::table('config_satusehat')->where('id', 1)->update(['organization_id' => $nilai]);
        }

        Schema::table('config_satusehat', function (Blueprint $table) {
            $table->dropColumn(['organization_id_sandbox', 'organization_id_production']);
        });
    }
};

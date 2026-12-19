<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pemeriksaan fisik ke SATUSEHAT (prd/pemeriksaan_fisik_satusehat.md), tahap 1.
 *
 * - Menambah kolom TD sistolik dan diastolik. tekanan_darah (string) tetap ada
 *   dan tidak diubah. Data lama TIDAK di-backfill.
 * - Menambah tabel status pengiriman per parameter. Tabel ini kosong sampai
 *   pengiriman pertama dijalankan.
 *
 * Migration ini hanya menambah struktur. Tidak ada UPDATE atau DROP data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asesmen_perawat', function (Blueprint $table) {
            $table->unsignedSmallInteger('tekanan_sistolik')->nullable()->after('tekanan_darah');
            $table->unsignedSmallInteger('tekanan_diastolik')->nullable()->after('tekanan_sistolik');
        });

        Schema::create('satusehat_observations', function (Blueprint $table) {
            $table->id();
            // restrictOnDelete: data pemeriksaan tidak ikut terhapus diam-diam.
            $table->foreignId('asesmen_perawat_id')->constrained('asesmen_perawat')->restrictOnDelete();
            $table->string('kode', 20);
            $table->string('environment', 20);
            $table->string('remote_id', 64)->nullable();
            $table->string('status', 30)->default('pending');
            $table->text('error_msg')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['asesmen_perawat_id', 'kode', 'environment'], 'obs_asesmen_kode_env_unik');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('satusehat_observations');

        Schema::table('asesmen_perawat', function (Blueprint $table) {
            $table->dropColumn(['tekanan_sistolik', 'tekanan_diastolik']);
        });
    }
};

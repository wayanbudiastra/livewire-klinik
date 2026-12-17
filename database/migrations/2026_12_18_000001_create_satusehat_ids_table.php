<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ID remote SATUSEHAT per environment (sandbox / production) -- lihat
 * prd/pengiriman_data_satusehat.md §3a & §4.1 (opsi A, dipilih 18 Des 2026).
 *
 * Satu baris = satu entitas lokal di satu environment. Dipakai untuk IHS
 * pasien/dokter/perawat, Location poli, dan ID Encounter kunjungan, supaya
 * ID sandbox tidak pernah terbaca sebagai ID production.
 *
 * Tabel ini BELUM menggantikan kolom ihs_* yang lama (pasien.ihs_id,
 * dokter.ihs_id, perawat.ihs_id). Pemindahan data dilakukan terpisah setelah
 * data production diverifikasi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('satusehat_ids', function (Blueprint $table) {
            $table->id();
            // Daftar jenis entitas dikelola di model SatuSehatId (bukan enum DB,
            // supaya menambah jenis baru tidak butuh ALTER TABLE).
            $table->string('entity_type', 30);
            $table->unsignedBigInteger('entity_id');
            $table->enum('environment', ['sandbox', 'production']);
            $table->string('remote_id', 64)->nullable();
            $table->string('status', 30)->default('pending');
            $table->dateTime('synced_at')->nullable();
            $table->text('error_msg')->nullable();
            $table->timestamps();

            $table->unique(['entity_type', 'entity_id', 'environment'], 'satusehat_ids_entity_env_unique');
            $table->index(['environment', 'status'], 'satusehat_ids_env_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('satusehat_ids');
    }
};

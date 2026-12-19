<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paket pengiriman SATUSEHAT per pasien (prd/paket_pengiriman_satusehat.md, tahap 1).
 *
 * Migration ini hanya membuat tabel baru. Tidak ada data lama yang diubah.
 * ID resource tetap disimpan di tabel yang sudah ada (satusehat_ids,
 * satusehat_conditions, satusehat_observations). Kolom remote_id di item
 * hanya salinan untuk ringkasan paket.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('satusehat_paket', function (Blueprint $table) {
            $table->id();
            // restrictOnDelete: paket tidak ikut terhapus diam-diam bersama data pasien.
            $table->foreignId('pasien_id')->constrained('pasien')->restrictOnDelete();
            $table->string('environment', 20);
            $table->string('status', 20)->default('tidak_lengkap');
            $table->json('kekurangan')->nullable();
            $table->string('hash_sumber', 64)->nullable();
            $table->foreignId('dibuat_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dibangun_at')->nullable();
            $table->timestamp('dikirim_at')->nullable();
            $table->timestamps();

            $table->index(['pasien_id', 'environment', 'status'], 'paket_pasien_env_status');
        });

        Schema::create('satusehat_paket_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('paket_id')->constrained('satusehat_paket')->cascadeOnDelete();
            $table->foreignId('kunjungan_id')->nullable()->constrained('kunjungan')->restrictOnDelete();
            $table->unsignedSmallInteger('urutan');
            $table->string('tipe', 30);
            $table->string('kunci_lokal', 80);
            $table->json('payload');
            $table->string('status', 20)->default('pending');
            $table->string('remote_id', 64)->nullable();
            $table->text('error_msg')->nullable();
            $table->unsignedSmallInteger('percobaan')->default(0);
            $table->timestamp('dikirim_at')->nullable();
            $table->timestamps();

            $table->unique(['paket_id', 'kunci_lokal'], 'paket_item_kunci_unik');
            $table->index(['paket_id', 'urutan'], 'paket_item_urutan');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('satusehat_paket_item');
        Schema::dropIfExists('satusehat_paket');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alergi terstruktur pasien untuk AllergyIntolerance SATUSEHAT (docs/PRD_alergi_satusehat.md).
 *
 * Hanya menambah tabel dan kolom. Kolom pasien.alergi dan soap_note.s_allergies tidak diubah.
 * Data alergi tidak dihapus: perubahan dilakukan dengan menonaktifkan (status_klinis).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pasien_alergi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pasien_id')->constrained('pasien')->restrictOnDelete();
            $table->foreignId('kunjungan_id')->constrained('kunjungan')->restrictOnDelete();
            $table->enum('kategori', ['food', 'medication', 'environment', 'biologic']);
            $table->enum('tipe_input', ['default', 'zat_aktif']);
            $table->string('zat_nama', 150);
            $table->enum('kode_sistem', ['snomed', 'kfa']);
            $table->string('kode', 30);
            $table->string('kode_display', 255)->nullable();
            $table->string('manifestasi_kode', 30)->nullable();
            $table->string('manifestasi_display', 255)->nullable();
            $table->text('catatan')->nullable();
            $table->enum('severity', ['mild', 'moderate', 'severe']);
            $table->enum('status_klinis', ['active', 'inactive', 'resolved'])->index();
            $table->enum('verifikasi', ['unconfirmed', 'presumed', 'confirmed', 'refuted', 'entered-in-error']);
            $table->dateTime('tercatat_pada');
            $table->foreignId('dicatat_oleh')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index('kunjungan_id');
            $table->index(['pasien_id', 'status_klinis']);
        });

        // Penanda eksplisit "tidak ada alergi" (docs/PRD_alergi_satusehat.md, keputusan 21/12).
        Schema::table('soap_note', function (Blueprint $table) {
            $table->string('alergi_status', 10)->nullable()->after('s_allergies');
        });
    }

    public function down(): void
    {
        Schema::table('soap_note', function (Blueprint $table) {
            $table->dropColumn('alergi_status');
        });

        Schema::dropIfExists('pasien_alergi');
    }
};

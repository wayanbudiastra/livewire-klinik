<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menyimpan ID struktur organisasi yang dibuat lewat API per environment:
 * {"sandbox": {"ukp": "...", "poli_org": "..."}, "production": {...}}.
 *
 * Dipakai supaya perintah satusehat:buat-struktur-poli tidak membuat
 * Organization ganda kalau dijalankan ulang setelah langkah sebelumnya berhasil.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('config_satusehat', function (Blueprint $table) {
            $table->json('struktur_satusehat')->nullable()->after('organization_code_production');
        });
    }

    public function down(): void
    {
        Schema::table('config_satusehat', function (Blueprint $table) {
            $table->dropColumn('struktur_satusehat');
        });
    }
};

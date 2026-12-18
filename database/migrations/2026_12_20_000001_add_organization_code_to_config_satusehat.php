<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kode Organisasi (angka) dipisah dari Organization ID (UUID).
 *
 * - organization_id_* (UUID FHIR) dipakai untuk referensi "Organization/{id}".
 * - organization_code_* (angka, misalnya 10000005) dipakai untuk identifier
 *   "http://sys-ids.kemkes.go.id/.../{kode}", sama seperti pola di koleksi Postman.
 *
 * Kolom baru dibiarkan kosong. Setiap environment harus diisi manual di Setup IHS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('config_satusehat', function (Blueprint $table) {
            $table->string('organization_code_sandbox', 20)->nullable()->after('organization_id_production');
            $table->string('organization_code_production', 20)->nullable()->after('organization_code_sandbox');
        });
    }

    public function down(): void
    {
        Schema::table('config_satusehat', function (Blueprint $table) {
            $table->dropColumn(['organization_code_sandbox', 'organization_code_production']);
        });
    }
};

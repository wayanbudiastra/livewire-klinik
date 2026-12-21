<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mapping KFA (prd/PRD Mapping KFA SATUSEHAT livewire-klinik.md), bagian data.
 *
 * Hanya menambah tabel. Tabel barang tidak diubah. Sinkronisasi ke API KFA belum
 * termasuk di sini, karena endpoint-nya belum diverifikasi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hl7_units', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('display', 100);
            $table->string('system', 255)->default('http://terminology.hl7.org/CodeSystem/v3-orderableDrugForm');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('kfa_form_hl7_maps', function (Blueprint $table) {
            $table->id();
            $table->string('dosage_form_code', 20)->unique();
            $table->string('dosage_form_name', 100);
            $table->foreignId('hl7_unit_id')->nullable()->constrained('hl7_units')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('item_kfa_mappings', function (Blueprint $table) {
            $table->id();
            // restrictOnDelete: mapping tidak ikut terhapus diam-diam bersama barang.
            $table->foreignId('barang_id')->unique()->constrained('barang')->restrictOnDelete();
            $table->string('kfa_bza', 20)->nullable();
            $table->string('kfa_pov', 20)->nullable();
            $table->string('kfa_poa', 20)->nullable()->index();
            $table->string('kfa_poak', 20)->nullable();
            $table->string('kfa_display', 255)->nullable();
            $table->string('dosage_form_code', 20)->nullable();
            $table->string('dosage_form_name', 100)->nullable();
            $table->string('route_code', 20)->nullable();
            $table->string('route_name', 100)->nullable();
            $table->foreignId('hl7_unit_id')->nullable()->constrained('hl7_units')->nullOnDelete();
            $table->string('infocom_code', 50)->nullable();
            $table->enum('status', ['unmapped', 'mapped', 'need_review', 'not_applicable'])->default('unmapped')->index();
            $table->boolean('is_overridden')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('mapped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_kfa_mappings');
        Schema::dropIfExists('kfa_form_hl7_maps');
        Schema::dropIfExists('hl7_units');
    }
};

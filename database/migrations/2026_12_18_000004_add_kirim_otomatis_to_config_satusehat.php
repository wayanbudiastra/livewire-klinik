<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saklar "Kirim otomatis" pengiriman SATUSEHAT (tahap 4, lihat
 * prd/pengiriman_data_satusehat.md §4.6).
 *
 * Default OFF. Pengiriman otomatis dari selesai/revisi hanya jalan kalau
 * saklar ini ON DAN config_satusehat.is_active = 1. Dua kunci ini mencegah
 * data pasien terkirim tanpa sengaja ke production.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('config_satusehat', function (Blueprint $table) {
            $table->boolean('kirim_otomatis')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('config_satusehat', function (Blueprint $table) {
            $table->dropColumn('kirim_otomatis');
        });
    }
};

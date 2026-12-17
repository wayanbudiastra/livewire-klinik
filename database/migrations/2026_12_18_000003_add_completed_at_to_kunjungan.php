<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Waktu pemeriksaan selesai -- dipakai sebagai period.end Encounter SATUSEHAT
 * (prd/pengiriman_data_satusehat.md §4.3). Kunjungan lama tidak punya nilai
 * ini (NULL); tidak diisi otomatis dari updated_at karena itu bisa berubah
 * oleh aksi lain setelah selesai.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kunjungan', function (Blueprint $table) {
            $table->dateTime('completed_at')->nullable()->after('waktu_panggil');
        });
    }

    public function down(): void
    {
        Schema::table('kunjungan', function (Blueprint $table) {
            $table->dropColumn('completed_at');
        });
    }
};

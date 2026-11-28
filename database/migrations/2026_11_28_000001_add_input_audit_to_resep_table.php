<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resep', function (Blueprint $table) {
            $table->string('sumber_input', 20)->default('pemeriksaan')->after('catatan');
            $table->foreignId('input_oleh')->nullable()
                ->constrained('users')->nullOnDelete()->after('sumber_input');
            $table->timestamp('input_at')->nullable()->after('input_oleh');

            $table->index(['sumber_input', 'input_at']);
        });
    }

    public function down(): void
    {
        Schema::table('resep', function (Blueprint $table) {
            $table->dropIndex(['sumber_input', 'input_at']);
            $table->dropConstrainedForeignId('input_oleh');
            $table->dropColumn('sumber_input');
            $table->dropColumn('input_at');
        });
    }
};

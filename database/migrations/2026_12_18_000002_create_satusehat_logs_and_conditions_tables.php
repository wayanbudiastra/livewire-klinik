<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log pengiriman SATUSEHAT dan Condition per diagnosa (prd/pengiriman_data_satusehat.md §4.1).
 *
 * - satusehat_logs: audit setiap request. request_ringkas/response_ringkas
 *   TIDAK boleh memuat identitas pasien (nama, NIK, alamat, tgl lahir) --
 *   CLAUDE.md §5. Pembatasan ini ditegakkan di service, bukan di skema.
 * - satusehat_conditions: satu baris = satu diagnosa ICD-10 pada satu
 *   kunjungan di satu environment. Diagnosa asalnya di soap_note.icd_codes
 *   (JSON), jadi tabel ini menyimpan ID Condition balikan dan statusnya.
 *   Baris tidak di-hard-delete (dokumen legal).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('satusehat_logs', function (Blueprint $table) {
            $table->id();
            $table->enum('environment', ['sandbox', 'production']);
            $table->string('resource_type', 40);
            $table->string('local_type', 40)->nullable();
            $table->unsignedBigInteger('local_id')->nullable();
            $table->string('method', 10);
            $table->string('endpoint', 255);
            $table->json('request_ringkas')->nullable();
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->json('response_ringkas')->nullable();
            $table->unsignedTinyInteger('attempt')->default(1);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['resource_type', 'local_type', 'local_id'], 'satusehat_logs_resource_index');
            $table->index('created_at', 'satusehat_logs_created_index');
        });

        Schema::create('satusehat_conditions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kunjungan_id')->constrained('kunjungan')->restrictOnDelete();
            $table->foreignId('soap_note_id')->nullable()->constrained('soap_note')->restrictOnDelete();
            $table->enum('environment', ['sandbox', 'production']);
            $table->string('kode_icd10', 10);
            $table->string('nama_diagnosis', 255)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->unsignedTinyInteger('rank')->default(1);
            $table->string('remote_id', 64)->nullable();
            $table->string('status', 30)->default('pending');
            $table->text('error_msg')->nullable();
            $table->dateTime('dikirim_pada')->nullable();
            $table->timestamps();

            $table->index(['kunjungan_id', 'environment'], 'satusehat_conditions_kunjungan_env_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('satusehat_conditions');
        Schema::dropIfExists('satusehat_logs');
    }
};

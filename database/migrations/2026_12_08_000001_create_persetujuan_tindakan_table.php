<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Form Persetujuan/Penolakan Tindakan Medis (informed consent/refusal) --
     * lihat prd/persetujuan_tindakan_medis.md. Satu tabel untuk kedua jenis
     * dokumen (dibedakan kolom `status`), bukan di-merge ke surat_keterangan
     * karena aturan "SOAP harus final dulu" tidak berlaku di sini (§7.1 PRD).
     *
     * dicetak_pertama_pada & jumlah_cetak memisahkan aksi "Simpan" (menyimpan
     * data, tanpa PDF) dari "Cetak" (generate PDF, dipicu terpisah dari
     * riwayat dokumen) -- beda dari surat_keterangan yang langsung unduh PDF
     * begitu disimpan.
     */
    public function up(): void
    {
        Schema::create('persetujuan_tindakan', function (Blueprint $table) {
            $table->id();
            $table->string('nomor_dokumen', 30)->unique();
            $table->foreignId('kunjungan_id')->constrained('kunjungan')->cascadeOnDelete();
            $table->foreignId('dokter_id')->constrained('dokter')->restrictOnDelete();
            $table->enum('status', ['disetujui', 'ditolak']);
            $table->json('data');
            $table->foreignId('dibuat_oleh')->constrained('users')->restrictOnDelete();
            $table->timestamp('dibuat_pada');
            $table->timestamp('dicetak_pertama_pada')->nullable();
            $table->unsignedInteger('jumlah_cetak')->default(0);
            $table->timestamp('revised_at')->nullable();
            $table->foreignId('revised_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('revision_count')->default(0);
            $table->text('revision_reason')->nullable();
            $table->timestamps();

            $table->index(['kunjungan_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('persetujuan_tindakan');
    }
};

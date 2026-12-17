<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Enkripsi client secret SATUSEHAT yang tersimpan di config_satusehat.
 *
 * Sebelumnya sandbox_client_secret & prod_client_secret disimpan plaintext.
 * Model sekarang memakai cast 'encrypted', jadi migration ini mengubah nilai
 * lama menjadi terenkripsi. Migration ini sengaja memakai DB::table (bukan
 * model) supaya tidak terpengaruh cast yang baru.
 *
 * Idempoten: nilai yang sudah bisa didekripsi dibiarkan apa adanya, jadi
 * aman dijalankan ulang. Nilai yang tidak bisa didekripsi dianggap plaintext
 * dan dienkripsi.
 *
 * PERINGATAN: hasil enkripsi bergantung pada APP_KEY. Jangan mengganti
 * APP_KEY di server setelah migration ini jalan, karena secret tidak bisa
 * didekripsi lagi (perlu input ulang lewat Pengaturan SatuSehat).
 */
return new class extends Migration
{
    private const KOLOM = ['sandbox_client_secret', 'prod_client_secret'];

    public function up(): void
    {
        DB::table('config_satusehat')->get()->each(function ($row) {
            $update = [];

            foreach (self::KOLOM as $kolom) {
                $nilai = $row->{$kolom} ?? null;
                if ($nilai === null || $nilai === '') {
                    continue;
                }

                if ($this->sudahTerenkripsi($nilai)) {
                    continue;
                }

                $update[$kolom] = Crypt::encryptString($nilai);
            }

            if ($update) {
                DB::table('config_satusehat')->where('id', $row->id)->update($update);
            }
        });
    }

    /** Kembalikan ke plaintext (rollback). */
    public function down(): void
    {
        DB::table('config_satusehat')->get()->each(function ($row) {
            $update = [];

            foreach (self::KOLOM as $kolom) {
                $nilai = $row->{$kolom} ?? null;
                if ($nilai === null || $nilai === '') {
                    continue;
                }

                if (! $this->sudahTerenkripsi($nilai)) {
                    continue;
                }

                $update[$kolom] = Crypt::decryptString($nilai);
            }

            if ($update) {
                DB::table('config_satusehat')->where('id', $row->id)->update($update);
            }
        });
    }

    private function sudahTerenkripsi(string $nilai): bool
    {
        try {
            Crypt::decryptString($nilai);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
};

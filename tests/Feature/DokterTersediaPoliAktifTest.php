<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\DokterPoli;
use App\Models\JadwalPraktek;
use App\Models\Poli;
use App\Models\User;
use App\Services\KunjunganService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Daftar dokter tersedia (pendaftaran walk-in & appointment) hanya boleh
 * menampilkan poli yang AKTIF. Sebelumnya getDokterTersedia() cuma cek
 * dokter_poli.is_aktif -- poli yang sudah dinonaktifkan di Master Data
 * Poli tetap muncul lewat mapping dokter yang masih aktif.
 *
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class DokterTersediaPoliAktifTest extends TestCase
{
    use DatabaseTransactions;

    private function dokterDenganPoli(array $poliList): Dokter
    {
        $user = User::create([
            'nama' => 'Dokter Poli Uji ' . uniqid(),
            'email' => 'dokter-poli-' . uniqid() . '@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);

        // tgl_expired_sip > 30 hari ke depan supaya sip_status = 'aktif'.
        $dokter = Dokter::create([
            'user_id' => $user->id,
            'tgl_expired_sip' => now()->addYear()->toDateString(),
        ]);

        $hari = strtolower(now()->locale('id')->isoFormat('dddd'));
        foreach ($poliList as $poli) {
            $dp = DokterPoli::create([
                'dokter_id' => $dokter->id,
                'poli_id' => $poli->id,
                'is_aktif' => true,
            ]);
            JadwalPraktek::create([
                'dokter_poli_id' => $dp->id,
                'hari' => $hari,
                'jam_mulai' => '00:00',
                'jam_selesai' => '23:59',
                'is_aktif' => true,
            ]);
        }

        return $dokter;
    }

    private function poli(bool $aktif): Poli
    {
        return Poli::create([
            'nama' => 'Poli Uji ' . uniqid(),
            'kode' => 'PU' . substr(uniqid(), -8),
            'is_active' => $aktif,
        ]);
    }

    public function test_poli_nonaktif_tidak_muncul_di_daftar_dokter_tersedia(): void
    {
        $aktif = $this->poli(true);
        $nonaktif = $this->poli(false);
        $dokter = $this->dokterDenganPoli([$aktif, $nonaktif]);

        $d = app(KunjunganService::class)->getDokterTersedia()->firstWhere('id', $dokter->id);

        $this->assertNotNull($d, 'Dokter yang punya poli aktif harus tetap tampil');
        $poliIds = $d->dokterPoli->pluck('poli_id')->all();
        $this->assertContains($aktif->id, $poliIds);
        $this->assertNotContains($nonaktif->id, $poliIds);
    }

    public function test_dokter_yang_hanya_punya_poli_nonaktif_tidak_tampil_sama_sekali(): void
    {
        $nonaktif = $this->poli(false);
        $dokter = $this->dokterDenganPoli([$nonaktif]);

        $ada = app(KunjunganService::class)->getDokterTersedia()->contains('id', $dokter->id);

        $this->assertFalse($ada, 'Dokter tanpa poli aktif tidak boleh muncul di daftar tersedia');
    }
}

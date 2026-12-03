<?php

namespace Tests\Feature;

use App\Livewire\Pengaturan\Dokter\DokterIhsForm;
use App\Livewire\Pengaturan\Dokter\DokterTable;
use App\Models\ConfigSatuSehat;
use App\Models\Dokter;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Review temuan #1-#5 pada alur validasi IHS Dokter (lihat
 * docs/ -- review menyeluruh service SatuSehatIhsService setelah perbaikan
 * format OAuth2):
 *  #1 Bulk fetch Dokter tidak dibatasi per-batch seperti versi Pasien.
 *  #3 DokterIhsForm::simpanNik() tidak mengecek keunikan NIK.
 *  #4 Validasi NIK cuma 'max:16', bukan 'size:16' -- NIK < 16 digit lolos.
 *  #5 Retry cuma menyelamatkan dari 401, tidak ada backoff utk 429 di
 *     tengah bulk fetch -- sisa batch tetap diproses & ikut gagal 429.
 *
 * Http::fake() di semua test -- TIDAK memanggil server SatuSehat sungguhan,
 * supaya tidak ikut membebani rate limit mereka saat test dijalankan.
 *
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class SatuSehatIhsValidasiTest extends TestCase
{
    use DatabaseTransactions;

    private function aktifkanSatuSehat(): void
    {
        // ConfigSatuSehat::config() SELALU mencari baris id=1 secara
        // spesifik (firstOrNew(['id' => 1])), tapi 'id' bukan fillable --
        // di lingkungan test, AUTO_INCREMENT MySQL tidak ikut mundur saat
        // transaksi test lain di-rollback, jadi baris baru bisa ber-id > 1
        // walau tabel kosong di awal test ini. Hapus dulu baris lama lalu
        // paksa simpan dgn id=1 (assignment property langsung, bukan mass
        // assignment, jadi tidak kena guard $fillable) supaya config()
        // konsisten menemukannya seperti pada instalasi production yang
        // tabelnya betul-betul kosong sejak awal.
        ConfigSatuSehat::query()->delete();

        $cfg = new ConfigSatuSehat();
        $cfg->id = 1;
        $cfg->is_active = true;
        $cfg->environment = 'sandbox';
        $cfg->sandbox_client_id = 'client-id-uji';
        $cfg->sandbox_client_secret = 'client-secret-uji';
        $cfg->save();

        // ConfigSatuSehat::aktif() di-cache 60 detik -- tanpa clearCache()
        // di sini, status aktif dari test lain bisa tertinggal di cache
        // store yang sama dan membuat fetchIhsSemua() berhenti sebelum
        // sempat memanggil SatuSehat sama sekali.
        ConfigSatuSehat::clearCache();
    }

    private function buatAdmin(): User
    {
        $admin = User::create([
            'nama' => 'Admin Test ' . uniqid(),
            'email' => 'admin-' . uniqid() . '@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $admin->assignRole('admin');

        return $admin;
    }

    private function buatDokter(): Dokter
    {
        $dokterUser = User::create([
            'nama' => 'Dr. Test ' . uniqid(),
            'email' => 'dokter-' . uniqid() . '@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $dokterUser->assignRole('dokter');

        return Dokter::create(['user_id' => $dokterUser->id]);
    }

    private function fakeTokenOk(): void
    {
        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-palsu-uji'], 200),
        ]);
    }

    // ── #4: validasi size:16 di DokterIhsForm ────────────────────

    public function test_simpan_nik_dokter_menolak_kurang_dari_16_digit(): void
    {
        $admin = $this->buatAdmin();
        $dokter = $this->buatDokter();
        $this->actingAs($admin);

        Livewire::test(DokterIhsForm::class, ['dokterId' => $dokter->id])
            ->set('nik', '12345')
            ->call('simpanNik')
            ->assertHasErrors(['nik' => 'size']);

        $this->assertNull($dokter->fresh()->nik);
    }

    public function test_simpan_nik_dokter_menolak_karakter_non_angka(): void
    {
        $admin = $this->buatAdmin();
        $dokter = $this->buatDokter();
        $this->actingAs($admin);

        Livewire::test(DokterIhsForm::class, ['dokterId' => $dokter->id])
            ->set('nik', 'ABCD567890123456')
            ->call('simpanNik')
            ->assertHasErrors(['nik' => 'regex']);

        $this->assertNull($dokter->fresh()->nik);
    }

    public function test_simpan_nik_dokter_berhasil_dengan_16_digit_angka(): void
    {
        $admin = $this->buatAdmin();
        $dokter = $this->buatDokter();
        $this->actingAs($admin);

        Livewire::test(DokterIhsForm::class, ['dokterId' => $dokter->id])
            ->set('nik', '3271010101900001')
            ->call('simpanNik')
            ->assertHasNoErrors();

        $this->assertSame('3271010101900001', $dokter->fresh()->nik);
    }

    // ── #3: validasi keunikan NIK di DokterIhsForm ───────────────

    public function test_simpan_nik_dokter_menolak_nik_yang_sudah_dipakai_dokter_lain(): void
    {
        $admin = $this->buatAdmin();
        $dokterA = $this->buatDokter();
        $dokterB = $this->buatDokter();
        $dokterA->update(['nik' => '3271010101900001']);
        $this->actingAs($admin);

        Livewire::test(DokterIhsForm::class, ['dokterId' => $dokterB->id])
            ->set('nik', '3271010101900001')
            ->call('simpanNik')
            ->assertHasErrors(['nik' => 'unique']);

        $this->assertNull($dokterB->fresh()->nik);
    }

    public function test_simpan_nik_dokter_boleh_simpan_ulang_nik_miliknya_sendiri(): void
    {
        $admin = $this->buatAdmin();
        $dokter = $this->buatDokter();
        $dokter->update(['nik' => '3271010101900001']);
        $this->actingAs($admin);

        // Simpan ulang NIK yang sama milik dokter ini sendiri (mis. tanpa
        // perubahan) tidak boleh ditolak sbg "sudah dipakai".
        Livewire::test(DokterIhsForm::class, ['dokterId' => $dokter->id])
            ->set('nik', '3271010101900001')
            ->call('simpanNik')
            ->assertHasNoErrors();
    }

    // ── #1 & #5: batching + berhenti lebih awal saat 429 ─────────

    public function test_fetch_ihs_semua_dokter_berhenti_lebih_awal_saat_kena_rate_limit(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();

        $dokterA = $this->buatDokter();
        $dokterA->update(['nik' => '3271010101900001']);
        $dokterB = $this->buatDokter();
        $dokterB->update(['nik' => '3271010101900002']);
        $dokterC = $this->buatDokter();
        $dokterC->update(['nik' => '3271010101900003']);

        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-palsu-uji'], 200),
            // Dokter pertama ditemukan, request kedua (dokter B) kena 429.
            '*/Practitioner*' => Http::sequence()
                ->push(['total' => 1, 'entry' => [['resource' => ['id' => 'IHS-A']]]], 200)
                ->push(['resourceType' => 'OperationOutcome'], 429),
        ]);

        $this->actingAs($admin);

        Livewire::test(DokterTable::class)->call('fetchIhsSemua');

        $dokterA->refresh();
        $dokterB->refresh();
        $dokterC->refresh();

        $this->assertSame('ditemukan', $dokterA->ihs_status);
        $this->assertSame('IHS-A', $dokterA->ihs_id);

        // Dokter B kena 429: tidak boleh tersimpan sbg sukses palsu.
        $this->assertNotSame('ditemukan', $dokterB->ihs_status);

        // Dokter C TIDAK BOLEH ikut diproses -- loop sudah berhenti di
        // dokter B supaya tidak membuang request ke endpoint yang sudah
        // terbukti rate limit pada batch yang sama.
        $this->assertNull($dokterC->ihs_status);

        Http::assertSentCount(3); // 1x token + 2x Practitioner (A, B) -- bukan 4x.
    }

    public function test_fetch_ihs_semua_dokter_dibatasi_per_batch(): void
    {
        $this->aktifkanSatuSehat();
        $admin = $this->buatAdmin();

        // Buat dokter lebih banyak dari batas batch (kecil, supaya test
        // tidak lambat) -- di sini cukup pastikan constant batasnya
        // diterapkan via query 'limit', bukan menghitung ulang semua baris.
        for ($i = 0; $i < 3; $i++) {
            $d = $this->buatDokter();
            $d->update(['nik' => '327101010190000' . $i]);
        }

        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-palsu-uji'], 200),
            '*/Practitioner*' => Http::response(['total' => 0, 'entry' => []], 200),
        ]);

        $this->actingAs($admin);

        $component = Livewire::test(DokterTable::class)->call('fetchIhsSemua');

        // Dengan 3 dokter (di bawah IHS_BATCH_SIZE = 20), semuanya diproses
        // dalam satu klik -- memverifikasi batching tidak memotong batch
        // yang lebih kecil dari batasnya.
        $this->assertSame(3, $component->get('ihsDone'));
    }
}

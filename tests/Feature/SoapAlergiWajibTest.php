<?php

namespace Tests\Feature;

use App\Livewire\Pemeriksaan\SoapNote as SoapNoteLivewire;
use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\PasienAlergi;
use App\Models\SoapNote as SoapNoteModel;
use App\Models\User;
use App\Services\Pemeriksaan\AlergiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Aturan wajib alergi saat menyimpan SOAP (docs/PRD_alergi_satusehat.md, keputusan 21/12):
 * SOAP hanya tersimpan jika ada alergi tercatat, atau pasien dicentang "Tidak Ada Alergi".
 */
class SoapAlergiWajibTest extends TestCase
{
    use DatabaseTransactions;

    /** @return array{dokterUser: User, kunjungan: Kunjungan} */
    private function buatKunjungan(): array
    {
        $dokterUser = User::create([
            'nama' => 'Dr. Wajib', 'email' => 'wajib-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $dokterUser->assignRole('dokter');
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);

        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(), 'nama' => 'Pasien Wajib', 'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'alamat' => 'Jl. Test', 'telepon' => '08123',
        ]);

        $kunjungan = Kunjungan::create([
            'nomor_antrean' => 'A-'.uniqid(), 'pasien_id' => $pasien->id, 'dokter_id' => $dokter->id,
            'status' => 'dalam_pemeriksaan', 'tanggal' => now(),
        ]);

        return compact('dokterUser', 'kunjungan');
    }

    private function catatAlergi(Kunjungan $kunjungan, User $user): void
    {
        app(AlergiService::class)->tambah($kunjungan, [
            'kategori' => 'environment', 'tipe_input' => 'default', 'zat_nama' => 'House dust / Debu rumah',
            'kode' => '232347008', 'severity' => 'mild', 'status_klinis' => 'active', 'verifikasi' => 'confirmed',
        ], $user);
    }

    public function test_soap_tidak_tersimpan_tanpa_alergi_dan_tanpa_centang(): void
    {
        ['dokterUser' => $dokterUser, 'kunjungan' => $kunjungan] = $this->buatKunjungan();
        $this->actingAs($dokterUser);

        Livewire::test(SoapNoteLivewire::class, ['kunjunganId' => $kunjungan->id])
            ->set('sChiefComplaint', 'Keluhan uji')
            ->call('simpan');

        $this->assertFalse(SoapNoteModel::where('kunjungan_id', $kunjungan->id)->exists());
    }

    public function test_centang_tidak_ada_alergi_disimpan_sebagai_tidak_ada(): void
    {
        ['dokterUser' => $dokterUser, 'kunjungan' => $kunjungan] = $this->buatKunjungan();
        $this->actingAs($dokterUser);

        Livewire::test(SoapNoteLivewire::class, ['kunjunganId' => $kunjungan->id])
            ->set('sChiefComplaint', 'Keluhan uji')
            ->set('tidakAdaAlergi', true)
            ->call('simpan')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('soap_note', ['kunjungan_id' => $kunjungan->id, 'alergi_status' => 'tidak_ada']);
    }

    public function test_alergi_tercatat_membuat_status_ada(): void
    {
        ['dokterUser' => $dokterUser, 'kunjungan' => $kunjungan] = $this->buatKunjungan();
        $this->catatAlergi($kunjungan, $dokterUser);
        $this->actingAs($dokterUser);

        Livewire::test(SoapNoteLivewire::class, ['kunjunganId' => $kunjungan->id])
            ->set('sChiefComplaint', 'Keluhan uji')
            ->call('simpan')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('soap_note', ['kunjungan_id' => $kunjungan->id, 'alergi_status' => 'ada']);
    }

    public function test_centang_tidak_bisa_dipakai_jika_sudah_ada_alergi(): void
    {
        ['dokterUser' => $dokterUser, 'kunjungan' => $kunjungan] = $this->buatKunjungan();
        $this->catatAlergi($kunjungan, $dokterUser);
        $this->actingAs($dokterUser);

        Livewire::test(SoapNoteLivewire::class, ['kunjunganId' => $kunjungan->id])
            ->set('tidakAdaAlergi', true)
            ->assertSet('tidakAdaAlergi', false);
    }

    public function test_centang_tersimpan_tidak_lolos_jika_alergi_ditambahkan_di_luar_komponen(): void
    {
        ['dokterUser' => $dokterUser, 'kunjungan' => $kunjungan] = $this->buatKunjungan();
        SoapNoteModel::create(['kunjungan_id' => $kunjungan->id, 'alergi_status' => 'tidak_ada']);
        $this->catatAlergi($kunjungan, $dokterUser);
        $this->actingAs($dokterUser);

        // Komponen memuat centang "tidak_ada" dari database, lalu alergi sudah ada: simpan harus ditolak.
        Livewire::test(SoapNoteLivewire::class, ['kunjunganId' => $kunjungan->id])
            ->assertSet('tidakAdaAlergi', true)
            ->set('sChiefComplaint', 'Keluhan uji')
            ->call('simpan');

        $this->assertDatabaseMissing('soap_note', ['kunjungan_id' => $kunjungan->id, 's_chief_complaint' => 'Keluhan uji']);
        $this->assertSame(1, PasienAlergi::where('kunjungan_id', $kunjungan->id)->count());
    }
}

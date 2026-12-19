<?php

namespace Tests\Feature;

use App\Livewire\Pemeriksaan\DetailPemeriksaan;
use App\Models\AsesmenPerawat;
use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * TD diisi sebagai dua input (sistolik dan diastolik) pada form pemeriksaan fisik,
 * sesuai prd/pemeriksaan_fisik_satusehat.md tahap 1.
 */
class TekananDarahDuaInputTest extends TestCase
{
    use DatabaseTransactions;

    private function buatKunjungan(): Kunjungan
    {
        $dokterUser = User::create([
            'nama' => 'Dr. Uji '.uniqid(), 'email' => 'dokter-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $dokterUser->assignRole('dokter');
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);

        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(), 'nama' => 'Pasien Uji', 'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'alamat' => 'Jl. Uji', 'telepon' => '08123',
        ]);

        $kunjungan = Kunjungan::create([
            'nomor_antrean' => 'A-'.uniqid(), 'pasien_id' => $pasien->id, 'dokter_id' => $dokter->id,
            'status' => 'dalam_pemeriksaan', 'tanggal' => now(),
        ]);

        $this->actingAs($dokterUser);

        return $kunjungan;
    }

    public function test_pecah_dan_gabung_tekanan_darah(): void
    {
        $this->assertSame([120, 80], AsesmenPerawat::pecahTekanan('120/80'));
        $this->assertSame([120, 80], AsesmenPerawat::pecahTekanan(' 120 / 80 '));
        $this->assertSame([null, null], AsesmenPerawat::pecahTekanan('120'));
        $this->assertSame([null, null], AsesmenPerawat::pecahTekanan(null));

        $this->assertSame('120/80', AsesmenPerawat::gabungTekanan(120, 80));
        $this->assertNull(AsesmenPerawat::gabungTekanan(120, null));
    }

    public function test_simpan_dua_input_mengisi_kolom_terpisah_dan_string_gabungan(): void
    {
        $kunjungan = $this->buatKunjungan();

        Livewire::test(DetailPemeriksaan::class, ['kunjunganId' => $kunjungan->id])
            ->set('tekananSistolik', '120')
            ->set('tekananDiastolik', '80')
            ->call('simpanVitals');

        $a = AsesmenPerawat::where('kunjungan_id', $kunjungan->id)->first();
        $this->assertSame(120, (int) $a->tekanan_sistolik);
        $this->assertSame(80, (int) $a->tekanan_diastolik);
        $this->assertSame('120/80', $a->tekanan_darah);
    }

    public function test_menolak_sistolik_yang_tidak_lebih_besar_dari_diastolik(): void
    {
        $kunjungan = $this->buatKunjungan();

        Livewire::test(DetailPemeriksaan::class, ['kunjunganId' => $kunjungan->id])
            ->set('tekananSistolik', '80')
            ->set('tekananDiastolik', '90')
            ->call('simpanVitals')
            ->assertHasErrors(['tekananSistolik']);

        $this->assertNull(AsesmenPerawat::where('kunjungan_id', $kunjungan->id)->value('tekanan_sistolik'));
    }

    public function test_menolak_hanya_satu_dari_sistolik_atau_diastolik(): void
    {
        $kunjungan = $this->buatKunjungan();

        Livewire::test(DetailPemeriksaan::class, ['kunjunganId' => $kunjungan->id])
            ->set('tekananSistolik', '120')
            ->set('tekananDiastolik', '')
            ->call('simpanVitals')
            ->assertHasErrors(['tekananDiastolik']);
    }

    public function test_data_lama_yang_hanya_string_dipecah_untuk_ditampilkan(): void
    {
        $kunjungan = $this->buatKunjungan();
        AsesmenPerawat::create([
            'kunjungan_id' => $kunjungan->id,
            'tekanan_darah' => '118/76',
        ]);

        Livewire::test(DetailPemeriksaan::class, ['kunjunganId' => $kunjungan->id])
            ->assertSet('tekananSistolik', '118')
            ->assertSet('tekananDiastolik', '76');
    }
}

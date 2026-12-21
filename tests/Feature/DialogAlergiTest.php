<?php

namespace Tests\Feature;

use App\Livewire\Pemeriksaan\DialogAlergi;
use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\PasienAlergi;
use App\Models\SoapNote;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Dialog isian alergi di SOAP (docs/PRD_alergi_satusehat.md).
 */
class DialogAlergiTest extends TestCase
{
    use DatabaseTransactions;

    private function dokter(): User
    {
        $user = User::create([
            'nama' => 'Dr. Dialog', 'email' => 'dialog-dokter-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $user->assignRole('dokter');
        Dokter::create(['user_id' => $user->id]);

        return $user;
    }

    private function kunjungan(User $dokterUser): Kunjungan
    {
        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(), 'nama' => 'Pasien Dialog', 'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'alamat' => 'Jl. Test', 'telepon' => '08123',
        ]);

        return Kunjungan::create([
            'nomor_antrean' => 'A-'.uniqid(), 'pasien_id' => $pasien->id,
            'dokter_id' => Dokter::where('user_id', $dokterUser->id)->value('id'),
            'status' => 'dalam_pemeriksaan', 'tanggal' => now(),
        ]);
    }

    private function isiDebuRumah($komponen): void
    {
        $komponen->set('tipe', 'default')
            ->set('zatNama', 'House dust / Debu rumah')
            ->set('kode', '232347008')
            ->set('kategori', 'environment')
            ->set('reaksi', 'Ruam (misalnya urtikaria atau dermatitis alergi)')
            ->set('severity', 'mild')
            ->set('statusKlinis', 'active')
            ->set('verifikasi', 'confirmed');
    }

    public function test_dokter_bisa_menambah_alergi_lewat_dialog(): void
    {
        $dokter = $this->dokter();
        $kunjungan = $this->kunjungan($dokter);

        $komponen = Livewire::actingAs($dokter)->test(DialogAlergi::class, ['kunjunganId' => $kunjungan->id])
            ->call('buka')
            ->assertSet('open', true);
        $this->isiDebuRumah($komponen);
        $komponen->call('simpan');

        $this->assertDatabaseHas('pasien_alergi', [
            'kunjungan_id' => $kunjungan->id,
            'zat_nama' => 'House dust / Debu rumah',
            'kode_sistem' => 'snomed',
            'manifestasi_display' => 'Ruam (misalnya urtikaria atau dermatitis alergi)',
        ]);
    }

    public function test_alergi_tanpa_severity_tidak_tersimpan(): void
    {
        $dokter = $this->dokter();
        $kunjungan = $this->kunjungan($dokter);

        $komponen = Livewire::actingAs($dokter)->test(DialogAlergi::class, ['kunjunganId' => $kunjungan->id])
            ->call('buka');
        $this->isiDebuRumah($komponen);
        $komponen->set('severity', '')->call('simpan');

        $this->assertSame(0, PasienAlergi::where('kunjungan_id', $kunjungan->id)->count());
    }

    public function test_pengguna_tanpa_izin_soap_tidak_bisa_menambah_alergi(): void
    {
        $dokter = $this->dokter();
        $kunjungan = $this->kunjungan($dokter);
        $tanpaIzin = User::create([
            'nama' => 'Tanpa Izin', 'email' => 'tanpa-izin-alergi-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);

        $komponen = Livewire::actingAs($tanpaIzin)->test(DialogAlergi::class, ['kunjunganId' => $kunjungan->id])
            ->call('buka');
        $this->isiDebuRumah($komponen);
        $komponen->call('simpan');

        $this->assertSame(0, PasienAlergi::where('kunjungan_id', $kunjungan->id)->count());
    }

    public function test_alergi_tidak_bisa_ditambah_setelah_soap_final(): void
    {
        $dokter = $this->dokter();
        $kunjungan = $this->kunjungan($dokter);
        SoapNote::create([
            'kunjungan_id' => $kunjungan->id, 'is_final' => true, 'finalized_at' => now(), 'finalized_by' => $dokter->id,
        ]);

        $komponen = Livewire::actingAs($dokter)->test(DialogAlergi::class, ['kunjunganId' => $kunjungan->id])
            ->call('buka');
        $this->isiDebuRumah($komponen);
        $komponen->call('simpan');

        $this->assertSame(0, PasienAlergi::where('kunjungan_id', $kunjungan->id)->count());
    }

    public function test_dokter_bisa_menonaktifkan_alergi_dengan_alasan(): void
    {
        $dokter = $this->dokter();
        $kunjungan = $this->kunjungan($dokter);

        $komponen = Livewire::actingAs($dokter)->test(DialogAlergi::class, ['kunjunganId' => $kunjungan->id])
            ->call('buka');
        $this->isiDebuRumah($komponen);
        $komponen->call('simpan');

        $alergi = PasienAlergi::where('kunjungan_id', $kunjungan->id)->firstOrFail();
        $komponen->set("alasanNonaktif.{$alergi->id}", 'Salah input, bukan alergi')
            ->call('nonaktifkan', $alergi->id);

        $this->assertDatabaseHas('pasien_alergi', ['id' => $alergi->id, 'status_klinis' => 'inactive']);
        $this->assertSame(1, PasienAlergi::where('kunjungan_id', $kunjungan->id)->count());
    }
}

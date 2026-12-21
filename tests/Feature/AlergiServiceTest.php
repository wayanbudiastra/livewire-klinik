<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\PasienAlergi;
use App\Models\SoapNote;
use App\Models\User;
use App\Services\Pemeriksaan\AlergiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Pencatatan dan penonaktifan alergi terstruktur (docs/PRD_alergi_satusehat.md).
 */
class AlergiServiceTest extends TestCase
{
    use DatabaseTransactions;

    private AlergiService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(AlergiService::class);
    }

    private function pengguna(): User
    {
        return User::create([
            'nama' => 'Perawat Alergi', 'email' => 'alergi-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
    }

    private function kunjungan(): Kunjungan
    {
        $dokterUser = User::create([
            'nama' => 'Dr. Alergi', 'email' => 'dokter-alergi-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $dokterUser->assignRole('dokter');
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);

        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(), 'nama' => 'Pasien Alergi', 'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'alamat' => 'Jl. Test', 'telepon' => '08123',
        ]);

        return Kunjungan::create([
            'nomor_antrean' => 'A-'.uniqid(), 'pasien_id' => $pasien->id, 'dokter_id' => $dokter->id,
            'status' => 'dalam_pemeriksaan', 'tanggal' => now(),
        ]);
    }

    /** @return array<string, string> */
    private function dataDebuRumah(array $ubah = []): array
    {
        return array_merge([
            'kategori' => 'environment',
            'tipe_input' => 'default',
            'zat_nama' => 'House dust / Debu rumah',
            'kode' => '232347008',
            'severity' => 'mild',
            'status_klinis' => 'active',
            'verifikasi' => 'confirmed',
        ], $ubah);
    }

    public function test_alergi_lengkap_tercatat_dan_terikat_ke_kunjungan(): void
    {
        $kunjungan = $this->kunjungan();
        $user = $this->pengguna();

        $alergi = $this->service->tambah($kunjungan, $this->dataDebuRumah(), $user);

        $this->assertSame($kunjungan->pasien_id, $alergi->pasien_id);
        $this->assertSame($kunjungan->id, $alergi->kunjungan_id);
        $this->assertSame('snomed', $alergi->kode_sistem);
        $this->assertSame($user->id, $alergi->dicatat_oleh);
        $this->assertNotNull(Activity::where('log_name', 'alergi')->where('subject_id', $alergi->id)->first());
    }

    public function test_tipe_zat_aktif_memakai_kode_kfa_produk(): void
    {
        $kunjungan = $this->kunjungan();

        $alergi = $this->service->tambah($kunjungan, $this->dataDebuRumah([
            'kategori' => 'medication',
            'tipe_input' => 'zat_aktif',
            'zat_nama' => 'Azithromycin 500 mg Tablet',
            'kode' => '93000359',
        ]), $this->pengguna());

        $this->assertSame('kfa', $alergi->kode_sistem);
        $this->assertSame('93000359', $alergi->kode);
    }

    public function test_severity_status_dan_verifikasi_wajib_dipilih(): void
    {
        $kunjungan = $this->kunjungan();

        foreach (['severity', 'status_klinis', 'verifikasi'] as $kolom) {
            $data = $this->dataDebuRumah([$kolom => null]);
            try {
                $this->service->tambah($kunjungan, $data, $this->pengguna());
                $this->fail("Kolom {$kolom} kosong seharusnya ditolak.");
            } catch (InvalidArgumentException) {
                // diharapkan
            }
        }

        $this->assertSame(0, PasienAlergi::where('kunjungan_id', $kunjungan->id)->count());
    }

    public function test_kode_snomed_yang_bukan_angka_ditolak(): void
    {
        $kunjungan = $this->kunjungan();

        $this->expectException(InvalidArgumentException::class);
        $this->service->tambah($kunjungan, $this->dataDebuRumah(['kode' => 'DEBU-RUMAH']), $this->pengguna());
    }

    public function test_kode_kfa_terlalu_pendek_ditolak(): void
    {
        $kunjungan = $this->kunjungan();

        $this->expectException(InvalidArgumentException::class);
        $this->service->tambah($kunjungan, $this->dataDebuRumah([
            'tipe_input' => 'zat_aktif', 'kode' => '9300',
        ]), $this->pengguna());
    }

    public function test_alergi_ditolak_jika_soap_sudah_final(): void
    {
        $kunjungan = $this->kunjungan();
        $pengguna = $this->pengguna();
        SoapNote::create(['kunjungan_id' => $kunjungan->id, 'is_final' => true, 'finalized_at' => now(), 'finalized_by' => $pengguna->id]);

        try {
            $this->service->tambah($kunjungan->fresh(), $this->dataDebuRumah(), $pengguna);
            $this->fail('Alergi tidak boleh ditambah setelah SOAP final.');
        } catch (InvalidArgumentException) {
            // diharapkan
        }

        $this->assertSame(0, PasienAlergi::where('kunjungan_id', $kunjungan->id)->count());
    }

    public function test_nonaktifkan_tidak_menghapus_data_dan_tercatat(): void
    {
        $kunjungan = $this->kunjungan();
        $user = $this->pengguna();
        $alergi = $this->service->tambah($kunjungan, $this->dataDebuRumah(), $user);

        $this->service->nonaktifkan($alergi, 'Sudah tidak alergi setelah tes ulang', $user);

        $this->assertDatabaseHas('pasien_alergi', ['id' => $alergi->id, 'status_klinis' => 'inactive']);
        $log = Activity::where('log_name', 'alergi')->where('subject_id', $alergi->id)->latest('id')->first();
        $this->assertSame('active', $log->properties['sebelum']['status_klinis']);
        $this->assertSame('inactive', $log->properties['sesudah']['status_klinis']);
    }

    public function test_alasan_penonaktifan_terlalu_pendek_ditolak(): void
    {
        $kunjungan = $this->kunjungan();
        $user = $this->pengguna();
        $alergi = $this->service->tambah($kunjungan, $this->dataDebuRumah(), $user);

        $this->expectException(InvalidArgumentException::class);
        $this->service->nonaktifkan($alergi, 'ok', $user);
    }

    public function test_nonaktifkan_ditolak_jika_soap_sudah_final(): void
    {
        $kunjungan = $this->kunjungan();
        $user = $this->pengguna();
        $alergi = $this->service->tambah($kunjungan, $this->dataDebuRumah(), $user);
        SoapNote::create(['kunjungan_id' => $kunjungan->id, 'is_final' => true, 'finalized_at' => now(), 'finalized_by' => $user->id]);

        try {
            $this->service->nonaktifkan($alergi->fresh(), 'Alasan yang cukup panjang', $user);
            $this->fail('Penonaktifan setelah SOAP final seharusnya ditolak.');
        } catch (InvalidArgumentException) {
            // diharapkan
        }

        $this->assertDatabaseHas('pasien_alergi', ['id' => $alergi->id, 'status_klinis' => 'active']);
    }
}

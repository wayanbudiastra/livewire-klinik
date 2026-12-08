<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\PersetujuanTindakan;
use App\Models\User;
use App\Services\Pemeriksaan\PersetujuanTindakanService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Fase 1 (fondasi) -- Form Persetujuan/Penolakan Tindakan Medis.
 * Lihat prd/persetujuan_tindakan_medis.md §13.
 *
 * Fase ini cuma mencakup: migration, model, PersetujuanTindakanService::
 * simpan() (TANPA render PDF -- itu Fase 2/3, lihat PRD §4.9/§5.1), dan
 * permission. Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class PersetujuanTindakanTest extends TestCase
{
    use DatabaseTransactions;

    private User $dokterUser;

    private Dokter $dokter;

    private Kunjungan $kunjungan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dokterUser = User::create([
            'nama' => 'Dr. Gina '.uniqid(), 'email' => 'dokter-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $this->dokterUser->assignRole('dokter');
        $this->dokter = Dokter::create(['user_id' => $this->dokterUser->id]);

        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(), 'nama' => 'Budi Santoso', 'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1980-01-01', 'jenis_kelamin' => 'L', 'alamat' => 'Jl. Mawar No. 5', 'telepon' => '08123',
        ]);

        $this->kunjungan = Kunjungan::create([
            'nomor_antrean' => 'A-'.uniqid(), 'pasien_id' => $pasien->id, 'dokter_id' => $this->dokter->id,
            'status' => 'dalam_pemeriksaan', 'tanggal' => now(),
        ]);
    }

    private function inputValid(array $override = []): array
    {
        return array_merge([
            'dokter_id' => $this->dokter->id,
            'status' => 'disetujui',
            'pemberi_informasi' => 'dr. Gina Maharani',
            'penerima_informasi' => 'Ny. Siti (istri pasien)',
            'dokumentasi_informasi' => [
                ['jenis' => 'diagnosis', 'isi' => 'Apendisitis akut', 'tanda' => true],
                ['jenis' => 'risiko', 'isi' => 'Infeksi luka operasi, perdarahan', 'tanda' => true],
            ],
            'nama_tindakan' => 'Appendektomi (Operasi Usus Buntu)',
            'pemberi_persetujuan' => [
                'nama' => 'Siti Aminah', 'tempat_lahir' => 'Denpasar', 'tanggal_lahir' => '1985-03-12',
                'jenis_kelamin' => 'P', 'alamat' => 'Jl. Mawar No. 5', 'no_ktp' => '5171xxxxxxxxxxxx',
                'no_telepon' => '08123456789',
            ],
            'hubungan_dengan_pasien' => 'istri',
            'pasien_tindakan' => [
                'nama' => 'Budi Santoso', 'no_rm' => 'RM-000123',
                'tempat_lahir' => 'Denpasar', 'tanggal_lahir' => '1980-01-01', 'jenis_kelamin' => 'L',
            ],
            'nama_saksi' => 'Agus Wijaya',
        ], $override);
    }

    public function test_dokumen_tersimpan_dengan_nomor_dan_data_lengkap(): void
    {
        $dok = app(PersetujuanTindakanService::class)->simpan($this->kunjungan, $this->inputValid(), $this->dokterUser->id);

        $this->assertMatchesRegularExpression('/^PTM-\d{6}-\d{4}$/', $dok->nomor_dokumen);
        $this->assertSame($this->kunjungan->id, $dok->kunjungan_id);
        $this->assertSame($this->dokter->id, $dok->dokter_id);
        $this->assertSame('disetujui', $dok->status);
        $this->assertSame($this->dokterUser->id, $dok->dibuat_oleh);
        $this->assertNotNull($dok->dibuat_pada);
        $this->assertNull($dok->dicetak_pertama_pada, 'Belum ada aksi Cetak -- harus null (PRD §5.1)');
        $this->assertSame(0, $dok->jumlah_cetak);

        $this->assertSame('Appendektomi (Operasi Usus Buntu)', $dok->data['nama_tindakan']);
        $this->assertSame('Siti Aminah', $dok->data['pemberi_persetujuan']['nama']);
        $this->assertSame('istri', $dok->data['hubungan_dengan_pasien']);
        $this->assertSame('Agus Wijaya', $dok->data['nama_saksi']);
    }

    public function test_simpan_tidak_mengisi_dicetak_pertama_pada_atau_jumlah_cetak(): void
    {
        // simpan() (langkah "Simpan", PRD §5.1) murni menyimpan row, tidak
        // ada side-effect PDF/pencatatan cetak -- itu tugas cetak() (§5.2,
        // Fase 2), dipicu terpisah dari baris Riwayat.
        $dok = app(PersetujuanTindakanService::class)->simpan($this->kunjungan, $this->inputValid(), $this->dokterUser->id);

        $this->assertNull($dok->dicetak_pertama_pada);
        $this->assertSame(0, $dok->jumlah_cetak);
    }

    public function test_checklist_dokumentasi_informasi_selalu_lengkap_10_baris_walau_input_sebagian(): void
    {
        $dok = app(PersetujuanTindakanService::class)->simpan($this->kunjungan, $this->inputValid(), $this->dokterUser->id);

        $this->assertCount(10, $dok->data['dokumentasi_informasi']);
        $jenisTersimpan = collect($dok->data['dokumentasi_informasi'])->pluck('jenis')->all();
        $this->assertSame(array_keys(PersetujuanTindakanService::JENIS_DOKUMENTASI_INFORMASI), $jenisTersimpan);

        $diagnosis = collect($dok->data['dokumentasi_informasi'])->firstWhere('jenis', 'diagnosis');
        $this->assertTrue($diagnosis['tanda']);
        $this->assertSame('Apendisitis akut', $diagnosis['isi']);

        $tataCara = collect($dok->data['dokumentasi_informasi'])->firstWhere('jenis', 'tata_cara');
        $this->assertFalse($tataCara['tanda'], 'Baris yang tidak diisi harus tetap ada (tanda=false), bukan hilang');
        $this->assertNull($tataCara['isi']);
    }

    public function test_minimal_satu_baris_checklist_wajib_ditandai_dan_diisi(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Dokumentasi Pemberian Informasi');

        app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid(['dokumentasi_informasi' => []]),
            $this->dokterUser->id
        );
    }

    public function test_checklist_ditolak_kalau_tanda_dicentang_tapi_isi_kosong(): void
    {
        $this->expectException(\DomainException::class);

        app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid(['dokumentasi_informasi' => [
                ['jenis' => 'diagnosis', 'isi' => '', 'tanda' => true],
            ]]),
            $this->dokterUser->id
        );
    }

    public function test_status_wajib_dipilih(): void
    {
        $this->expectException(\DomainException::class);

        app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid(['status' => null]),
            $this->dokterUser->id
        );
    }

    public function test_nama_tindakan_wajib_diisi(): void
    {
        $this->expectException(\DomainException::class);

        app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid(['nama_tindakan' => '  ']),
            $this->dokterUser->id
        );
    }

    public function test_hubungan_dengan_pasien_wajib_dipilih(): void
    {
        $this->expectException(\DomainException::class);

        app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid(['hubungan_dengan_pasien' => null]),
            $this->dokterUser->id
        );
    }

    public function test_hubungan_lainnya_wajib_isi_teks_kalau_pilih_lainnya(): void
    {
        $this->expectException(\DomainException::class);

        app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid(['hubungan_dengan_pasien' => 'lainnya', 'hubungan_lainnya' => '']),
            $this->dokterUser->id
        );
    }

    public function test_hubungan_lainnya_tersimpan_kalau_diisi(): void
    {
        $dok = app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid(['hubungan_dengan_pasien' => 'lainnya', 'hubungan_lainnya' => 'Menantu']),
            $this->dokterUser->id
        );

        $this->assertSame('lainnya', $dok->data['hubungan_dengan_pasien']);
        $this->assertSame('Menantu', $dok->data['hubungan_lainnya']);
    }

    public function test_nama_pemberi_persetujuan_wajib_minimal_2_karakter(): void
    {
        $this->expectException(\DomainException::class);

        app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid(['pemberi_persetujuan' => ['nama' => 'A']]),
            $this->dokterUser->id
        );
    }

    public function test_no_ktp_pemberi_persetujuan_bebas_format_tidak_divalidasi(): void
    {
        // Keputusan user 2026-12-08: No. KTP teks bebas, TANPA validasi 16
        // digit/regex (beda dari NIK pasien di modul Pasien).
        $dok = app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid(['pemberi_persetujuan' => [
                'nama' => 'Siti Aminah', 'no_ktp' => 'ABC-123-tidak-standar',
            ]]),
            $this->dokterUser->id
        );

        $this->assertSame('ABC-123-tidak-standar', $dok->data['pemberi_persetujuan']['no_ktp']);
    }

    public function test_nama_saksi_opsional_boleh_kosong(): void
    {
        $dok = app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid(['nama_saksi' => '']),
            $this->dokterUser->id
        );

        $this->assertNull($dok->data['nama_saksi']);
    }

    public function test_hubungan_sendiri_menyalin_identitas_pasien_dari_kunjungan_bukan_dari_input(): void
    {
        // Input mencoba menyelipkan identitas pasien palsu -- harus diabaikan
        // dan ditimpa dari data pasien kunjungan yang sebenarnya (PRD §6.4).
        $dok = app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid([
                'hubungan_dengan_pasien' => 'sendiri',
                'pasien_tindakan' => ['nama' => 'Nama Palsu', 'no_rm' => 'RM-PALSU'],
            ]),
            $this->dokterUser->id
        );

        $this->assertSame('Budi Santoso', $dok->data['pasien_tindakan']['nama']);
        $this->assertSame($this->kunjungan->pasien->nomor_rm, $dok->data['pasien_tindakan']['no_rm']);
        $this->assertNotSame('Nama Palsu', $dok->data['pasien_tindakan']['nama']);
    }

    public function test_hubungan_selain_sendiri_memakai_identitas_pasien_tindakan_dari_input(): void
    {
        $dok = app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid([
                'hubungan_dengan_pasien' => 'anak',
                'pasien_tindakan' => [
                    'nama' => 'Ibu Siti', 'no_rm' => 'RM-000999',
                    'tempat_lahir' => 'Gianyar', 'tanggal_lahir' => '1950-05-05', 'jenis_kelamin' => 'P',
                ],
            ]),
            $this->dokterUser->id
        );

        $this->assertSame('Ibu Siti', $dok->data['pasien_tindakan']['nama']);
        $this->assertSame('RM-000999', $dok->data['pasien_tindakan']['no_rm']);
    }

    public function test_dokumen_tidak_bisa_dibuat_untuk_kunjungan_dibatalkan(): void
    {
        $this->kunjungan->update(['status' => 'dibatalkan']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('dibatalkan');

        app(PersetujuanTindakanService::class)->simpan($this->kunjungan->fresh(), $this->inputValid(), $this->dokterUser->id);
    }

    public function test_dokumen_bisa_dibuat_tanpa_soap_note_final_sama_sekali(): void
    {
        // Beda dari SuratKeteranganService -- tidak ada assertSoapFinal().
        // Kunjungan ini bahkan tidak punya baris soap_note sama sekali.
        $this->assertNull($this->kunjungan->soapNote);

        $dok = app(PersetujuanTindakanService::class)->simpan($this->kunjungan, $this->inputValid(), $this->dokterUser->id);

        $this->assertNotNull($dok->id);
    }

    public function test_dokumen_bisa_dibuat_untuk_kunjungan_selesai(): void
    {
        $this->kunjungan->update(['status' => 'selesai']);

        $dok = app(PersetujuanTindakanService::class)->simpan($this->kunjungan->fresh(), $this->inputValid(), $this->dokterUser->id);

        $this->assertNotNull($dok->id);
    }

    public function test_tidak_ada_batas_jumlah_dokumen_per_kunjungan(): void
    {
        $service = app(PersetujuanTindakanService::class);
        $service->simpan($this->kunjungan, $this->inputValid(['nama_tindakan' => 'Tindakan A']), $this->dokterUser->id);
        $service->simpan($this->kunjungan, $this->inputValid(['nama_tindakan' => 'Tindakan B']), $this->dokterUser->id);

        $this->assertSame(2, PersetujuanTindakan::where('kunjungan_id', $this->kunjungan->id)->count());
    }

    public function test_nomor_dokumen_tidak_kembar_saat_dibuat_berurutan_dalam_bulan_yang_sama(): void
    {
        $service = app(PersetujuanTindakanService::class);
        $nomor1 = $service->simpan($this->kunjungan, $this->inputValid(), $this->dokterUser->id)->nomor_dokumen;
        $nomor2 = $service->simpan($this->kunjungan, $this->inputValid(), $this->dokterUser->id)->nomor_dokumen;
        $nomor3 = $service->simpan($this->kunjungan, $this->inputValid(), $this->dokterUser->id)->nomor_dokumen;

        $this->assertNotSame($nomor1, $nomor2);
        $this->assertNotSame($nomor2, $nomor3);
        $this->assertSame([$nomor1, $nomor2, $nomor3], collect([$nomor1, $nomor2, $nomor3])->sort()->values()->all());
    }

    public function test_tidak_hard_delete_sama_sekali(): void
    {
        $service = app(PersetujuanTindakanService::class);
        $this->assertFalse(method_exists($service, 'hapus'), 'Tidak boleh ada method hapus() -- dokumen legal tidak di-hard-delete (PRD §11.1)');
    }

    // ── Fase 2: cetak() -- render PDF, pencatatan dicetak_pertama_pada/jumlah_cetak ──

    public function test_cetak_pertama_kali_menghasilkan_pdf_dan_mencatat_dicetak_pertama_pada(): void
    {
        $dok = app(PersetujuanTindakanService::class)->simpan($this->kunjungan, $this->inputValid(), $this->dokterUser->id);
        $this->assertNull($dok->dicetak_pertama_pada);

        $pdf = app(PersetujuanTindakanService::class)->cetak($dok);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(1000, strlen($pdf));

        $dok->refresh();
        $this->assertNotNull($dok->dicetak_pertama_pada);
        $this->assertSame(1, $dok->jumlah_cetak);
    }

    public function test_cetak_kedua_increment_jumlah_cetak_tanpa_mengubah_dicetak_pertama_pada(): void
    {
        $dok = app(PersetujuanTindakanService::class)->simpan($this->kunjungan, $this->inputValid(), $this->dokterUser->id);
        $service = app(PersetujuanTindakanService::class);

        $service->cetak($dok);
        $dok->refresh();
        $pertamaKali = $dok->dicetak_pertama_pada;

        $service->cetak($dok);
        $dok->refresh();

        $this->assertSame(2, $dok->jumlah_cetak);
        $this->assertEquals($pertamaKali, $dok->dicetak_pertama_pada, 'dicetak_pertama_pada tidak boleh berubah pada cetak kedua dst');
    }

    public function test_cetak_untuk_status_ditolak_tetap_berhasil_render_pdf(): void
    {
        $dok = app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan, $this->inputValid(['status' => 'ditolak']), $this->dokterUser->id
        );

        $pdf = app(PersetujuanTindakanService::class)->cetak($dok);

        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_cetak_untuk_hubungan_sendiri_tetap_berhasil_render_pdf(): void
    {
        // Pastikan template tidak error saat pasien_tindakan diisi dari
        // kunjungan (bukan dari input form) -- lihat §6.4.
        $dok = app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid(['hubungan_dengan_pasien' => 'sendiri', 'pasien_tindakan' => null]),
            $this->dokterUser->id
        );

        $pdf = app(PersetujuanTindakanService::class)->cetak($dok);

        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_cetak_untuk_hubungan_lainnya_tetap_berhasil_render_pdf(): void
    {
        $dok = app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan,
            $this->inputValid(['hubungan_dengan_pasien' => 'lainnya', 'hubungan_lainnya' => 'Menantu']),
            $this->dokterUser->id
        );

        $pdf = app(PersetujuanTindakanService::class)->cetak($dok);

        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_cetak_tanpa_saksi_tetap_berhasil_render_pdf(): void
    {
        $dok = app(PersetujuanTindakanService::class)->simpan(
            $this->kunjungan, $this->inputValid(['nama_saksi' => '']), $this->dokterUser->id
        );

        $pdf = app(PersetujuanTindakanService::class)->cetak($dok);

        $this->assertStringStartsWith('%PDF', $pdf);
    }
}

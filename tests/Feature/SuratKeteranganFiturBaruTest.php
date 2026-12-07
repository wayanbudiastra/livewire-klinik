<?php

namespace Tests\Feature;

use App\Livewire\Pemeriksaan\CetakSurat;
use App\Models\AsesmenPerawat;
use App\Models\Dokter;
use App\Models\Klinik;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\SoapNote;
use App\Models\SuratKeterangan;
use App\Models\TujuanRujukan;
use App\Models\User;
use App\Services\Pemeriksaan\SuratKeteranganService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Regresi untuk 4 permintaan fitur baru di modul Cetak Surat:
 * 1. Bilingual (EN) untuk Keterangan Sehat & Sakit.
 * 2. Kolom Buta Warna (Colour Blindness) di Keterangan Sehat.
 * 3. Edit surat yang sudah terbit (pola sama dgn revisi SOAP -- dokter-only,
 *    wajib alasan, audit log, nomor_surat tidak berubah, boleh kapan pun
 *    termasuk setelah kunjungan Selesai).
 * 4. Dropdown Tujuan Rujukan dari master data, create-on-the-fly.
 *
 * Pakai DatabaseTransactions -- lihat catatan yang sama di
 * SensitiveActionAuthorizationTest.php soal kenapa bukan RefreshDatabase.
 */
class SuratKeteranganFiturBaruTest extends TestCase
{
    use DatabaseTransactions;

    private function buatKunjungan(string $status = 'dalam_pemeriksaan'): array
    {
        $dokterUser = User::create([
            'nama' => 'Dr. Test '.uniqid(), 'email' => 'dokter-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $dokterUser->assignRole('dokter');
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);

        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(), 'nama' => 'Pasien Test', 'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'alamat' => 'Jl. Test', 'telepon' => '08123',
        ]);

        $kunjungan = Kunjungan::create([
            'nomor_antrean' => 'A-'.uniqid(), 'pasien_id' => $pasien->id, 'dokter_id' => $dokter->id,
            'status' => $status, 'tanggal' => now(),
        ]);

        SoapNote::create([
            'kunjungan_id' => $kunjungan->id,
            'icd_codes' => [['kode' => 'A09', 'nama' => 'Diarrhoea', 'is_primary' => true]],
            'is_final' => true,
        ]);

        $this->actingAs($dokterUser);

        return compact('dokterUser', 'dokter', 'pasien', 'kunjungan');
    }

    /** @test */
    public function keterangan_sehat_bisa_dicetak_dalam_bahasa_inggris_dengan_buta_warna(): void
    {
        $ctx = $this->buatKunjungan();

        Livewire::test(CetakSurat::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka', 'keterangan_sehat')
            ->set('dokterId', $ctx['dokter']->id)
            ->set('bahasa', 'en')
            ->set('butaWarna', 'normal')
            ->call('cetak')
            ->assertOk();

        $surat = SuratKeterangan::where('kunjungan_id', $ctx['kunjungan']->id)->where('tipe', 'keterangan_sehat')->first();
        $this->assertNotNull($surat);
        $this->assertSame('en', $surat->data['bahasa']);
        $this->assertSame('normal', $surat->data['buta_warna']);
    }

    /**
     * Permintaan user (2026-12-07): RR, SpO2, dan GDS tidak muncul sama
     * sekali di Surat Sehat -- buildDataSehat() cuma mengambil TD/nadi/suhu/
     * BB/TB/BMI, padahal field itu sudah lengkap di asesmen_perawat (sama
     * seperti bug yang sudah dibenahi sebelumnya di builder Resume Medis).
     */
    public function test_surat_sehat_menyertakan_rr_spo2_dan_gds_lengkap(): void
    {
        $ctx = $this->buatKunjungan();
        AsesmenPerawat::create([
            'kunjungan_id' => $ctx['kunjungan']->id,
            'tekanan_darah' => '120/80', 'nadi' => 80, 'frekuensi_napas' => 18,
            'suhu' => 36.5, 'saturasi' => 98, 'gds' => 95,
            'berat_badan' => 60, 'tinggi_badan' => 165,
        ]);

        $surat = app(SuratKeteranganService::class)->simpanSehat(
            $ctx['kunjungan'], ['dokter_id' => $ctx['dokter']->id, 'bahasa' => 'id'], $ctx['dokterUser']->id
        );

        $v = $surat->data['vitals_snapshot'];
        $this->assertEquals(18, $v['frekuensi_napas'], 'RR harus ikut tersimpan di snapshot Surat Sehat');
        $this->assertEquals(98, $v['saturasi'], 'SpO2 harus ikut tersimpan di snapshot Surat Sehat');
        $this->assertEquals(95, $v['gds'], 'GDS harus ikut tersimpan di snapshot Surat Sehat');

        $pdf = app(SuratKeteranganService::class)->pdfOutput($surat);
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_surat_sehat_html_menampilkan_rr_spo2_gds(): void
    {
        $ctx = $this->buatKunjungan();
        AsesmenPerawat::create([
            'kunjungan_id' => $ctx['kunjungan']->id,
            'tekanan_darah' => '120/80', 'nadi' => 80, 'frekuensi_napas' => 18,
            'suhu' => 36.5, 'saturasi' => 98, 'gds' => 95,
            'berat_badan' => 60, 'tinggi_badan' => 165,
        ]);

        $surat = app(SuratKeteranganService::class)->simpanSehat(
            $ctx['kunjungan'], ['dokter_id' => $ctx['dokter']->id, 'bahasa' => 'id'], $ctx['dokterUser']->id
        );
        $surat->loadMissing(['kunjungan.pasien', 'kunjungan.asesmenPerawat', 'kunjungan.soapNote', 'dokter.user']);

        $html = view('surat.keterangan-sehat', [
            'surat' => $surat,
            'kunjungan' => $surat->kunjungan,
            'pasien' => $surat->kunjungan->pasien,
            'dokter' => $surat->dokter,
            'klinik' => Klinik::profil(),
            'isCopy' => false,
        ])->render();

        $this->assertStringContainsString('18 x/mnt', $html, 'RR harus tampil di HTML Surat Sehat');
        $this->assertStringContainsString('98.0 %', $html, 'SpO2 harus tampil di HTML Surat Sehat');
        $this->assertStringContainsString('95.00 mg/dL', $html, 'GDS harus tampil di HTML Surat Sehat');
    }

    /** @test */
    public function keterangan_sakit_bisa_dicetak_dalam_bahasa_inggris(): void
    {
        $ctx = $this->buatKunjungan();

        Livewire::test(CetakSurat::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka', 'keterangan_sakit')
            ->set('dokterId', $ctx['dokter']->id)
            ->set('bahasa', 'en')
            ->set('tanggalMulai', now()->toDateString())
            ->set('lamaHari', 3)
            ->call('cetak')
            ->assertOk();

        $surat = SuratKeterangan::where('kunjungan_id', $ctx['kunjungan']->id)->where('tipe', 'keterangan_sakit')->first();
        $this->assertSame('en', $surat->data['bahasa']);
    }

    /**
     * Permintaan user (2026-12-07): Surat Rujukan perlu versi Bahasa
     * Inggris -- sebelumnya satu-satunya tipe surat yang belum punya opsi
     * bahasa sama sekali (keterangan_sehat, keterangan_sakit, resume_medis
     * sudah lebih dulu punya).
     */
    public function test_rujukan_bisa_dicetak_dalam_bahasa_inggris(): void
    {
        $ctx = $this->buatKunjungan();

        Livewire::test(CetakSurat::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka', 'rujukan')
            ->set('dokterId', $ctx['dokter']->id)
            ->set('bahasa', 'en')
            ->set('tujuanFasilitas', 'Sanglah General Hospital')
            ->set('tujuanDokter', 'dr. Surgeon Specialist')
            ->set('indikasi', 'Requires further surgical evaluation')
            ->call('cetak')
            ->assertOk();

        $surat = SuratKeterangan::where('kunjungan_id', $ctx['kunjungan']->id)->where('tipe', 'rujukan')->first();
        $this->assertNotNull($surat);
        $this->assertSame('en', $surat->data['bahasa']);

        $pdf = app(SuratKeteranganService::class)->pdfOutput($surat);
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_rujukan_html_bahasa_inggris_menampilkan_label_terjemahan(): void
    {
        $ctx = $this->buatKunjungan();

        $surat = app(SuratKeteranganService::class)->simpanRujukan(
            $ctx['kunjungan'],
            [
                'dokter_id' => $ctx['dokter']->id, 'bahasa' => 'en',
                'tujuan_fasilitas' => 'Sanglah General Hospital',
                'tujuan_dokter' => 'dr. Surgeon Specialist',
                'indikasi' => 'Requires further surgical evaluation',
            ],
            $ctx['dokterUser']->id
        );
        $surat->loadMissing(['kunjungan.pasien', 'kunjungan.asesmenPerawat', 'kunjungan.soapNote', 'dokter.user']);

        $html = view('surat.rujukan', [
            'surat' => $surat,
            'kunjungan' => $surat->kunjungan,
            'pasien' => $surat->kunjungan->pasien,
            'dokter' => $surat->dokter,
            'klinik' => Klinik::profil(),
            'isCopy' => false,
        ])->render();

        $this->assertStringContainsString('Letter of Referral', $html);
        $this->assertStringContainsString('Referral Destination', $html);
        $this->assertStringContainsString('Facility/Hospital', $html);
        $this->assertStringContainsString('Referred Doctor', $html);
        $this->assertStringContainsString('Diagnosis', $html);
        $this->assertStringContainsString('Indication / Reason for Referral', $html);
        $this->assertStringContainsString('Sanglah General Hospital', $html);
        $this->assertStringContainsString('Requires further surgical evaluation', $html);
        $this->assertStringContainsString('<html lang="en">', $html);
    }

    public function test_rujukan_html_bahasa_indonesia_default_tidak_berubah(): void
    {
        $ctx = $this->buatKunjungan();

        $surat = app(SuratKeteranganService::class)->simpanRujukan(
            $ctx['kunjungan'],
            [
                'dokter_id' => $ctx['dokter']->id,
                'tujuan_fasilitas' => 'RSUP Sanglah Denpasar',
                'indikasi' => 'Perlu pemeriksaan lanjutan',
            ],
            $ctx['dokterUser']->id
        );
        $surat->loadMissing(['kunjungan.pasien', 'kunjungan.asesmenPerawat', 'kunjungan.soapNote', 'dokter.user']);

        $this->assertSame('id', $surat->data['bahasa'], 'Bahasa default tetap id kalau tidak diisi');

        $html = view('surat.rujukan', [
            'surat' => $surat,
            'kunjungan' => $surat->kunjungan,
            'pasien' => $surat->kunjungan->pasien,
            'dokter' => $surat->dokter,
            'klinik' => Klinik::profil(),
            'isCopy' => false,
        ])->render();

        $this->assertStringContainsString('Surat Rujukan', $html);
        $this->assertStringContainsString('Tujuan Rujukan', $html);
        $this->assertStringContainsString('<html lang="id">', $html);
    }

    /** @test */
    public function rujukan_membuat_tujuan_baru_otomatis_dari_combobox(): void
    {
        $ctx = $this->buatKunjungan();
        $this->assertSame(0, TujuanRujukan::count());

        Livewire::test(CetakSurat::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka', 'rujukan')
            ->set('dokterId', $ctx['dokter']->id)
            ->set('tujuanFasilitas', 'RSUP Sanglah Denpasar')
            ->set('indikasi', 'Perlu pemeriksaan lanjutan')
            ->call('cetak')
            ->assertOk();

        $this->assertSame(1, TujuanRujukan::count());
        $tujuan = TujuanRujukan::first();
        $this->assertSame('RSUP Sanglah Denpasar', $tujuan->nama);

        $surat = SuratKeterangan::where('kunjungan_id', $ctx['kunjungan']->id)->first();
        $this->assertSame($tujuan->id, $surat->tujuan_rujukan_id);
        $this->assertSame('RSUP Sanglah Denpasar', $surat->data['tujuan_fasilitas']);
    }

    /** @test */
    public function rujukan_reuse_tujuan_yang_sudah_ada_case_insensitive(): void
    {
        TujuanRujukan::create(['nama' => 'RSUP Sanglah Denpasar']);
        $ctx = $this->buatKunjungan();

        Livewire::test(CetakSurat::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka', 'rujukan')
            ->set('dokterId', $ctx['dokter']->id)
            ->set('tujuanFasilitas', 'rsup sanglah denpasar') // huruf kecil semua
            ->set('indikasi', 'Kontrol lanjutan')
            ->call('cetak')
            ->assertOk();

        // Tidak nambah baris baru -- reuse yang sudah ada.
        $this->assertSame(1, TujuanRujukan::count());
    }

    /** @test */
    public function dokter_bisa_edit_surat_yang_sudah_terbit_dengan_alasan(): void
    {
        $ctx = $this->buatKunjungan();
        $surat = app(SuratKeteranganService::class)->simpanSakit($ctx['kunjungan'], [
            'dokter_id' => $ctx['dokter']->id, 'tanggal_mulai' => now()->toDateString(), 'lama_hari' => 2,
        ], $ctx['dokterUser']->id);
        $nomorAsli = $surat->nomor_surat;
        $dicetakPadaAsli = $surat->dicetak_pada;

        Livewire::test(CetakSurat::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('mulaiEdit', $surat->id)
            ->assertSet('showRevisiPrompt', true)
            ->set('alasanRevisi', 'Salah jumlah hari istirahat, seharusnya 5 hari')
            ->call('konfirmasiRevisi')
            ->assertSet('showModal', true)
            ->assertSet('lamaHari', 2) // ke-load dari data lama
            ->set('lamaHari', 5)
            ->call('cetak')
            ->assertOk();

        $surat->refresh();
        $this->assertSame($nomorAsli, $surat->nomor_surat, 'Nomor surat tidak boleh berubah saat revisi');
        $this->assertEquals($dicetakPadaAsli->timestamp, $surat->dicetak_pada->timestamp, 'dicetak_pada asli tidak boleh berubah');
        $this->assertSame(5, $surat->data['lama_hari']);
        $this->assertSame(1, $surat->revision_count);
        $this->assertSame($ctx['dokterUser']->id, $surat->revised_by);
        $this->assertSame('Salah jumlah hari istirahat, seharusnya 5 hari', $surat->revision_reason);

        $log = Activity::where('log_name', 'surat_keterangan')->where('subject_id', $surat->id)->latest()->first();
        $this->assertNotNull($log, 'Revisi harus tercatat di activity_log');
    }

    /** @test */
    public function edit_surat_wajib_isi_alasan(): void
    {
        $ctx = $this->buatKunjungan();
        $surat = app(SuratKeteranganService::class)->simpanSakit($ctx['kunjungan'], [
            'dokter_id' => $ctx['dokter']->id, 'tanggal_mulai' => now()->toDateString(), 'lama_hari' => 2,
        ], $ctx['dokterUser']->id);

        Livewire::test(CetakSurat::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('mulaiEdit', $surat->id)
            ->set('alasanRevisi', '')
            ->call('konfirmasiRevisi')
            ->assertHasErrors(['alasanRevisi' => 'required'])
            ->assertSet('showModal', false);
    }

    /** @test */
    public function non_dokter_tidak_bisa_edit_surat_walau_punya_surat_cetak(): void
    {
        $ctx = $this->buatKunjungan();
        $surat = app(SuratKeteranganService::class)->simpanSakit($ctx['kunjungan'], [
            'dokter_id' => $ctx['dokter']->id, 'tanggal_mulai' => now()->toDateString(), 'lama_hari' => 2,
        ], $ctx['dokterUser']->id);

        $perawatUser = User::create([
            'nama' => 'Perawat Test '.uniqid(), 'email' => 'perawat-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $perawatUser->assignRole('perawat');
        $perawatUser->givePermissionTo('surat.cetak'); // extra permission, tapi bukan surat.revisi
        $this->actingAs($perawatUser);

        Livewire::test(CetakSurat::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('mulaiEdit', $surat->id)
            ->assertSet('showRevisiPrompt', false); // ditolak -- prompt tidak kebuka

        $this->assertSame(0, $surat->fresh()->revision_count);
    }

    /** @test */
    public function edit_surat_boleh_walau_kunjungan_sudah_selesai(): void
    {
        $ctx = $this->buatKunjungan('selesai');
        $surat = app(SuratKeteranganService::class)->simpanSakit($ctx['kunjungan'], [
            'dokter_id' => $ctx['dokter']->id, 'tanggal_mulai' => now()->toDateString(), 'lama_hari' => 2,
        ], $ctx['dokterUser']->id);

        Livewire::test(CetakSurat::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('mulaiEdit', $surat->id)
            ->assertSet('showRevisiPrompt', true);
    }

    /** @test */
    public function edit_surat_rujukan_memperbarui_tujuan_rujukan_id(): void
    {
        $ctx = $this->buatKunjungan();
        $tujuanLama = TujuanRujukan::create(['nama' => 'RS Lama']);

        $surat = app(SuratKeteranganService::class)->simpanRujukan($ctx['kunjungan'], [
            'dokter_id' => $ctx['dokter']->id, 'tujuan_fasilitas' => 'RS Lama', 'indikasi' => 'Awal',
        ], $ctx['dokterUser']->id);
        $this->assertSame($tujuanLama->id, $surat->tujuan_rujukan_id);

        Livewire::test(CetakSurat::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('mulaiEdit', $surat->id)
            ->set('alasanRevisi', 'Salah tujuan rujukan, seharusnya RS Baru')
            ->call('konfirmasiRevisi')
            ->set('tujuanFasilitas', 'RS Baru Sekali')
            ->call('cetak')
            ->assertOk();

        $surat->refresh();
        $tujuanBaru = TujuanRujukan::where('nama', 'RS Baru Sekali')->first();
        $this->assertNotNull($tujuanBaru);
        $this->assertSame($tujuanBaru->id, $surat->tujuan_rujukan_id);
        $this->assertSame('RS Baru Sekali', $surat->data['tujuan_fasilitas']);
        $this->assertSame(1, $surat->revision_count);
    }

    /** @test */
    public function pencarian_tujuan_rujukan_suggestions_berfungsi(): void
    {
        TujuanRujukan::create(['nama' => 'RSUP Sanglah Denpasar']);
        TujuanRujukan::create(['nama' => 'RS Bali Mandara']);
        $ctx = $this->buatKunjungan();

        $component = Livewire::test(CetakSurat::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka', 'rujukan')
            ->set('tujuanFasilitas', 'Sanglah');

        $suggestions = $component->get('tujuanRujukanSuggestions');
        $this->assertCount(1, $suggestions);
        $this->assertSame('RSUP Sanglah Denpasar', $suggestions->first()->nama);
    }
}

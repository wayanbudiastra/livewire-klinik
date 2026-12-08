<?php

namespace Tests\Feature;

use App\Livewire\Pemeriksaan\PersetujuanTindakan;
use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\PersetujuanTindakan as PersetujuanTindakanModel;
use App\Models\User;
use App\Services\Pemeriksaan\PersetujuanTindakanService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Fase 3 (UI & Trigger) + Fase 4 (Revisi & Unduh Ulang) -- Form
 * Persetujuan/Penolakan Tindakan Medis. Lihat
 * prd/persetujuan_tindakan_medis.md §13.
 *
 * Fase 1-2 (model/service/PDF) sudah diuji di PersetujuanTindakanTest.php
 * via pemanggilan service langsung -- file ini menguji lapisan Livewire
 * (otorisasi, validasi presentasi, alur Simpan/Cetak dua langkah, revisi).
 *
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class PersetujuanTindakanLivewireTest extends TestCase
{
    use DatabaseTransactions;

    private function buatKunjungan(string $status = 'dalam_pemeriksaan'): array
    {
        $dokterUser = User::create([
            'nama' => 'Dr. Gina '.uniqid(), 'email' => 'dokter-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $dokterUser->assignRole('dokter');
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);

        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(), 'nama' => 'Budi Santoso', 'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1980-01-01', 'jenis_kelamin' => 'L', 'alamat' => 'Jl. Mawar No. 5', 'telepon' => '08123',
        ]);

        $kunjungan = Kunjungan::create([
            'nomor_antrean' => 'A-'.uniqid(), 'pasien_id' => $pasien->id, 'dokter_id' => $dokter->id,
            'status' => $status, 'tanggal' => now(),
        ]);

        $this->actingAs($dokterUser);

        return compact('dokterUser', 'dokter', 'pasien', 'kunjungan');
    }

    private function isiFormValid($component, array $override = []): void
    {
        $defaults = [
            'status' => 'disetujui',
            'pemberiInformasi' => 'dr. Gina Maharani',
            'penerimaInformasi' => 'Ny. Siti (istri pasien)',
            'namaTindakan' => 'Appendektomi (Operasi Usus Buntu)',
            'hubunganDenganPasien' => 'istri',
            'pemberiNama' => 'Siti Aminah',
            'pemberiTempatLahir' => 'Denpasar',
            'pemberiTanggalLahir' => '1985-03-12',
            'pemberiJenisKelamin' => 'P',
            'pemberiAlamat' => 'Jl. Mawar No. 5',
            'pemberiNoKtp' => '5171020312850002',
            'pemberiNoTelepon' => '08123456789',
            'pasienNama' => 'Budi Santoso',
            'pasienNoRm' => 'RM-000123',
            'pasienTempatLahir' => 'Denpasar',
            'pasienTanggalLahir' => '1980-01-01',
            'pasienJenisKelamin' => 'L',
            'namaSaksi' => 'Agus Wijaya',
        ];

        foreach (array_merge($defaults, $override) as $prop => $value) {
            $component->set($prop, $value);
        }

        $component->set('dokumentasiInformasi.0.isi', 'Apendisitis akut');
        $component->set('dokumentasiInformasi.0.tanda', true);
    }

    // ── buka() & validasi dasar ──────────────────────────────

    public function test_buka_mengosongkan_form_dan_mengisi_default_dari_kunjungan(): void
    {
        $ctx = $this->buatKunjungan();

        $component = Livewire::test(PersetujuanTindakan::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka')
            ->assertSet('showModal', true)
            ->assertSet('dokterId', $ctx['dokter']->id);

        $this->assertCount(10, $component->get('dokumentasiInformasi'));
    }

    public function test_simpan_berhasil_tanpa_mengunduh_pdf(): void
    {
        $ctx = $this->buatKunjungan();

        $component = Livewire::test(PersetujuanTindakan::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka');
        $this->isiFormValid($component);
        $component->call('simpan')->assertSet('showModal', false);

        $dok = PersetujuanTindakanModel::where('kunjungan_id', $ctx['kunjungan']->id)->first();
        $this->assertNotNull($dok);
        $this->assertNull($dok->dicetak_pertama_pada);
        $this->assertSame('Appendektomi (Operasi Usus Buntu)', $dok->data['nama_tindakan']);
    }

    public function test_simpan_gagal_tanpa_dokter_dipilih(): void
    {
        $ctx = $this->buatKunjungan();

        $component = Livewire::test(PersetujuanTindakan::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka')
            ->set('dokterId', null);
        $this->isiFormValid($component);

        $component->call('simpan')->assertHasErrors(['dokterId' => 'required']);
        $this->assertSame(0, PersetujuanTindakanModel::where('kunjungan_id', $ctx['kunjungan']->id)->count());
    }

    public function test_simpan_gagal_tanpa_status_dipilih(): void
    {
        $ctx = $this->buatKunjungan();

        $component = Livewire::test(PersetujuanTindakan::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka');
        $this->isiFormValid($component, ['status' => '']);

        $component->call('simpan')->assertHasErrors(['status']);
    }

    public function test_simpan_gagal_tanpa_checklist_diisi_pesan_dari_service(): void
    {
        $ctx = $this->buatKunjungan();

        $component = Livewire::test(PersetujuanTindakan::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka');
        // Isi form valid tapi KOSONGKAN checklist lagi setelahnya -- validasi
        // dasar Livewire lolos, harus ditangkap DomainException dari service.
        $this->isiFormValid($component);
        $component->set('dokumentasiInformasi.0.tanda', false);
        $component->set('dokumentasiInformasi.0.isi', '');

        $component->call('simpan');
        $this->assertNotNull($component->get('errorMsg'));
        $this->assertSame(0, PersetujuanTindakanModel::where('kunjungan_id', $ctx['kunjungan']->id)->count());
    }

    public function test_user_tanpa_permission_tidak_bisa_simpan(): void
    {
        $ctx = $this->buatKunjungan();
        $perawat = User::create([
            'nama' => 'Perawat Tanpa Izin', 'email' => 'perawat-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        // TIDAK diberi persetujuan_tindakan.buat.
        $this->actingAs($perawat);

        Livewire::test(PersetujuanTindakan::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka')
            ->assertSet('showModal', false);
    }

    public function test_perawat_dengan_permission_bisa_simpan(): void
    {
        $ctx = $this->buatKunjungan();
        $perawat = User::create([
            'nama' => 'Perawat Berizin', 'email' => 'perawat-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $perawat->assignRole('perawat'); // role perawat sudah dapat persetujuan_tindakan.buat (bukan .revisi)
        $this->actingAs($perawat);

        $component = Livewire::test(PersetujuanTindakan::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka');
        $this->isiFormValid($component);
        $component->call('simpan')->assertSet('showModal', false);

        $this->assertSame(1, PersetujuanTindakanModel::where('kunjungan_id', $ctx['kunjungan']->id)->count());
    }

    // ── Hubungan "sendiri" menyalin identitas pasien ─────────

    public function test_updated_hubungan_sendiri_menyalin_identitas_pasien_otomatis(): void
    {
        $ctx = $this->buatKunjungan();

        $component = Livewire::test(PersetujuanTindakan::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('buka')
            ->set('hubunganDenganPasien', 'sendiri');

        $this->assertSame('Budi Santoso', $component->get('pasienNama'));
        $this->assertSame($ctx['pasien']->nomor_rm, $component->get('pasienNoRm'));
    }

    // ── Cetak (via route, bukan method Livewire) ─────────────

    public function test_dokumen_bisa_diunduh_lewat_route_dan_mencatat_cetak(): void
    {
        $ctx = $this->buatKunjungan();
        $dok = app(PersetujuanTindakanService::class)->simpan($ctx['kunjungan'], [
            'dokter_id' => $ctx['dokter']->id, 'status' => 'disetujui',
            'dokumentasi_informasi' => [['jenis' => 'diagnosis', 'isi' => 'Apendisitis akut', 'tanda' => true]],
            'nama_tindakan' => 'Appendektomi',
            'pemberi_persetujuan' => ['nama' => 'Siti Aminah'],
            'hubungan_dengan_pasien' => 'sendiri',
        ], $ctx['dokterUser']->id);

        $response = $this->get(route('pemeriksaan.persetujuan-tindakan.unduh', $dok->id));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(1, $dok->fresh()->jumlah_cetak);
        $this->assertNotNull($dok->fresh()->dicetak_pertama_pada);
    }

    public function test_route_unduh_ditolak_tanpa_permission(): void
    {
        $ctx = $this->buatKunjungan();
        $dok = app(PersetujuanTindakanService::class)->simpan($ctx['kunjungan'], [
            'dokter_id' => $ctx['dokter']->id, 'status' => 'disetujui',
            'dokumentasi_informasi' => [['jenis' => 'diagnosis', 'isi' => 'Apendisitis akut', 'tanda' => true]],
            'nama_tindakan' => 'Appendektomi',
            'pemberi_persetujuan' => ['nama' => 'Siti Aminah'],
            'hubungan_dengan_pasien' => 'sendiri',
        ], $ctx['dokterUser']->id);

        $perawatTanpaIzin = User::create([
            'nama' => 'Perawat', 'email' => 'perawat-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $this->actingAs($perawatTanpaIzin);

        $this->get(route('pemeriksaan.persetujuan-tindakan.unduh', $dok->id))->assertForbidden();
        $this->assertSame(0, $dok->fresh()->jumlah_cetak, 'Percobaan yg ditolak tidak boleh ikut menaikkan jumlah_cetak');
    }

    // ── Revisi (Fase 4) ───────────────────────────────────────

    public function test_dokter_bisa_merevisi_dokumen_yang_sudah_tersimpan(): void
    {
        $ctx = $this->buatKunjungan();
        $dok = app(PersetujuanTindakanService::class)->simpan($ctx['kunjungan'], [
            'dokter_id' => $ctx['dokter']->id, 'status' => 'disetujui',
            'dokumentasi_informasi' => [['jenis' => 'diagnosis', 'isi' => 'Apendisitis akut', 'tanda' => true]],
            'nama_tindakan' => 'Appendektomi',
            'pemberi_persetujuan' => ['nama' => 'Siti Aminah'],
            'hubungan_dengan_pasien' => 'sendiri',
        ], $ctx['dokterUser']->id);
        $nomorAsli = $dok->nomor_dokumen;
        $dibuatPadaAsli = $dok->dibuat_pada;

        $component = Livewire::test(PersetujuanTindakan::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('mulaiEdit', $dok->id)
            ->assertSet('showRevisiPrompt', true)
            ->set('alasanRevisi', 'Salah nama tindakan, seharusnya Appendektomi Laparoskopi')
            ->call('konfirmasiRevisi')
            ->assertSet('showModal', true)
            ->assertSet('namaTindakan', 'Appendektomi'); // ter-load dari data lama

        $component->set('namaTindakan', 'Appendektomi Laparoskopi');
        $component->call('simpanRevisi')->assertSet('showModal', false);

        $dok->refresh();
        $this->assertSame($nomorAsli, $dok->nomor_dokumen, 'Nomor dokumen tidak boleh berubah saat revisi');
        $this->assertEquals($dibuatPadaAsli->timestamp, $dok->dibuat_pada->timestamp, 'dibuat_pada asli tidak boleh berubah');
        $this->assertSame('Appendektomi Laparoskopi', $dok->data['nama_tindakan']);
        $this->assertSame(1, $dok->revision_count);
        $this->assertSame($ctx['dokterUser']->id, $dok->revised_by);
        $this->assertSame('Salah nama tindakan, seharusnya Appendektomi Laparoskopi', $dok->revision_reason);

        $log = Activity::where('log_name', 'persetujuan_tindakan')->where('subject_id', $dok->id)->latest()->first();
        $this->assertNotNull($log, 'Revisi harus tercatat di activity_log');
        $this->assertSame('Appendektomi', $log->properties['sebelum']['nama_tindakan']);
        $this->assertSame('Appendektomi Laparoskopi', $log->properties['sesudah']['nama_tindakan']);
        $this->assertSame('Salah nama tindakan, seharusnya Appendektomi Laparoskopi', $log->properties['alasan']);
    }

    public function test_revisi_tidak_mengubah_jumlah_cetak_atau_dicetak_pertama_pada(): void
    {
        $ctx = $this->buatKunjungan();
        $dok = app(PersetujuanTindakanService::class)->simpan($ctx['kunjungan'], [
            'dokter_id' => $ctx['dokter']->id, 'status' => 'disetujui',
            'dokumentasi_informasi' => [['jenis' => 'diagnosis', 'isi' => 'Apendisitis akut', 'tanda' => true]],
            'nama_tindakan' => 'Appendektomi',
            'pemberi_persetujuan' => ['nama' => 'Siti Aminah'],
            'hubungan_dengan_pasien' => 'sendiri',
        ], $ctx['dokterUser']->id);
        $this->get(route('pemeriksaan.persetujuan-tindakan.unduh', $dok->id)); // cetak dulu
        $dok->refresh();
        $jumlahCetakSebelum = $dok->jumlah_cetak;
        $dicetakPertamaSebelum = $dok->dicetak_pertama_pada;

        $component = Livewire::test(PersetujuanTindakan::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('mulaiEdit', $dok->id)
            ->set('alasanRevisi', 'Koreksi nama tindakan')
            ->call('konfirmasiRevisi');
        $component->set('namaTindakan', 'Appendektomi Revisi');
        $component->call('simpanRevisi');

        $dok->refresh();
        $this->assertSame($jumlahCetakSebelum, $dok->jumlah_cetak);
        $this->assertEquals($dicetakPertamaSebelum->timestamp, $dok->dicetak_pertama_pada->timestamp);
    }

    public function test_edit_dokumen_wajib_isi_alasan(): void
    {
        $ctx = $this->buatKunjungan();
        $dok = app(PersetujuanTindakanService::class)->simpan($ctx['kunjungan'], [
            'dokter_id' => $ctx['dokter']->id, 'status' => 'disetujui',
            'dokumentasi_informasi' => [['jenis' => 'diagnosis', 'isi' => 'Apendisitis akut', 'tanda' => true]],
            'nama_tindakan' => 'Appendektomi',
            'pemberi_persetujuan' => ['nama' => 'Siti Aminah'],
            'hubungan_dengan_pasien' => 'sendiri',
        ], $ctx['dokterUser']->id);

        Livewire::test(PersetujuanTindakan::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('mulaiEdit', $dok->id)
            ->set('alasanRevisi', '')
            ->call('konfirmasiRevisi')
            ->assertHasErrors(['alasanRevisi' => 'required'])
            ->assertSet('showModal', false);
    }

    public function test_perawat_tidak_bisa_merevisi_walau_punya_persetujuan_tindakan_buat(): void
    {
        $ctx = $this->buatKunjungan();
        $dok = app(PersetujuanTindakanService::class)->simpan($ctx['kunjungan'], [
            'dokter_id' => $ctx['dokter']->id, 'status' => 'disetujui',
            'dokumentasi_informasi' => [['jenis' => 'diagnosis', 'isi' => 'Apendisitis akut', 'tanda' => true]],
            'nama_tindakan' => 'Appendektomi',
            'pemberi_persetujuan' => ['nama' => 'Siti Aminah'],
            'hubungan_dengan_pasien' => 'sendiri',
        ], $ctx['dokterUser']->id);

        $perawat = User::create([
            'nama' => 'Perawat Berizin', 'email' => 'perawat-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $perawat->assignRole('perawat'); // punya .buat, TIDAK punya .revisi
        $this->actingAs($perawat);

        Livewire::test(PersetujuanTindakan::class, ['kunjunganId' => $ctx['kunjungan']->id])
            ->call('mulaiEdit', $dok->id)
            ->assertSet('showRevisiPrompt', false);

        $this->assertSame('Appendektomi', $dok->fresh()->data['nama_tindakan']);
    }
}

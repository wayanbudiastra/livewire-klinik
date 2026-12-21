<?php

namespace Tests\Feature;

use App\Livewire\Farmasi\KfaMappingForm;
use App\Models\Barang;
use App\Models\Hl7Unit;
use App\Models\ItemKfaMapping;
use App\Models\KfaFormHl7Map;
use App\Models\User;
use App\Services\Farmasi\KfaMappingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Layanan dan form mapping KFA (prd/PRD Mapping KFA SATUSEHAT livewire-klinik.md, bagian data).
 */
class KfaMappingServiceTest extends TestCase
{
    use DatabaseTransactions;

    private KfaMappingService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(KfaMappingService::class);
    }

    private function barang(): Barang
    {
        return Barang::create([
            'kode' => 'KFA-'.uniqid(), 'nama' => 'Paracetamol Test', 'jenis' => 'obat',
            'satuan' => 'Tablet', 'stok' => 0, 'harga_pokok' => 0, 'harga_jual' => 0, 'is_active' => true,
        ]);
    }

    private function pengguna(string $role = 'apoteker'): User
    {
        $user = User::create([
            'nama' => 'Petugas KFA', 'email' => 'kfa-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        if ($role !== '') {
            $user->assignRole($role);
        }

        return $user;
    }

    /** Satuan HL7 dan pemetaan bentuk sediaan minimal untuk test. */
    private function petaBentukTablet(): Hl7Unit
    {
        $unit = Hl7Unit::firstOrCreate(['code' => 'TAB'], ['display' => 'Tablet']);
        KfaFormHl7Map::firstOrCreate(
            ['dosage_form_code' => 'tablet-test'],
            ['dosage_form_name' => 'Tablet', 'hl7_unit_id' => $unit->id]
        );

        return $unit;
    }

    public function test_tanpa_data_status_unmapped(): void
    {
        $barang = $this->barang();

        $mapping = $this->service->simpan($barang, [], $this->pengguna());

        $this->assertSame(ItemKfaMapping::STATUS_UNMAPPED, $mapping->status);
    }

    public function test_kode_kfa_saja_menjadi_need_review(): void
    {
        $barang = $this->barang();

        $mapping = $this->service->simpan($barang, ['kfa_poa' => '930001234'], $this->pengguna());

        $this->assertSame(ItemKfaMapping::STATUS_NEED_REVIEW, $mapping->status);
        $this->assertSame('930001234', $mapping->kfa_poa);
    }

    public function test_lengkap_menjadi_mapped_dan_satuan_hl7_terisi_dari_bentuk_sediaan(): void
    {
        $unit = $this->petaBentukTablet();
        $barang = $this->barang();

        $mapping = $this->service->simpan($barang, [
            'kfa_poa' => '930001234',
            'dosage_form_name' => 'Tablet',
            'route_name' => 'Oral',
        ], $this->pengguna());

        $this->assertSame(ItemKfaMapping::STATUS_MAPPED, $mapping->status);
        $this->assertSame($unit->id, $mapping->hl7_unit_id);
    }

    public function test_tanda_tidak_berlaku_menjadi_not_applicable(): void
    {
        $barang = $this->barang();

        $mapping = $this->service->simpan($barang, ['not_applicable' => true], $this->pengguna());

        $this->assertSame(ItemKfaMapping::STATUS_NOT_APPLICABLE, $mapping->status);
    }

    public function test_kode_kfa_bukan_angka_ditolak_dan_tidak_membuat_mapping(): void
    {
        $barang = $this->barang();

        $this->expectException(InvalidArgumentException::class);
        try {
            $this->service->simpan($barang, ['kfa_poa' => 'ABC123'], $this->pengguna());
        } finally {
            $this->assertFalse(ItemKfaMapping::where('barang_id', $barang->id)->exists());
        }
    }

    public function test_kode_kfa_kurang_dari_enam_digit_ditolak(): void
    {
        $barang = $this->barang();

        $this->expectException(InvalidArgumentException::class);
        $this->service->simpan($barang, ['kfa_pov' => '92123'], $this->pengguna());
    }

    public function test_satuan_hl7_tidak_dikenal_ditolak(): void
    {
        $barang = $this->barang();

        $this->expectException(InvalidArgumentException::class);
        $this->service->simpan($barang, ['hl7_unit_id' => 999999], $this->pengguna());
    }

    public function test_pembuatan_dan_perubahan_tercatat_di_activity_log(): void
    {
        $barang = $this->barang();
        $user = $this->pengguna();

        $this->service->simpan($barang, ['kfa_poa' => '930001234'], $user);

        $log = Activity::where('log_name', 'kfa_mapping')->where('subject_id', $barang->id)->latest('id')->first();
        $this->assertNotNull($log, 'Pembuatan mapping harus tercatat.');
        $this->assertSame($user->id, $log->causer_id);
        $this->assertNull($log->properties['sebelum']);
        $this->assertSame('930001234', $log->properties['sesudah']['kfa_poa']);

        $this->service->simpan($barang, ['kfa_poa' => '930005678'], $user);

        $log = Activity::where('log_name', 'kfa_mapping')->where('subject_id', $barang->id)->latest('id')->first();
        $this->assertSame('930001234', $log->properties['sebelum']['kfa_poa']);
        $this->assertSame('930005678', $log->properties['sesudah']['kfa_poa']);
    }

    public function test_simpan_tanpa_perubahan_tidak_menambah_log(): void
    {
        $barang = $this->barang();
        $user = $this->pengguna();
        $data = ['kfa_poa' => '930001234'];

        $this->service->simpan($barang, $data, $user);
        $this->service->simpan($barang, $data, $user);

        $this->assertSame(1, Activity::where('log_name', 'kfa_mapping')->where('subject_id', $barang->id)->count());
    }

    public function test_apoteker_bisa_menyimpan_lewat_form(): void
    {
        $this->petaBentukTablet();
        $barang = $this->barang();

        Livewire::actingAs($this->pengguna('apoteker'))
            ->test(KfaMappingForm::class, ['barangId' => $barang->id])
            ->set('kfaPoa', '930001234')
            ->set('dosageFormName', 'Tablet')
            ->set('routeName', 'Oral')
            ->call('simpan')
            ->assertHasNoErrors();

        $this->assertSame(
            ItemKfaMapping::STATUS_MAPPED,
            ItemKfaMapping::where('barang_id', $barang->id)->value('status')
        );
    }

    public function test_pengguna_tanpa_izin_edit_tidak_mengubah_data(): void
    {
        $barang = $this->barang();

        // Hanya obat.view, tanpa obat.edit: halaman boleh dibuka, tetapi simpan harus ditolak.
        $pembaca = $this->pengguna('');
        $pembaca->givePermissionTo('obat.view');

        Livewire::actingAs($pembaca)
            ->test(KfaMappingForm::class, ['barangId' => $barang->id])
            ->set('kfaPoa', '930001234')
            ->call('simpan');

        $this->assertFalse(ItemKfaMapping::where('barang_id', $barang->id)->exists());
    }
}

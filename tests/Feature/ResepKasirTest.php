<?php

namespace Tests\Feature;

use App\Livewire\Kasir\TagihanPasien;
use App\Models\Barang;
use App\Models\Dokter;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ItemResep;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\Resep;
use App\Models\SesiKas;
use App\Models\User;
use App\Services\Farmasi\ResepKasirService;
use App\Services\Farmasi\ResepKonfirmasiService;
use App\Services\InvoiceService;
use App\Services\Kasir\BhpKasirService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ResepKasirTest extends TestCase
{
    use DatabaseTransactions;

    private User $staff;

    private Kunjungan $kunjungan;

    private Barang $obat;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['billing.view', 'billing.create', 'billing.edit', 'resep.kasir.create', 'resep.kasir.confirm'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        Role::findOrCreate('kasir', 'web');

        $this->staff = User::create([
            'nama' => 'Staff Resep Kasir '.uniqid(),
            'email' => 'resep-kasir-'.uniqid().'@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $this->staff->assignRole('kasir');
        $this->staff->givePermissionTo(['billing.view', 'billing.create', 'billing.edit', 'resep.kasir.create', 'resep.kasir.confirm']);

        SesiKas::create([
            'user_id' => $this->staff->id,
            'tanggal' => now()->toDateString(),
            'dibuka_pada' => now(),
            'saldo_awal' => 0,
            'status' => 'buka',
        ]);

        $dokterUser = User::create([
            'nama' => 'Dokter Resep '.uniqid(),
            'email' => 'dokter-resep-'.uniqid().'@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);
        $poli = Poli::create([
            'nama' => 'Poli Resep '.uniqid(),
            'kode' => 'PR'.rand(1000, 9999),
            'is_active' => true,
        ]);
        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(),
            'nama' => 'Pasien Resep Uji',
            'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
            'alamat' => 'Alamat uji',
            'telepon' => '08123',
        ]);

        $this->kunjungan = Kunjungan::create([
            'nomor_antrean' => 'R-'.rand(100, 999),
            'pasien_id' => $pasien->id,
            'dokter_id' => $dokter->id,
            'poli_id' => $poli->id,
            'tanggal' => now(),
            'status' => 'selesai',
        ]);

        $this->obat = Barang::create([
            'kode' => 'OBR'.rand(1000, 9999),
            'nama' => 'Obat Resep Kasir Uji',
            'jenis' => 'obat',
            'satuan' => 'tablet',
            'stok' => 20,
            'harga_pokok' => 1000,
            'harga_jual' => 2000,
            'is_active' => true,
        ]);

        $this->actingAs($this->staff);
        $this->invoice = app(InvoiceService::class)->createOrRefresh(
            $this->kunjungan,
            SesiKas::where('user_id', $this->staff->id)->firstOrFail(),
        );
    }

    public function test_kasir_dapat_menyimpan_resep_non_racikan_tanpa_memotong_stok(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1 sesudah makan',
        ]], $this->staff->id);

        $this->assertFalse($resep->is_locked);
        $this->assertSame('kasir', $resep->sumber_input);
        $this->assertSame($this->staff->id, $resep->input_oleh);
        $this->assertNotNull($resep->input_at);
        $this->assertSame(20, (int) $this->obat->fresh()->stok);
        $this->assertDatabaseHas('item_resep', [
            'resep_id' => $resep->id,
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
        ]);
        $this->assertDatabaseMissing('mutasi_stok', [
            'referensi_tipe' => 'resep',
            'referensi_id' => $resep->id,
        ]);
    }

    public function test_kasir_dapat_menyimpan_dan_mengonfirmasi_resep_dari_billing(): void
    {
        $component = Livewire::test(TagihanPasien::class);
        try {
            $component->call('selectKunjungan', $this->kunjungan->id);
        } catch (\Throwable $e) {
            $this->fail('Livewire gagal saat memilih kunjungan: '.$e->getMessage());
        }
        try {
            $component->call('switchKomponenTab', 'resep');
        } catch (\Throwable $e) {
            $this->fail('Livewire gagal saat membuka tab resep: '.$e->getMessage());
        }
        try {
            $component->call('addResepObat', $this->obat->id);
        } catch (\Throwable $e) {
            $this->fail('Livewire gagal saat menambah obat: '.$e->getMessage());
        }
        $component->set('resepCart.0.jumlah', 2);
        $component->set('resepCart.0.aturan_pakai', '3 x 1 sesudah makan');
        try {
            $component->call('simpanDanKonfirmasiResepKasir');
        } catch (\Throwable $e) {
            $this->fail('Livewire gagal saat menyimpan resep: '.$e->getMessage());
        }

        $resep = Resep::where('kunjungan_id', $this->kunjungan->id)->latest()->firstOrFail();

        $this->assertTrue($resep->is_locked);
        $this->assertSame('kasir', $resep->sumber_input);
        $this->assertSame($this->staff->id, $resep->input_oleh);
        $this->assertSame('siap', $resep->status);
        $this->assertSame(18, (int) $this->obat->fresh()->stok);
        $this->assertDatabaseHas('mutasi_stok', [
            'referensi_tipe' => 'resep',
            'referensi_id' => $resep->id,
            'jumlah' => 2,
            'tipe' => 'keluar_resep',
        ]);
        $this->assertDatabaseHas('invoice_item', [
            'billing_id' => Invoice::where('kunjungan_id', $this->kunjungan->id)->value('id'),
            'jenis' => 'obat',
            'ref_id' => ItemResep::where('resep_id', $resep->id)->value('id'),
        ]);
        $component->assertDispatched('notify');
    }

    public function test_resep_kasir_menolak_barang_bukan_obat(): void
    {
        $bhp = Barang::create([
            'kode' => 'BHP'.rand(1000, 9999),
            'nama' => 'BHP Bukan Obat Uji',
            'jenis' => 'bahan_habis_pakai',
            'satuan' => 'pcs',
            'stok' => 10,
            'harga_pokok' => 500,
            'harga_jual' => 1000,
            'is_active' => true,
        ]);

        $this->expectException(\DomainException::class);
        app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $bhp->id,
            'jumlah' => 1,
            'aturan_pakai' => '1 x 1',
        ]], $this->staff->id);
    }

    public function test_resep_kasir_menolak_konfirmasi_saat_stok_kurang_dan_tidak_membuat_invoice_item(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 99,
            'aturan_pakai' => '1 x 1',
        ]], $this->staff->id);

        try {
            app(ResepKonfirmasiService::class)->konfirmasi($resep->id, $this->staff->id, 'kasir');
            $this->fail('Konfirmasi seharusnya gagal saat stok tidak cukup.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('tidak mencukupi', $e->getMessage());
        }

        $this->assertFalse($resep->fresh()->is_locked);
        $this->assertSame('kasir', $resep->sumber_input);
        $this->assertSame($this->staff->id, $resep->input_oleh);
        $this->assertSame(20, (int) $this->obat->fresh()->stok);
        $this->assertSame(0, InvoiceItem::where('billing_id', $this->invoice->id)->where('jenis', 'obat')->count());
    }

    private function buatUserKasir(array $permissions): User
    {
        $user = User::create([
            'nama' => 'Kasir Hak Akses '.uniqid(),
            'email' => 'kasir-akses-'.uniqid().'@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $user->givePermissionTo($permissions);

        SesiKas::create([
            'user_id' => $user->id,
            'tanggal' => now()->toDateString(),
            'dibuka_pada' => now(),
            'saldo_awal' => 0,
            'status' => 'buka',
        ]);

        return $user;
    }

    private function isiKeranjangResep(User $user)
    {
        $this->actingAs($user);

        $component = Livewire::test(TagihanPasien::class);
        $component->call('selectKunjungan', $this->kunjungan->id);
        $component->call('switchKomponenTab', 'resep');
        // Isi keranjang langsung: addResepObat sendiri juga digerbang permission.
        $component->set('resepCart', [[
            'barang_id' => $this->obat->id,
            'nama' => $this->obat->nama,
            'satuan' => $this->obat->satuan,
            'stok' => 20,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1',
        ]]);

        return $component;
    }

    public function test_user_tanpa_permission_input_resep_tidak_bisa_menyimpan(): void
    {
        $user = $this->buatUserKasir(['billing.view', 'billing.create', 'billing.edit']);

        $this->isiKeranjangResep($user)->call('simpanResepKasir');

        $this->assertSame(0, Resep::where('kunjungan_id', $this->kunjungan->id)->count());
        $this->assertSame(20, (int) $this->obat->fresh()->stok);
    }

    public function test_user_tanpa_permission_konfirmasi_tidak_bisa_memotong_stok(): void
    {
        $user = $this->buatUserKasir(['billing.view', 'billing.create', 'billing.edit', 'resep.kasir.create']);

        $this->isiKeranjangResep($user)->call('simpanDanKonfirmasiResepKasir');

        // Ditolak sebelum menyimpan: tidak ada resep, stok utuh, tidak ada obat di tagihan.
        $this->assertSame(0, Resep::where('kunjungan_id', $this->kunjungan->id)->count());
        $this->assertSame(20, (int) $this->obat->fresh()->stok);
        $this->assertSame(0, InvoiceItem::where('billing_id', $this->invoice->id)->where('jenis', 'obat')->count());
    }

    public function test_peringatan_muncul_saat_obat_ada_di_resep_dan_obat_langsung(): void
    {
        app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1',
        ]], $this->staff->id);

        app(BhpKasirService::class)->tambah($this->invoice->fresh(), $this->obat->id, 1, $this->staff->id, BhpKasirService::JENIS_OBAT);

        $this->assertSame([$this->obat->nama], app(ResepKasirService::class)->obatGanda($this->kunjungan->id));

        Livewire::test(TagihanPasien::class)
            ->call('selectKunjungan', $this->kunjungan->id)
            ->assertSee('Obat tercatat dua kali');
    }

    public function test_peringatan_tidak_muncul_jika_obat_hanya_di_resep(): void
    {
        app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1',
        ]], $this->staff->id);

        $this->assertSame([], app(ResepKasirService::class)->obatGanda($this->kunjungan->id));

        Livewire::test(TagihanPasien::class)
            ->call('selectKunjungan', $this->kunjungan->id)
            ->assertDontSee('Obat tercatat dua kali');
    }

    public function test_resep_kasir_tidak_dapat_ditambahkan_setelah_billing_lunas(): void
    {
        $this->invoice->update(['status' => 'lunas']);

        $this->expectException(\DomainException::class);
        app(ResepKasirService::class)->simpan($this->invoice->fresh(), [[
            'barang_id' => $this->obat->id,
            'jumlah' => 1,
            'aturan_pakai' => '1 x 1',
        ]], $this->staff->id);
    }
}

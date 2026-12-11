<?php

namespace Tests\Feature;

use App\Livewire\Kasir\TagihanPasien;
use App\Models\BahanRacikan;
use App\Models\Barang;
use App\Models\Dokter;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ItemResep;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\Racikan;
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

    // ── Edit/hapus item resep kasir yang sudah tersimpan, status 'menunggu' ──

    public function test_resep_menunggu_yang_tersimpan_tampil_di_resep_menunggu_items(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1 sesudah makan',
        ]], $this->staff->id);

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $list = $component->get('resepMenungguItems');

        $this->assertCount(1, $list);
        $this->assertSame($this->obat->nama, $list[0]['nama']);
        $this->assertSame(2, $list[0]['jumlah']);
        $this->assertSame('3 x 1 sesudah makan', $list[0]['aturan_pakai']);

        $item = ItemResep::where('resep_id', $resep->id)->firstOrFail();
        $this->assertSame($item->id, $list[0]['id']);
    }

    public function test_kasir_dapat_mengedit_qty_dan_signa_resep_menunggu(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1 sesudah makan',
        ]], $this->staff->id);
        $item = ItemResep::where('resep_id', $resep->id)->firstOrFail();

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $component->call('openEditResepItem', $item->id);
        $component->assertSet('editResepJumlah', '2');
        $component->assertSet('editResepSigna', '3 x 1 sesudah makan');

        $component->set('editResepJumlah', '5');
        $component->set('editResepSigna', '2 x 1 sebelum makan');
        $component->call('saveEditResepItem');

        $item->refresh();
        $this->assertSame(5, (int) $item->jumlah);
        $this->assertSame('2 x 1 sebelum makan', $item->aturan_pakai);
        $this->assertNull($component->get('editResepItemId'));
        $this->assertSame(20, (int) $this->obat->fresh()->stok, 'Stok belum dipotong -- resep masih menunggu');
    }

    public function test_edit_resep_menunggu_ditolak_jika_stok_tidak_cukup(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1',
        ]], $this->staff->id);
        $item = ItemResep::where('resep_id', $resep->id)->firstOrFail();

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $component->call('openEditResepItem', $item->id);
        $component->set('editResepJumlah', '999');
        $component->call('saveEditResepItem');

        $this->assertSame(2, (int) $item->fresh()->jumlah, 'Qty tidak boleh berubah kalau stok tidak cukup');
        $component->assertDispatched('notify');
    }

    public function test_kasir_dapat_menghapus_item_resep_menunggu(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1',
        ]], $this->staff->id);
        $item = ItemResep::where('resep_id', $resep->id)->firstOrFail();

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $component->call('hapusItemResepMenunggu', $item->id);

        $this->assertDatabaseMissing('item_resep', ['id' => $item->id]);
        // Resep jadi kosong (item satu-satunya dihapus) -- baris resep ikut dibuang.
        $this->assertDatabaseMissing('resep', ['id' => $resep->id]);
        $this->assertSame(20, (int) $this->obat->fresh()->stok, 'Stok tidak boleh berubah, resep belum pernah dikonfirmasi');
    }

    public function test_hapus_item_resep_menunggu_tidak_menghapus_resep_jika_item_lain_masih_ada(): void
    {
        $obatLain = Barang::create([
            'kode' => 'OBR'.rand(1000, 9999), 'nama' => 'Obat Resep Kasir Uji 2', 'jenis' => 'obat',
            'satuan' => 'tablet', 'stok' => 10, 'harga_pokok' => 500, 'harga_jual' => 1500, 'is_active' => true,
        ]);
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [
            ['barang_id' => $this->obat->id, 'jumlah' => 2, 'aturan_pakai' => '3 x 1'],
            ['barang_id' => $obatLain->id, 'jumlah' => 1, 'aturan_pakai' => '1 x 1'],
        ], $this->staff->id);
        $item = ItemResep::where('resep_id', $resep->id)->where('barang_id', $this->obat->id)->firstOrFail();

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $component->call('hapusItemResepMenunggu', $item->id);

        $this->assertDatabaseMissing('item_resep', ['id' => $item->id]);
        $this->assertDatabaseHas('resep', ['id' => $resep->id]);
        $this->assertSame(1, ItemResep::where('resep_id', $resep->id)->count());
    }

    public function test_resep_yang_sudah_dikonfirmasi_tidak_bisa_diedit_atau_dihapus_dari_kasir(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1',
        ]], $this->staff->id);
        $item = ItemResep::where('resep_id', $resep->id)->firstOrFail();
        app(ResepKonfirmasiService::class)->konfirmasi($resep->id, $this->staff->id, 'kasir');

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);

        // Tidak lagi tampil di daftar menunggu (sudah terkunci).
        $this->assertCount(0, $component->get('resepMenungguItems'));

        $component->call('openEditResepItem', $item->id);
        $this->assertNull($component->get('editResepItemId'), 'Tidak boleh bisa membuka form edit resep yang sudah terkunci');

        $component->call('hapusItemResepMenunggu', $item->id);
        $this->assertDatabaseHas('item_resep', ['id' => $item->id]);
    }

    public function test_user_tanpa_permission_input_resep_tidak_bisa_edit_atau_hapus(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1',
        ]], $this->staff->id);
        $item = ItemResep::where('resep_id', $resep->id)->firstOrFail();

        $user = $this->buatUserKasir(['billing.view', 'billing.create', 'billing.edit']);
        $this->actingAs($user);

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $component->call('hapusItemResepMenunggu', $item->id);

        $this->assertDatabaseHas('item_resep', ['id' => $item->id]);
    }

    // ── Batalkan konfirmasi resep kasir langsung dari panel billing ──

    public function test_resep_terkonfirmasi_tampil_di_resep_terkonfirmasi_list_dan_hilang_dari_menunggu(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1 sesudah makan',
        ]], $this->staff->id);
        app(ResepKonfirmasiService::class)->konfirmasi($resep->id, $this->staff->id, 'kasir');

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);

        $this->assertCount(0, $component->get('resepMenungguItems'));
        $terkonfirmasi = $component->get('resepTerkonfirmasiList');
        $this->assertCount(1, $terkonfirmasi);
        $this->assertSame($resep->id, $terkonfirmasi[0]['id']);
        $this->assertSame($this->obat->nama, $terkonfirmasi[0]['items'][0]['nama']);
    }

    public function test_kasir_dapat_membatalkan_konfirmasi_resep_dan_obat_hilang_dari_tagihan(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1',
        ]], $this->staff->id);
        app(ResepKonfirmasiService::class)->konfirmasi($resep->id, $this->staff->id, 'kasir');
        $this->assertSame(18, (int) $this->obat->fresh()->stok);

        // invoice_item utk resep terkunci dibangun ulang oleh
        // InvoiceService::createOrRefresh() (dipanggil lewat fetchTagihan()),
        // bukan otomatis saat konfirmasi() -- selectKunjungan() memicunya.
        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $this->assertDatabaseHas('invoice_item', ['billing_id' => $this->invoice->id, 'jenis' => 'obat']);

        $component->call('batalkanKonfirmasiResepKasir', $resep->id);

        $this->assertSame(20, (int) $this->obat->fresh()->stok, 'Stok harus kembali penuh');
        $this->assertFalse($resep->fresh()->is_locked);
        $this->assertSame('menunggu', $resep->fresh()->status);
        $this->assertDatabaseMissing('invoice_item', ['billing_id' => $this->invoice->id, 'jenis' => 'obat']);

        // Pindah ke daftar menunggu, bisa langsung diedit lagi di kasir.
        $this->assertCount(1, $component->get('resepMenungguItems'));
        $this->assertCount(0, $component->get('resepTerkonfirmasiList'));
        $component->assertDispatched('notify');
    }

    public function test_batalkan_konfirmasi_resep_ditolak_jika_billing_sudah_lunas(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1',
        ]], $this->staff->id);
        app(ResepKonfirmasiService::class)->konfirmasi($resep->id, $this->staff->id, 'kasir');
        $this->invoice->fresh()->update(['status' => 'lunas']);

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $component->call('batalkanKonfirmasiResepKasir', $resep->id);

        $this->assertTrue($resep->fresh()->is_locked, 'Resep tidak boleh terbuka kalau billing sudah lunas');
        $this->assertSame(18, (int) $this->obat->fresh()->stok, 'Stok tidak boleh berubah');
        $component->assertDispatched('notify');
    }

    public function test_user_tanpa_permission_confirm_tidak_bisa_batalkan_konfirmasi_resep(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1',
        ]], $this->staff->id);
        app(ResepKonfirmasiService::class)->konfirmasi($resep->id, $this->staff->id, 'kasir');

        $user = $this->buatUserKasir(['billing.view', 'billing.create', 'billing.edit', 'resep.kasir.create']);
        $this->actingAs($user);

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $component->call('batalkanKonfirmasiResepKasir', $resep->id);

        $this->assertTrue($resep->fresh()->is_locked, 'User tanpa resep.kasir.confirm tidak boleh bisa membatalkan konfirmasi');
        $this->assertSame(18, (int) $this->obat->fresh()->stok);
    }

    // ── Resep dari modul Pemeriksaan (dokter) juga bisa dikelola dari kasir ──
    // (permintaan user 2026-12-05: tidak perlu bolak-balik ke menu Farmasi,
    // berlaku utk resep sumber_input='pemeriksaan', BUKAN cuma 'kasir')

    private function buatResepDariDokter(array $items): Resep
    {
        $resep = Resep::create([
            'kunjungan_id' => $this->kunjungan->id,
            'dokter_id' => $this->kunjungan->dokter_id,
            'status' => 'menunggu',
            'sumber_input' => 'pemeriksaan',
            'input_oleh' => $this->kunjungan->dokter->user_id,
            'input_at' => now(),
        ]);

        foreach ($items as $item) {
            ItemResep::create([
                'resep_id' => $resep->id,
                'barang_id' => $item['barang_id'],
                'jumlah' => $item['jumlah'],
                'aturan_pakai' => $item['aturan_pakai'],
            ]);
        }

        return $resep;
    }

    public function test_resep_dari_pemeriksaan_dokter_tampil_di_resep_menunggu_items_dan_bisa_diedit_dihapus(): void
    {
        $resep = $this->buatResepDariDokter([
            ['barang_id' => $this->obat->id, 'jumlah' => 3, 'aturan_pakai' => '3 x 1 sesudah makan'],
        ]);
        $item = ItemResep::where('resep_id', $resep->id)->firstOrFail();

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $list = $component->get('resepMenungguItems');
        $this->assertCount(1, $list);
        $this->assertSame($item->id, $list[0]['id']);

        $component->call('openEditResepItem', $item->id);
        $component->assertSet('editResepJumlah', '3');
        $component->set('editResepJumlah', '5');
        $component->set('editResepSigna', '2 x 1');
        $component->call('saveEditResepItem');
        $this->assertSame(5, (int) $item->fresh()->jumlah);

        $component->call('hapusItemResepMenunggu', $item->id);
        $this->assertDatabaseMissing('item_resep', ['id' => $item->id]);
    }

    public function test_resep_dari_pemeriksaan_dokter_yang_sudah_dikonfirmasi_tampil_dan_bisa_dibatalkan(): void
    {
        $resep = $this->buatResepDariDokter([
            ['barang_id' => $this->obat->id, 'jumlah' => 2, 'aturan_pakai' => '3 x 1'],
        ]);
        app(ResepKonfirmasiService::class)->konfirmasi($resep->id, $this->staff->id, 'farmasi');

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $terkonfirmasi = $component->get('resepTerkonfirmasiList');
        $this->assertCount(1, $terkonfirmasi);
        $this->assertSame($resep->id, $terkonfirmasi[0]['id']);

        $component->call('batalkanKonfirmasiResepKasir', $resep->id);

        $this->assertFalse($resep->fresh()->is_locked);
        $this->assertSame(20, (int) $this->obat->fresh()->stok, 'Stok harus kembali penuh');
        $this->assertCount(1, $component->get('resepMenungguItems'), 'Setelah dibatalkan, pindah ke daftar menunggu');
    }

    public function test_resep_berisi_racikan_tidak_tampil_di_manapun_dan_ditolak_server_walau_dipaksa_lewat_id(): void
    {
        $resep = $this->buatResepDariDokter([
            ['barang_id' => $this->obat->id, 'jumlah' => 2, 'aturan_pakai' => '3 x 1'],
        ]);
        $bahan = Barang::create([
            'kode' => 'OBR'.rand(1000, 9999), 'nama' => 'Bahan Racikan Uji', 'jenis' => 'obat',
            'satuan' => 'gram', 'stok' => 50, 'harga_pokok' => 100, 'harga_jual' => 200, 'is_active' => true,
        ]);
        $racikan = Racikan::create(['resep_id' => $resep->id, 'nama_racikan' => 'Puyer Uji', 'jumlah_sediaan' => 10]);
        BahanRacikan::create(['racikan_id' => $racikan->id, 'barang_id' => $bahan->id, 'jumlah' => 15, 'satuan' => 'gram']);

        $item = ItemResep::where('resep_id', $resep->id)->firstOrFail();

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);

        // Tidak tampil di daftar menunggu sama sekali (resep campuran item + racikan dikecualikan SELURUHNYA).
        $this->assertCount(0, $component->get('resepMenungguItems'));

        // Server menolak walau ID item dikirim langsung (bukan cuma disembunyikan di UI).
        $component->call('openEditResepItem', $item->id);
        $this->assertNull($component->get('editResepItemId'));

        $component->call('hapusItemResepMenunggu', $item->id);
        $this->assertDatabaseHas('item_resep', ['id' => $item->id]);

        // Setelah dikonfirmasi lewat Farmasi, juga tidak tampil & tidak bisa dibatalkan dari kasir.
        app(ResepKonfirmasiService::class)->konfirmasi($resep->id, $this->staff->id, 'farmasi');
        unset($component);
        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $this->assertCount(0, $component->get('resepTerkonfirmasiList'));

        $component->call('batalkanKonfirmasiResepKasir', $resep->id);
        $this->assertTrue($resep->fresh()->is_locked, 'Resep racikan tidak boleh bisa dibatalkan dari kasir');
    }

    // ── Konfirmasi resep yang sudah tersimpan 'menunggu', langsung dari
    // panel billing (permintaan user: setelah "Simpan Resep Menunggu",
    // sebelumnya tidak ada jalur konfirmasi di kasir sama sekali -- harus
    // pindah ke menu Farmasi > Resep) ──

    public function test_kasir_dapat_konfirmasi_resep_menunggu_langsung_dari_panel_billing(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1 sesudah makan',
        ]], $this->staff->id);

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $this->assertCount(1, $component->get('resepMenungguItems'));

        $component->call('konfirmasiResepKasirDariMenunggu', $resep->id);

        $this->assertTrue($resep->fresh()->is_locked);
        $this->assertSame('siap', $resep->fresh()->status);
        $this->assertSame(18, (int) $this->obat->fresh()->stok, 'Stok harus terpotong setelah konfirmasi');
        $this->assertCount(0, $component->get('resepMenungguItems'));
        $this->assertCount(1, $component->get('resepTerkonfirmasiList'));
        $component->assertDispatched('notify');
    }

    public function test_konfirmasi_resep_menunggu_ditolak_saat_stok_kurang_dan_resep_tetap_menunggu(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 999,
            'aturan_pakai' => '3 x 1',
        ]], $this->staff->id);

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $component->call('konfirmasiResepKasirDariMenunggu', $resep->id);

        $this->assertFalse($resep->fresh()->is_locked, 'Stok kurang -- resep tidak boleh ikut terkunci');
        $this->assertSame(20, (int) $this->obat->fresh()->stok, 'Stok tidak boleh berkurang sama sekali');
        $component->assertDispatched('notify');
    }

    public function test_user_tanpa_permission_confirm_tidak_bisa_konfirmasi_resep_menunggu_dari_kasir(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1',
        ]], $this->staff->id);

        $user = $this->buatUserKasir(['billing.view', 'billing.create', 'billing.edit', 'resep.kasir.create']);
        $this->actingAs($user);

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $component->call('konfirmasiResepKasirDariMenunggu', $resep->id);

        $this->assertFalse($resep->fresh()->is_locked, 'User tanpa resep.kasir.confirm tidak boleh bisa mengonfirmasi');
        $this->assertSame(20, (int) $this->obat->fresh()->stok);
    }

    public function test_resep_dari_pemeriksaan_dokter_juga_bisa_dikonfirmasi_dari_kasir(): void
    {
        $resep = $this->buatResepDariDokter([
            ['barang_id' => $this->obat->id, 'jumlah' => 2, 'aturan_pakai' => '3 x 1'],
        ]);

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $component->call('konfirmasiResepKasirDariMenunggu', $resep->id);

        $this->assertTrue($resep->fresh()->is_locked);
        $this->assertSame(18, (int) $this->obat->fresh()->stok);
    }

    public function test_konfirmasi_resep_menunggu_ditolak_untuk_resep_berisi_racikan_walau_dipaksa_lewat_id(): void
    {
        $resep = $this->buatResepDariDokter([
            ['barang_id' => $this->obat->id, 'jumlah' => 2, 'aturan_pakai' => '3 x 1'],
        ]);
        $bahan = Barang::create([
            'kode' => 'OBR'.rand(1000, 9999), 'nama' => 'Bahan Racikan Uji 2', 'jenis' => 'obat',
            'satuan' => 'gram', 'stok' => 50, 'harga_pokok' => 100, 'harga_jual' => 200, 'is_active' => true,
        ]);
        $racikan = Racikan::create(['resep_id' => $resep->id, 'nama_racikan' => 'Puyer Uji 2', 'jumlah_sediaan' => 10]);
        BahanRacikan::create(['racikan_id' => $racikan->id, 'barang_id' => $bahan->id, 'jumlah' => 15, 'satuan' => 'gram']);

        $component = Livewire::test(TagihanPasien::class)->call('selectKunjungan', $this->kunjungan->id);
        $component->call('konfirmasiResepKasirDariMenunggu', $resep->id);

        $this->assertFalse($resep->fresh()->is_locked, 'Resep berisi racikan tidak boleh bisa dikonfirmasi dari kasir');
        $this->assertSame(20, (int) $this->obat->fresh()->stok);
        $this->assertSame(50, (int) $bahan->fresh()->stok);
    }
}

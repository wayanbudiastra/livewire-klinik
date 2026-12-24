<?php

namespace Tests\Feature;

use App\Livewire\Kasir\TagihanPasien;
use App\Models\Barang;
use App\Models\BahanRacikan;
use App\Models\Dokter;
use App\Models\ItemResep;
use App\Models\Kunjungan;
use App\Models\MasterTindakan;
use App\Models\PemakaianAlkes;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\Racikan;
use App\Models\Resep;
use App\Models\SesiKas;
use App\Models\Tindakan;
use App\Models\User;
use App\Services\Farmasi\ResepKonfirmasiService;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Tombol "Tambah Komponen" di Rincian Tagihan harus membuka panel komponen
 * (prosedur/peralatan/BHP/obat/resep/lab/radiologi). Test ini memastikan
 * panel benar-benar merender saat showKomponenForm = true, untuk setiap tab.
 *
 * Pakai DatabaseTransactions -- bukan RefreshDatabase.
 */
class TambahKomponenPanelTest extends TestCase
{
    use DatabaseTransactions;

    private User $staff;

    private Kunjungan $kunjungan;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['billing.view', 'billing.create', 'billing.edit'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->staff = User::create([
            'nama' => 'Staff Panel Komponen '.uniqid(),
            'email' => 'panel-komponen-'.uniqid().'@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $this->staff->givePermissionTo(['billing.view', 'billing.create', 'billing.edit']);

        SesiKas::create([
            'user_id' => $this->staff->id,
            'tanggal' => now()->toDateString(),
            'dibuka_pada' => now(),
            'saldo_awal' => 0,
            'status' => 'buka',
        ]);

        $dokterUser = User::create([
            'nama' => 'Dokter Panel '.uniqid(),
            'email' => 'dokter-panel-'.uniqid().'@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);
        $poli = Poli::create(['nama' => 'Poli Panel '.uniqid(), 'kode' => 'PP'.rand(1000, 9999), 'is_active' => true]);
        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(),
            'nama' => 'Pasien Panel Uji',
            'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
            'alamat' => 'Alamat uji',
            'telepon' => '08123',
        ]);

        $this->kunjungan = Kunjungan::create([
            'nomor_antrean' => 'P-'.rand(100, 999),
            'pasien_id' => $pasien->id,
            'dokter_id' => $dokter->id,
            'poli_id' => $poli->id,
            'tanggal' => now(),
            'status' => 'selesai',
        ]);

        $this->actingAs($this->staff);
        app(InvoiceService::class)->createOrRefresh(
            $this->kunjungan,
            SesiKas::where('user_id', $this->staff->id)->firstOrFail(),
        );
    }

    public function test_tombol_tambah_komponen_membuka_panel_untuk_tab_default(): void
    {
        Livewire::test(TagihanPasien::class)
            ->call('selectKunjungan', $this->kunjungan->id)
            ->set('showKomponenForm', true)
            ->assertSee('Tambah Komponen Tagihan')
            ->assertSee('Prosedur');
    }

    public function test_panel_komponen_bisa_dibuka_untuk_setiap_tab(): void
    {
        $tabs = ['prosedur', 'peralatan', 'bhp', 'obat', 'resep', 'lab', 'radiologi'];

        foreach ($tabs as $tab) {
            Livewire::test(TagihanPasien::class)
                ->call('selectKunjungan', $this->kunjungan->id)
                ->set('showKomponenForm', true)
                ->call('switchKomponenTab', $tab)
                ->assertSee('Tambah Komponen Tagihan');
        }
    }

    /** Hapus invoice yang dibuat setUp, supaya tiap skenario membangun tagihannya sendiri. */
    private function hapusInvoiceSetup(): void
    {
        $invoiceIds = \App\Models\Invoice::where('kunjungan_id', $this->kunjungan->id)->pluck('id');
        \App\Models\InvoiceItem::whereIn('billing_id', $invoiceIds)->delete();
        \App\Models\Invoice::whereIn('id', $invoiceIds)->delete();
    }

    public function test_diagnosa_kunjungan_dalam_pemeriksaan_tanpa_ttv_tidak_menampilkan_rincian(): void
    {
        $this->kunjungan->update(['status' => 'dalam_pemeriksaan']);
        $this->hapusInvoiceSetup();

        Livewire::test(TagihanPasien::class)
            ->call('selectKunjungan', $this->kunjungan->id)
            ->assertDontSee('Tambah Komponen');
    }

    public function test_diagnosa_kunjungan_dalam_pemeriksaan_dengan_ttv_menampilkan_tambah_komponen(): void
    {
        $this->kunjungan->update(['status' => 'dalam_pemeriksaan']);
        $this->hapusInvoiceSetup();
        \App\Models\AsesmenPerawat::create([
            'kunjungan_id' => $this->kunjungan->id,
            'perawat_id' => null,
            'tekanan_darah' => '120/80', 'nadi' => 80, 'suhu' => 36.5, 'saturasi' => 98,
        ]);

        Livewire::test(TagihanPasien::class)
            ->call('selectKunjungan', $this->kunjungan->id)
            ->assertSee('Tambah Komponen');
    }

    /**
     * Data yang diinput dari menu Pemeriksaan (tindakan, alkes, resep dokter
     * yang belum & sudah dikonfirmasi, racikan) ikut masuk ke tagihan. Panel
     * "Tambah Komponen" harus tetap bisa dibuka setelah itu.
     */
    public function test_panel_komponen_tetap_bisa_dibuka_setelah_input_dari_pemeriksaan(): void
    {
        $tindakan = MasterTindakan::create([
            'kode' => 'TPK'.substr(uniqid(), -6), 'nama' => 'Tindakan Pemeriksaan Uji',
            'tarif' => 50000, 'kategori' => 'umum', 'is_active' => true,
        ]);
        Tindakan::create([
            'kunjungan_id' => $this->kunjungan->id, 'master_tindakan_id' => $tindakan->id,
            'jumlah' => 1, 'waktu_tindakan' => now(),
        ]);

        $alkes = Barang::create([
            'kode' => 'ALK'.substr(uniqid(), -6), 'nama' => 'Alkes Pemeriksaan Uji', 'jenis' => 'alkes',
            'satuan' => 'pcs', 'stok' => 10, 'harga_pokok' => 1000, 'harga_jual' => 5000, 'is_active' => true,
        ]);
        PemakaianAlkes::create([
            'kunjungan_id' => $this->kunjungan->id, 'barang_id' => $alkes->id,
            'jumlah' => 2, 'sumber' => 'dokter',
        ]);

        $obat = Barang::create([
            'kode' => 'OBP'.substr(uniqid(), -6), 'nama' => 'Obat Pemeriksaan Uji', 'jenis' => 'obat',
            'satuan' => 'tablet', 'stok' => 20, 'harga_pokok' => 1000, 'harga_jual' => 2000, 'is_active' => true,
        ]);
        $resepBelumKonfirmasi = Resep::create([
            'kunjungan_id' => $this->kunjungan->id, 'dokter_id' => $this->kunjungan->dokter_id,
            'status' => 'menunggu', 'sumber_input' => 'pemeriksaan',
        ]);
        ItemResep::create([
            'resep_id' => $resepBelumKonfirmasi->id, 'barang_id' => $obat->id,
            'jumlah' => 2, 'aturan_pakai' => '3 x 1',
        ]);

        $racikan = Racikan::create([
            'resep_id' => $resepBelumKonfirmasi->id, 'nama_racikan' => 'Puyer Uji',
            'metode' => 'puyer', 'jumlah_sediaan' => 10,
        ]);
        BahanRacikan::create([
            'racikan_id' => $racikan->id, 'barang_id' => $obat->id, 'jumlah' => 1, 'satuan' => 'tablet',
        ]);

        $resepKonfirmasi = Resep::create([
            'kunjungan_id' => $this->kunjungan->id, 'dokter_id' => $this->kunjungan->dokter_id,
            'status' => 'menunggu', 'sumber_input' => 'pemeriksaan',
        ]);
        ItemResep::create([
            'resep_id' => $resepKonfirmasi->id, 'barang_id' => $obat->id,
            'jumlah' => 1, 'aturan_pakai' => '2 x 1',
        ]);
        app(ResepKonfirmasiService::class)->konfirmasi($resepKonfirmasi->id, $this->staff->id, 'farmasi');

        $tabs = ['prosedur', 'peralatan', 'bhp', 'obat', 'resep', 'lab', 'radiologi'];
        foreach ($tabs as $tab) {
            Livewire::test(TagihanPasien::class)
                ->call('selectKunjungan', $this->kunjungan->id)
                ->set('showKomponenForm', true)
                ->call('switchKomponenTab', $tab)
                ->assertSee('Tambah Komponen Tagihan');
        }
    }

    /**
     * Setelah ada data dari Pemeriksaan, komponen BENAR-BENAR bisa ditambahkan
     * (bukan hanya panelnya yang terbuka).
     */
    public function test_komponen_benar_benar_masuk_tagihan_setelah_input_dari_pemeriksaan(): void
    {
        $tindakanPemeriksaan = MasterTindakan::create([
            'kode' => 'TPX'.substr(uniqid(), -6), 'nama' => 'Tindakan Pemeriksaan X',
            'tarif' => 50000, 'kategori' => 'umum', 'is_active' => true,
        ]);
        Tindakan::create([
            'kunjungan_id' => $this->kunjungan->id, 'master_tindakan_id' => $tindakanPemeriksaan->id,
            'jumlah' => 1, 'waktu_tindakan' => now(),
        ]);

        $alkesPemeriksaan = Barang::create([
            'kode' => 'ALX'.substr(uniqid(), -6), 'nama' => 'Alkes Pemeriksaan X', 'jenis' => 'alkes',
            'satuan' => 'pcs', 'stok' => 10, 'harga_pokok' => 1000, 'harga_jual' => 5000, 'is_active' => true,
        ]);
        PemakaianAlkes::create([
            'kunjungan_id' => $this->kunjungan->id, 'barang_id' => $alkesPemeriksaan->id,
            'jumlah' => 2, 'sumber' => 'dokter',
        ]);

        $invoice = \App\Models\Invoice::where('kunjungan_id', $this->kunjungan->id)->firstOrFail();

        Livewire::test(TagihanPasien::class)
            ->call('selectKunjungan', $this->kunjungan->id)
            ->set('showKomponenForm', true)
            ->call('switchKomponenTab', 'prosedur')
            ->call('addKomponenItem', 999, 'Komponen Tambahan Uji', 30000, 'tindakan', 1)
            ->call('switchKomponenTab', 'peralatan')
            ->call('addKomponenItem', 998, 'Peralatan Tambahan Uji', 20000, 'penggunaan', 1);

        $this->assertDatabaseHas('invoice_item', [
            'billing_id' => $invoice->id, 'nama_item' => 'Komponen Tambahan Uji', 'jenis' => 'tindakan',
        ]);
        $this->assertDatabaseHas('invoice_item', [
            'billing_id' => $invoice->id, 'nama_item' => 'Peralatan Tambahan Uji', 'jenis' => 'alkes',
        ]);
    }
}

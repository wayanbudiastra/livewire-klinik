<?php

namespace Tests\Feature;

use App\Livewire\Kasir\RiwayatPembayaran;
use App\Models\BahanRacikan;
use App\Models\Barang;
use App\Models\Dokter;
use App\Models\Invoice;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\Racikan;
use App\Models\SesiKas;
use App\Models\User;
use App\Services\Farmasi\ResepKasirService;
use App\Services\Farmasi\ResepKonfirmasiService;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class EtiketKasirTest extends TestCase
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

        $this->staff = User::create([
            'nama' => 'Staff Etiket Kasir '.uniqid(),
            'email' => 'etiket-kasir-'.uniqid().'@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $this->staff->givePermissionTo(['billing.view', 'billing.create', 'billing.edit', 'resep.kasir.create', 'resep.kasir.confirm']);

        SesiKas::create([
            'user_id' => $this->staff->id,
            'tanggal' => now()->toDateString(),
            'dibuka_pada' => now(),
            'saldo_awal' => 0,
            'status' => 'buka',
        ]);

        $dokterUser = User::create([
            'nama' => 'Dokter Etiket '.uniqid(),
            'email' => 'dokter-etiket-'.uniqid().'@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $dokter = Dokter::create(['user_id' => $dokterUser->id]);
        $poli = Poli::create([
            'nama' => 'Poli Etiket '.uniqid(),
            'kode' => 'PE'.rand(1000, 9999),
            'is_active' => true,
        ]);
        $pasien = Pasien::create([
            'nomor_rm' => 'RM-'.uniqid(),
            'nama' => 'Pasien Etiket Uji',
            'tempat_lahir' => 'Denpasar',
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
            'alamat' => 'Alamat uji',
            'telepon' => '08123',
        ]);

        $this->kunjungan = Kunjungan::create([
            'nomor_antrean' => 'E-'.rand(100, 999),
            'pasien_id' => $pasien->id,
            'dokter_id' => $dokter->id,
            'poli_id' => $poli->id,
            'tanggal' => now(),
            'status' => 'selesai',
        ]);

        $this->obat = Barang::create([
            'kode' => 'OBE'.rand(1000, 9999),
            'nama' => 'Obat Etiket Uji',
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

    public function test_etiket_menampilkan_signa_resep_non_racikan_yang_sudah_dikonfirmasi(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1 sesudah makan',
        ]], $this->staff->id);
        app(ResepKonfirmasiService::class)->konfirmasi($resep->id, $this->staff->id, 'kasir');

        $response = $this->get(route('kasir.billing.etiket', $this->invoice->id));

        $response->assertOk();
        $response->assertSee('Pasien Etiket Uji');
        $response->assertSee('Obat Etiket Uji');
        $response->assertSee('3 x 1 sesudah makan');
        $response->assertSee('Patient Name');
        $response->assertSee('DOB');
        $response->assertSee('Medication is not refundable', false);
    }

    public function test_etiket_tidak_menampilkan_resep_yang_belum_dikonfirmasi(): void
    {
        app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1 sesudah makan',
        ]], $this->staff->id);

        $response = $this->get(route('kasir.billing.etiket', $this->invoice->id));

        $response->assertOk();
        $response->assertDontSee('3 x 1 sesudah makan');
        $response->assertSee('Belum ada resep non-racikan');
    }

    public function test_etiket_tidak_menampilkan_resep_yang_mengandung_racikan(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1 sesudah makan',
        ]], $this->staff->id);
        app(ResepKonfirmasiService::class)->konfirmasi($resep->id, $this->staff->id, 'kasir');

        $bahan = Barang::create([
            'kode' => 'OBE'.rand(1000, 9999), 'nama' => 'Bahan Racikan Etiket Uji', 'jenis' => 'obat',
            'satuan' => 'gram', 'stok' => 50, 'harga_pokok' => 100, 'harga_jual' => 200, 'is_active' => true,
        ]);
        $racikan = Racikan::create([
            'resep_id' => $resep->id, 'nama_racikan' => 'Puyer Etiket Uji', 'jumlah_sediaan' => 10,
            'aturan_pakai' => '2 x 1 bungkus',
        ]);
        BahanRacikan::create(['racikan_id' => $racikan->id, 'barang_id' => $bahan->id, 'jumlah' => 15, 'satuan' => 'gram']);

        $response = $this->get(route('kasir.billing.etiket', $this->invoice->id));

        $response->assertOk();
        // Resep ini sekarang punya racikan -- whole resep dikecualikan, termasuk item non-racikannya.
        $response->assertDontSee('3 x 1 sesudah makan');
        $response->assertDontSee('2 x 1 bungkus');
        $response->assertSee('Belum ada resep non-racikan');
    }

    public function test_user_tanpa_permission_billing_view_tidak_bisa_akses_etiket(): void
    {
        $lain = User::create([
            'nama' => 'User Tanpa Akses '.uniqid(),
            'email' => 'tanpa-akses-'.uniqid().'@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $this->actingAs($lain);

        $response = $this->get(route('kasir.billing.etiket', $this->invoice->id));

        $response->assertForbidden();
    }

    // ── Riwayat Pembayaran: tombol Cetak Etiket setelah lunas ──

    public function test_riwayat_pembayaran_menampilkan_cetak_etiket_untuk_lunas_dengan_resep_terkonfirmasi(): void
    {
        $resep = app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1 sesudah makan',
        ]], $this->staff->id);
        app(ResepKonfirmasiService::class)->konfirmasi($resep->id, $this->staff->id, 'kasir');
        $this->invoice->update(['status' => 'lunas']);

        Livewire::test(RiwayatPembayaran::class)
            ->assertSee('Cetak Etiket')
            ->assertSee(route('kasir.billing.etiket', $this->invoice->id));
    }

    public function test_riwayat_pembayaran_tidak_menampilkan_cetak_etiket_tanpa_resep_terkonfirmasi(): void
    {
        $this->invoice->update(['status' => 'lunas']);

        Livewire::test(RiwayatPembayaran::class)
            ->assertDontSee('Cetak Etiket');
    }

    public function test_riwayat_pembayaran_tidak_menampilkan_cetak_etiket_untuk_resep_belum_dikonfirmasi(): void
    {
        app(ResepKasirService::class)->simpan($this->invoice, [[
            'barang_id' => $this->obat->id,
            'jumlah' => 2,
            'aturan_pakai' => '3 x 1 sesudah makan',
        ]], $this->staff->id);
        $this->invoice->update(['status' => 'lunas']);

        Livewire::test(RiwayatPembayaran::class)
            ->assertDontSee('Cetak Etiket');
    }
}

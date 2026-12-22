<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('dashboard'));

Route::middleware(['auth', 'active'])->group(function () {

    // Dashboard
    Route::get('/dashboard', fn () => view('dashboard'))->name('dashboard');

    // Manajemen Pasien
    Route::prefix('pasien')->name('pasien.')->group(function () {

        // ⚠ Route statis WAJIB sebelum wildcard {pasien}
        Route::middleware('permission:pasien.view')
             ->get('/', fn () => view('pasien.index'))->name('index');

        Route::middleware('permission:pasien.create')
             ->get('/create', fn () => view('pasien.create'))->name('create');

        // Wildcard — harus paling bawah
        Route::middleware('permission:pasien.view')
             ->get('/{pasien}', function ($pasien) {
                $p = \App\Models\Pasien::with(['kontakDarurat',
                    'kunjungan' => fn ($q) => $q->with(['poli:id,nama','dokter.user:id,nama'])->take(10)
                ])->findOrFail($pasien);
                return view('pasien.show', ['pasien' => $p]);
             })->name('show');

        Route::middleware('permission:pasien.edit')
             ->get('/{pasien}/edit', function ($pasien) {
                $p = \App\Models\Pasien::findOrFail($pasien);
                return view('pasien.edit', ['pasien' => $p]);
             })->name('edit');
    });

    // Pendaftaran & Kunjungan
    Route::prefix('kunjungan')->name('kunjungan.')->middleware('permission:kunjungan.view')->group(function () {
        Route::get('/', fn () => view('kunjungan.index'))->name('index');
        Route::get('/pendaftaran', fn () => redirect()->route('kunjungan.index', ['tab' => 'pendaftaran']))->name('pendaftaran');

        // Cetak Label Pasien (permintaan user) -- cuma boleh selama
        // kunjungan masih aktif & billing belum ditutup, lihat
        // Kunjungan::getBisaCetakLabelAttribute(). Query ?jumlah= dipilih
        // user lewat popup sebelum cetak (default 3, lihat
        // promptCetakLabel() di resources/js/app.js), dibatasi 1-20 lembar.
        Route::get('/{kunjungan}/label', function (\App\Models\Kunjungan $kunjungan) {
            $kunjungan->load(['pasien', 'invoice']);
            abort_if(! $kunjungan->pasien, 404);
            abort_unless($kunjungan->bisa_cetak_label, 403, 'Label hanya bisa dicetak selama kunjungan masih aktif dan billing belum ditutup.');

            $jumlah = (int) request()->query('jumlah', 3);
            $jumlah = max(1, min(20, $jumlah));

            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('kunjungan.label-pasien-pdf', [
                'pasien' => $kunjungan->pasien,
                'klinik' => \App\Models\Klinik::profil(),
                'jumlah' => $jumlah,
            ])->setPaper([0, 0, 283.46, 141.73]); // ~10cm x 5cm

            return $pdf->stream("Label-{$kunjungan->pasien->nomor_rm}.pdf");
        })->name('label.cetak');
    });

    // Pemeriksaan
    Route::get('/pemeriksaan', fn () => view('pemeriksaan.index'))
        ->middleware('permission:asesmen.view')
        ->name('pemeriksaan.index');

    // Lampiran SOAP Note (foto luka, hasil jahitan, radiologi, dll) --
    // disk 'local' (private), sengaja digerbang permission yang sama dgn
    // halaman pemeriksaan supaya konsisten dgn siapa saja yang bisa
    // melihat SOAP Note kunjungan tsb.
    Route::middleware('permission:asesmen.view')->get('/pemeriksaan/lampiran/{lampiran}/unduh', function (\App\Models\SoapLampiran $lampiran) {
        abort_unless(\Illuminate\Support\Facades\Storage::disk('local')->exists($lampiran->path), 404);
        return \Illuminate\Support\Facades\Storage::disk('local')->response($lampiran->path, $lampiran->nama_file);
    })->name('pemeriksaan.lampiran.unduh');

    // Cetak Surat
    Route::middleware('permission:surat.cetak')->group(function () {
        Route::get('/pemeriksaan/surat/{surat}/unduh', function (\App\Models\SuratKeterangan $surat) {
            $output = app(\App\Services\Pemeriksaan\SuratKeteranganService::class)->pdfOutputCopy($surat);
            return response()->streamDownload(
                fn () => print($output),
                $surat->nomor_surat . '-COPY.pdf',
                ['Content-Type' => 'application/pdf']
            );
        })->name('pemeriksaan.surat.unduh');
    });

    // Persetujuan/Penolakan Tindakan Medis -- lihat prd/persetujuan_tindakan_medis.md.
    // Panggil PersetujuanTindakanService::cetak() (bukan pdfOutputCopy() seperti
    // Surat Keterangan) karena watermark COPY di sini ditentukan dari
    // jumlah_cetak (naik tiap klik), bukan selalu "copy" -- cetakan pertama
    // memang belum pernah dicetak sama sekali (lihat PRD §5.2).
    Route::middleware('permission:persetujuan_tindakan.buat')->group(function () {
        Route::get('/pemeriksaan/persetujuan-tindakan/{persetujuanTindakan}/unduh', function (\App\Models\PersetujuanTindakan $persetujuanTindakan) {
            $output = app(\App\Services\Pemeriksaan\PersetujuanTindakanService::class)->cetak($persetujuanTindakan);
            return response()->streamDownload(
                fn () => print($output),
                $persetujuanTindakan->nomor_dokumen . '.pdf',
                ['Content-Type' => 'application/pdf']
            );
        })->name('pemeriksaan.persetujuan-tindakan.unduh');
    });

    // Rawat Inap (dalam pengembangan)
    Route::get('/rawat-inap', fn () => view('coming-soon', [
        'modul'      => 'Rawat Inap',
        'deskripsi'  => 'Modul admisi pasien, manajemen kamar & bed, CPPT, dan discharge planning.',
        'progress'   => 5,
        'roadmap'    => ['Admisi pasien rawat inap', 'Manajemen kamar & bed', 'CPPT harian', 'Discharge planning', 'Surat keterangan rawat inap'],
    ]))->name('rawat-inap.index');

    // Farmasi
    Route::prefix('farmasi')->name('farmasi.')->middleware('permission:obat.view')->group(function () {

        // Stok Obat & Master Data → IMPLEMENTASI
        Route::get('/stok-obat', fn () => view('farmasi.index'))->name('stok.index');

        // Resep
        Route::get('/resep', fn () => view('farmasi.resep'))->name('resep.index');

        // Retur Resep
        Route::prefix('retur-resep')->name('retur-resep.')->group(function () {
            Route::get('/', fn () => view('farmasi.retur-resep-index'))->name('index');
            Route::get('/create', fn () => view('farmasi.retur-resep-create'))
                 ->name('create')
                 ->middleware('permission:obat.edit');
        });
    });

    // Penjualan Ritel -- SENGAJA di luar grup farmasi (obat.view) di atas:
    // pembayaran ritel wajib lewat kasir (pembayaran.create), sedangkan kasir
    // tidak punya obat.view. Halaman daftar/detail/struk dibuka utk keduanya;
    // menyusun/mengedit draft tetap khusus apoteker (obat.create). Aksi di
    // dalam komponen digerbang lagi per peran -- lihat RitelTable & RitelDetail.
    Route::prefix('farmasi/ritel')->name('farmasi.ritel.')->middleware('permission:obat.view|pembayaran.create')->group(function () {
        Route::get('/', fn () => view('farmasi.ritel.index'))->name('index');

        Route::get('/create', fn () => view('farmasi.ritel.create'))
             ->name('create')
             ->middleware('permission:obat.create');

        Route::get('/{id}', function ($id) {
            $tr = \App\Models\TransaksiRitel::with(['items.barang', 'apoteker', 'kasir', 'pasien'])
                    ->findOrFail($id);
            return view('farmasi.ritel.show', compact('tr'));
        })->name('show');

        Route::get('/{id}/edit', function ($id) {
            $tr = \App\Models\TransaksiRitel::findOrFail($id);
            abort_unless($tr->status === 'draft', 403, 'Hanya transaksi draft yang bisa diedit.');
            return view('farmasi.ritel.edit', compact('tr'));
        })->name('edit')
          ->middleware('permission:obat.create');

        Route::get('/{id}/print', function ($id) {
            $tr = \App\Models\TransaksiRitel::with(['items.barang', 'apoteker', 'kasir', 'pasien'])
                  ->findOrFail($id);
            abort_unless(in_array($tr->status, ['dibayar', 'selesai']), 403, 'Struk hanya tersedia untuk transaksi yang sudah dibayar.');
            return view('farmasi.ritel.invoice-print', compact('tr'));
        })->name('print');
    });

    // Billing & Kasir
    //
    // ⚠ Audit Priority 1 (sapuan otorisasi): sebelum ini prefix kasir/billing
    // TIDAK punya middleware permission sama sekali (cuma auth+active), jadi
    // role apa pun (apoteker, rekam_medis, dokter, perawat, dst -- yang semua
    // TIDAK punya permission billing.*/pembayaran.*) bisa buka dashboard Kasir
    // penuh: cari & proses pembayaran tagihan pasien mana pun, top-up/refund
    // deposit, buka/tutup sesi kas. billing.view digate di level route (dan
    // authorize() di masing2 komponen sbg lapis kedua, lihat komponennya),
    // sedangkan aksi yg benar2 memindahkan uang (split-payment) butuh
    // pembayaran.create yang cuma dipegang role kasir.
    Route::middleware('permission:billing.view')->group(function () {
        Route::get('/billing', fn () => view('kasir.index'))->name('billing.index');
        Route::get('/billing/invoice/{billing}/print', function (\App\Models\Invoice $billing) {
            $invoice = $billing->load([
                'kunjungan.pasien',
                'kunjungan.dokter',
                'kunjungan.poli',
                'items',
                'pembayaran',
                'shift.user',
            ]);
            return view('kasir.invoice-print', compact('invoice'));
        })->name('invoice.print');
    });

    // Order Susulan (lab/obat tambahan setelah bill lunas) — dibuat kasir
    Route::get('/kasir/susulan', fn () => view('kasir.susulan'))
        ->name('kasir.susulan.index')
        ->middleware('permission:ritel.susulan');

    // Kasir v2 — Billing Detail, Split Payment, Cetak
    Route::prefix('kasir')->name('kasir.')->middleware('permission:billing.view')->group(function () {
        Route::get('/billing', fn () => view('kasir.index'))->name('billing.index');

        Route::get('/billing/{billing}', function (\App\Models\Invoice $billing) {
            $billing->load('kunjungan.pasien');
            return view('kasir.billing-show', compact('billing'));
        })->name('billing.show');

        Route::get('/billing/{billing}/split-payment', function (\App\Models\Invoice $billing) {
            $billing->load('kunjungan.pasien');
            return view('kasir.split-payment', compact('billing'));
        })->name('billing.split-payment')
          ->middleware('permission:pembayaran.create');

        // Tagihan Gabungan: billing asal + susulan (bukti klaim reimburse asuransi)
        Route::get('/billing/{billing}/gabungan', function (\App\Models\Invoice $billing) {
            return view('kasir.billing-gabungan', app(\App\Services\Kasir\TagihanGabunganService::class)->susun($billing));
        })->name('billing.gabungan')
          ->middleware('permission:billing.gabung');

        Route::get('/billing/{billing}/cetak', function (\App\Models\Invoice $billing) {
            $service = app(\App\Services\Kasir\CetakInvoiceService::class);
            return $service->cetak($billing, auth()->id());
        })->name('billing.cetak');

        // Cetak etiket obat (resep non-racikan yang SUDAH dikonfirmasi apoteker)
        // supaya kasir tidak perlu bolak-balik ke menu Farmasi. Racikan SENGAJA
        // tidak diikutkan -- tetap dicetak dari Farmasi (lihat keputusan
        // "racikan hold" di TagihanPasien.php).
        Route::get('/billing/{billing}/etiket', function (\App\Models\Invoice $billing) {
            $billing->load('kunjungan.pasien');
            $resepList = \App\Models\Resep::query()
                ->where('kunjungan_id', $billing->kunjungan_id)
                ->where('is_locked', true)
                ->whereDoesntHave('racikan')
                ->with('itemResep.barang:id,nama,satuan')
                ->orderBy('id')
                ->get();

            $klinik = \App\Models\Klinik::first();

            return view('kasir.etiket-print', compact('billing', 'resepList', 'klinik'));
        })->name('billing.etiket');
    });

    // ── Laporan ─────────────────────────────────────────────
    Route::prefix('laporan')->name('laporan.')->group(function () {

        Route::get('/', function () {
            $user = auth()->user();
            if ($user->can('laporan.registrasi.view')) return redirect()->route('laporan.registrasi.kunjungan');
            if ($user->can('laporan.pemeriksaan.view')) return redirect()->route('laporan.pemeriksaan.diagnosa');
            if ($user->can('laporan.kasir.view'))       return redirect()->route('laporan.kasir.transaksi');
            if ($user->can('laporan.pharmacy.view'))    return redirect()->route('laporan.pharmacy.resep');
            abort(403);
        })->name('index');

        // Registrasi
        Route::middleware('permission:laporan.registrasi.view')->prefix('registrasi')->name('registrasi.')->group(function () {
            Route::get('/kunjungan',        [\App\Http\Controllers\Laporan\LaporanRegistrasiController::class, 'kunjungan'])->name('kunjungan');
            Route::get('/batal',            [\App\Http\Controllers\Laporan\LaporanRegistrasiController::class, 'batal'])->name('batal');
            Route::get('/appointment',      [\App\Http\Controllers\Laporan\LaporanRegistrasiController::class, 'appointment'])->name('appointment');
            Route::get('/warga-negara',     [\App\Http\Controllers\Laporan\LaporanRegistrasiController::class, 'wargaNegara'])->name('warga-negara');
            Route::get('/sumber-informasi', [\App\Http\Controllers\Laporan\LaporanRegistrasiController::class, 'sumberInformasi'])->name('sumber-informasi');
        });

        // Pemeriksaan
        Route::middleware('permission:laporan.pemeriksaan.view')->prefix('pemeriksaan')->name('pemeriksaan.')->group(function () {
            Route::get('/diagnosa', [\App\Http\Controllers\Laporan\LaporanPemeriksaanController::class, 'diagnosa'])->name('diagnosa');
            Route::get('/tindakan', [\App\Http\Controllers\Laporan\LaporanPemeriksaanController::class, 'tindakan'])->name('tindakan');
            Route::get('/poli',     [\App\Http\Controllers\Laporan\LaporanPemeriksaanController::class, 'poli'])->name('poli');
            Route::get('/dokter',   [\App\Http\Controllers\Laporan\LaporanPemeriksaanController::class, 'dokter'])->name('dokter');
        });

        // Kasir
        Route::middleware('permission:laporan.kasir.view')->prefix('kasir')->name('kasir.')->group(function () {
            Route::get('/transaksi',   [\App\Http\Controllers\Laporan\LaporanKasirController::class, 'transaksi'])->name('transaksi');
            Route::get('/cancel-bill', [\App\Http\Controllers\Laporan\LaporanKasirController::class, 'cancelBill'])->name('cancel-bill');
            Route::get('/deposit',     [\App\Http\Controllers\Laporan\LaporanKasirController::class, 'deposit'])->name('deposit');
            Route::get('/bhp',         [\App\Http\Controllers\Laporan\LaporanKasirController::class, 'bhp'])->name('bhp');
        });

        // Pharmacy
        Route::middleware('permission:laporan.pharmacy.view')->prefix('pharmacy')->name('pharmacy.')->group(function () {
            Route::get('/resep',          [\App\Http\Controllers\Laporan\LaporanPharmacyController::class, 'resep'])->name('resep');
            Route::get('/fast-moving',    [\App\Http\Controllers\Laporan\LaporanPharmacyController::class, 'fastMoving'])->name('fast-moving');
            Route::get('/nilai-inventory',[\App\Http\Controllers\Laporan\LaporanPharmacyController::class, 'nilaiInventory'])->name('nilai-inventory');
        });
    });

    // ── Inventory ───────────────────────────────────────────
    Route::prefix('inventory')->name('inventory.')->middleware('permission:obat.view')->group(function () {
        Route::get('/', fn () => view('inventory.index'))->name('index');

        // Mapping KFA (kode Kamus Farmasi dan Alat Kesehatan). Halaman ini masih placeholder
        // sampai template KFA tersedia.
        Route::get('/kfa', function (\Illuminate\Http\Request $request) {
            $barang = $request->integer('barang') ? \App\Models\Barang::find($request->integer('barang')) : null;

            return view('inventory.kfa-mapping', compact('barang'));
        })->name('kfa.index');

        // Template XLS Master Barang -- download. Upload & impor ditangani
        // di komponen Livewire BarangTable (WithFileUploads), pola sama
        // dgn template Master Data Klinis (Tindakan/Lab/Radiologi/Peralatan).
        Route::get('/barang/template', function () {
            return \Maatwebsite\Excel\Facades\Excel::download(
                new \App\Exports\Masterdata\MasterdataTemplateExport(
                    ['Kode (kosongkan utk auto-generate -- khusus Upload Data Baru)', 'Nama Barang',
                     'Jenis (obat/alkes/bhp/lainnya)', 'Satuan',
                     'Stok Awal', 'Stok Minimum', 'HPR / Harga Modal (Rp)', 'Harga Jual (Rp)',
                     'Kode Supplier Utama (opsional)', 'Status Aktif (Y/N)'],
                    [['OBT999', 'Contoh Obat', 'obat', 'Tablet', 100, 10, 5000, 8000, '', 'Y']],
                    'Template Master Barang'
                ),
                'Template-Master-Barang.xlsx'
            );
        })->name('barang.template');

        // PO
        Route::get('/po', fn () => view('inventory.index', ['tab' => 'po']))->name('po.index');
        // Audit Priority 1 (Rendah): sebelumnya cuma ikut permission:obat.view
        // level prefix (beda dgn retur-gr/create, bhp/create, opname/create
        // yg sudah eksplisit obat.edit) -- tidak berdampak nyata sekarang
        // krn satu2nya role dgn obat.view (apoteker) juga otomatis punya
        // obat.create, tapi ditambahkan eksplisit utk konsistensi & antisipasi
        // kalau nanti ada role baru yg cuma obat.view (mis. staf gudang).
        Route::get('/po/create', fn () => view('inventory.po-create'))
             ->name('po.create')
             ->middleware('permission:obat.create');

        // GR
        Route::get('/gr', fn () => view('inventory.index', ['tab' => 'gr']))->name('gr.index');
        Route::get('/gr/create', fn () => view('inventory.gr-create'))
             ->name('gr.create')
             ->middleware('permission:obat.create');

        // Retur ke Supplier
        Route::prefix('retur-gr')->name('retur-gr.')->group(function () {
            Route::get('/', fn () => view('inventory.retur-gr-index'))->name('index');
            Route::get('/create', fn () => view('inventory.retur-gr-create'))
                 ->name('create')
                 ->middleware('permission:obat.edit');
        });

        // Kartu Stok
        Route::prefix('kartu-stok')->name('kartu-stok.')->group(function () {
            Route::get('/', fn () => view('inventory.kartu-stok'))->name('index');
            Route::get('/export-pdf',   [\App\Http\Controllers\Inventory\KartuStokController::class, 'exportPdf'])->name('export-pdf');
            Route::get('/export-excel', [\App\Http\Controllers\Inventory\KartuStokController::class, 'exportExcel'])->name('export-excel');
        });

        // Pemakaian BHP
        Route::prefix('bhp')->name('bhp.')->group(function () {
            Route::get('/',        fn () => view('inventory.bhp.index'))->name('index');
            Route::get('/create',  fn () => view('inventory.bhp.create'))
                 ->name('create')
                 ->middleware('permission:obat.edit');
            Route::get('/{id}/edit', function ($id) {
                $bhp = \App\Models\PemakaianBhp::findOrFail($id);
                return view('inventory.bhp.edit', compact('bhp'));
            })->name('edit');
        });

        // Adjustment Stok -- route-nya ada di grup terpisah di bawah (di luar
        // prefix ini) krn pakai permission granular adjustment.*, bukan obat.view.

        // Stok Opname
        Route::prefix('opname')->name('opname.')->group(function () {
            Route::get('/',       fn () => view('inventory.opname.index'))->name('index');
            Route::get('/create', fn () => view('inventory.opname.create'))
                 ->name('create')
                 ->middleware('permission:obat.edit');
            Route::get('/{id}',  function ($id) {
                $opname = \App\Models\StokOpname::with(['items.barang', 'pembuat', 'verifikator'])->findOrFail($id);
                return view('inventory.opname.show', compact('opname'));
            })->name('show');
        });
    });

    // ── Adjustment Stok ─────────────────────────────────────
    // Sengaja DI LUAR grup inventory (permission:obat.view) supaya staf non-
    // farmasi (mis. perawat yg ditunjuk) bisa diberi akses HANYA ke fitur ini
    // lewat Hak Akses Tambahan (adjustment.*), tanpa ikut dapat akses master
    // barang/PO/GR/Retur. URL & nama route tetap inventory/adjustment/...
    Route::prefix('inventory/adjustment')->name('inventory.adjustment.')->group(function () {
        Route::get('/', fn () => view('inventory.adjustment'))
             ->name('index')
             ->middleware('permission:adjustment.view');
        Route::get('/create', fn () => view('inventory.adjustment', ['tab' => 'create']))
             ->name('create')
             ->middleware('permission:adjustment.create');
        Route::get('/{adjustment}', fn (\App\Models\AdjustmentStok $adjustment) => view('inventory.adjustment-detail', compact('adjustment')))
             ->name('show')
             ->middleware('permission:adjustment.view');
        // Attachment berisi bukti/dokumen internal (foto fisik stok, nota, memo)
        // -- pola sama dgn /pemeriksaan/lampiran/{lampiran}/unduh.
        Route::get('/{adjustment}/attachment', [\App\Http\Controllers\Inventory\AdjustmentController::class, 'download'])
             ->name('attachment')
             ->middleware('permission:adjustment.view');
    });

    // ── Pengaturan ──────────────────────────────────────────
    Route::prefix('pengaturan')->name('pengaturan.')->group(function () {

        // Manajemen Pengguna — hanya super_admin via policy
        Route::get('/pengguna', fn () => view('pengaturan.user.index'))
             ->name('pengguna')
             ->middleware('can:viewAny,App\Models\User');

        // Master Data Klinis
        Route::get('/masterdata', fn () => view('pengaturan.masterdata.index'))
             ->name('masterdata')
             ->middleware('permission:masterdata.view');

        // Template XLS -- download (Tindakan/Lab/Radiologi/Peralatan Medis).
        // Upload & impor filenya sendiri ditangani di komponen Livewire
        // masing2 tab (lihat TindakanTable/PenunjangTable/PeralatanTable),
        // bukan lewat route -- konsisten dgn pola upload file Livewire lain
        // di codebase ini (WithFileUploads), bukan form HTML biasa.
        Route::middleware('permission:masterdata.view')->prefix('masterdata')->name('masterdata.')->group(function () {
            Route::get('/tindakan/template', function () {
                return \Maatwebsite\Excel\Facades\Excel::download(
                    new \App\Exports\Masterdata\MasterdataTemplateExport(
                        ['Kode', 'Nama', 'Deskripsi', 'Tarif', 'Tarif BPJS', 'Tarif WNA', 'Kode Poli (pisah koma)', 'Status Aktif (Y/N)'],
                        [['T999', 'Contoh Tindakan', 'Deskripsi opsional', 50000, 0, 75000, 'UMUM,ANAK', 'Y']],
                        'Template Tindakan'
                    ),
                    'Template-Tindakan.xlsx'
                );
            })->name('tindakan.template');

            Route::get('/penunjang/template/{kategori}', function (string $kategori) {
                abort_unless(in_array($kategori, ['lab', 'radiologi']), 404);
                $label = $kategori === 'lab' ? 'Laboratorium' : 'Radiologi';

                $headings = ['Kode', 'Nama', 'Deskripsi', 'Tarif', 'Tarif BPJS', 'Tarif WNA', 'Satuan Waktu', 'Status Aktif (Y/N)'];
                $contoh   = ['L999', "Contoh Item {$label}", 'Deskripsi opsional', 50000, 0, 75000, 'hari', 'Y'];

                // Lab ikut markup otomatis berbasis harga modal -- kolom
                // ke-9 ini kalau diisi, Tarif & Tarif WNA di kolom 4 & 6
                // DIABAIKAN dan dihitung ulang otomatis (lihat
                // MasterdataService::importPenunjang()). Radiologi tetap
                // manual, jadi kolom ini tidak relevan utk radiologi.
                if ($kategori === 'lab') {
                    $headings[] = 'Harga Modal (opsional, isi utk hitung otomatis)';
                    $contoh[]   = 25000;
                }

                return \Maatwebsite\Excel\Facades\Excel::download(
                    new \App\Exports\Masterdata\MasterdataTemplateExport($headings, [$contoh], "Template {$label}"),
                    "Template-{$label}.xlsx"
                );
            })->name('penunjang.template');

            Route::get('/peralatan/template', function () {
                return \Maatwebsite\Excel\Facades\Excel::download(
                    new \App\Exports\Masterdata\MasterdataTemplateExport(
                        ['Kode', 'Nama', 'Merk', 'Nomor Seri', 'Deskripsi', 'Status Aktif (Y/N)'],
                        [['ALT999', 'Contoh Alat', 'Merk Contoh', 'SN-0001', 'Deskripsi opsional', 'Y']],
                        'Template Peralatan Medis'
                    ),
                    'Template-Peralatan-Medis.xlsx'
                );
            })->name('peralatan.template');
        });

        // Data ICD-10
        Route::middleware('permission:masterdata.view')->prefix('icd10')->name('icd.')->group(function () {
            Route::get('/', fn () => view('pengaturan.masterdata.icd'))->name('index');
            Route::get('/template', function () {
                $csv  = "kode,nama,kategori\r\n";
                $csv .= "A00,Kolera,BAB I - Penyakit Infeksi dan Parasit Tertentu\r\n";
                $csv .= "A00.0,Kolera akibat Vibrio cholerae 01 biotipe cholerae,BAB I - Penyakit Infeksi dan Parasit Tertentu\r\n";
                $csv .= "A00.1,Kolera akibat Vibrio cholerae 01 biotipe eltor,BAB I - Penyakit Infeksi dan Parasit Tertentu\r\n";
                $csv .= "A09,Gastroenteritis dan kolitis infeksi yang tidak ditentukan,BAB I - Penyakit Infeksi dan Parasit Tertentu\r\n";
                $csv .= "Z99.9,Ketergantungan pada peralatan atau perangkat penunjang tidak ditentukan,BAB XXI - Faktor yang Mempengaruhi Status Kesehatan\r\n";
                return response($csv, 200, [
                    'Content-Type'        => 'text/csv; charset=UTF-8',
                    'Content-Disposition' => 'attachment; filename="template_icd10.csv"',
                ]);
            })->name('template');
        });

        // Data Dokter
        Route::middleware('permission:masterdata.view')->group(function () {
            Route::get('/dokter', fn () => view('pengaturan.dokter.index'))
                 ->name('dokter');
            Route::get('/dokter/{dokter}', function ($dokter) {
                $d = \App\Models\Dokter::with(['user', 'poli', 'sharingFee', 'dokterPoli.poli'])
                    ->findOrFail($dokter);
                return view('pengaturan.dokter.show', ['dokter' => $d]);
            })->name('dokter.show');
        });

        // Master Sumber Informasi
        Route::get('/sumber-informasi', fn () => view('pengaturan.sumber-informasi.index'))
             ->name('sumber-informasi')
             ->middleware('permission:masterdata.create');

        // Markup Harga Jual (WNA manual + otomatis Obat/BHP/Lab) --
        // sebelumnya hardcode role:super_admin, sekarang permission spt
        // yang lain supaya bisa dibagikan ke user tertentu lewat "Hak
        // Akses Tambahan" tanpa perlu jadi super_admin (default tetap
        // cuma super_admin via Gate::before sampai dibagikan manual).
        Route::get('/harga-wna', fn () => view('pengaturan.harga-wna'))
             ->name('harga-wna')
             ->middleware('permission:harga.markup.manage');

        // Asuransi & Penjamin
        Route::prefix('asuransi')->name('asuransi.')->group(function () {
            Route::get('/bpjs', fn () => view('pengaturan.asuransi.bpjs'))
                 ->name('bpjs')
                 ->middleware('permission:asuransi.config_bpjs');
            Route::get('/', fn () => view('pengaturan.asuransi.index'))
                 ->name('index')
                 ->middleware('permission:asuransi.master.view');
            Route::get('/create', fn () => view('pengaturan.asuransi.create'))
                 ->name('create')
                 ->middleware('permission:asuransi.master.manage');
            Route::get('/{id}/edit', function ($id) {
                $asuransi = \App\Models\Asuransi::findOrFail($id);
                return view('pengaturan.asuransi.edit', compact('asuransi'));
            })->name('edit')
              ->middleware('permission:asuransi.master.manage');
        });

        // Profil Klinik
        Route::get('/klinik', fn () => view('pengaturan.klinik'))
             ->name('klinik')
             ->middleware('permission:pengaturan.view');

        // Konfigurasi SatuSehat -- dipindah ke menu khusus "SatuSehat"
        // (lihat grup route satusehat.* di bawah), link lama ini dibiarkan
        // sbg redirect supaya bookmark/link lama tetap jalan.
        Route::get('/satusehat', fn () => redirect()->route('satusehat.setup'))
             ->name('satusehat')
             ->middleware('permission:pengaturan.satusehat');

        // Demo Data Generator — hanya super_admin
        Route::get('/demo-generator', fn () => view('pengaturan.demo-generator'))
             ->name('demo.generator')
             ->middleware('role:super_admin');

        // Log Login User — hanya super_admin
        Route::get('/log-login', fn () => view('pengaturan.login-log'))
             ->name('log-login')
             ->middleware('role:super_admin');
    });

    // ── SatuSehat ───────────────────────────────────────────
    // Menu khusus terpisah dari Pengaturan (sebelumnya cuma 1 halaman
    // "Konfigurasi SatuSehat" di dalam submenu Pengaturan). Sekarang jadi
    // grup sendiri berisi 2 proses: Setup IHS (kredensial & tes koneksi
    // OAuth ke SatuSehat -- sudah ada) dan Pengiriman Data (proses kirim
    // data rekam medis ke SatuSehat -- BELUM diimplementasikan, masih
    // coming-soon, detail fungsional menyusul di PRD terpisah).
    Route::prefix('satusehat')->name('satusehat.')->middleware('permission:pengaturan.satusehat')->group(function () {
        Route::get('/setup-ihs', fn () => view('pengaturan.satusehat'))->name('setup');

        // Pengiriman Data (tahap 5). Aksi tulis di halaman ini dijaga juga di komponen
        // (authorize 'satusehat.kirim'), jadi permission ini hanya gerbang halaman.
        Route::get('/pengiriman-data', fn () => view('satusehat.pengiriman-data'))
            ->middleware('permission:satusehat.kirim')
            ->name('pengiriman');

        // Pengiriman Paket: halaman terpisah dari Pengiriman Data (paket per pasien).
        Route::get('/pengiriman-paket', fn () => view('satusehat.pengiriman-paket'))
            ->middleware('permission:satusehat.kirim')
            ->name('pengiriman-paket');
    });

    // ── Keuangan ────────────────────────────────────────────
    Route::prefix('keuangan')->name('keuangan.')->middleware('permission:piutang.view')->group(function () {
        Route::get('/piutang', fn () => view('keuangan.piutang.index'))->name('piutang.index');

        Route::get('/penagihan', fn () => view('keuangan.penagihan.index'))->name('penagihan.index');
        Route::get('/penagihan/create', fn () => view('keuangan.penagihan.create'))
             ->name('penagihan.create')
             ->middleware('permission:piutang.tagih');
        Route::get('/penagihan/{id}', function ($id) {
            $penagihan = \App\Models\PenagihanAsuransi::findOrFail($id);
            return view('keuangan.penagihan.show', compact('penagihan'));
        })->name('penagihan.show');
    });

    // ── Akuntansi ───────────────────────────────────────────
    Route::prefix('akuntansi')->name('akuntansi.')->middleware('permission:akuntansi.jurnal.view')->group(function () {
        Route::get('/coa', fn () => view('akuntansi.coa'))
             ->name('coa')->middleware('permission:akuntansi.coa.manage');
        Route::get('/jurnal-pending', fn () => view('akuntansi.jurnal-pending'))->name('jurnal-pending');
        Route::get('/jurnal-umum', fn () => view('akuntansi.jurnal-umum'))->name('jurnal-umum');
        Route::get('/jurnal-manual', fn () => view('akuntansi.jurnal-manual'))->name('jurnal-manual');

        Route::middleware('permission:akuntansi.periode.tutup')->group(function () {
            Route::get('/periode', fn () => view('akuntansi.periode'))->name('periode');
        });

        Route::middleware('permission:akuntansi.jurnal_manual.create')->group(function () {
            Route::get('/jurnal-manual/create', fn () => view('akuntansi.jurnal-manual-create'))->name('jurnal-manual.create');
        });

        Route::middleware('permission:akuntansi.laporan.view')->group(function () {
            Route::get('/buku-besar', fn () => view('akuntansi.buku-besar'))->name('buku-besar');
            Route::get('/neraca-saldo', fn () => view('akuntansi.neraca-saldo'))->name('neraca-saldo');
            Route::get('/laba-rugi', fn () => view('akuntansi.laba-rugi'))->name('laba-rugi');
            Route::get('/neraca', fn () => view('akuntansi.neraca'))->name('neraca');
            Route::get('/arus-kas', fn () => view('akuntansi.arus-kas'))->name('arus-kas');
        });
    });

    // ── Update Harga ─────────────────────────────────────────
    Route::prefix('harga')->name('harga.')->middleware('permission:harga.lihat')->group(function () {
        Route::get('/proposal', fn () => view('harga.proposal-index'))
             ->name('proposal.index');

        Route::get('/proposal/create', fn () => view('harga.proposal-create'))
             ->name('proposal.create')
             ->middleware('permission:harga.proposal');

        Route::get('/proposal/{id}', function ($id) {
            return view('harga.proposal-detail', ['proposalId' => (int) $id]);
        })->name('proposal.show');

        Route::get('/riwayat', fn () => view('harga.riwayat-index'))
             ->name('riwayat.index');
    });

    // Profile
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';

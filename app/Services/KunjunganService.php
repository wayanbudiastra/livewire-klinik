<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\DokterPoli;
use App\Models\JadwalPraktek;
use App\Models\Kunjungan;
use App\Models\Pasien;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KunjunganService
{
    // ── Nomor Antrean ─────────────────────────────────────────
    // A-001 = Appointment (prioritas), W-001 = Walk-in

    public function generateNomorAntrean(int $poliId, string $tanggal, bool $isAppointment = false): string
    {
        return DB::transaction(function () use ($poliId, $tanggal, $isAppointment) {
            $prefix = $isAppointment ? 'A' : 'W';

            // whereDate('tanggal', ...) sebelumnya membungkus kolom tanggal
            // dalam fungsi (DATE(tanggal) = ?), yang mencegah MySQL memakai
            // index range scan pada kolom ini -- lockForUpdate() jadi tidak
            // efektif mengunci baris yang relevan sehingga rawan race
            // condition kalau 2 pendaftaran poli+hari yang sama terjadi
            // bersamaan. Diganti whereBetween supaya sargable dan lock
          // benar-benar berlaku pada baris yang dihitung di bawah.
            $awal  = "{$tanggal} 00:00:00";
            $akhir = "{$tanggal} 23:59:59";

            $nomorAktif = Kunjungan::where('poli_id', $poliId)
                ->whereBetween('tanggal', [$awal, $akhir])
                ->where('nomor_antrean', 'like', "{$prefix}-%")
                ->whereNotIn('status', ['dibatalkan'])
                ->lockForUpdate()
                ->pluck('nomor_antrean')
                ->all();

            $nomor    = count($nomorAktif) + 1;
            $terpakai = array_flip($nomorAktif);

            // Pengaman tambahan: kalau angka hasil hitungan di atas ternyata
            // sudah dipakai kunjungan AKTIF lain, naikkan sampai ketemu yang
            // benar-benar kosong. Kunjungan yang sudah dibatalkan sengaja
            // TIDAK dihitung di sini (dan boleh nomornya dipakai ulang) --
            // itu perilaku existing yang sengaja dipertahankan, bukan bug.
            while (isset($terpakai[$prefix . '-' . str_pad($nomor, 3, '0', STR_PAD_LEFT)])) {
                $nomor++;
            }

            return $prefix . '-' . str_pad($nomor, 3, '0', STR_PAD_LEFT);
        });
    }

    // ── Validasi Kuota ────────────────────────────────────────

    public function cekSisaKuota(int $jadwalPraktekId, string $tanggal): int
    {
        $jadwal = JadwalPraktek::findOrFail($jadwalPraktekId);

        $terpakai = Kunjungan::whereDate('tanggal', $tanggal)
            ->whereHas('appointment', fn ($q) =>
                $q->where('jadwal_praktek_id', $jadwalPraktekId))
            ->whereNotIn('status', ['dibatalkan'])
            ->count();

        // Tambah appointment yang belum check-in -- $terpakai (sudah
        // checked-in, punya Kunjungan) dan $appointment (masih status
        // 'booked') SALING LEPAS: begitu appointment check-in, statusnya
        // berubah dari 'booked' (keluar dari $appointment) sekaligus
        // punya Kunjungan baru (masuk ke $terpakai). Jadi total slot
        // terpakai = jumlah keduanya, BUKAN nilai terbesarnya -- pakai
        // max() di sini bikin kuota keliru dihitung lebih longgar begitu
        // sebagian appointment pada jadwal yang sama sudah check-in
        // sementara sisanya masih booked (bisa overbooking).
        $appointment = Appointment::where('jadwal_praktek_id', $jadwalPraktekId)
            ->where('tanggal_appointment', $tanggal)
            ->where('status', 'booked')
            ->count();

        $total = $terpakai + $appointment;
        return max(0, $jadwal->kuota_pasien - $total);
    }

    // ── Jadwal Dokter Tersedia ────────────────────────────────

    public function getDokterTersedia(?string $spesialisasi = null, ?string $tanggal = null): \Illuminate\Support\Collection
    {
        $hari = $tanggal
            ? strtolower(Carbon::parse($tanggal)->locale('id')->isoFormat('dddd'))
            : strtolower(now()->locale('id')->isoFormat('dddd'));

        // Map nama hari Indonesia → enum hari
        $hariMap = [
            'senin' => 'senin', 'selasa' => 'selasa', 'rabu' => 'rabu',
            'kamis' => 'kamis', 'jumat' => 'jumat', 'sabtu' => 'sabtu', 'minggu' => 'minggu',
        ];
        $hariEnum = $hariMap[$hari] ?? $hari;

        // Poli yang sudah dinonaktifkan di Master Data Poli TIDAK boleh
        // muncul di sini, walau mapping dokter-nya (dokter_poli) masih
        // aktif -- dulu hanya dokter_poli.is_aktif yang dicek.
        return \App\Models\Dokter::with(['user:id,nama', 'poli:id,nama,kode',
            'dokterPoli' => fn ($q) => $q->where('is_aktif', true)
                ->whereHas('poli', fn ($p) => $p->where('is_active', true))
                ->with(['poli:id,nama,kode',
                    'jadwalPraktek' => fn ($jq) => $jq->where('hari', $hariEnum)->where('is_aktif', true),
                ]),
        ])
        ->whereHas('user', fn ($q) => $q->where('is_active', true))
        ->when($spesialisasi, fn ($q, $s) => $q->where('spesialisasi', 'like', "%{$s}%"))
        ->whereHas('dokterPoli', fn ($q) => $q->where('is_aktif', true)
            ->whereHas('poli', fn ($p) => $p->where('is_active', true))
            ->whereHas('jadwalPraktek', fn ($jq) =>
                $jq->where('hari', $hariEnum)->where('is_aktif', true)))
        ->get()
        ->filter(fn ($d) => $d->isSipAktif());
    }

    // ── Buat Appointment (Tab 1) ──────────────────────────────

    public function buatAppointment(array $data): Appointment
    {
        return DB::transaction(function () use ($data) {
            // Validasi kuota
            if (isset($data['jadwal_praktek_id'])) {
                $sisa = $this->cekSisaKuota($data['jadwal_praktek_id'], $data['tanggal_appointment']);
                if ($sisa <= 0) {
                    throw ValidationException::withMessages([
                        'jadwal_praktek_id' => 'Kuota jadwal dokter ini sudah penuh.',
                    ]);
                }
            }

            // Cek duplikat appointment (pasien + dokter + tanggal) DI DALAM
            // transaksi dgn lockForUpdate. Tanpa lock, 2 request bersamaan
            // sama-sama lolos cek lalu insert 2 appointment. Dgn lock, request
            // kedua menunggu sampai yg pertama commit (gap lock InnoDB mencegah
            // insert di range yg sama), lalu melihat duplikatnya & ditolak.
            $duplikat = Appointment::where('pasien_id', $data['pasien_id'])
                ->where('dokter_id', $data['dokter_id'])
                ->where('tanggal_appointment', $data['tanggal_appointment'])
                ->where('status', 'booked')
                ->lockForUpdate()
                ->exists();

            if ($duplikat) {
                throw ValidationException::withMessages([
                    'pasien_id' => 'Pasien sudah memiliki appointment dengan dokter ini pada tanggal tersebut.',
                ]);
            }

            $data['kode_booking'] = Appointment::generateKodeBooking();

            $appointment = Appointment::create($data);

            activity('kunjungan')
                ->performedOn($appointment)
                ->causedBy(auth()->user())
                ->withProperties(['kode_booking' => $appointment->kode_booking])
                ->log('Appointment dibuat');

            return $appointment;
        });
    }

    // ── Daftarkan Kunjungan (Tab 2 - Walk-in / dari Appointment) ──

    public function daftarKunjungan(array $data, ?int $appointmentId = null): Kunjungan
    {
        return DB::transaction(function () use ($data, $appointmentId) {

            // Validasi dokter punya jadwal hari ini (jika bukan dari appointment)
            if (! $appointmentId && isset($data['dokter_id']) && isset($data['poli_id'])) {
                $hariIni = strtolower(now()->locale('id')->isoFormat('dddd'));
                $hariMap = ['senin'=>'senin','selasa'=>'selasa','rabu'=>'rabu',
                            'kamis'=>'kamis','jumat'=>'jumat','sabtu'=>'sabtu','minggu'=>'minggu'];
                $hari = $hariMap[$hariIni] ?? $hariIni;

                $adaJadwal = DokterPoli::where('dokter_id', $data['dokter_id'])
                    ->where('poli_id', $data['poli_id'])
                    ->where('is_aktif', true)
                    ->whereHas('jadwalPraktek', fn ($q) =>
                        $q->where('hari', $hari)->where('is_aktif', true))
                    ->exists();

                if (! $adaJadwal) {
                    throw ValidationException::withMessages([
                        'dokter_id' => 'Dokter tidak memiliki jadwal aktif hari ini untuk poli yang dipilih.',
                    ]);
                }
            }

            // Update appointment jika dari appointment. Dikunci & dicek ulang
            // statusnya DI DALAM transaksi -- tanpa ini, klik ganda "Daftarkan"
            // (atau auto-daftar dari link + klik manual) membuat 2 kunjungan &
            // 2 nomor antrean untuk 1 appointment.
            if ($appointmentId) {
                $appointment = Appointment::where('id', $appointmentId)->lockForUpdate()->first();

                if (! $appointment || $appointment->status !== 'booked') {
                    throw ValidationException::withMessages([
                        'appointment_id' => 'Appointment ini sudah didaftarkan atau tidak lagi aktif.',
                    ]);
                }

                $appointment->update(['status' => 'checked_in']);
            }

            // Appointment → prefix A (prioritas), Walk-in → prefix W
            $isAppointment = $appointmentId !== null;
            $noAntrean = $this->generateNomorAntrean(
                $data['poli_id'],
                now()->toDateString(),
                $isAppointment
            );

            $kunjungan = Kunjungan::create([
                'appointment_id' => $appointmentId,
                'nomor_antrean'  => $noAntrean,
                'pasien_id'      => $data['pasien_id'],
                'dokter_id'      => $data['dokter_id'],
                'poli_id'        => $data['poli_id'],
                'tanggal'        => now(),
                'keluhan'        => $data['keluhan'] ?? null,
                'status'         => 'menunggu',
                'tipe_pembayaran'=> $data['tipe_pembayaran'] ?? 'umum',
            ]);

            activity('kunjungan')
                ->performedOn($kunjungan)
                ->causedBy(auth()->user())
                ->withProperties(['nomor_antrean' => $noAntrean])
                ->log('Pasien didaftarkan kunjungan');

            return $kunjungan;
        });
    }

    // ── Panggil Pasien (Menunggu → Dalam Pemeriksaan) ────────

    public function panggilPasien(int $kunjunganId): Kunjungan
    {
        $kunjungan = Kunjungan::findOrFail($kunjunganId);

        // Hanya status "menunggu" yg boleh dipanggil. Sebelumnya tidak dicek,
        // jadi klik "Panggil" pada kunjungan yg sudah "selesai" atau "dibatalkan"
        // bisa memundurkan statusnya kembali jadi "dalam_pemeriksaan".
        if ($kunjungan->status !== 'menunggu') {
            throw ValidationException::withMessages([
                'id' => 'Hanya kunjungan berstatus menunggu yang bisa dipanggil.',
            ]);
        }

        $kunjungan->update([
            'status'        => 'dalam_pemeriksaan',
            'waktu_panggil' => now(),
        ]);

        activity('kunjungan')
            ->performedOn($kunjungan)
            ->causedBy(auth()->user())
            ->log('Pasien dipanggil ke ruang pemeriksaan');

        return $kunjungan;
    }

    // ── Selesai Pemeriksaan ────────────────────────────────────

    /**
     * Menandai kunjungan selesai -- status ini yang jadi syarat pasien
     * boleh masuk alur billing (lihat TagihanPasien::prosesPembayaran()).
     * Sebelumnya TIDAK ADA pengecekan apa pun: kunjungan bisa "Selesai"
     * dan lanjut ke kasir walau dokter belum pernah menulis/
     * memfinalisasi SOAP Note-nya sama sekali -- rekam medis kunjungan
     * bisa jadi kosong padahal sudah ditagih ke pasien. Dibandingkan
     * dengan hasPendingResep yang SUDAH benar dicek sebelum pembayaran
     * bisa diproses, tapi finalisasi SOAP Note tidak.
     */
    public function selesaiPemeriksaan(int $kunjunganId): Kunjungan
    {
        $kunjungan = Kunjungan::with('soapNote')->findOrFail($kunjunganId);

        // Kunjungan yg sudah dibatalkan tidak boleh "dihidupkan" lagi jadi
        // selesai: SOAP bisa saja sudah final sebelum dibatalkan (cancelKunjungan
        // tidak mengecek SOAP), jadi tanpa cek ini kunjungan batal bisa masuk
        // alur billing.
        if ($kunjungan->status === 'dibatalkan') {
            throw ValidationException::withMessages([
                'id' => 'Kunjungan sudah dibatalkan -- tidak dapat diselesaikan.',
            ]);
        }

        if (! $kunjungan->soapNote || ! $kunjungan->soapNote->is_final) {
            throw ValidationException::withMessages([
                'id' => 'Pemeriksaan belum bisa diselesaikan -- SOAP Note dokter belum difinalisasi.',
            ]);
        }

        $kunjungan->update([
            'status' => 'selesai',
            'completed_at' => now(),
        ]);

        activity('kunjungan')
            ->performedOn($kunjungan)
            ->causedBy(auth()->user())
            ->log('Pemeriksaan selesai');

        // Pengiriman SATUSEHAT (tahap 4). Kegagalan menjadwalkan TIDAK boleh
        // membatalkan penyelesaian pemeriksaan. Pengiriman hanya jalan kalau
        // saklar kirim_otomatis ON (default OFF).
        $this->jadwalkanSatuSehat(fn ($pengiriman) => $pengiriman->jadwalkanSelesai($kunjungan->fresh()), $kunjungan->id);

        return $kunjungan;
    }

    /**
     * Jalankan penjadwalan SATUSEHAT tanpa pernah melempar ke pemanggil.
     * Pengiriman adalah efek samping; penyelesaian kunjungan tidak boleh gagal karenanya.
     */
    private function jadwalkanSatuSehat(\Closure $aksi, int $kunjunganId): void
    {
        try {
            $aksi(app(\App\Services\SatuSehat\PengirimanKunjunganService::class));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Gagal menjadwalkan pengiriman SATUSEHAT', [
                'kunjungan_id' => $kunjunganId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    // ── Simpan Asesmen Perawat ────────────────────────────────

    public function simpanAsesmen(int $kunjunganId, array $data): \App\Models\AsesmenPerawat
    {
        $existing = \App\Models\AsesmenPerawat::where('kunjungan_id', $kunjunganId)->first();
        if ($existing && $existing->is_final) {
            throw ValidationException::withMessages([
                'id' => 'Tanda vital sudah difinalisasi. Buka kunci finalisasi terlebih dahulu untuk mengubahnya.',
            ]);
        }

        $perawatId = \App\Models\Perawat::where('user_id', auth()->id())->value('id');

        return \App\Models\AsesmenPerawat::updateOrCreate(
            ['kunjungan_id' => $kunjunganId],
            array_merge($data, ['perawat_id' => $perawatId])
        );
    }

    // ── Finalisasi Tanda Vital (TTV) ─────────────────────────────

    /** Kolom tanda vital -- minimal satu harus terisi sebelum TTV boleh dikunci. */
    private const KOLOM_TTV = [
        'berat_badan', 'tinggi_badan', 'tekanan_darah', 'nadi',
        'frekuensi_napas', 'suhu', 'saturasi', 'gds',
    ];

    /**
     * Perawat (atau dokter) mengunci tanda vital. Begitu TTV final, kasir
     * sudah boleh memproses PEMBAYARAN tanpa menunggu dokter memfinalisasi
     * SOAP Note (lihat TagihanPasien::prosesPembayaran()).
     *
     * Keputusan kebijakan klinik (permintaan user 2026-11-09): billing cukup
     * berdasarkan TTV final + tindakan yang tercatat. Status kunjungan
     * SENGAJA tidak diubah -- dokter tetap bisa menulis & memfinalisasi SOAP
     * Note lalu menekan "Selesai" seperti biasa; syarat SOAP final untuk
     * status 'selesai' (selesaiPemeriksaan()) tetap berlaku.
     */
    public function finalisasiTtv(int $kunjunganId): \App\Models\AsesmenPerawat
    {
        $kunjungan = Kunjungan::with('asesmenPerawat')->findOrFail($kunjunganId);

        if ($kunjungan->status === 'dibatalkan') {
            throw ValidationException::withMessages([
                'id' => 'Kunjungan sudah dibatalkan -- tanda vital tidak dapat difinalisasi.',
            ]);
        }

        $asesmen = $kunjungan->asesmenPerawat;
        $adaTtv  = $asesmen && collect(self::KOLOM_TTV)
            ->contains(fn ($kolom) => $asesmen->{$kolom} !== null && $asesmen->{$kolom} !== '');

        if (! $adaTtv) {
            throw ValidationException::withMessages([
                'id' => 'Simpan minimal satu tanda vital terlebih dahulu sebelum finalisasi.',
            ]);
        }

        if ($asesmen->is_final) {
            return $asesmen;
        }

        $asesmen->update([
            'is_final'     => true,
            'finalized_at' => now(),
            'finalized_by' => auth()->id(),
        ]);

        activity('kunjungan')
            ->performedOn($kunjungan)
            ->causedBy(auth()->user())
            ->log('Tanda vital difinalisasi');

        return $asesmen;
    }

    /**
     * Buka kunci TTV supaya bisa dikoreksi. Ditolak kalau tagihan kunjungan
     * sudah lunas -- data yang jadi dasar pembayaran tidak boleh berubah lagi.
     */
    public function bukaFinalisasiTtv(int $kunjunganId): \App\Models\AsesmenPerawat
    {
        $kunjungan = Kunjungan::with(['asesmenPerawat', 'invoice'])->findOrFail($kunjunganId);
        $asesmen   = $kunjungan->asesmenPerawat;

        if (! $asesmen || ! $asesmen->is_final) {
            throw ValidationException::withMessages([
                'id' => 'Tanda vital belum difinalisasi.',
            ]);
        }

        if ($kunjungan->invoice && $kunjungan->invoice->status === 'lunas') {
            throw ValidationException::withMessages([
                'id' => 'Tagihan kunjungan ini sudah lunas -- finalisasi tanda vital tidak dapat dibuka lagi.',
            ]);
        }

        $asesmen->update([
            'is_final'     => false,
            'finalized_at' => null,
            'finalized_by' => null,
        ]);

        activity('kunjungan')
            ->performedOn($kunjungan)
            ->causedBy(auth()->user())
            ->log('Finalisasi tanda vital dibuka');

        return $asesmen;
    }

    // ── Cancel Kunjungan ──────────────────────────────────────

    public function cancelKunjungan(int $kunjunganId): Kunjungan
    {
        $kunjungan = Kunjungan::with(['appointment', 'invoice'])->findOrFail($kunjunganId);

        // Billing sudah diimplementasi penuh (tabel billing/Invoice) --
        // cek ini sebelumnya cuma placeholder ter-comment dan lupa
        // diaktifkan lagi setelah modul billing jadi. Kunjungan yang
        // sudah punya tagihan (apa pun statusnya selain 'dibatalkan')
        // tidak boleh dibatalkan langsung -- tagihannya harus diurus dulu,
        // supaya tidak ada kunjungan berstatus "dibatalkan" tapi masih
        // punya tagihan aktif/lunas yang menggantung.
        if ($kunjungan->invoice && $kunjungan->invoice->status !== 'dibatalkan') {
            throw ValidationException::withMessages([
                'id' => "Kunjungan tidak bisa dibatalkan -- sudah ada tagihan #{$kunjungan->invoice->nomor_invoice} "
                      . "berstatus \"{$kunjungan->invoice->status}\". Batalkan/selesaikan tagihannya terlebih dahulu.",
            ]);
        }

        $kunjungan->update(['status' => 'dibatalkan']);

        // Encounter yang sudah terkirim ke SATUSEHAT perlu dibatalkan manual (lihat tandaiBatal).
        $this->jadwalkanSatuSehat(fn ($pengiriman) => $pengiriman->tandaiBatal($kunjungan), $kunjungan->id);

        // Kembalikan appointment ke booked jika ada
        if ($kunjungan->appointment) {
            $kunjungan->appointment->update(['status' => 'booked']);
        }

        activity('kunjungan')
            ->performedOn($kunjungan)
            ->causedBy(auth()->user())
            ->log('Kunjungan dibatalkan');

        return $kunjungan;
    }
}

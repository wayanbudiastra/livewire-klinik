<?php

namespace App\Livewire\SatuSehat;

use App\Models\ConfigSatuSehat;
use App\Models\Dokter;
use App\Models\Kunjungan;
use App\Models\Poli;
use App\Models\SatuSehatCondition;
use App\Models\SatuSehatId;
use App\Models\SatuSehatLog;
use App\Services\SatuSehat\PengirimanKunjunganService;
use App\Services\SatuSehat\SatuSehatClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Halaman SatuSehat -> Pengiriman Data (tahap 5, lihat
 * prd/pengiriman_data_satusehat.md §6).
 *
 * Halaman operasional: ringkasan, daftar kunjungan dengan status pengiriman,
 * kirim ulang (satu & massal), log per kunjungan, saklar kirim otomatis, dan
 * Location ID per poli. Semua aksi tulis dijaga permission satusehat.kirim.
 *
 * Halaman ini tidak menampilkan NIK. Log yang ditampilkan hanya ringkasan
 * (lihat SatuSehatLog::catat).
 */
class PengirimanData extends Component
{
    use WithPagination;

    /** Batas kunjungan per klik "Kirim ulang yang gagal" (sama dengan batch IHS). */
    private const BATCH_KIRIM_ULANG = 20;

    public string $tanggalMulai = '';

    public string $tanggalSelesai = '';

    public ?int $poliId = null;

    public ?int $dokterId = null;

    public string $filterStatus = '';

    public bool $kirimOtomatis = false;

    public bool $konfirmasiProduksi = false;

    /** @var array<int, string>  poli_id => Location ID (sesuai environment aktif) */
    public array $lokasi = [];

    public ?int $logKunjunganId = null;

    public ?int $previewKunjunganId = null;

    public ?string $pesanAksi = null;

    /** @var array<int, array<string, mixed>>  poli_id => hasil cekLocation() terakhir */
    public array $hasilCekLokasi = [];

    public function mount(): void
    {
        $this->tanggalMulai = now()->subDays(6)->toDateString();
        $this->tanggalSelesai = now()->toDateString();
        $this->kirimOtomatis = (bool) ConfigSatuSehat::config()->kirim_otomatis;
        $this->muatLokasi();
    }

    public function updatedTanggalMulai(): void
    {
        $this->resetPage();
    }

    public function updatedTanggalSelesai(): void
    {
        $this->resetPage();
    }

    public function updatedPoliId(): void
    {
        $this->resetPage();
    }

    public function updatedDokterId(): void
    {
        $this->resetPage();
    }

    public function updatedFilterStatus(): void
    {
        $this->resetPage();
    }

    private function muatLokasi(): void
    {
        $environment = ConfigSatuSehat::config()->environment ?? 'sandbox';

        $this->lokasi = Poli::where('is_active', true)->pluck('id')
            ->mapWithKeys(fn ($id) => [$id => (string) (SatuSehatId::untuk(SatuSehatId::ENTITY_POLI, $id, $environment)?->remote_id ?? '')])
            ->all();
    }

    // ── Konfigurasi & ringkasan ─────────────────────────────────

    #[Computed]
    public function cfg(): ConfigSatuSehat
    {
        return ConfigSatuSehat::config();
    }

    #[Computed]
    public function environment(): string
    {
        return $this->cfg->environment ?? 'sandbox';
    }

    /** Ada job pengiriman yang masih menunggu di queue -- dipakai untuk mengaktifkan polling. */
    #[Computed]
    public function adaYangBerjalan(): bool
    {
        return DB::table('jobs')->where('queue', 'satusehat')->exists();
    }

    #[Computed]
    public function polis()
    {
        return Poli::where('is_active', true)->orderBy('nama')->get(['id', 'nama', 'kode']);
    }

    #[Computed]
    public function dokters()
    {
        return Dokter::with('user:id,nama')->get()
            ->filter(fn ($d) => $d->user)
            ->sortBy(fn ($d) => $d->user->nama)
            ->values();
    }

    /** Kunjungan dalam rentang & filter poli/dokter (tanpa filter status). */
    private function rentang()
    {
        return Kunjungan::query()
            ->whereIn('status', ['selesai', 'dibatalkan'])
            ->whereBetween('tanggal', [
                Carbon::parse($this->tanggalMulai)->startOfDay(),
                Carbon::parse($this->tanggalSelesai)->endOfDay(),
            ])
            ->when($this->poliId, fn ($q, $v) => $q->where('poli_id', $v))
            ->when($this->dokterId, fn ($q, $v) => $q->where('dokter_id', $v));
    }

    #[Computed]
    public function ringkasan(): array
    {
        $idRentang = $this->rentang()->select('kunjungan.id');
        $env = $this->environment;

        $encounter = SatuSehatId::where('entity_type', SatuSehatId::ENTITY_KUNJUNGAN)
            ->where('environment', $env)
            ->whereIn('entity_id', $idRentang);

        $kondisi = SatuSehatCondition::where('environment', $env)
            ->whereIn('kunjungan_id', $idRentang);

        return [
            'selesai' => (clone $this->rentang())->where('status', 'selesai')->count(),
            'encounter_terkirim' => (clone $encounter)->where('status', SatuSehatId::STATUS_SENT)->count(),
            'gagal' => (clone $encounter)->whereIn('status', [SatuSehatId::STATUS_FAILED, SatuSehatId::STATUS_TIMEOUT])->count(),
            'blokir' => (clone $encounter)->where('status', SatuSehatId::STATUS_BLOCKED_MASTER)->count(),
            'kondisi_terkirim' => (clone $kondisi)->where('status', SatuSehatId::STATUS_SENT)->count(),
            'kondisi_total' => (clone $kondisi)->whereNotIn('status', [SatuSehatId::STATUS_PERLU_KOREKSI])->count(),
        ];
    }

    // ── Daftar kunjungan ───────────────────────────────────────

    /** Filter status pengiriman -> kondisi pada satusehat_ids. */
    private function terapkanFilterStatus($query): void
    {
        $env = $this->environment;

        $ada = fn (array $status) => function ($q) use ($status, $env) {
            $q->select(DB::raw(1))->from('satusehat_ids')
                ->whereColumn('satusehat_ids.entity_id', 'kunjungan.id')
                ->where('satusehat_ids.entity_type', SatuSehatId::ENTITY_KUNJUNGAN)
                ->where('satusehat_ids.environment', $env)
                ->whereIn('satusehat_ids.status', $status);
        };

        match ($this->filterStatus) {
            'terkirim' => $query->whereExists($ada([SatuSehatId::STATUS_SENT])),
            'gagal' => $query->whereExists($ada([SatuSehatId::STATUS_FAILED, SatuSehatId::STATUS_TIMEOUT])),
            'blokir' => $query->whereExists($ada([SatuSehatId::STATUS_BLOCKED_MASTER])),
            'koreksi' => $query->whereExists($ada([SatuSehatId::STATUS_PERLU_KOREKSI])),
            'belum' => $query->whereNotExists(fn ($q) => $ada([SatuSehatId::STATUS_SENT, SatuSehatId::STATUS_FAILED, SatuSehatId::STATUS_TIMEOUT, SatuSehatId::STATUS_BLOCKED_MASTER, SatuSehatId::STATUS_PERLU_KOREKSI])($q)),
            default => null,
        };
    }

    #[Computed]
    public function daftarKunjungan()
    {
        $query = $this->rentang()
            ->with(['pasien:id,nama', 'dokter.user:id,nama', 'poli:id,nama'])
            ->orderByDesc('tanggal');

        $this->terapkanFilterStatus($query);

        return $query->paginate(15);
    }

    /**
     * Status tiap kunjungan pada satu halaman. Diambil sekali per halaman
     * (tidak per baris) untuk menghindari N+1.
     *
     * @return array<int, array{encounter: ?SatuSehatId, kondisi_total: int, kondisi_terkirim: int}>
     */
    #[Computed]
    public function statusHalaman(): array
    {
        $ids = $this->daftarKunjungan->pluck('id')->all();
        if ($ids === []) {
            return [];
        }

        $env = $this->environment;

        $encounter = SatuSehatId::where('entity_type', SatuSehatId::ENTITY_KUNJUNGAN)
            ->where('environment', $env)
            ->whereIn('entity_id', $ids)
            ->get()
            ->keyBy('entity_id');

        $kondisi = SatuSehatCondition::selectRaw('kunjungan_id, COUNT(*) AS total, SUM(status = ?) AS terkirim', [SatuSehatId::STATUS_SENT])
            ->where('environment', $env)
            ->whereIn('kunjungan_id', $ids)
            ->where('status', '!=', SatuSehatId::STATUS_PERLU_KOREKSI)
            ->groupBy('kunjungan_id')
            ->get()
            ->keyBy('kunjungan_id');

        $hasil = [];
        foreach ($ids as $id) {
            $hasil[$id] = [
                'encounter' => $encounter->get($id),
                'kondisi_total' => (int) ($kondisi->get($id)->total ?? 0),
                'kondisi_terkirim' => (int) ($kondisi->get($id)->terkirim ?? 0),
            ];
        }

        return $hasil;
    }

    // ── Aksi ───────────────────────────────────────────────────

    public function simpanPengaturanKirim(): void
    {
        $this->authorize('satusehat.kirim');

        $cfg = ConfigSatuSehat::config();

        // Menyalakan kirim otomatis di production harus dikonfirmasi eksplisit.
        if ($this->kirimOtomatis && ! $cfg->kirim_otomatis && $this->environment === 'production' && ! $this->konfirmasiProduksi) {
            $this->pesanAksi = null;
            $this->dispatch('notify', type: 'error', message: 'Centang konfirmasi dulu untuk menyalakan kirim otomatis di production.');

            return;
        }

        $cfg->id = 1;
        $cfg->kirim_otomatis = $this->kirimOtomatis;
        $cfg->save();
        ConfigSatuSehat::clearCache();

        $this->konfirmasiProduksi = false;
        unset($this->cfg);

        $this->dispatch('notify', type: 'success', message: $this->kirimOtomatis
            ? 'Kirim otomatis dinyalakan. Pemeriksaan selesai akan dikirim ke SATUSEHAT.'
            : 'Kirim otomatis dimatikan. Pengiriman hanya lewat tombol manual.');
    }

    public function simpanLocation(int $poliId): void
    {
        $this->authorize('satusehat.kirim');

        $nilai = trim((string) ($this->lokasi[$poliId] ?? ''));

        if ($nilai !== '' && ! preg_match('/^[A-Za-z0-9-]{1,64}$/', $nilai)) {
            $this->dispatch('notify', type: 'error', message: 'Location ID hanya boleh huruf, angka, dan tanda hubung (maks. 64).');

            return;
        }

        $environment = $this->environment;

        if ($nilai === '') {
            SatuSehatId::where('entity_type', SatuSehatId::ENTITY_POLI)
                ->where('entity_id', $poliId)
                ->where('environment', $environment)
                ->delete();
        } else {
            SatuSehatId::updateOrCreate(
                ['entity_type' => SatuSehatId::ENTITY_POLI, 'entity_id' => $poliId, 'environment' => $environment],
                ['remote_id' => $nilai, 'status' => 'ditemukan', 'synced_at' => now(), 'error_msg' => null],
            );
        }

        $this->dispatch('notify', type: 'success', message: 'Location ID poli disimpan.');
    }

    /**
     * Cek Location ID yang sedang diisi ke SATUSEHAT (GET Location/{id}). Tidak menyimpan
     * apa pun. Hasilnya: nama Location, dan apakah Location itu milik Organization faskes.
     */
    public function cekLocation(int $poliId): void
    {
        $this->authorize('satusehat.kirim');

        unset($this->hasilCekLokasi[$poliId]);

        $id = trim((string) ($this->lokasi[$poliId] ?? ''));

        if ($id === '') {
            $this->dispatch('notify', type: 'warning', message: 'Isi Location ID dulu sebelum dicek.');

            return;
        }

        if (! preg_match('/^[A-Za-z0-9-]{1,64}$/', $id)) {
            $this->dispatch('notify', type: 'error', message: 'Format Location ID tidak valid.');

            return;
        }

        try {
            ConfigSatuSehat::pastikanSiapKirim($this->environment);
        } catch (\RuntimeException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        $hasil = app(SatuSehatClient::class)->get("Location/{$id}");

        if (! $hasil['ok']) {
            $this->hasilCekLokasi[$poliId] = [
                'ok' => false,
                'pesan' => $hasil['kategori'] === 'tidak_ditemukan'
                    ? 'Location ID tidak ditemukan di environment '.strtoupper($this->environment).'.'
                    : 'Gagal menghubungi SATUSEHAT: '.($hasil['pesan'] ?? $hasil['kategori']),
            ];

            return;
        }

        $nama = $hasil['body']['name'] ?? null;
        $orgDiLocation = $hasil['body']['managingOrganization']['reference'] ?? null;
        $orgFaskes = ConfigSatuSehat::config()->organizationIdUntuk($this->environment);
        $cocokOrg = $orgFaskes !== null && $this->beradaDiBawahFaskes($orgDiLocation, $orgFaskes);

        $this->hasilCekLokasi[$poliId] = [
            'ok' => true,
            'nama' => $nama ?? '(tanpa nama)',
            'status' => $hasil['body']['status'] ?? null,
            'cocok_org' => $cocokOrg,
            'pesan' => $cocokOrg
                ? 'Location ditemukan dan berada di bawah Organization faskes ini (langsung atau lewat UKP).'
                : 'Location ditemukan, TAPI managingOrganization-nya ('.($orgDiLocation ?? 'kosong').') tidak mengarah ke Organization faskes ini, baik langsung maupun lewat rantai partOf. Periksa lagi sebelum dipakai.',
        ];
    }

    /**
     * Cek apakah Organization yang dirujuk Location berada di bawah Organization faskes:
     * langsung, atau lewat rantai partOf (Poli → UKP → faskes). Hanya membaca dari
     * SATUSEHAT, maksimal 3 kali GET.
     */
    private function beradaDiBawahFaskes(?string $reference, string $faskes): bool
    {
        $id = $this->idDariReferensiOrganisasi($reference);

        for ($langkah = 0; $langkah < 3; $langkah++) {
            if ($id === $faskes) {
                return true;
            }

            if ($id === null || $id === '') {
                return false;
            }

            $org = app(SatuSehatClient::class)->get("Organization/{$id}");
            if (! $org['ok']) {
                return false;
            }

            $id = $this->idDariReferensiOrganisasi($org['body']['partOf']['reference'] ?? null);
        }

        return $id === $faskes;
    }

    private function idDariReferensiOrganisasi(?string $reference): ?string
    {
        if (! is_string($reference) || ! str_starts_with($reference, 'Organization/')) {
            return null;
        }

        return substr($reference, strlen('Organization/'));
    }

    public function kirimUlang(int $kunjunganId): void
    {
        $this->authorize('satusehat.kirim');

        $kunjungan = Kunjungan::find($kunjunganId);
        if (! $kunjungan) {
            $this->dispatch('notify', type: 'error', message: 'Kunjungan tidak ditemukan.');

            return;
        }

        try {
            // Tombol per baris dikirim langsung ke SATUSEHAT, tanpa antrean.
            $hasil = app(PengirimanKunjunganService::class)->kirimManual($kunjungan, langsung: true);
            $this->dispatch('notify', type: $hasil['ok'] ? 'success' : 'warning', message: $hasil['pesan']);
        } catch (\RuntimeException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());
        }

        unset($this->daftarKunjungan, $this->statusHalaman, $this->ringkasan, $this->adaYangBerjalan);
    }

    /** Kirim ulang semua kunjungan yang gagal/terblokir dalam rentang (maks. satu batch). */
    public function kirimUlangGagal(): void
    {
        $this->authorize('satusehat.kirim');

        $env = $this->environment;

        $ids = $this->rentang()
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('satusehat_ids')
                ->whereColumn('satusehat_ids.entity_id', 'kunjungan.id')
                ->where('satusehat_ids.entity_type', SatuSehatId::ENTITY_KUNJUNGAN)
                ->where('satusehat_ids.environment', $env)
                ->whereIn('satusehat_ids.status', [SatuSehatId::STATUS_FAILED, SatuSehatId::STATUS_TIMEOUT, SatuSehatId::STATUS_BLOCKED_MASTER]))
            ->limit(self::BATCH_KIRIM_ULANG)
            ->pluck('kunjungan.id');

        if ($ids->isEmpty()) {
            $this->dispatch('notify', type: 'success', message: 'Tidak ada kunjungan yang gagal dalam rentang ini.');

            return;
        }

        // Kirim langsung (tanpa antrean). Batas waktu PHP dinaikkan agar batch tidak terputus di tengah.
        set_time_limit(300);

        $service = app(PengirimanKunjunganService::class);
        $terkirim = 0;
        $dilewati = 0;

        try {
            foreach (Kunjungan::whereIn('id', $ids)->get() as $kunjungan) {
                $hasil = $service->kirimManual($kunjungan, langsung: true);
                $hasil['ok'] ? $terkirim++ : $dilewati++;
            }
        } catch (\RuntimeException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        $sisa = $this->rentang()
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('satusehat_ids')
                ->whereColumn('satusehat_ids.entity_id', 'kunjungan.id')
                ->where('satusehat_ids.entity_type', SatuSehatId::ENTITY_KUNJUNGAN)
                ->where('satusehat_ids.environment', $env)
                ->whereIn('satusehat_ids.status', [SatuSehatId::STATUS_FAILED, SatuSehatId::STATUS_TIMEOUT, SatuSehatId::STATUS_BLOCKED_MASTER]))
            ->count();

        $pesan = "{$terkirim} kunjungan terkirim, {$dilewati} belum berhasil atau dilewati. Rincian per kunjungan ada di log.";
        if ($sisa > $terkirim) {
            $pesan .= ' Masih ada kunjungan gagal lain: klik lagi untuk batch berikutnya.';
        }

        $this->dispatch('notify', type: 'success', message: $pesan);
        unset($this->daftarKunjungan, $this->statusHalaman, $this->ringkasan, $this->adaYangBerjalan);
    }

    public function bukaPreview(int $kunjunganId): void
    {
        $this->authorize('satusehat.kirim');
        $this->previewKunjunganId = $kunjunganId;
    }

    public function tutupPreview(): void
    {
        $this->previewKunjunganId = null;
    }

    /** Pratinjau payload kunjungan yang dipilih. Tidak mengirim apa pun. */
    #[Computed]
    public function pratinjau(): ?array
    {
        if (! $this->previewKunjunganId) {
            return null;
        }

        $kunjungan = Kunjungan::find($this->previewKunjunganId);

        return $kunjungan
            ? app(PengirimanKunjunganService::class)->pratinjau($kunjungan, $this->environment)
            : null;
    }

    public function bukaLog(int $kunjunganId): void
    {
        $this->authorize('satusehat.kirim');
        $this->logKunjunganId = $kunjunganId;
    }

    public function tutupLog(): void
    {
        $this->logKunjunganId = null;
    }

    #[Computed]
    public function logKunjungan()
    {
        if (! $this->logKunjunganId) {
            return collect();
        }

        $env = $this->environment;
        $idKondisi = SatuSehatCondition::where('kunjungan_id', $this->logKunjunganId)->pluck('id');

        return SatuSehatLog::where('environment', $env)
            ->where(function ($q) use ($idKondisi) {
                $q->where(fn ($k) => $k->where('local_type', SatuSehatId::ENTITY_KUNJUNGAN)->where('local_id', $this->logKunjunganId))
                    ->orWhere(fn ($k) => $k->where('local_type', 'diagnosa')->whereIn('local_id', $idKondisi));
            })
            ->orderByDesc('id')
            ->limit(100)
            ->get();
    }

    public function render()
    {
        return view('livewire.satusehat.pengiriman-data');
    }
}

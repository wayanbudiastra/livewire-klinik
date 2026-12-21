<?php

namespace App\Services\SatuSehat;

use App\Jobs\SatuSehat\KirimConditionJob;
use App\Jobs\SatuSehat\KirimEncounterJob;
use App\Jobs\SatuSehat\SelesaikanEncounterJob;
use App\Models\ConfigSatuSehat;
use App\Models\Kunjungan;
use App\Models\SatuSehatCondition;
use App\Models\SatuSehatId;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use RuntimeException;

/**
 * Orkestrasi pengiriman satu kunjungan ke SATUSEHAT (tahap 4, lihat
 * prd/pengiriman_data_satusehat.md §4.3, §4.6, §5 tahap 4).
 *
 * Tugas service ini:
 * - memeriksa prasyarat (IHS pasien/dokter, Location poli, Organization ID)
 *   dan menandai kunjungan `blocked_master` kalau belum lengkap;
 * - menyinkronkan baris satusehat_conditions dengan diagnosa SOAP;
 * - menyusun input builder dari data kunjungan dan ID per environment;
 * - menjadwalkan job (rantai) saat selesai dan saat revisi SOAP.
 *
 * Service ini TIDAK memanggil HTTP langsung. HTTP ada di EncounterService
 * dan ConditionService, yang dipanggil dari job.
 *
 * Pengiriman otomatis hanya dijadwalkan kalau saklar kirim_otomatis ON dan
 * integrasi aktif. Default OFF.
 */
final class PengirimanKunjunganService
{
    /** Diagnosa di SOAP yang tidak lagi ada: dicatat, tidak dihapus otomatis (lihat prd §4.6). */
    public const PESAN_DIAGNOSA_DIHAPUS = 'Diagnosa dihapus dari SOAP setelah terkirim. Pembatalannya belum didukung otomatis; koreksi manual di SATUSEHAT.';

    public function environmentAktif(): string
    {
        return ConfigSatuSehat::config()->environment ?? 'sandbox';
    }

    /**
     * Daftar hal yang belum lengkap. Kosong = siap dikirim.
     *
     * @return array<int, string>
     */
    public function prasyarat(Kunjungan $kunjungan, string $environment): array
    {
        $kunjungan->loadMissing(['pasien', 'dokter.user', 'poli']);

        $kurang = [];

        if (! ConfigSatuSehat::config()->organizationIdUntuk($environment)) {
            $kurang[] = "Organization ID environment {$environment} belum diisi di Setup IHS";
        }

        if (! $this->remoteIdAktif(SatuSehatId::ENTITY_PASIEN, $kunjungan->pasien_id, $environment)) {
            $kurang[] = 'IHS pasien belum ada';
        }

        if (! $kunjungan->dokter_id) {
            $kurang[] = 'dokter pelaksana belum dipilih';
        } elseif (! $this->remoteIdAktif(SatuSehatId::ENTITY_DOKTER, $kunjungan->dokter_id, $environment)) {
            $kurang[] = 'IHS dokter belum ada';
        }

        if (! $kunjungan->poli_id) {
            $kurang[] = 'poli belum diisi';
        } elseif (! $this->remoteIdAktif(SatuSehatId::ENTITY_POLI, $kunjungan->poli_id, $environment)) {
            $kurang[] = 'Location ID poli belum diisi';
        }

        // Encounter finished wajib memuat diagnosa (SATUSEHAT 10457), jadi kunjungan tanpa diagnosa ditahan.
        if (! $this->adaDiagnosa($kunjungan)) {
            $kurang[] = 'diagnosa belum diisi di SOAP (Encounter selesai wajib memuat diagnosa)';
        }

        return $kurang;
    }

    /** @param  array<int, string>  $kurang */
    public function tandaiBlokir(Kunjungan $kunjungan, string $environment, array $kurang): void
    {
        SatuSehatId::updateOrCreate(
            [
                'entity_type' => SatuSehatId::ENTITY_KUNJUNGAN,
                'entity_id' => $kunjungan->id,
                'environment' => $environment,
            ],
            [
                'status' => SatuSehatId::STATUS_BLOCKED_MASTER,
                'synced_at' => now(),
                'error_msg' => 'Belum bisa dikirim: '.implode(', ', $kurang).'.',
            ],
        );
    }

    /**
     * Input EncounterBuilder dari data kunjungan. Pemanggil wajib memastikan
     * prasyarat sudah lengkap (lihat prasyarat()).
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException jika data kunjungan belum siap (mis. waktu selesai kosong)
     */
    public function encounterInput(Kunjungan $kunjungan, string $environment, bool $denganDiagnosis = false): array
    {
        $kunjungan->loadMissing(['pasien', 'dokter.user', 'poli']);

        if (! $kunjungan->completed_at) {
            throw new RuntimeException('Waktu selesai pemeriksaan belum tercatat.');
        }

        $input = [
            'org_id' => ConfigSatuSehat::config()->organizationIdUntuk($environment),
            'local_id' => 'KJN-'.$kunjungan->id,
            'patient_ihs' => $this->remoteIdAktif(SatuSehatId::ENTITY_PASIEN, $kunjungan->pasien_id, $environment),
            'practitioner_ihs' => $this->remoteIdAktif(SatuSehatId::ENTITY_DOKTER, $kunjungan->dokter_id, $environment),
            'practitioner_nama' => $kunjungan->dokter?->user?->nama,
            'location_id' => $this->remoteIdAktif(SatuSehatId::ENTITY_POLI, $kunjungan->poli_id, $environment),
            'location_nama' => $kunjungan->poli?->nama,
            'mulai' => $kunjungan->tanggal,
            'dipanggil' => $kunjungan->waktu_panggil,
            'selesai' => $kunjungan->completed_at,
        ];

        if ($denganDiagnosis) {
            $input['diagnosis'] = $this->diagnosisUntukEncounter($kunjungan, $environment);
        }

        return $input;
    }

    /**
     * Diagnosa untuk Encounter.diagnosis[]: hanya baris yang sudah punya ID
     * Condition di environment ini dan tidak ditandai perlu koreksi.
     *
     * @return array<int, array{condition_id: string, rank: int, nama: ?string}>
     *
     * @throws RuntimeException jika ada diagnosa yang belum terkirim
     */
    public function diagnosisUntukEncounter(Kunjungan $kunjungan, string $environment): array
    {
        $baris = SatuSehatCondition::query()
            ->where('kunjungan_id', $kunjungan->id)
            ->where('environment', $environment)
            ->where('status', '!=', SatuSehatId::STATUS_PERLU_KOREKSI)
            ->orderBy('rank')
            ->get();

        $hasil = [];

        foreach ($baris as $dx) {
            if (! $dx->remote_id || $dx->status !== SatuSehatId::STATUS_SENT) {
                throw new RuntimeException("Diagnosa {$dx->kode_icd10} belum terkirim.");
            }

            $hasil[] = [
                'condition_id' => $dx->remote_id,
                'rank' => (int) $dx->rank,
                'nama' => $dx->nama_diagnosis,
            ];
        }

        return $hasil;
    }

    /**
     * Input ConditionBuilder untuk satu baris diagnosa.
     *
     * @return array<string, mixed>
     */
    public function conditionInput(SatuSehatCondition $dx, Kunjungan $kunjungan, string $environment, string $encounterRemoteId): array
    {
        $kunjungan->loadMissing('soapNote');

        return [
            'org_id' => ConfigSatuSehat::config()->organizationIdUntuk($environment),
            'local_id' => 'DX-'.$dx->id,
            'patient_ihs' => $this->remoteIdAktif(SatuSehatId::ENTITY_PASIEN, $kunjungan->pasien_id, $environment),
            'encounter_id' => $encounterRemoteId,
            'kode' => $dx->kode_icd10,
            'nama' => $dx->nama_diagnosis,
            'dicatat' => $kunjungan->soapNote?->finalized_at ?? $kunjungan->tanggal,
        ];
    }

    /** ID Encounter yang sudah terkirim di environment ini, atau exception jika belum. */
    public function encounterRemoteId(Kunjungan $kunjungan, string $environment): string
    {
        $catatan = SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $kunjungan->id, $environment);

        if (! $catatan?->remote_id || $catatan->status !== SatuSehatId::STATUS_SENT) {
            throw new RuntimeException('Encounter belum terkirim ke SATUSEHAT.');
        }

        return $catatan->remote_id;
    }

    /**
     * Sinkronkan baris satusehat_conditions dengan diagnosa SOAP saat ini.
     *
     * - Kode baru: dibuat sebagai pending.
     * - Kode yang berubah (primary, rank, nama): ditandai pending untuk dikirim ulang.
     * - Kode yang sudah hilang dari SOAP: ditandai perlu_koreksi (tidak dihapus).
     *
     * @return array{kirim: array<int, int>, dihapus: int} kirim = ID baris yang harus dikirim
     */
    public function sinkronkanDiagnosa(Kunjungan $kunjungan, string $environment): array
    {
        $kunjungan->loadMissing('soapNote');
        $soap = $kunjungan->soapNote;
        $codes = $soap?->icd_codes ?? [];

        $desired = $this->diagnosaDiinginkan($codes);
        $kirim = [];

        foreach ($desired as $item) {
            $baris = SatuSehatCondition::query()
                ->where('kunjungan_id', $kunjungan->id)
                ->where('environment', $environment)
                ->where('kode_icd10', $item['kode'])
                ->first();

            if (! $baris) {
                $baris = SatuSehatCondition::create([
                    'kunjungan_id' => $kunjungan->id,
                    'soap_note_id' => $soap?->id,
                    'environment' => $environment,
                    'kode_icd10' => $item['kode'],
                    'nama_diagnosis' => $item['nama'],
                    'is_primary' => $item['is_primary'],
                    'rank' => $item['rank'],
                    'status' => SatuSehatId::STATUS_PENDING,
                ]);
                $kirim[] = $baris->id;

                continue;
            }

            $berubah = (bool) $baris->is_primary !== $item['is_primary']
                || (int) $baris->rank !== $item['rank']
                || $baris->nama_diagnosis !== $item['nama'];

            if ($berubah || $baris->status === SatuSehatId::STATUS_PERLU_KOREKSI) {
                $baris->update([
                    'is_primary' => $item['is_primary'],
                    'rank' => $item['rank'],
                    'nama_diagnosis' => $item['nama'],
                    'soap_note_id' => $soap?->id,
                    'status' => SatuSehatId::STATUS_PENDING,
                    'error_msg' => null,
                ]);
                $kirim[] = $baris->id;

                continue;
            }

            // Tidak berubah: kirim lagi hanya kalau belum berhasil sebelumnya.
            if ($baris->status !== SatuSehatId::STATUS_SENT) {
                $kirim[] = $baris->id;
            }
        }

        $hilang = SatuSehatCondition::query()
            ->where('kunjungan_id', $kunjungan->id)
            ->where('environment', $environment)
            ->whereNotIn('kode_icd10', $desired->pluck('kode')->all())
            ->where('status', '!=', SatuSehatId::STATUS_PERLU_KOREKSI)
            ->get();

        foreach ($hilang as $baris) {
            $baris->update([
                'status' => SatuSehatId::STATUS_PERLU_KOREKSI,
                'error_msg' => self::PESAN_DIAGNOSA_DIHAPUS,
            ]);
        }

        return ['kirim' => $kirim, 'dihapus' => $hilang->count()];
    }

    /**
     * Jadwalkan pengiriman otomatis saat pemeriksaan selesai. Hanya jika saklar
     * kirim_otomatis ON dan integrasi aktif.
     */
    public function jadwalkanSelesai(Kunjungan $kunjungan): void
    {
        if (! ConfigSatuSehat::kirimOtomatisAktif()) {
            return;
        }

        $environment = $this->environmentAktif();

        if ($this->encounterSudahTerkirim($kunjungan, $environment)) {
            $this->susunRevisi($kunjungan, $environment, manual: false);

            return;
        }

        $kurang = $this->prasyarat($kunjungan, $environment);
        if ($kurang) {
            $this->tandaiBlokir($kunjungan, $environment, $kurang);

            return;
        }

        $this->susunBaru($kunjungan, $environment, manual: false);
    }

    /**
     * Jadwalkan revisi diagnosa setelah SOAP direvisi. Hanya jika Encounter
     * sudah terkirim. Kalau belum, pengiriman pertama (saat selesai) yang
     * akan membawa diagnosa terbaru.
     */
    public function jadwalkanRevisiDiagnosa(Kunjungan $kunjungan): void
    {
        if (! ConfigSatuSehat::kirimOtomatisAktif()) {
            return;
        }

        $environment = $this->environmentAktif();

        if (! $this->encounterSudahTerkirim($kunjungan, $environment)) {
            return;
        }

        $this->susunRevisi($kunjungan, $environment, manual: false);
    }

    /**
     * Kirim ulang manual dari halaman Pengiriman Data. Tidak dibatasi saklar
     * kirim_otomatis (itu hanya untuk pengiriman otomatis), tetapi environment
     * dan integrasi tetap dijaga.
     *
     * @return array{ok: bool, pesan: string}
     *
     * @throws RuntimeException jika integrasi tidak aktif atau environment tidak cocok
     */
    public function kirimManual(Kunjungan $kunjungan, bool $langsung = false): array
    {
        $environment = $this->environmentAktif();
        ConfigSatuSehat::pastikanSiapKirim($environment);

        if ($kunjungan->status === 'dibatalkan') {
            return ['ok' => false, 'pesan' => 'Kunjungan dibatalkan tidak dikirim.'];
        }

        if (! $kunjungan->completed_at) {
            return ['ok' => false, 'pesan' => 'Pemeriksaan belum selesai, belum bisa dikirim.'];
        }

        if ($this->encounterSudahTerkirim($kunjungan, $environment)) {
            $adaYangDikirim = $this->susunRevisi($kunjungan, $environment, manual: true, langsung: $langsung);

            if ($langsung) {
                return $this->hasilLangsung($kunjungan, $environment);
            }

            return $adaYangDikirim
                ? ['ok' => true, 'pesan' => 'Pengiriman diperbarui dijadwalkan.']
                : ['ok' => true, 'pesan' => 'Tidak ada perubahan diagnosa yang perlu dikirim.'];
        }

        $kurang = $this->prasyarat($kunjungan, $environment);
        if ($kurang) {
            $this->tandaiBlokir($kunjungan, $environment, $kurang);

            return ['ok' => false, 'pesan' => 'Belum lengkap: '.implode(', ', $kurang).'.'];
        }

        $this->susunBaru($kunjungan, $environment, manual: true, langsung: $langsung);

        return $langsung
            ? $this->hasilLangsung($kunjungan, $environment)
            : ['ok' => true, 'pesan' => 'Pengiriman dijadwalkan.'];
    }

    /** Encounter kunjungan sudah berstatus sent di environment ini. */
    private function encounterSudahTerkirim(Kunjungan $kunjungan, string $environment): bool
    {
        return SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $kunjungan->id, $environment)?->status === SatuSehatId::STATUS_SENT;
    }

    /**
     * Rantai pengiriman pertama: Encounter (tanpa diagnosa) -> Condition per diagnosa
     * -> Encounter + diagnosa. Diasumsikan prasyarat sudah diperiksa pemanggil.
     */
    private function susunBaru(Kunjungan $kunjungan, string $environment, bool $manual, bool $langsung = false): void
    {
        $sinkron = $this->sinkronkanDiagnosa($kunjungan, $environment);

        // POST Encounter (arrived) -> Condition -> PUT Encounter finished + diagnosis[]. Urutan ini wajib.
        $rantai = [new KirimEncounterJob($kunjungan->id, $environment, $manual)];
        foreach ($sinkron['kirim'] as $dxId) {
            $rantai[] = new KirimConditionJob($dxId, $environment, $manual);
        }
        $rantai[] = new SelesaikanEncounterJob($kunjungan->id, $environment, $manual);

        $this->jalankan($rantai, $langsung);
    }

    /**
     * Jalankan rantai job. Mode antrean (default) dikirim ke queue. Mode langsung
     * menjalankan setiap job sekarang juga, dalam urutan yang sama, tanpa queue.
     *
     * @param  array<int, object>  $rantai
     */
    private function jalankan(array $rantai, bool $langsung): void
    {
        if (! $langsung) {
            Bus::chain($rantai)->onQueue('satusehat')->dispatch();

            return;
        }

        foreach ($rantai as $job) {
            dispatch_sync($job);
        }
    }

    /** Hasil pengiriman langsung: sukses bila Encounter sudah berstatus sent. */
    private function hasilLangsung(Kunjungan $kunjungan, string $environment): array
    {
        $sukses = SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $kunjungan->id, $environment)?->status === SatuSehatId::STATUS_SENT;

        return $sukses
            ? ['ok' => true, 'pesan' => 'Terkirim ke SATUSEHAT langsung. Rincian ada di log pengiriman.']
            : ['ok' => false, 'pesan' => 'Pengiriman belum berhasil. Lihat log pengiriman untuk penyebabnya.'];
    }

    /** Kunjungan punya minimal satu kode diagnosa di SOAP. */
    private function adaDiagnosa(Kunjungan $kunjungan): bool
    {
        $kunjungan->loadMissing('soapNote');

        return collect($kunjungan->soapNote?->icd_codes ?? [])->isNotEmpty();
    }

    /**
     * Rantai untuk Encounter yang sudah ada: kirim diagnosa yang berubah, lalu
     * perbarui diagnosis[] Encounter. Mengembalikan false jika tidak ada yang perlu dikirim.
     */
    private function susunRevisi(Kunjungan $kunjungan, string $environment, bool $manual, bool $langsung = false): bool
    {
        $sinkron = $this->sinkronkanDiagnosa($kunjungan, $environment);

        if ($sinkron['kirim'] === [] && $sinkron['dihapus'] === 0) {
            return false;
        }

        $rantai = [];
        foreach ($sinkron['kirim'] as $dxId) {
            $rantai[] = new KirimConditionJob($dxId, $environment, $manual);
        }
        // Diagnosa Encounter ikut diperbarui (termasuk saat ada yang dihapus dari SOAP).
        $rantai[] = new SelesaikanEncounterJob($kunjungan->id, $environment, $manual);

        $this->jalankan($rantai, $langsung);

        return true;
    }

    /**
     * Pembatalan kunjungan setelah Encounter terkirim. Pembatalan otomatis
     * belum didukung (payload cancelled belum dirancang), jadi kunjungan
     * ditandai untuk koreksi manual.
     */
    public function tandaiBatal(Kunjungan $kunjungan): void
    {
        $environment = $this->environmentAktif();

        if (SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $kunjungan->id, $environment)?->status !== SatuSehatId::STATUS_SENT) {
            return;
        }

        SatuSehatId::updateOrCreate(
            [
                'entity_type' => SatuSehatId::ENTITY_KUNJUNGAN,
                'entity_id' => $kunjungan->id,
                'environment' => $environment,
            ],
            [
                'status' => SatuSehatId::STATUS_PERLU_KOREKSI,
                'synced_at' => now(),
                'error_msg' => 'Kunjungan dibatalkan setelah Encounter terkirim ke SATUSEHAT. Batalkan manual di SATUSEHAT (pembatalan otomatis belum didukung).',
            ],
        );
    }

    /**
     * Pratinjau payload tanpa mengirim apa pun (dry-run, prd/pengiriman_data_satusehat.md §9).
     * Tidak ada HTTP, tidak ada penulisan ke database. Dipakai untuk memeriksa payload
     * sebelum pengiriman sungguhan.
     *
     * @return array{kurang: array<int, string>, encounter: ?array, conditions: array<int, array>, error: ?string}
     */
    public function pratinjau(Kunjungan $kunjungan, string $environment): array
    {
        $hasil = ['kurang' => [], 'encounter' => null, 'conditions' => [], 'error' => null];

        $hasil['kurang'] = $this->prasyarat($kunjungan, $environment);
        if ($hasil['kurang']) {
            return $hasil;
        }

        $kunjungan->loadMissing('soapNote');
        $soap = $kunjungan->soapNote;

        try {
            $hasil['encounter'] = EncounterBuilder::build($this->encounterInput($kunjungan, $environment));

            // Encounter belum punya ID di server saat pratinjau, jadi ID dummy dipakai di referensi.
            $encounterPratinjau = 'PRATINJAU-ENC';
            foreach ($this->diagnosaDiinginkan($soap?->icd_codes ?? []) as $dx) {
                $hasil['conditions'][] = ConditionBuilder::build([
                    'org_id' => ConfigSatuSehat::config()->organizationIdUntuk($environment),
                    'local_id' => 'DX-PRATINJAU-'.$dx['rank'],
                    'patient_ihs' => $this->remoteIdAktif(SatuSehatId::ENTITY_PASIEN, $kunjungan->pasien_id, $environment),
                    'encounter_id' => $encounterPratinjau,
                    'kode' => $dx['kode'],
                    'nama' => $dx['nama'],
                    'dicatat' => $soap?->finalized_at ?? $kunjungan->tanggal,
                ]);
            }
        } catch (\InvalidArgumentException|RuntimeException $e) {
            $hasil['error'] = $e->getMessage();
        }

        return $hasil;
    }

    /** ID remote satu entitas di environment ini, hanya jika statusnya ditemukan/sent. */
    private function remoteIdAktif(string $entityType, ?int $entityId, string $environment): ?string
    {
        if (! $entityId) {
            return null;
        }

        $catatan = SatuSehatId::untuk($entityType, $entityId, $environment);

        return $catatan?->status === 'ditemukan' && $catatan->remote_id ? $catatan->remote_id : null;
    }

    /**
     * Diagnosa SOAP -> daftar yang akan dikirim: kode unik, satu primary (rank 1),
     * sisanya rank 2, 3, ... sesuai urutan di SOAP.
     *
     * @param  array<int, array<string, mixed>>  $codes
     * @return Collection<int, array{kode: string, nama: ?string, is_primary: bool, rank: int}>
     */
    private function diagnosaDiinginkan(array $codes): Collection
    {
        $unik = collect($codes)
            ->map(fn ($c) => [
                'kode' => strtoupper(trim((string) ($c['kode'] ?? ''))),
                'nama' => isset($c['nama']) && trim((string) $c['nama']) !== '' ? trim((string) $c['nama']) : null,
                'is_primary' => (bool) ($c['is_primary'] ?? false),
            ])
            ->filter(fn ($c) => $c['kode'] !== '')
            ->unique('kode')
            ->values();

        // Utama = diagnosa pertama yang ditandai primary. Kalau tidak ada yang
        // ditandai, diagnosa pertama di SOAP dijadikan utama (rank 1 harus selalu ada).
        $utama = $unik->firstWhere('is_primary', true) ?? $unik->first();
        $sisanya = $unik->reject(fn ($c) => $utama && $c['kode'] === $utama['kode'])->values();

        $hasil = collect();

        if ($utama) {
            $hasil->push(array_merge($utama, ['is_primary' => true, 'rank' => 1]));
        }

        // array_merge (bukan +): nilai di sini yang menang, jadi diagnosa lain yang
        // juga bertanda primary tetap dipaksa jadi sekunder.
        $rank = 1;
        foreach ($sisanya as $c) {
            $hasil->push(array_merge($c, ['is_primary' => false, 'rank' => ++$rank]));
        }

        return $hasil;
    }
}

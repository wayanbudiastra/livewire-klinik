<?php

namespace App\Services\SatuSehat\Paket;

use App\Models\AsesmenPerawat;
use App\Models\ConfigSatuSehat;
use App\Models\Kunjungan;
use App\Models\SatuSehatCondition;
use App\Models\SatuSehatId;
use App\Models\SatuSehatLog;
use App\Models\SatuSehatObservation;
use App\Models\SatuSehatPaket;
use App\Models\SatuSehatPaketItem;
use App\Services\SatuSehat\EncounterBuilder;
use App\Services\SatuSehat\PengirimanKunjunganService;
use App\Services\SatuSehat\SatuSehatClient;
use RuntimeException;

/**
 * Mengirim item paket berurutan dari payload beku (prd/paket_pengiriman_satusehat.md, tahap 4).
 *
 * - Data sumber diperiksa dulu. Kalau berubah, paket tidak dikirim.
 * - Item `terkirim`, `sudah_ada`, dan `gagal` tidak dikirim lagi. Item `gagal` harus diperbaiki
 *   lewat paket baru. Item `pending` dikirim. Item `timeout` dicari dulu, dan POST hanya dilakukan
 *   kalau pencarian berhasil dan tidak menemukan data yang sama.
 * - Placeholder Encounter diganti dengan ID Encounter yang sudah tersimpan.
 * - Item yang bergantung pada Encounter ditandai gagal kalau Encounter gagal atau belum ada.
 * - 400 dan 404 gagal permanen. Timeout, kuota, autentikasi, dan server menghentikan pengiriman.
 */
final class PaketKirimService
{
    private const ENDPOINT = [
        'encounter' => 'Encounter',
        'condition' => 'Condition',
        'observation' => 'Observation',
    ];

    private const SELESAI = [SatuSehatPaketItem::STATUS_TERKIRIM, SatuSehatPaketItem::STATUS_SUDAH_ADA];

    public function __construct(
        private readonly SatuSehatClient $client,
        private readonly PaketBuilder $builder,
    ) {}

    /**
     * @return array{status: string, ringkasan: array<string, int>}
     *
     * @throws RuntimeException jika integrasi tidak siap atau paket tidak boleh dikirim
     */
    public function kirim(SatuSehatPaket $paket): array
    {
        ConfigSatuSehat::pastikanSiapKirim($paket->environment);

        if (! in_array($paket->status, [SatuSehatPaket::STATUS_SIAP, SatuSehatPaket::STATUS_SEBAGIAN], true)) {
            throw new RuntimeException("Paket berstatus '{$paket->status}' tidak bisa dikirim. Bangun paket baru.");
        }

        $perubahan = $this->builder->periksaPerubahan($paket);
        if (! $perubahan['sama']) {
            $paket->update(['status' => SatuSehatPaket::STATUS_TIDAK_LENGKAP, 'kekurangan' => $perubahan['kekurangan']]);

            throw new RuntimeException('Paket tidak dikirim: '.collect($perubahan['kekurangan'])->flatMap(fn ($k) => $k['daftar'])->implode(' '));
        }

        $paket->update(['status' => SatuSehatPaket::STATUS_BERJALAN]);

        $berhenti = false;
        foreach ($paket->items()->get() as $item) {
            if ($item->tipe === 'encounter_diagnosis') {
                continue;
            }
            if ($berhenti || in_array($item->status, [...self::SELESAI, SatuSehatPaketItem::STATUS_GAGAL], true)) {
                continue;
            }

            if ($this->kirimItem($item, $paket->environment) === 'berhenti') {
                $berhenti = true;
            }
        }

        if (! $berhenti) {
            $berhenti = $this->hubungkanDiagnosa($paket, $paket->environment) === 'berhenti';
        }

        $paket = $paket->fresh('items');
        $status = $this->statusAkhir($paket);
        $paket->update(['status' => $status, 'dikirim_at' => now()]);

        $ringkasan = $paket->items->countBy('status')->all();
        $this->catatRingkasan($paket, $status, $ringkasan);

        return ['status' => $status, 'ringkasan' => $ringkasan];
    }

    /**
     * Satu baris ringkasan per menjalankan paket. Hanya berisi jumlah per status, tanpa data pasien.
     *
     * @param  array<string, int>  $ringkasan
     */
    private function catatRingkasan(SatuSehatPaket $paket, string $status, array $ringkasan): void
    {
        $teks = collect($ringkasan)->map(fn ($n, $s) => "{$s}={$n}")->implode(', ');

        SatuSehatLog::catat(
            $paket->environment,
            'paket',
            'satusehat_paket',
            $paket->id,
            'RINGKASAN',
            'paket/'.$paket->id,
            ['jumlah_item' => $paket->items->count()],
            ['status' => null, 'kategori' => $status, 'remote_id' => null, 'pesan' => "status paket: {$status}; {$teks}"],
        );
    }

    /**
     * Mencatat setiap panggilan HTTP yang dilakukan untuk satu item. Respons hanya berisi kode dan kategori.
     *
     * @param  array<string, mixed>  $r  hasil dari SatuSehatClient
     */
    private function catatHttp(SatuSehatPaketItem $item, string $environment, string $method, string $endpoint, array $r): void
    {
        SatuSehatLog::catat(
            $environment,
            $item->tipe,
            'satusehat_paket_item',
            $item->id,
            $method,
            $endpoint,
            ['kunci_lokal' => $item->kunci_lokal, 'paket_id' => $item->paket_id],
            [
                'status' => $r['status'] ?? null,
                'kategori' => $r['kategori'] ?? 'lainnya',
                'remote_id' => $r['remote_id'] ?? ($r['body']['id'] ?? null),
                'pesan' => $r['pesan'] ?? null,
            ],
            max(1, (int) $item->percobaan),
        );
    }

    /** @return 'ok'|'gagal'|'berhenti'|'lewati' */
    private function kirimItem(SatuSehatPaketItem $item, string $environment): string
    {
        $item->increment('percobaan');

        if ($item->status === SatuSehatPaketItem::STATUS_TIMEOUT) {
            $cari = $this->cari($item, $environment);
            if (! $cari['ok']) {
                $item->update(['error_msg' => 'Pencarian sebelum kirim ulang gagal. Tidak dikirim ulang.']);

                return 'berhenti';
            }
            if ($cari['remote_id']) {
                $this->simpanSumber($item, $environment, $cari['remote_id']);
                $item->update(['status' => SatuSehatPaketItem::STATUS_SUDAH_ADA, 'remote_id' => $cari['remote_id'], 'error_msg' => null]);

                return 'lewati';
            }
        }

        return match ($item->tipe) {
            'encounter' => $this->kirimEncounter($item, $environment),
            'condition' => $this->kirimCondition($item, $environment),
            'observation' => $this->kirimObservation($item, $environment),
            default => $this->gagalLangsung($item, "Tipe '{$item->tipe}' belum didukung pengirim."),
        };
    }

    private function kirimEncounter(SatuSehatPaketItem $item, string $environment): string
    {
        $catatan = SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $item->kunjungan_id, $environment);
        if ($catatan?->remote_id) {
            $item->update(['status' => SatuSehatPaketItem::STATUS_SUDAH_ADA, 'remote_id' => $catatan->remote_id]);

            return 'lewati';
        }

        return $this->postDanSimpan($item, $environment, null);
    }

    private function kirimCondition(SatuSehatPaketItem $item, string $environment): string
    {
        $encounterId = $this->encounterId($item, $environment);
        if (! $encounterId) {
            return $this->gagalLangsung($item, $this->pesanEncounter($item));
        }

        $kode = $this->kodeDariKunci($item->kunci_lokal, '/^DX-\d+-(.+)$/');
        $sudahAda = $kode ? SatuSehatCondition::where('kunjungan_id', $item->kunjungan_id)
            ->where('environment', $environment)->where('kode_icd10', $kode)
            ->whereNotNull('remote_id')->value('remote_id') : null;

        if ($sudahAda) {
            $item->update(['status' => SatuSehatPaketItem::STATUS_SUDAH_ADA, 'remote_id' => $sudahAda]);

            return 'lewati';
        }

        return $this->postDanSimpan($item, $environment, $encounterId);
    }

    private function kirimObservation(SatuSehatPaketItem $item, string $environment): string
    {
        $encounterId = $this->encounterId($item, $environment);
        if (! $encounterId) {
            return $this->gagalLangsung($item, $this->pesanEncounter($item));
        }

        $kode = $this->kodeDariKunci($item->kunci_lokal, '/^OBS-(.+)-\d+$/');
        if (! $kode) {
            return $this->gagalLangsung($item, 'Kunci item tidak dikenali.');
        }

        $sudahAda = $this->observationTersimpan($item, $environment, $kode);
        if ($sudahAda) {
            $item->update(['status' => SatuSehatPaketItem::STATUS_SUDAH_ADA, 'remote_id' => $sudahAda]);

            return 'lewati';
        }

        return $this->postDanSimpan($item, $environment, $encounterId);
    }

    /**
     * @param  ?string  $encounterId  wajib untuk condition dan observation (mengganti placeholder)
     * @return 'ok'|'gagal'|'berhenti'
     */
    private function postDanSimpan(SatuSehatPaketItem $item, string $environment, ?string $encounterId): string
    {
        $payload = $this->isiPlaceholder($item->payload, $encounterId);
        $r = $this->client->post(self::ENDPOINT[$item->tipe], $payload);
        $this->catatHttp($item, $environment, 'POST', self::ENDPOINT[$item->tipe], $r);
        $id = $r['ok'] ? (string) ($r['body']['id'] ?? '') : '';

        if ($r['ok'] && $id !== '') {
            $this->simpanSumber($item, $environment, $id);
            $item->update(['status' => SatuSehatPaketItem::STATUS_TERKIRIM, 'remote_id' => $id, 'error_msg' => null, 'dikirim_at' => now()]);

            return 'ok';
        }

        $kategori = $r['kategori'] ?? 'lainnya';
        $pesan = $r['ok'] ? 'Respons berhasil, tetapi tanpa ID.' : ($r['pesan'] ?? $kategori);

        if ($kategori === 'timeout') {
            $item->update(['status' => SatuSehatPaketItem::STATUS_TIMEOUT, 'error_msg' => "[timeout] {$pesan}"]);

            return 'berhenti';
        }

        $item->update(['status' => SatuSehatPaketItem::STATUS_GAGAL, 'error_msg' => "[{$kategori}] {$pesan}"]);

        // Validasi atau tidak ditemukan: gagal permanen, lanjut ke item lain.
        // Kuota, autentikasi, server, atau respons tanpa ID: hentikan.
        return in_array($kategori, ['validasi', 'tidak_ditemukan'], true) ? 'gagal' : 'berhenti';
    }

    /**
     * Mencari resource yang mungkin sudah ada di server, dipakai setelah timeout.
     *
     * @return array{ok: bool, kategori: string, remote_id: ?string}
     */
    private function cari(SatuSehatPaketItem $item, string $environment): array
    {
        $encounterId = $this->encounterId($item, $environment);
        $payload = $this->isiPlaceholder($item->payload, $encounterId);

        $parameter = match (true) {
            $item->tipe === 'observation' => [
                'patient' => $payload['subject']['reference'] ?? null,
                'encounter' => $payload['encounter']['reference'] ?? null,
                'code' => 'http://loinc.org|'.($payload['code']['coding'][0]['code'] ?? ''),
            ],
            default => isset($payload['identifier'][0]['system'], $payload['identifier'][0]['value'])
                ? ['identifier' => $payload['identifier'][0]['system'].'|'.$payload['identifier'][0]['value']]
                : null,
        };

        if ($parameter === null || in_array(null, $parameter, true)) {
            return ['ok' => false, 'kategori' => 'lainnya', 'remote_id' => null];
        }

        $hasil = $this->client->get(self::ENDPOINT[$item->tipe], $parameter);
        $this->catatHttp($item, $environment, 'GET', self::ENDPOINT[$item->tipe], $hasil);
        if (! $hasil['ok']) {
            return ['ok' => false, 'kategori' => $hasil['kategori'], 'remote_id' => null];
        }

        $id = $hasil['body']['entry'][0]['resource']['id'] ?? null;

        return ['ok' => true, 'kategori' => 'ok', 'remote_id' => $id ? (string) $id : null];
    }

    /** Menyimpan ID remote ke tabel sumber, supaya alur lama dan paket tetap satu sumber kebenaran. */
    private function simpanSumber(SatuSehatPaketItem $item, string $environment, string $id): void
    {
        if ($item->tipe === 'encounter') {
            SatuSehatId::updateOrCreate(
                ['entity_type' => SatuSehatId::ENTITY_KUNJUNGAN, 'entity_id' => $item->kunjungan_id, 'environment' => $environment],
                ['remote_id' => $id, 'status' => SatuSehatId::STATUS_SENT, 'synced_at' => now(), 'error_msg' => null],
            );
        } elseif ($item->tipe === 'condition') {
            $kode = $this->kodeDariKunci($item->kunci_lokal, '/^DX-\d+-(.+)$/');
            $kunjungan = Kunjungan::with('soapNote')->find($item->kunjungan_id);
            $urutan = SatuSehatPaketItem::where('paket_id', $item->paket_id)->where('tipe', 'condition')
                ->where('kunjungan_id', $item->kunjungan_id)->where('urutan', '<=', $item->urutan)->count();

            SatuSehatCondition::updateOrCreate(
                ['kunjungan_id' => $item->kunjungan_id, 'environment' => $environment, 'kode_icd10' => $kode],
                [
                    'soap_note_id' => $kunjungan?->soapNote?->id,
                    'nama_diagnosis' => $item->payload['code']['coding'][0]['display'] ?? null,
                    'is_primary' => $urutan === 1,
                    'rank' => $urutan,
                    'remote_id' => $id,
                    'status' => SatuSehatId::STATUS_SENT,
                    'error_msg' => null,
                    'dikirim_pada' => now(),
                ],
            );
        } elseif ($item->tipe === 'observation') {
            $kode = $this->kodeDariKunci($item->kunci_lokal, '/^OBS-(.+)-\d+$/');
            $asesmen = AsesmenPerawat::where('kunjungan_id', $item->kunjungan_id)->first();
            if ($asesmen && $kode) {
                SatuSehatObservation::updateOrCreate(
                    ['asesmen_perawat_id' => $asesmen->id, 'kode' => $kode, 'environment' => $environment],
                    ['remote_id' => $id, 'status' => SatuSehatObservation::STATUS_SENT, 'synced_at' => now(), 'error_msg' => null],
                );
            }
        }
    }

    private function observationTersimpan(SatuSehatPaketItem $item, string $environment, string $kode): ?string
    {
        $asesmen = AsesmenPerawat::where('kunjungan_id', $item->kunjungan_id)->first();

        return $asesmen ? SatuSehatObservation::where('asesmen_perawat_id', $asesmen->id)
            ->where('kode', $kode)->where('environment', $environment)
            ->whereNotNull('remote_id')->value('remote_id') : null;
    }

    private function encounterId(SatuSehatPaketItem $item, string $environment): ?string
    {
        return SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $item->kunjungan_id, $environment)?->remote_id;
    }

    private function pesanEncounter(SatuSehatPaketItem $item): string
    {
        $statusEncounter = SatuSehatPaketItem::where('paket_id', $item->paket_id)->where('tipe', 'encounter')
            ->where('kunjungan_id', $item->kunjungan_id)->value('status');

        return $statusEncounter === SatuSehatPaketItem::STATUS_GAGAL
            ? 'Encounter kunjungan ini gagal dikirim, jadi item ini tidak bisa dikirim.'
            : 'Encounter kunjungan ini belum terkirim, jadi item ini tidak bisa dikirim.';
    }

    /** @return 'gagal' */
    private function gagalLangsung(SatuSehatPaketItem $item, string $pesan): string
    {
        $item->update(['status' => SatuSehatPaketItem::STATUS_GAGAL, 'error_msg' => $pesan]);

        return 'gagal';
    }

    private function kodeDariKunci(string $kunci, string $pola): ?string
    {
        return preg_match($pola, $kunci, $m) ? $m[1] : null;
    }

    /** Mengganti placeholder Encounter dengan ID yang sebenarnya. Bagian lain payload tidak berubah. */
    private function isiPlaceholder(array $payload, ?string $encounterId): array
    {
        if ($encounterId === null) {
            return $payload;
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return json_decode(str_replace(
            'Encounter/'.ResourceSatuSehat::PLACEHOLDER_ENCOUNTER,
            'Encounter/'.$encounterId,
            $json,
        ), true);
    }

    /**
     * PUT Encounter dengan diagnosa setelah semua Condition kunjungan terkirim.
     * Disimpan sebagai item `encounter_diagnosis` di paket, supaya pengiriman ulang tidak mengulangnya.
     *
     * @return 'berhenti'|'selesai'
     */
    private function hubungkanDiagnosa(SatuSehatPaket $paket, string $environment): string
    {
        $paket->load('items');

        $kunjunganIds = $paket->items->where('tipe', 'encounter')->pluck('kunjungan_id')->unique()->values();

        foreach ($kunjunganIds as $kunjunganId) {
            $encounterId = SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $kunjunganId, $environment)?->remote_id;
            if (! $encounterId) {
                continue;
            }

            $kondisi = $paket->items->where('tipe', 'condition')->where('kunjungan_id', $kunjunganId);
            if ($kondisi->isEmpty() || $kondisi->contains(fn ($i) => ! in_array($i->status, self::SELESAI, true))) {
                continue;
            }

            $item = $paket->items->where('tipe', 'encounter_diagnosis')->where('kunjungan_id', $kunjunganId)->first();
            if ($item && in_array($item->status, [...self::SELESAI, SatuSehatPaketItem::STATUS_GAGAL], true)) {
                continue;
            }

            try {
                $kunjungan = Kunjungan::findOrFail($kunjunganId);
                $payload = EncounterBuilder::build(
                    app(PengirimanKunjunganService::class)->encounterInput($kunjungan, $environment, true),
                );
                $payload['id'] = $encounterId;
            } catch (\Throwable $e) {
                $item ??= SatuSehatPaketItem::create([
                    'paket_id' => $paket->id, 'kunjungan_id' => $kunjunganId,
                    'urutan' => $paket->items->max('urutan') + 1, 'tipe' => 'encounter_diagnosis',
                    'kunci_lokal' => 'EDX-'.$kunjunganId, 'payload' => [], 'status' => SatuSehatPaketItem::STATUS_PENDING,
                ]);
                $item->update(['status' => SatuSehatPaketItem::STATUS_GAGAL, 'error_msg' => $e->getMessage()]);
                $paket->load('items');

                continue;
            }

            $item ??= SatuSehatPaketItem::create([
                'paket_id' => $paket->id, 'kunjungan_id' => $kunjunganId,
                'urutan' => $paket->items->max('urutan') + 1, 'tipe' => 'encounter_diagnosis',
                'kunci_lokal' => 'EDX-'.$kunjunganId, 'payload' => $payload, 'status' => SatuSehatPaketItem::STATUS_PENDING,
            ]);
            $item->update(['payload' => $payload]);
            $item->increment('percobaan');

            // Setelah timeout, cek dulu. Kalau diagnosa sudah tersambung di server, PUT tidak dilakukan.
            if ($item->status === SatuSehatPaketItem::STATUS_TIMEOUT) {
                $cek = $this->client->get('Encounter/'.$encounterId);
                $this->catatHttp($item, $environment, 'GET', 'Encounter/'.$encounterId, $cek);

                if (! $cek['ok']) {
                    $item->update(['error_msg' => '[timeout] Pemeriksaan Encounter sebelum kirim ulang gagal. Tidak dikirim ulang.']);
                    $paket->load('items');

                    return 'berhenti';
                }

                if (count($cek['body']['diagnosis'] ?? []) >= count($payload['diagnosis'] ?? [])) {
                    $item->update(['status' => SatuSehatPaketItem::STATUS_SUDAH_ADA, 'remote_id' => $encounterId, 'error_msg' => null]);
                    $paket->load('items');

                    continue;
                }
            }

            $r = $this->client->put('Encounter/'.$encounterId, $payload);
            $this->catatHttp($item, $environment, 'PUT', 'Encounter/'.$encounterId, $r);
            if ($r['ok']) {
                $item->update(['status' => SatuSehatPaketItem::STATUS_TERKIRIM, 'remote_id' => $encounterId, 'error_msg' => null, 'dikirim_at' => now()]);
                $paket->load('items');

                continue;
            }

            $kategori = $r['kategori'] ?? 'lainnya';
            $item->update(['status' => $kategori === 'timeout' ? SatuSehatPaketItem::STATUS_TIMEOUT : SatuSehatPaketItem::STATUS_GAGAL,
                'error_msg' => "[{$kategori}] ".($r['pesan'] ?? '')]);
            $paket->load('items');

            if (! in_array($kategori, ['validasi', 'tidak_ditemukan'], true)) {
                return 'berhenti';
            }
        }

        return 'selesai';
    }

    private function statusAkhir(SatuSehatPaket $paket): string
    {
        $status = $paket->items->pluck('status');
        $ok = $status->filter(fn ($s) => in_array($s, self::SELESAI, true))->count();
        $belum = $status->filter(fn ($s) => ! in_array($s, [...self::SELESAI, SatuSehatPaketItem::STATUS_GAGAL], true))->count();
        $gagal = $status->filter(fn ($s) => $s === SatuSehatPaketItem::STATUS_GAGAL)->count();

        if ($belum === 0 && $gagal === 0) {
            return SatuSehatPaket::STATUS_SELESAI;
        }

        return $ok > 0 ? SatuSehatPaket::STATUS_SEBAGIAN : SatuSehatPaket::STATUS_GAGAL;
    }
}

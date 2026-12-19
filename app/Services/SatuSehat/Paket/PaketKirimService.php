<?php

namespace App\Services\SatuSehat\Paket;

use App\Models\AsesmenPerawat;
use App\Models\ConfigSatuSehat;
use App\Models\SatuSehatId;
use App\Models\SatuSehatObservation;
use App\Models\SatuSehatPaket;
use App\Models\SatuSehatPaketItem;
use App\Services\SatuSehat\SatuSehatClient;
use RuntimeException;

/**
 * Mengirim item paket berurutan dari payload beku (prd/paket_pengiriman_satusehat.md, tahap 4).
 *
 * - Sebelum kirim, data sumber diperiksa. Kalau berubah, paket tidak dikirim.
 * - Item yang sudah ada di tabel sumber (satusehat_ids, satusehat_observations) tidak dikirim ulang.
 * - Placeholder referensi Encounter diganti dengan ID Encounter yang sudah tersimpan.
 * - Item yang bergantung pada Encounter ditandai gagal kalau Encounter belum ada.
 * - 400 dan 404 gagal permanen dan tidak diulang. Timeout, kuota, autentikasi, dan server
 *   menghentikan pengiriman. Sisa item tetap pending.
 */
final class PaketKirimService
{
    private const ENDPOINT = [
        'encounter' => 'Encounter',
        'observation' => 'Observation',
    ];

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
            if (in_array($item->status, [SatuSehatPaketItem::STATUS_TERKIRIM, SatuSehatPaketItem::STATUS_SUDAH_ADA], true)) {
                continue;
            }
            if ($berhenti) {
                continue;
            }

            $hasil = $this->kirimItem($item, $paket->environment);
            if ($hasil === 'berhenti') {
                $berhenti = true;
            }
        }

        $status = $this->statusAkhir($paket->fresh());
        $paket->update(['status' => $status, 'dikirim_at' => now()]);

        return [
            'status' => $status,
            'ringkasan' => $this->ringkasan($paket->fresh()),
        ];
    }

    /** @return 'ok'|'gagal'|'berhenti'|'lewati' */
    private function kirimItem(SatuSehatPaketItem $item, string $environment): string
    {
        $item->increment('percobaan');

        if ($item->tipe === 'encounter') {
            return $this->kirimEncounter($item, $environment);
        }

        if ($item->tipe === 'observation') {
            return $this->kirimObservation($item, $environment);
        }

        $item->update(['status' => SatuSehatPaketItem::STATUS_GAGAL, 'error_msg' => "Tipe '{$item->tipe}' belum didukung pengirim."]);

        return 'gagal';
    }

    private function kirimEncounter(SatuSehatPaketItem $item, string $environment): string
    {
        $catatan = SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $item->kunjungan_id, $environment);
        if ($catatan?->remote_id) {
            $item->update(['status' => SatuSehatPaketItem::STATUS_SUDAH_ADA, 'remote_id' => $catatan->remote_id]);

            return 'lewati';
        }

        return $this->postDanSimpan($item, $environment, fn (string $id) => SatuSehatId::updateOrCreate(
            ['entity_type' => SatuSehatId::ENTITY_KUNJUNGAN, 'entity_id' => $item->kunjungan_id, 'environment' => $environment],
            ['remote_id' => $id, 'status' => SatuSehatId::STATUS_SENT, 'synced_at' => now(), 'error_msg' => null],
        ));
    }

    private function kirimObservation(SatuSehatPaketItem $item, string $environment): string
    {
        // Observation bergantung pada Encounter. Kalau Encounter belum ada, item ditandai gagal.
        $encounterId = SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $item->kunjungan_id, $environment)?->remote_id;
        if (! $encounterId) {
            $item->update(['status' => SatuSehatPaketItem::STATUS_GAGAL, 'error_msg' => 'Encounter kunjungan belum terkirim.']);

            return 'gagal';
        }

        if (! preg_match('/^OBS-(.+)-(\d+)$/', $item->kunci_lokal, $m)) {
            $item->update(['status' => SatuSehatPaketItem::STATUS_GAGAL, 'error_msg' => 'Kunci item tidak dikenali.']);

            return 'gagal';
        }
        $kode = $m[1];

        $asesmen = AsesmenPerawat::where('kunjungan_id', $item->kunjungan_id)->first();
        $sudahAda = $asesmen
            ? SatuSehatObservation::where('asesmen_perawat_id', $asesmen->id)
                ->where('kode', $kode)->where('environment', $environment)
                ->whereNotNull('remote_id')->value('remote_id')
            : null;

        if ($sudahAda) {
            $item->update(['status' => SatuSehatPaketItem::STATUS_SUDAH_ADA, 'remote_id' => $sudahAda]);

            return 'lewati';
        }

        return $this->postDanSimpan($item, $environment, function (string $id) use ($asesmen, $kode, $environment) {
            if ($asesmen) {
                SatuSehatObservation::updateOrCreate(
                    ['asesmen_perawat_id' => $asesmen->id, 'kode' => $kode, 'environment' => $environment],
                    ['remote_id' => $id, 'status' => SatuSehatObservation::STATUS_SENT, 'synced_at' => now(), 'error_msg' => null],
                );
            }
        }, $encounterId);
    }

    /**
     * @param  callable(string): mixed  $simpanId
     * @return 'ok'|'gagal'|'berhenti'
     */
    private function postDanSimpan(SatuSehatPaketItem $item, string $environment, callable $simpanId, ?string $encounterId = null): string
    {
        $payload = $this->isiPlaceholder($item->payload, $encounterId);
        $path = self::ENDPOINT[$item->tipe];

        $r = $this->client->post($path, $payload);
        $id = $r['ok'] ? (string) ($r['body']['id'] ?? '') : '';

        if ($r['ok'] && $id !== '') {
            $simpanId($id);
            $item->update(['status' => SatuSehatPaketItem::STATUS_TERKIRIM, 'remote_id' => $id, 'error_msg' => null, 'dikirim_at' => now()]);

            return 'ok';
        }

        $kategori = $r['kategori'] ?? 'lainnya';
        $pesan = $r['ok'] ? 'Respons berhasil, tetapi tanpa ID.' : ($r['pesan'] ?? $kategori);

        if ($kategori === 'timeout') {
            $item->update(['status' => SatuSehatPaketItem::STATUS_TIMEOUT, 'error_msg' => $pesan]);

            return 'berhenti';
        }

        if (in_array($kategori, ['validasi', 'tidak_ditemukan'], true) || $r['ok']) {
            $item->update(['status' => SatuSehatPaketItem::STATUS_GAGAL, 'error_msg' => "[{$kategori}] {$pesan}"]);

            return 'gagal';
        }

        // Kuota, autentikasi, atau server: hentikan.
        $item->update(['status' => SatuSehatPaketItem::STATUS_GAGAL, 'error_msg' => "[{$kategori}] {$pesan}"]);

        return 'berhenti';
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

    private function statusAkhir(SatuSehatPaket $paket): string
    {
        $status = $paket->items->pluck('status');
        $ok = $status->filter(fn ($s) => in_array($s, [SatuSehatPaketItem::STATUS_TERKIRIM, SatuSehatPaketItem::STATUS_SUDAH_ADA], true))->count();
        $belum = $status->filter(fn ($s) => ! in_array($s, [SatuSehatPaketItem::STATUS_TERKIRIM, SatuSehatPaketItem::STATUS_SUDAH_ADA], true))->count();

        if ($belum === 0) {
            return SatuSehatPaket::STATUS_SELESAI;
        }

        return $ok > 0 ? SatuSehatPaket::STATUS_SEBAGIAN : SatuSehatPaket::STATUS_GAGAL;
    }

    /** @return array<string, int> */
    private function ringkasan(SatuSehatPaket $paket): array
    {
        return $paket->items->countBy('status')->all();
    }
}

<?php

namespace App\Services\SatuSehat;

use App\Models\ConfigSatuSehat;
use App\Models\SatuSehatId;
use App\Models\SatuSehatLog;
use Illuminate\Support\Facades\DB;

/**
 * Kirim Encounter ke SATUSEHAT (tahap 3, lihat prd/pengiriman_data_satusehat.md
 * §4.3 Mode B, §4.4 idempotensi).
 *
 * Aturan:
 * - Sudah ada ID di satusehat_ids untuk environment ini -> PUT, bukan POST baru.
 * - Percobaan sebelumnya timeout (status timeout) -> cari dulu dengan
 *   identifier. Kalau server ternyata sudah menyimpan, pakai ID-nya.
 *   Baru POST kalau tidak ditemukan.
 * - Gagal -> status failed/timeout. Tidak ada retry di sini (itu tugas job).
 *
 * Data identitas pasien tidak masuk log. Log hanya berisi ringkasan
 * (lihat requestRingkas()).
 */
final class EncounterService
{
    private const ENDPOINT = 'Encounter';

    public function __construct(private readonly SatuSehatClient $client) {}

    /**
     * @param  array<string, mixed>  $payloadInput  input untuk EncounterBuilder::build()
     * @return array{ok: bool, kategori: string, pesan: ?string, remote_id: ?string}
     *
     * @throws \InvalidArgumentException jika builder menolak data (sebelum ada request)
     * @throws \RuntimeException jika integrasi tidak aktif atau environment tidak cocok
     */
    public function kirim(int $kunjunganId, array $payloadInput, string $environment): array
    {
        ConfigSatuSehat::pastikanSiapKirim($environment);

        // Bangun dulu: kalau data salah, gagal sebelum ada request ke server.
        $encounter = EncounterBuilder::build($payloadInput);

        $catatan = SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $kunjunganId, $environment);
        $remoteId = $catatan?->remote_id;

        if (! $remoteId && $catatan?->status === SatuSehatId::STATUS_TIMEOUT) {
            $cari = $this->cariDenganIdentifier($payloadInput['org_code'], $payloadInput['local_id']);

            if (! $cari['ok']) {
                return $this->simpanHasil($kunjunganId, $environment, $payloadInput, 'GET', $cari, null);
            }

            $remoteId = $cari['remote_id'];
        }

        if ($remoteId) {
            $encounter['id'] = $remoteId;
            $metode = 'PUT';
            $hasil = $this->client->put(self::ENDPOINT.'/'.$remoteId, $encounter);
        } else {
            $metode = 'POST';
            $hasil = $this->client->post(self::ENDPOINT, $encounter);
        }

        return $this->simpanHasil($kunjunganId, $environment, $payloadInput, $metode, $hasil, $remoteId);
    }

    /**
     * Cari Encounter yang sudah ada di server dengan identifier yang sama.
     *
     * @return array{ok: bool, kategori: string, pesan: ?string, remote_id: ?string, status: ?int, body: ?array}
     */
    private function cariDenganIdentifier(string $orgKode, string $localId): array
    {
        $identifier = "http://sys-ids.kemkes.go.id/encounter/{$orgKode}|{$localId}";
        $hasil = $this->client->get(self::ENDPOINT, ['identifier' => $identifier]);

        if (! $hasil['ok']) {
            return $hasil + ['remote_id' => null];
        }

        $remoteId = $hasil['body']['entry'][0]['resource']['id'] ?? null;

        return $hasil + ['remote_id' => $remoteId ?: null];
    }

    /**
     * @param  array<string, mixed>  $payloadInput
     * @param  array{ok: bool, kategori: string, pesan: ?string, status?: ?int, body?: ?array, remote_id?: ?string}  $hasil
     * @return array{ok: bool, kategori: string, pesan: ?string, remote_id: ?string}
     */
    private function simpanHasil(
        int $kunjunganId,
        string $environment,
        array $payloadInput,
        string $metode,
        array $hasil,
        ?string $remoteIdSebelumnya,
    ): array {
        $remoteId = $hasil['ok']
            ? ($hasil['body']['id'] ?? $hasil['remote_id'] ?? $remoteIdSebelumnya)
            : $remoteIdSebelumnya;

        return DB::transaction(function () use ($kunjunganId, $environment, $payloadInput, $metode, $hasil, $remoteId) {
            $status = match (true) {
                $hasil['ok'] => SatuSehatId::STATUS_SENT,
                ($hasil['kategori'] ?? '') === 'timeout' => SatuSehatId::STATUS_TIMEOUT,
                default => SatuSehatId::STATUS_FAILED,
            };

            SatuSehatId::updateOrCreate(
                [
                    'entity_type' => SatuSehatId::ENTITY_KUNJUNGAN,
                    'entity_id' => $kunjunganId,
                    'environment' => $environment,
                ],
                [
                    'remote_id' => $remoteId,
                    'status' => $status,
                    'synced_at' => now(),
                    'error_msg' => $hasil['ok'] ? null : ($hasil['pesan'] ?? null),
                ],
            );

            SatuSehatLog::catat(
                environment: $environment,
                resourceType: 'Encounter',
                localType: SatuSehatId::ENTITY_KUNJUNGAN,
                localId: $kunjunganId,
                method: $metode,
                endpoint: self::ENDPOINT.($metode === 'PUT' && $remoteId ? '/'.$remoteId : ''),
                requestRingkas: self::requestRingkas($payloadInput),
                hasil: [
                    'kategori' => $hasil['kategori'],
                    'status' => $hasil['status'] ?? null,
                    'remote_id' => $remoteId,
                    'pesan' => $hasil['pesan'] ?? null,
                ],
            );

            return [
                'ok' => $hasil['ok'],
                'kategori' => $hasil['kategori'],
                'pesan' => $hasil['pesan'] ?? null,
                'remote_id' => $remoteId,
            ];
        });
    }

    /**
     * Ringkasan request untuk log. Hanya ID, kode, dan waktu. Tidak ada nama,
     * NIK, atau alamat (CLAUDE.md §5).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function requestRingkas(array $input): array
    {
        return [
            'resourceType' => 'Encounter',
            'status' => 'finished',
            'patient_ihs' => $input['patient_ihs'] ?? null,
            'practitioner_ihs' => $input['practitioner_ihs'] ?? null,
            'location_id' => $input['location_id'] ?? null,
            'mulai' => isset($input['mulai']) ? SatuSehatFormat::waktu($input['mulai']) : null,
            'selesai' => isset($input['selesai']) ? SatuSehatFormat::waktu($input['selesai']) : null,
            'jumlah_diagnosis' => count($input['diagnosis'] ?? []),
        ];
    }
}

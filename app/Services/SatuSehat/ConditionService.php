<?php

namespace App\Services\SatuSehat;

use App\Models\ConfigSatuSehat;
use App\Models\SatuSehatCondition;
use App\Models\SatuSehatId;
use App\Models\SatuSehatLog;
use Illuminate\Support\Facades\DB;

/**
 * Kirim satu Condition (diagnosa ICD-10) ke SATUSEHAT (tahap 3, lihat
 * prd/pengiriman_data_satusehat.md §4.3, §4.4).
 *
 * Aturan sama dengan EncounterService: PUT kalau sudah punya ID, cari dulu
 * dengan identifier kalau percobaan sebelumnya timeout, POST kalau belum ada.
 * Tidak ada retry di sini; retry adalah tugas job (tahap 4).
 *
 * ID balikan disimpan di satusehat_conditions.remote_id, bukan di JSON
 * soap_note.icd_codes, supaya bisa dilacak per environment dan per status.
 */
final class ConditionService
{
    private const ENDPOINT = 'Condition';

    public function __construct(private readonly SatuSehatClient $client) {}

    /**
     * @param  array<string, mixed>  $payloadInput  input untuk ConditionBuilder::build()
     * @return array{ok: bool, kategori: string, pesan: ?string, remote_id: ?string}
     *
     * @throws \InvalidArgumentException jika builder menolak data (sebelum ada request)
     * @throws \RuntimeException jika integrasi tidak aktif, environment tidak cocok, atau baris tidak sesuai
     */
    public function kirim(SatuSehatCondition $diagnosa, array $payloadInput, string $environment): array
    {
        ConfigSatuSehat::pastikanSiapKirim($environment);

        if ($diagnosa->environment !== $environment) {
            throw new \RuntimeException('Diagnosa ini milik environment lain -- pengiriman dibatalkan.');
        }

        $condition = ConditionBuilder::build($payloadInput);

        $remoteId = $diagnosa->remote_id;

        if (! $remoteId && $diagnosa->status === SatuSehatId::STATUS_TIMEOUT) {
            $cari = $this->cariDenganIdentifier($payloadInput['org_code'], $payloadInput['local_id']);

            if (! $cari['ok']) {
                return $this->simpanHasil($diagnosa, $payloadInput, 'GET', $cari, null);
            }

            $remoteId = $cari['remote_id'];
        }

        if ($remoteId) {
            $condition['id'] = $remoteId;
            $metode = 'PUT';
            $hasil = $this->client->put(self::ENDPOINT.'/'.$remoteId, $condition);
        } else {
            $metode = 'POST';
            $hasil = $this->client->post(self::ENDPOINT, $condition);
        }

        return $this->simpanHasil($diagnosa, $payloadInput, $metode, $hasil, $remoteId);
    }

    /** @return array{ok: bool, kategori: string, pesan: ?string, remote_id: ?string, status: ?int, body: ?array} */
    private function cariDenganIdentifier(string $orgKode, string $localId): array
    {
        $identifier = "http://sys-ids.kemkes.go.id/condition/{$orgKode}|{$localId}";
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
        SatuSehatCondition $diagnosa,
        array $payloadInput,
        string $metode,
        array $hasil,
        ?string $remoteIdSebelumnya,
    ): array {
        $remoteId = $hasil['ok']
            ? ($hasil['body']['id'] ?? $hasil['remote_id'] ?? $remoteIdSebelumnya)
            : $remoteIdSebelumnya;

        return DB::transaction(function () use ($diagnosa, $payloadInput, $metode, $hasil, $remoteId) {
            $status = match (true) {
                $hasil['ok'] => SatuSehatId::STATUS_SENT,
                ($hasil['kategori'] ?? '') === 'timeout' => SatuSehatId::STATUS_TIMEOUT,
                default => SatuSehatId::STATUS_FAILED,
            };

            $diagnosa->update([
                'remote_id' => $remoteId,
                'status' => $status,
                'dikirim_pada' => now(),
                'error_msg' => $hasil['ok'] ? null : ($hasil['pesan'] ?? null),
            ]);

            SatuSehatLog::catat(
                environment: $diagnosa->environment,
                resourceType: 'Condition',
                localType: 'diagnosa',
                localId: $diagnosa->id,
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
     * Ringkasan request untuk log: ID, kode, dan waktu saja. Tanpa nama pasien.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function requestRingkas(array $input): array
    {
        return [
            'resourceType' => 'Condition',
            'patient_ihs' => $input['patient_ihs'] ?? null,
            'encounter_id' => $input['encounter_id'] ?? null,
            'kode' => $input['kode'] ?? null,
            'dicatat' => isset($input['dicatat']) ? SatuSehatFormat::waktu($input['dicatat']) : null,
        ];
    }
}

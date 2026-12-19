<?php

namespace App\Services\SatuSehat\Paket;

use App\Models\ConfigSatuSehat;
use App\Models\Kunjungan;
use App\Models\SatuSehatId;
use App\Services\SatuSehat\ConditionBuilder;
use InvalidArgumentException;

/**
 * Diagnosa (Condition) dari SOAP yang sudah final. Satu item per kode ICD-10 unik.
 * Membaca dari SOAP saja, tanpa menulis ke database. Referensi Encounter memakai placeholder.
 */
final class ConditionResource implements ResourceSatuSehat
{
    public function tipe(): string
    {
        return 'condition';
    }

    public function urutan(): int
    {
        return 20;
    }

    public function bangun(Kunjungan $kunjungan, string $environment): array
    {
        $kunjungan->loadMissing('soapNote');
        $soap = $kunjungan->soapNote;
        $diagnosa = collect($soap?->icd_codes ?? [])
            ->map(fn ($d) => [
                'kode' => strtoupper(trim((string) ($d['kode'] ?? ''))),
                'nama' => isset($d['nama']) && trim((string) $d['nama']) !== '' ? trim((string) $d['nama']) : null,
                'is_primary' => (bool) ($d['is_primary'] ?? false),
            ])
            ->filter(fn ($d) => $d['kode'] !== '')
            ->unique('kode')
            ->values();

        if ($diagnosa->isEmpty()) {
            return [];
        }

        if (! $soap->is_final || ! $soap->finalized_at) {
            throw new KekuranganData(['SOAP belum difinalisasi, diagnosa belum bisa dikirim.']);
        }

        $orgId = ConfigSatuSehat::config()->organizationIdUntuk($environment);
        $pasienIhs = SatuSehatId::untuk(SatuSehatId::ENTITY_PASIEN, $kunjungan->pasien_id, $environment)?->remote_id;

        $kurang = [];
        if (! $orgId) {
            $kurang[] = 'Organization ID belum diisi di Setup IHS.';
        }
        if (! $pasienIhs) {
            $kurang[] = 'IHS pasien belum tersedia untuk environment ini.';
        }
        if ($kurang) {
            throw new KekuranganData($kurang);
        }

        // Utama = yang ditandai primary, atau yang pertama bila tidak ada yang ditandai.
        $utama = $diagnosa->firstWhere('is_primary', true) ?? $diagnosa->first();
        $urut = collect([$utama])->merge($diagnosa->reject(fn ($d) => $d['kode'] === $utama['kode']));

        $item = [];
        foreach ($urut as $d) {
            try {
                $payload = ConditionBuilder::build([
                    'org_id' => $orgId,
                    'local_id' => 'DX-'.$kunjungan->id.'-'.$d['kode'],
                    'patient_ihs' => $pasienIhs,
                    'encounter_id' => ResourceSatuSehat::PLACEHOLDER_ENCOUNTER,
                    'kode' => $d['kode'],
                    'nama' => $d['nama'],
                    'dicatat' => $soap->finalized_at,
                ]);
            } catch (InvalidArgumentException $e) {
                throw new KekuranganData(["Diagnosa {$d['kode']}: ".$e->getMessage()]);
            }

            $item[] = [
                'kunci_lokal' => 'DX-'.$kunjungan->id.'-'.$d['kode'],
                'kunjungan_id' => $kunjungan->id,
                'payload' => $payload,
            ];
        }

        return $item;
    }
}

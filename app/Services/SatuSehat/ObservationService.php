<?php

namespace App\Services\SatuSehat;

use App\Models\AsesmenPerawat;
use App\Models\ConfigSatuSehat;
use App\Models\SatuSehatId;
use App\Models\SatuSehatObservation;
use RuntimeException;

/**
 * Mengirim pemeriksaan fisik (Observation) dari asesmen perawat yang sudah final
 * ke SATUSEHAT, satu POST per parameter (prd/pemeriksaan_fisik_satusehat.md, tahap 1).
 *
 * Aturan:
 * - Hanya asesmen final, dengan Encounter kunjungan yang sudah punya ID di SATUSEHAT.
 * - Parameter yang kosong tidak dikirim.
 * - Parameter yang sudah terkirim dilewati (tidak dibuat ulang).
 * - Setelah timeout, sistem mencari dulu. POST ulang hanya dilakukan kalau pencarian
 *   berhasil dan tidak menemukan data yang sama.
 * - Gagal karena 400 atau 404 ditandai gagal dan tidak diulang. Gagal karena kuota,
 *   autentikasi, atau server menghentikan pengiriman, dan sisa parameter tetap pending.
 */
final class ObservationService
{
    /** Urutan pengiriman, mengikuti urutan di dokumentasi. */
    private const URUTAN = ['td_sistolik', 'td_diastolik', 'suhu', 'nadi', 'pernapasan', 'berat_badan', 'tinggi_badan'];

    public function __construct(private readonly SatuSehatClient $client) {}

    /**
     * @return array{ok: bool, parameter: array<string, array{status: string, kategori: ?string, pesan: ?string}>}
     *
     * @throws RuntimeException jika prasyarat belum terpenuhi
     */
    public function kirimAsesmen(AsesmenPerawat $asesmen, string $environment): array
    {
        ConfigSatuSehat::pastikanSiapKirim($environment);

        if (! $asesmen->is_final || ! $asesmen->finalized_at) {
            throw new RuntimeException('Asesmen perawat belum difinalisasi.');
        }

        $kunjungan = $asesmen->kunjungan;
        $encounterId = SatuSehatId::untuk(SatuSehatId::ENTITY_KUNJUNGAN, $kunjungan->id, $environment)?->remote_id;
        if (! $encounterId) {
            throw new RuntimeException('Encounter kunjungan belum terkirim ke SATUSEHAT.');
        }

        $pasienIhs = SatuSehatId::untuk(SatuSehatId::ENTITY_PASIEN, $kunjungan->pasien_id, $environment)?->remote_id;
        $perawatIhs = $asesmen->perawat_id
            ? SatuSehatId::untuk(SatuSehatId::ENTITY_PERAWAT, $asesmen->perawat_id, $environment)?->remote_id
            : null;

        if (! $pasienIhs) {
            throw new RuntimeException('IHS pasien belum tersedia untuk environment ini.');
        }
        if (! $perawatIhs) {
            throw new RuntimeException('IHS perawat yang mengisi asesmen belum tersedia untuk environment ini.');
        }

        $hasil = [];
        $berhenti = false;

        foreach (self::URUTAN as $kode) {
            $nilai = $this->nilaiUntuk($asesmen, $kode);
            if ($nilai === null) {
                continue;
            }

            if ($berhenti) {
                $hasil[$kode] = ['status' => 'pending', 'kategori' => null, 'pesan' => 'Dilewati karena pengiriman sebelumnya terhenti.'];

                continue;
            }

            $catatan = SatuSehatObservation::query()
                ->where('asesmen_perawat_id', $asesmen->id)
                ->where('kode', $kode)
                ->where('environment', $environment)
                ->first();

            if ($catatan && $catatan->status === SatuSehatObservation::STATUS_SENT && $catatan->remote_id) {
                $hasil[$kode] = ['status' => 'sudah_ada', 'kategori' => null, 'pesan' => null];

                continue;
            }

            $loinc = ObservationBuilder::PARAMETER[$kode]['loinc'];

            // Setelah timeout, cari dulu. Kalau pencarian gagal, jangan POST.
            if ($catatan && $catatan->status === SatuSehatObservation::STATUS_TIMEOUT) {
                $cari = $this->cariDenganKode($pasienIhs, $encounterId, $loinc);
                if (! $cari['ok']) {
                    $hasil[$kode] = ['status' => 'timeout', 'kategori' => $cari['kategori'], 'pesan' => 'Pencarian sebelum kirim ulang gagal. Tidak dikirim ulang.'];
                    $berhenti = true;

                    continue;
                }
                if ($cari['remote_id']) {
                    $this->simpan($asesmen->id, $kode, $environment, SatuSehatObservation::STATUS_SENT, $cari['remote_id'], null);
                    $hasil[$kode] = ['status' => 'sudah_ada', 'kategori' => null, 'pesan' => 'Ditemukan di SATUSEHAT, tidak dikirim ulang.'];

                    continue;
                }
            }

            $body = ObservationBuilder::build([
                'parameter' => $kode,
                'nilai' => $nilai,
                'patient_ihs' => $pasienIhs,
                'encounter_id' => $encounterId,
                'performer_ihs' => $perawatIhs,
                'waktu' => $asesmen->finalized_at,
            ]);

            $r = $this->client->post('Observation', $body);
            $id = $r['ok'] ? (string) ($r['body']['id'] ?? '') : '';

            if ($r['ok'] && $id !== '') {
                $this->simpan($asesmen->id, $kode, $environment, SatuSehatObservation::STATUS_SENT, $id, null);
                $hasil[$kode] = ['status' => 'terkirim', 'kategori' => 'ok', 'pesan' => null];

                continue;
            }

            $kategori = $r['kategori'] ?? 'lainnya';
            $pesan = $r['ok'] ? 'Respons berhasil, tetapi tanpa ID.' : ($r['pesan'] ?? null);

            if ($kategori === 'timeout') {
                $this->simpan($asesmen->id, $kode, $environment, SatuSehatObservation::STATUS_TIMEOUT, null, $pesan);
                $hasil[$kode] = ['status' => 'timeout', 'kategori' => $kategori, 'pesan' => $pesan];
                $berhenti = true;

                continue;
            }

            if (in_array($kategori, ['validasi', 'tidak_ditemukan'], true)) {
                $this->simpan($asesmen->id, $kode, $environment, SatuSehatObservation::STATUS_FAILED, null, $pesan);
                $hasil[$kode] = ['status' => 'gagal', 'kategori' => $kategori, 'pesan' => $pesan];

                continue;
            }

            // Kuota, autentikasi, atau server: hentikan, parameter lain tetap pending.
            $this->simpan($asesmen->id, $kode, $environment, SatuSehatObservation::STATUS_FAILED, null, $pesan);
            $hasil[$kode] = ['status' => 'gagal', 'kategori' => $kategori, 'pesan' => $pesan];
            $berhenti = true;
        }

        $ok = collect($hasil)->every(fn ($h) => in_array($h['status'], ['terkirim', 'sudah_ada'], true));

        return ['ok' => $ok, 'parameter' => $hasil];
    }

    /** Nilai parameter dari asesmen, atau null jika kosong. */
    public function nilaiUntuk(AsesmenPerawat $a, string $kode): int|float|null
    {
        $nilai = match ($kode) {
            'td_sistolik' => $a->tekanan_sistolik,
            'td_diastolik' => $a->tekanan_diastolik,
            'suhu' => $a->suhu,
            'nadi' => $a->nadi,
            'pernapasan' => $a->frekuensi_napas,
            'berat_badan' => $a->berat_badan,
            'tinggi_badan' => $a->tinggi_badan,
            default => null,
        };

        return $nilai === null || $nilai === '' ? null : (float) $nilai;
    }

    /**
     * Cari Observation yang sudah ada di server untuk pasien, encounter, dan kode LOINC yang sama.
     *
     * @return array{ok: bool, kategori: string, remote_id: ?string}
     */
    private function cariDenganKode(string $pasienIhs, string $encounterId, string $loinc): array
    {
        $hasil = $this->client->get('Observation', [
            'patient' => "Patient/{$pasienIhs}",
            'encounter' => "Encounter/{$encounterId}",
            'code' => "http://loinc.org|{$loinc}",
        ]);

        if (! $hasil['ok']) {
            return ['ok' => false, 'kategori' => $hasil['kategori'], 'remote_id' => null];
        }

        $id = $hasil['body']['entry'][0]['resource']['id'] ?? null;

        return ['ok' => true, 'kategori' => 'ok', 'remote_id' => $id ? (string) $id : null];
    }

    private function simpan(int $asesmenId, string $kode, string $environment, string $status, ?string $remoteId, ?string $error): void
    {
        SatuSehatObservation::updateOrCreate(
            ['asesmen_perawat_id' => $asesmenId, 'kode' => $kode, 'environment' => $environment],
            [
                'status' => $status,
                'remote_id' => $remoteId,
                'error_msg' => $error,
                'synced_at' => now(),
            ],
        );
    }
}

<?php

namespace App\Services\SatuSehat;

use App\Models\ConfigSatuSehat;
use App\Models\Poli;
use App\Models\SatuSehatId;
use InvalidArgumentException;
use RuntimeException;

/**
 * Membuat struktur Organization UKP → Organization Poli → Location Ruang di SATUSEHAT
 * untuk satu poli yang dipakai klinik (prd/pengiriman_data_satusehat.md).
 *
 * Aturan:
 * - Hanya membuat yang belum ada. ID yang sudah tersimpan dilewati, supaya
 *   tidak ada Organization atau Location ganda.
 * - Setiap ID disimpan begitu berhasil, jadi kalau langkah berikutnya gagal,
 *   langkah yang sudah jadi tidak perlu diulang.
 * - Berhenti di langkah pertama yang gagal. Tidak ada retry otomatis, karena
 *   POST yang berakhir timeout bisa saja sudah membuat data di server.
 */
final class StrukturPoliService
{
    /** @var list<string> */
    private const FIELD_WAJIB = [
        'poli_kode', 'nama_ukp', 'nama_poli', 'nama_ruang', 'email', 'alamat',
        'kota', 'kecamatan', 'provinsi', 'kode_provinsi', 'kode_kota', 'kode_kecamatan', 'kode_desa',
    ];

    /** @var list<string> */
    private const KODE_ANGKA = ['kode_provinsi', 'kode_kota', 'kode_kecamatan', 'kode_desa'];

    public function __construct(private readonly SatuSehatClient $client) {}

    /** @throws InvalidArgumentException jika file data belum lengkap atau salah format */
    public function validasi(array $d): void
    {
        foreach (self::FIELD_WAJIB as $field) {
            if (trim((string) ($d[$field] ?? '')) === '') {
                throw new InvalidArgumentException("Field '{$field}' wajib diisi di file data.");
            }
        }

        foreach (self::KODE_ANGKA as $field) {
            if (! preg_match('/^\d+$/', (string) $d[$field])) {
                throw new InvalidArgumentException("Field '{$field}' harus berisi angka saja.");
            }
        }

        if (! filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Field 'email' tidak valid.");
        }
    }

    /** @return array<string, mixed> */
    public function bodyUkp(array $d, string $idFaskes): array
    {
        return $this->organisasi($d, $d['nama_ukp'], "Organization/{$idFaskes}");
    }

    /** @return array<string, mixed> */
    public function bodyPoli(array $d, string $idUkp): array
    {
        return $this->organisasi($d, $d['nama_poli'], "Organization/{$idUkp}");
    }

    /** @return array<string, mixed> */
    public function bodyLokasi(array $d, string $idPoli): array
    {
        return [
            'resourceType' => 'Location',
            'status' => 'active',
            'name' => $d['nama_ruang'],
            'description' => $d['nama_ruang'],
            'mode' => 'instance',
            'telecom' => [['system' => 'email', 'value' => $d['email'], 'use' => 'work']],
            'physicalType' => ['coding' => [[
                'system' => 'http://terminology.hl7.org/CodeSystem/location-physical-type',
                'code' => 'ro',
                'display' => 'Room',
            ]]],
            'managingOrganization' => ['reference' => "Organization/{$idPoli}"],
        ];
    }

    /**
     * Menjalankan langkah pembuatan. Mengembalikan status tiap langkah.
     *
     * @return array{ok: bool, langkah: array<string, array{status: string, id: ?string, kategori: ?string, pesan: ?string}>}
     *
     * @throws RuntimeException jika integrasi belum siap, organisasi faskes belum diisi, atau poli tidak ada
     */
    public function jalankan(ConfigSatuSehat $cfg, string $environment, array $d): array
    {
        ConfigSatuSehat::pastikanSiapKirim($environment);

        $idFaskes = $cfg->organizationIdUntuk($environment);
        if ($idFaskes === null) {
            throw new RuntimeException("Organization ID {$environment} belum diisi di Setup IHS.");
        }

        $poli = Poli::where('kode', $d['poli_kode'])->first();
        if (! $poli) {
            throw new RuntimeException("Poli dengan kode {$d['poli_kode']} tidak ada di data master.");
        }

        $langkah = ['ukp' => null, 'poli_org' => null, 'lokasi' => null];
        $struktur = $cfg->strukturUntuk($environment);

        // 1. Organization UKP, di bawah Organization faskes.
        $idUkp = $struktur['ukp'] ?? null;
        if ($idUkp) {
            $langkah['ukp'] = ['status' => 'sudah_ada', 'id' => $idUkp, 'kategori' => null, 'pesan' => null];
        } else {
            $r = $this->client->post('Organization', $this->bodyUkp($d, $idFaskes));
            $idUkp = $this->idDariRespons($r);
            if ($idUkp === null) {
                $langkah['ukp'] = $this->gagal($r);

                return ['ok' => false, 'langkah' => $langkah];
            }
            $cfg->simpanStruktur($environment, 'ukp', $idUkp);
            $langkah['ukp'] = ['status' => 'dibuat', 'id' => $idUkp, 'kategori' => 'ok', 'pesan' => null];
        }

        // 2. Organization Poli, di bawah UKP.
        $idPoli = $struktur['poli_org'] ?? null;
        if ($idPoli) {
            $langkah['poli_org'] = ['status' => 'sudah_ada', 'id' => $idPoli, 'kategori' => null, 'pesan' => null];
        } else {
            $r = $this->client->post('Organization', $this->bodyPoli($d, $idUkp));
            $idPoli = $this->idDariRespons($r);
            if ($idPoli === null) {
                $langkah['poli_org'] = $this->gagal($r);

                return ['ok' => false, 'langkah' => $langkah];
            }
            $cfg->simpanStruktur($environment, 'poli_org', $idPoli);
            $langkah['poli_org'] = ['status' => 'dibuat', 'id' => $idPoli, 'kategori' => 'ok', 'pesan' => null];
        }

        // 3. Location Ruang, di bawah Organization Poli. ID-nya disimpan sebagai Location ID poli.
        $sudahAda = SatuSehatId::untuk(SatuSehatId::ENTITY_POLI, $poli->id, $environment)?->remote_id;
        if ($sudahAda) {
            $langkah['lokasi'] = ['status' => 'sudah_ada', 'id' => $sudahAda, 'kategori' => null, 'pesan' => null];
        } else {
            $r = $this->client->post('Location', $this->bodyLokasi($d, $idPoli));
            $idLokasi = $this->idDariRespons($r);
            if ($idLokasi === null) {
                $langkah['lokasi'] = $this->gagal($r);

                return ['ok' => false, 'langkah' => $langkah];
            }
            SatuSehatId::updateOrCreate(
                ['entity_type' => SatuSehatId::ENTITY_POLI, 'entity_id' => $poli->id, 'environment' => $environment],
                ['remote_id' => $idLokasi, 'status' => 'ditemukan', 'synced_at' => now(), 'error_msg' => null],
            );
            $langkah['lokasi'] = ['status' => 'dibuat', 'id' => $idLokasi, 'kategori' => 'ok', 'pesan' => null];
        }

        return ['ok' => true, 'langkah' => $langkah];
    }

    /** @return array<string, mixed> */
    private function organisasi(array $d, string $nama, string $induk): array
    {
        return [
            'resourceType' => 'Organization',
            'active' => true,
            'type' => [['coding' => [[
                'system' => 'http://terminology.hl7.org/CodeSystem/organization-type',
                'code' => 'team',
                'display' => 'Organizational team',
            ]]]],
            'name' => $nama,
            'telecom' => [['system' => 'email', 'value' => $d['email'], 'use' => 'work']],
            'address' => [[
                'use' => 'work',
                'type' => 'both',
                'line' => [$d['alamat']],
                'city' => $d['kota'],
                'district' => $d['kecamatan'],
                'state' => $d['provinsi'],
                'country' => 'ID',
                'extension' => [[
                    'url' => 'https://fhir.kemkes.go.id/r4/StructureDefinition/administrativeCode',
                    'extension' => [
                        ['url' => 'province', 'valueCode' => (string) $d['kode_provinsi']],
                        ['url' => 'city', 'valueCode' => (string) $d['kode_kota']],
                        ['url' => 'district', 'valueCode' => (string) $d['kode_kecamatan']],
                        ['url' => 'village', 'valueCode' => (string) $d['kode_desa']],
                    ],
                ]],
            ]],
            'partOf' => ['reference' => $induk],
        ];
    }

    /** ID dari respons 201, atau null jika gagal atau tidak ada ID. */
    private function idDariRespons(array $r): ?string
    {
        if (! $r['ok']) {
            return null;
        }

        $id = (string) ($r['body']['id'] ?? '');

        return $id !== '' ? $id : null;
    }

    /** @return array{status: string, id: ?string, kategori: ?string, pesan: ?string} */
    private function gagal(array $r): array
    {
        // Respons sukses tanpa ID tetap dianggap gagal, dan dilaporkan jelas.
        $sukses = (bool) ($r['ok'] ?? false);

        return [
            'status' => 'gagal',
            'id' => null,
            'kategori' => $sukses ? 'respons_tanpa_id' : ($r['kategori'] ?? null),
            'pesan' => $sukses ? 'Respons berhasil, tetapi tidak berisi ID resource.' : ($r['pesan'] ?? null),
        ];
    }
}

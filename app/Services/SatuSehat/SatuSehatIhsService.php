<?php

namespace App\Services\SatuSehat;

use App\Models\ConfigSatuSehat;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Perawat;
use App\Models\SatuSehatId;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class SatuSehatIhsService
{
    private ?string $accessToken = null;

    // ── Token OAuth2 ────────────────────────────────────────────

    /**
     * Ambil access token dari SatuSehat OAuth2.
     *
     * Di-cache DUA lapis: property (hemat panggilan Cache berulang dalam
     * satu bulk fetch) DAN Laravel Cache (persisten lintas request) --
     * sesuai CLAUDE.md §7 "Token OAuth di-cache sampai habis masa
     * berlakunya". Sebelumnya CUMA di-cache di property, yang berarti
     * token baru diminta ulang dari SatuSehat di SETIAP klik "Get IHS"
     * (tiap klik = request PHP baru = instance service baru) -- memboroskan
     * kuota endpoint accesstoken (yang rate limit-nya ketat) dan bisa
     * memicu 429 walau baru dites beberapa kali berturut-turut (dibuktikan
     * manual: Postman kena 429 di percobaan generate token PERTAMA setelah
     * aplikasi dipakai testing berulang).
     *
     * Key cache dipisah per environment (sandbox/production) karena
     * kredensial & tokennya memang berbeda.
     *
     * @throws \RuntimeException jika login gagal
     */
    public function getAccessToken(): string
    {
        if ($this->accessToken) {
            return $this->accessToken;
        }

        $config   = ConfigSatuSehat::config();
        $cacheKey = "satusehat.access_token.{$config->environment}";

        $cached = Cache::get($cacheKey);
        if ($cached) {
            $this->accessToken = $cached;

            return $this->accessToken;
        }

        $clientId = $config->getClientId();
        $secret   = $config->getClientSecret();
        $authUrl  = $config->getAuthUrl();

        if (! $clientId || ! $secret) {
            throw new \RuntimeException(
                'Client ID atau Client Secret belum dikonfigurasi di Pengaturan SatuSehat.'
            );
        }

        try {
            // Kredensial dikirim di BODY (form-urlencoded), bukan header Basic
            // Auth -- sesuai Postman collection resmi SatuSehat ("Generate
            // Token"). withBasicAuth() sebelumnya menaruh client_id/secret di
            // header Authorization, yang ternyata DITOLAK server SatuSehat
            // (401 "client_id atau client_secret combination is
            // unacceptable") walau kredensialnya sendiri valid -- dibuktikan
            // lewat tes manual di Postman dengan kredensial yang sama persis.
            $response = Http::timeout(15)
                ->asForm()
                ->post($authUrl . '?grant_type=client_credentials', [
                    'client_id'     => $clientId,
                    'client_secret' => $secret,
                ]);
        } catch (ConnectionException) {
            throw new \RuntimeException(
                'Tidak dapat terhubung ke server SatuSehat. Periksa koneksi internet.'
            );
        }

        $data = $response->json();

        if (! $response->successful() || empty($data['access_token'])) {
            $pesan = $data['fault']['faultstring']
                ?? ($data['error_description'] ?? 'Respons tidak valid dari server SatuSehat.');
            throw new \RuntimeException("Login SatuSehat gagal: {$pesan}");
        }

        $this->accessToken = $data['access_token'];

        // SatuSehat biasanya mengembalikan expires_in dalam detik (umumnya
        // 3599/3600 = 1 jam). Fallback 3000 detik kalau field ini ternyata
        // tidak ada di response. Buffer 5 menit (300 detik) sebelum
        // kedaluwarsa sungguhan supaya tidak ada request yang memakai token
        // yang baru saja expired di tengah jalan.
        $expiresIn = (int) ($data['expires_in'] ?? 3000);
        $ttl       = max(60, $expiresIn - 300);
        Cache::put($cacheKey, $this->accessToken, $ttl);

        return $this->accessToken;
    }

    /** Reset token (dipanggil jika response 401 di tengah bulk fetch). */
    public function resetToken(): void
    {
        $this->accessToken = null;

        $config = ConfigSatuSehat::config();
        Cache::forget("satusehat.access_token.{$config->environment}");
    }

    // ── Fetch IHS Pasien ────────────────────────────────────────

    /**
     * Fetch dan simpan IHS ID untuk satu Pasien.
     *
     * @return array{ihs_id:?string, status:string, pesan:string}
     */
    public function fetchPasien(Pasien $pasien): array
    {
        // trim() -- data lama (sebelum validasi size:16+regex diterapkan di
        // PasienForm) bisa menyimpan NIK/paspor dgn spasi tersisa di
        // awal/akhir yg tidak terlihat di layar tapi membuat identifier yg
        // dikirim ke SatuSehat berbeda dari nilai aslinya, menghasilkan
        // 'tidak_ditemukan' meski NIK sebenarnya valid & terdaftar
        // (dibuktikan manual: NIK yang sama berhasil 200 OK via Postman).
        $nik = $pasien->nik ? trim($pasien->nik) : null;

        // WNI lookup via NIK, WNA via paspor
        if ($pasien->tipe_pasien === 'WNA') {
            $identifier = $pasien->no_paspor ? trim($pasien->no_paspor) : null;
            $prefix     = 'https://fhir.kemkes.go.id/id/paspor';
        } else {
            $identifier = $nik;
            $prefix     = 'https://fhir.kemkes.go.id/id/nik';
        }

        if (! $identifier) {
            $label = $pasien->tipe_pasien === 'WNA' ? 'No. Paspor' : 'NIK';
            $hasil = ['ihs_id' => null, 'status' => 'error', 'pesan' => "{$label} belum diisi."];
            $this->simpanHasilPasien($pasien, $hasil);
            return $hasil;
        }

        $config  = ConfigSatuSehat::config();
        $baseUrl = $config->getBaseUrl();

        $hasil = $this->queryFhir(
            "{$baseUrl}/fhir-r4/v1/Patient",
            ['identifier' => "{$prefix}|{$identifier}"],
            'Patient'
        );

        $this->simpanHasilPasien($pasien, $hasil);

        return $hasil;
    }

    private function simpanHasilPasien(Pasien $pasien, array $hasil): void
    {
        $pasien->update([
            'ihs_id'        => $hasil['ihs_id'],
            'ihs_status'    => $hasil['status'],
            'ihs_synced_at' => now(),
            'ihs_error_msg' => $hasil['status'] !== 'ditemukan' ? $hasil['pesan'] : null,
        ]);
        $this->catatSatuSehatId(SatuSehatId::ENTITY_PASIEN, $pasien->id, $hasil);
    }

    // ── Fetch IHS Dokter ────────────────────────────────────────

    /**
     * Fetch dan simpan IHS ID untuk satu Dokter (Practitioner).
     *
     * @return array{ihs_id:?string, status:string, pesan:string}
     */
    public function fetchDokter(Dokter $dokter): array
    {
        if (! $dokter->nik) {
            $hasil = ['ihs_id' => null, 'status' => 'error', 'pesan' => 'NIK belum diisi.'];
            $this->simpanHasilDokter($dokter, $hasil);
            return $hasil;
        }

        $config  = ConfigSatuSehat::config();
        $baseUrl = $config->getBaseUrl();

        $hasil = $this->queryFhir(
            "{$baseUrl}/fhir-r4/v1/Practitioner",
            ['identifier' => "https://fhir.kemkes.go.id/id/nik|{$dokter->nik}"],
            'Practitioner'
        );

        $this->simpanHasilDokter($dokter, $hasil);

        return $hasil;
    }

    private function simpanHasilDokter(Dokter $dokter, array $hasil): void
    {
        $dokter->update([
            'ihs_id'        => $hasil['ihs_id'],
            'ihs_status'    => $hasil['status'],
            'ihs_synced_at' => now(),
            'ihs_error_msg' => $hasil['status'] !== 'ditemukan' ? $hasil['pesan'] : null,
        ]);
        $this->catatSatuSehatId(SatuSehatId::ENTITY_DOKTER, $dokter->id, $hasil);
    }

    // ── Fetch IHS Perawat (Nakkes) ──────────────────────────────

    /**
     * Fetch dan simpan IHS ID untuk satu Perawat (Practitioner).
     *
     * @return array{ihs_id:?string, status:string, pesan:string}
     */
    public function fetchPerawat(Perawat $perawat): array
    {
        if (! $perawat->nik) {
            $hasil = ['ihs_id' => null, 'status' => 'error', 'pesan' => 'NIK belum diisi.'];
            $this->simpanHasilPerawat($perawat, $hasil);
            return $hasil;
        }

        $config  = ConfigSatuSehat::config();
        $baseUrl = $config->getBaseUrl();

        $hasil = $this->queryFhir(
            "{$baseUrl}/fhir-r4/v1/Practitioner",
            ['identifier' => "https://fhir.kemkes.go.id/id/nik|{$perawat->nik}"],
            'Practitioner'
        );

        $this->simpanHasilPerawat($perawat, $hasil);

        return $hasil;
    }

    private function simpanHasilPerawat(Perawat $perawat, array $hasil): void
    {
        $perawat->update([
            'ihs_id'        => $hasil['ihs_id'],
            'ihs_status'    => $hasil['status'],
            'ihs_synced_at' => now(),
            'ihs_error_msg' => $hasil['status'] !== 'ditemukan' ? $hasil['pesan'] : null,
        ]);
        $this->catatSatuSehatId(SatuSehatId::ENTITY_PERAWAT, $perawat->id, $hasil);
    }

    /**
     * Tulis hasil IHS juga ke satusehat_ids untuk environment aktif (tahap 4,
     * prd/pengiriman_data_satusehat.md §3a). Kolom ihs_* lama tetap diisi
     * seperti biasa. Prasyarat pengiriman Encounter membaca tabel ini.
     *
     * @param  array{ihs_id: ?string, status: string, pesan: string}  $hasil
     */
    private function catatSatuSehatId(string $entityType, int $entityId, array $hasil): void
    {
        SatuSehatId::updateOrCreate(
            [
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'environment' => ConfigSatuSehat::config()->environment,
            ],
            [
                'remote_id' => $hasil['ihs_id'],
                'status' => $hasil['status'],
                'synced_at' => now(),
                'error_msg' => $hasil['status'] !== 'ditemukan' ? $hasil['pesan'] : null,
            ],
        );
    }

    // ── Core FHIR query ─────────────────────────────────────────

    /**
     * Query endpoint FHIR, parse Bundle, return hasil standar.
     * Otomatis retry satu kali jika token expired (HTTP 401).
     *
     * @return array{ihs_id:?string, status:string, pesan:string}
     */
    private function queryFhir(string $url, array $params, string $resourceType, bool $isRetry = false): array
    {
        try {
            $token    = $this->getAccessToken();
            $response = Http::timeout(15)
                ->withToken($token)
                ->get($url, $params);
        } catch (ConnectionException) {
            return [
                'ihs_id' => null,
                'status' => 'error',
                'pesan'  => 'Tidak dapat terhubung ke server SatuSehat.',
            ];
        } catch (\RuntimeException $e) {
            return ['ihs_id' => null, 'status' => 'error', 'pesan' => $e->getMessage()];
        }

        // Jika 401 — refresh token sekali lagi
        if ($response->status() === 401 && ! $isRetry) {
            $this->resetToken();
            return $this->queryFhir($url, $params, $resourceType, true);
        }

        if ($response->status() === 429) {
            return [
                'ihs_id'       => null,
                'status'       => 'error',
                'pesan'        => 'Rate limit SatuSehat tercapai. Coba lagi beberapa menit.',
                'rate_limited' => true,
            ];
        }

        if (! $response->successful()) {
            return [
                'ihs_id' => null,
                'status' => 'error',
                'pesan'  => "Server SatuSehat error (HTTP {$response->status()}).",
            ];
        }

        return $this->parseFhirBundle($response->json(), $resourceType);
    }

    /**
     * Parse FHIR Bundle response.
     *
     * @return array{ihs_id:?string, status:string, pesan:string}
     */
    private function parseFhirBundle(array $data, string $resourceType): array
    {
        $total = $data['total'] ?? 0;

        if ($total < 1 || empty($data['entry'])) {
            return [
                'ihs_id' => null,
                'status' => 'tidak_ditemukan',
                'pesan'  => "Identitas tidak ditemukan di SatuSehat ({$resourceType}).",
            ];
        }

        $ihsId = $data['entry'][0]['resource']['id'] ?? null;

        if (! $ihsId) {
            return [
                'ihs_id' => null,
                'status' => 'error',
                'pesan'  => 'Response SatuSehat tidak mengandung ID.',
            ];
        }

        return [
            'ihs_id' => $ihsId,
            'status' => 'ditemukan',
            'pesan'  => "IHS ID ditemukan: {$ihsId}",
        ];
    }
}

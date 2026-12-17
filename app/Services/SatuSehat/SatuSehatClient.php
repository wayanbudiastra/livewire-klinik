<?php

namespace App\Services\SatuSehat;

use App\Models\ConfigSatuSehat;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * HTTP client untuk resource FHIR SATUSEHAT (tahap 3, lihat
 * prd/pengiriman_data_satusehat.md §4.2, §4.4).
 *
 * Token diambil dari SatuSehatIhsService supaya cache token yang sama dipakai
 * bersama (CLAUDE.md §7). Client ini tidak melakukan retry untuk 429 atau 5xx:
 * keputusan backoff ada di job (tahap 4). Satu-satunya retry di sini adalah
 * refresh token satu kali saat 401.
 *
 * Client tidak mencatat body request/response. Pencatatan ringkas dilakukan
 * pemanggil (lihat SatuSehatLog::catat).
 */
final class SatuSehatClient
{
    private const TIMEOUT_DETIK = 20;

    public function __construct(private readonly SatuSehatIhsService $auth) {}

    /** @return array{ok: bool, status: ?int, body: ?array, kategori: string, pesan: ?string} */
    public function get(string $path, array $query = []): array
    {
        return $this->kirim('get', $path, $query);
    }

    /** @return array{ok: bool, status: ?int, body: ?array, kategori: string, pesan: ?string} */
    public function post(string $path, array $body): array
    {
        return $this->kirim('post', $path, $body);
    }

    /** @return array{ok: bool, status: ?int, body: ?array, kategori: string, pesan: ?string} */
    public function put(string $path, array $body): array
    {
        return $this->kirim('put', $path, $body);
    }

    /** @return array{ok: bool, status: ?int, body: ?array, kategori: string, pesan: ?string} */
    private function kirim(string $metode, string $path, array $data, bool $sudahCobaUlang = false): array
    {
        try {
            $token = $this->auth->getAccessToken();
        } catch (\RuntimeException $e) {
            return $this->hasil(null, null, 'auth', $e->getMessage());
        }

        try {
            $response = $this->permintaan($metode, $this->urlDasar().'/'.ltrim($path, '/'), $data, $token);
        } catch (ConnectionException) {
            return $this->hasil(null, null, 'timeout', 'Tidak ada respons dari server SATUSEHAT (timeout atau koneksi putus).');
        }

        // 401: token mungkin sudah kedaluwarsa. Refresh sekali, lalu ulangi.
        if ($response->status() === 401 && ! $sudahCobaUlang) {
            $this->auth->resetToken();

            return $this->kirim($metode, $path, $data, true);
        }

        return $this->dariRespons($response);
    }

    private function permintaan(string $metode, string $url, array $data, string $token): Response
    {
        $klien = Http::timeout(self::TIMEOUT_DETIK)->withToken($token)->acceptJson();

        return match ($metode) {
            'get' => $klien->get($url, $data),
            'post' => $klien->asJson()->post($url, $data),
            'put' => $klien->asJson()->put($url, $data),
        };
    }

    /** @return array{ok: bool, status: ?int, body: ?array, kategori: string, pesan: ?string} */
    private function dariRespons(Response $response): array
    {
        $status = $response->status();
        $body = $response->json();
        $body = is_array($body) ? $body : null;

        if ($response->successful()) {
            return $this->hasil($status, $body, 'ok', null);
        }

        $kategori = match (true) {
            $status === 429 => 'rate_limit',
            $status === 401, $status === 403 => 'auth',
            $status === 404 => 'tidak_ditemukan',
            $status === 400, $status === 422 => 'validasi',
            $status >= 500 => 'server',
            default => 'lainnya',
        };

        return $this->hasil($status, $body, $kategori, $this->pesanOperationOutcome($body) ?? "HTTP {$status}");
    }

    /**
     * Ambil teks singkat dari OperationOutcome. Hanya teks pertama, dipotong di
     * pemanggil. Tidak memakai seluruh body.
     */
    private function pesanOperationOutcome(?array $body): ?string
    {
        $teks = $body['issue'][0]['details']['text'] ?? $body['issue'][0]['diagnostics'] ?? null;

        return is_string($teks) && $teks !== '' ? $teks : null;
    }

    private function urlDasar(): string
    {
        return ConfigSatuSehat::config()->getBaseUrl().'/fhir-r4/v1';
    }

    /** @return array{ok: bool, status: ?int, body: ?array, kategori: string, pesan: ?string} */
    private function hasil(?int $status, ?array $body, string $kategori, ?string $pesan): array
    {
        return [
            'ok' => $kategori === 'ok',
            'status' => $status,
            'body' => $body,
            'kategori' => $kategori,
            'pesan' => $pesan,
        ];
    }
}

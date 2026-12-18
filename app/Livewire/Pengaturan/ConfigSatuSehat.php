<?php

namespace App\Livewire\Pengaturan;

use App\Models\ConfigSatuSehat as ConfigSatuSehatModel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Livewire\Component;

class ConfigSatuSehat extends Component
{
    // ── Status ─────────────────────────────────────────────────────
    public bool $isActive = false;

    public string $environment = 'sandbox';

    // ── Identitas Faskes ───────────────────────────────────────────
    public string $orgSandbox = '';

    public string $orgProduction = '';

    // Kode Organisasi (angka) untuk identifier SATUSEHAT, dipisah dari Organization ID (UUID).
    public string $kodeSandbox = '';

    public string $kodeProduction = '';

    // ── Kredensial Sandbox ─────────────────────────────────────────
    public string $sandboxClientId = '';

    public string $sandboxClientSecret = '';

    // ── Kredensial Production ──────────────────────────────────────
    public string $prodClientId = '';

    public string $prodClientSecret = '';

    // ── Catatan ────────────────────────────────────────────────────
    public string $catatan = '';

    // ── State ping ─────────────────────────────────────────────────
    public ?string $pingEnv = null;  // 'sandbox' | 'production'

    public bool $pingLoading = false;

    public ?string $pingStatus = null;  // 'ok' | 'error' | null

    public ?string $pingMessage = null;

    public function mount(): void
    {
        $c = ConfigSatuSehatModel::config();

        $this->isActive = (bool) $c->is_active;
        $this->environment = $c->environment ?? 'sandbox';
        $this->orgSandbox = $c->organization_id_sandbox ?? '';
        $this->orgProduction = $c->organization_id_production ?? '';
        $this->kodeSandbox = $c->organization_code_sandbox ?? '';
        $this->kodeProduction = $c->organization_code_production ?? '';
        $this->sandboxClientId = $c->sandbox_client_id ?? '';
        $this->sandboxClientSecret = $c->sandbox_client_secret ?? '';
        $this->prodClientId = $c->prod_client_id ?? '';
        $this->prodClientSecret = $c->prod_client_secret ?? '';
        $this->catatan = $c->catatan ?? '';
    }

    public function simpan(): void
    {
        $this->validate([
            'environment' => ['required', 'in:sandbox,production'],
            'orgSandbox' => ['nullable', 'string', 'max:36'],
            'orgProduction' => ['nullable', 'string', 'max:36'],
            'kodeSandbox' => ['nullable', 'regex:/^\d{0,20}$/'],
            'kodeProduction' => ['nullable', 'regex:/^\d{0,20}$/'],
            'sandboxClientId' => ['nullable', 'string', 'max:255'],
            'sandboxClientSecret' => ['nullable', 'string', 'max:1000'],
            'prodClientId' => ['nullable', 'string', 'max:255'],
            'prodClientSecret' => ['nullable', 'string', 'max:1000'],
        ], [
            'environment.in' => 'Lingkungan harus sandbox atau production.',
        ]);

        ConfigSatuSehatModel::updateOrCreate(['id' => 1], [
            'is_active' => $this->isActive,
            'environment' => $this->environment,
            'organization_id_sandbox' => $this->orgSandbox ?: null,
            'organization_id_production' => $this->orgProduction ?: null,
            'organization_code_sandbox' => $this->kodeSandbox ?: null,
            'organization_code_production' => $this->kodeProduction ?: null,
            'sandbox_client_id' => $this->sandboxClientId ?: null,
            'sandbox_client_secret' => $this->sandboxClientSecret ?: null,
            'prod_client_id' => $this->prodClientId ?: null,
            'prod_client_secret' => $this->prodClientSecret ?: null,
            'catatan' => $this->catatan ?: null,
        ]);

        ConfigSatuSehatModel::clearCache();

        $this->dispatch('notify', type: 'success', message: 'Konfigurasi SatuSehat berhasil disimpan.');
    }

    /**
     * Uji koneksi ke endpoint OAuth SatuSehat.
     * Kredensial dikirim di body (form-urlencoded), bukan header Basic Auth --
     * lihat catatan di SatuSehatIhsService::getAccessToken().
     */
    public function testKoneksi(string $env): void
    {
        $clientId = $env === 'production' ? $this->prodClientId : $this->sandboxClientId;
        $clientSecret = $env === 'production' ? $this->prodClientSecret : $this->sandboxClientSecret;

        if (! $clientId || ! $clientSecret) {
            $this->pingEnv = $env;
            $this->pingStatus = 'error';
            $this->pingMessage = 'Client ID dan Client Secret wajib diisi sebelum tes koneksi.';

            return;
        }

        $authUrl = ConfigSatuSehatModel::AUTH_URL[$env] ?? ConfigSatuSehatModel::AUTH_URL['sandbox'];

        $this->pingEnv = $env;
        $this->pingStatus = null;
        $this->pingMessage = null;

        try {
            $response = Http::timeout(10)
                ->asForm()
                ->post($authUrl.'?grant_type=client_credentials', [
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                ]);

            $now = now();

            if ($response->successful() && isset($response->json()['access_token'])) {
                $this->pingStatus = 'ok';
                $this->pingMessage = 'Koneksi berhasil! Token diterima dari server SatuSehat.';

                // Simpan status ping ke DB
                $column = $env === 'production' ? 'prod' : 'sandbox';
                ConfigSatuSehatModel::where('id', 1)->update([
                    "{$column}_last_ping_at" => $now,
                    "{$column}_last_ping_status" => 'ok',
                ]);
            } else {
                $body = $response->json();
                $pesan = $body['fault']['faultstring'] ?? ($body['error_description'] ?? 'Respons tidak valid dari server.');

                $this->pingStatus = 'error';
                $this->pingMessage = "Gagal: {$pesan} (HTTP {$response->status()})";

                $column = $env === 'production' ? 'prod' : 'sandbox';
                ConfigSatuSehatModel::where('id', 1)->update([
                    "{$column}_last_ping_at" => $now,
                    "{$column}_last_ping_status" => 'error',
                ]);
            }
        } catch (ConnectionException) {
            $this->pingStatus = 'error';
            $this->pingMessage = 'Tidak dapat terhubung ke server SatuSehat. Periksa koneksi internet.';
        } catch (\Throwable $e) {
            $this->pingStatus = 'error';
            $this->pingMessage = 'Kesalahan tidak terduga: '.$e->getMessage();
        }
    }

    public function render()
    {
        $config = ConfigSatuSehatModel::first();

        return view('livewire.pengaturan.config-satu-sehat', [
            'sandboxPingAt' => $config?->sandbox_last_ping_at,
            'sandboxPingStatus' => $config?->sandbox_last_ping_status,
            'prodPingAt' => $config?->prod_last_ping_at,
            'prodPingStatus' => $config?->prod_last_ping_status,
            'baseUrlSandbox' => ConfigSatuSehatModel::BASE_URL['sandbox'],
            'baseUrlProd' => ConfigSatuSehatModel::BASE_URL['production'],
        ]);
    }
}

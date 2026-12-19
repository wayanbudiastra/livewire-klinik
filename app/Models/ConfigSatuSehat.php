<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class ConfigSatuSehat extends Model
{
    protected $table = 'config_satusehat';

    protected $fillable = [
        // organization_id (kolom lama, bersama) TIDAK dipakai lagi; gunakan
        // organization_id_sandbox / organization_id_production (lihat organizationIdUntuk()).
        'is_active', 'kirim_otomatis', 'environment', 'organization_id',
        'organization_id_sandbox', 'organization_id_production',
        'organization_code_sandbox', 'organization_code_production',
        'struktur_satusehat',
        'sandbox_client_id', 'sandbox_client_secret',
        'prod_client_id', 'prod_client_secret',
        'sandbox_last_ping_at', 'sandbox_last_ping_status',
        'prod_last_ping_at', 'prod_last_ping_status',
        'catatan',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'struktur_satusehat' => 'array',
            'sandbox_last_ping_at' => 'datetime',
            'prod_last_ping_at' => 'datetime',
            // Client secret DIENKRIPSI di database (pakai APP_KEY). Dibaca &
            // ditulis lewat model seperti biasa, jadi kode pemanggil tidak
            // perlu tahu. Data lama yang masih plaintext diubah oleh migration
            // 2026_12_17_000001_encrypt_config_satusehat_secrets.
            'sandbox_client_secret' => 'encrypted',
            'prod_client_secret' => 'encrypted',
        ];
    }

    // Base URL per lingkungan (tidak disimpan di DB — tetap dari Kemkes)
    public const BASE_URL = [
        'sandbox' => 'https://api-satusehat-stg.dto.kemkes.go.id',
        'production' => 'https://api-satusehat.kemkes.go.id',
    ];

    public const AUTH_URL = [
        'sandbox' => 'https://api-satusehat-stg.dto.kemkes.go.id/oauth2/v1/accesstoken',
        'production' => 'https://api-satusehat.kemkes.go.id/oauth2/v1/accesstoken',
    ];

    /** Ambil konfigurasi (singleton, baris pertama atau baru). */
    public static function config(): self
    {
        return static::firstOrNew(['id' => 1]);
    }

    /** Apakah integrasi SatuSehat aktif (di-cache 60 detik). */
    public static function aktif(): bool
    {
        return Cache::remember('satusehat.aktif', 60, function () {
            return (bool) static::value('is_active');
        });
    }

    /** Hapus cache status aktif (dipanggil setelah config disimpan). */
    public static function clearCache(): void
    {
        Cache::forget('satusehat.aktif');
    }

    /**
     * Organization ID faskes untuk satu environment (sandbox atau production).
     * Null jika belum diisi untuk environment itu.
     */
    public function organizationIdUntuk(string $environment): ?string
    {
        $nilai = $environment === 'production'
            ? $this->organization_id_production
            : $this->organization_id_sandbox;

        return $nilai !== null && trim($nilai) !== '' ? trim($nilai) : null;
    }

    /**
     * Kode Organisasi (angka) untuk identifier, per environment. Null jika belum diisi.
     */
    public function kodeOrganisasiUntuk(string $environment): ?string
    {
        $nilai = $environment === 'production'
            ? $this->organization_code_production
            : $this->organization_code_sandbox;

        return $nilai !== null && trim($nilai) !== '' ? trim($nilai) : null;
    }

    /**
     * ID struktur yang sudah dibuat di SATUSEHAT untuk satu environment,
     * misalnya ['ukp' => '...', 'poli_org' => '...']. Kosong jika belum ada.
     *
     * @return array<string, string>
     */
    public function strukturUntuk(string $environment): array
    {
        return $this->struktur_satusehat[$environment] ?? [];
    }

    /** Simpan satu ID struktur untuk environment tertentu, tanpa menghapus yang lain. */
    public function simpanStruktur(string $environment, string $kunci, string $id): void
    {
        $semua = $this->struktur_satusehat ?? [];
        $semua[$environment][$kunci] = $id;

        $this->struktur_satusehat = $semua;
        $this->save();
    }

    /** Kembalikan client_id untuk environment saat ini. */
    public function getClientId(): ?string
    {
        return $this->environment === 'production'
            ? $this->prod_client_id
            : $this->sandbox_client_id;
    }

    /** Kembalikan client_secret untuk environment saat ini. */
    public function getClientSecret(): ?string
    {
        return $this->environment === 'production'
            ? $this->prod_client_secret
            : $this->sandbox_client_secret;
    }

    /** Saklar kirim otomatis aktif DAN integrasi aktif (tahap 4, prd §4.6). */
    public static function kirimOtomatisAktif(): bool
    {
        $cfg = static::config();

        return (bool) ($cfg->is_active && $cfg->kirim_otomatis);
    }

    /**
     * Penjaga sebelum mengirim data klinis ke SATUSEHAT (tahap 3).
     * Pengiriman hanya boleh jika integrasi aktif DAN environment yang diminta
     * sama dengan environment konfigurasi. Mencegah kiriman ke environment
     * yang salah, misalnya ID sandbox dikirim ke production.
     *
     * @throws \RuntimeException jika tidak boleh mengirim
     */
    public static function pastikanSiapKirim(string $environment): void
    {
        $cfg = static::config();

        if (! $cfg->is_active) {
            throw new \RuntimeException('Integrasi SATUSEHAT belum aktif -- pengiriman dibatalkan.');
        }

        if ($cfg->environment !== $environment) {
            throw new \RuntimeException(
                "Environment \"{$environment}\" tidak sama dengan environment aktif \"{$cfg->environment}\" -- pengiriman dibatalkan."
            );
        }
    }

    /** Base URL API untuk environment saat ini. */
    public function getBaseUrl(): string
    {
        return self::BASE_URL[$this->environment] ?? self::BASE_URL['sandbox'];
    }

    /** URL OAuth token untuk environment saat ini. */
    public function getAuthUrl(): string
    {
        return self::AUTH_URL[$this->environment] ?? self::AUTH_URL['sandbox'];
    }
}

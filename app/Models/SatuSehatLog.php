<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Audit setiap request ke SATUSEHAT (lihat migration 2026_12_18_000002).
 *
 * request_ringkas & response_ringkas TIDAK boleh berisi identitas pasien
 * (CLAUDE.md §5). Pembatasan ini dijaga oleh service pengirim, bukan model.
 * Tabel ini tidak punya updated_at.
 */
class SatuSehatLog extends Model
{
    protected $table = 'satusehat_logs';

    public const UPDATED_AT = null;

    protected $fillable = [
        'environment', 'resource_type', 'local_type', 'local_id', 'method',
        'endpoint', 'request_ringkas', 'response_code', 'response_ringkas', 'attempt',
    ];

    protected function casts(): array
    {
        return [
            'request_ringkas' => 'array',
            'response_ringkas' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Catat satu request. Pemanggil WAJIB mengirim ringkasan yang sudah dipilih
     * (ID, kode, waktu, status). Metode ini tidak menerima body FHIR mentah,
     * supaya identitas pasien tidak ikut tersimpan (CLAUDE.md §5).
     *
     * @param  array<string, mixed>  $requestRingkas
     * @param  array{kategori: string, status: ?int, remote_id: ?string, pesan: ?string}  $hasil
     */
    public static function catat(
        string $environment,
        string $resourceType,
        ?string $localType,
        ?int $localId,
        string $method,
        string $endpoint,
        array $requestRingkas,
        array $hasil,
        int $attempt = 1,
    ): self {
        return static::create([
            'environment' => $environment,
            'resource_type' => $resourceType,
            'local_type' => $localType,
            'local_id' => $localId,
            'method' => $method,
            'endpoint' => mb_substr($endpoint, 0, 255),
            'request_ringkas' => $requestRingkas,
            'response_code' => $hasil['status'],
            'response_ringkas' => [
                'kategori' => $hasil['kategori'],
                'remote_id' => $hasil['remote_id'],
                // Pesan dipotong. Pesan dari server tidak boleh membawa data pasien utuh.
                'pesan' => $hasil['pesan'] !== null ? mb_substr($hasil['pesan'], 0, 300) : null,
            ],
            'attempt' => $attempt,
        ]);
    }
}

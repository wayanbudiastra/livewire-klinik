<?php

namespace Tests\Feature;

use App\Models\ConfigSatuSehat;
use App\Services\SatuSehat\SatuSehatIhsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Regresi: SatuSehat menolak (401 "client_id atau client_secret combination
 * is unacceptable") saat kredensial dikirim lewat header Basic Auth --
 * dibuktikan manual via Postman (collection resmi SatuSehat) dengan
 * kredensial yang sama persis. Format yang DITERIMA: client_id/client_secret
 * di body (form-urlencoded), grant_type di query string URL.
 *
 * Test ini TIDAK memanggil server SatuSehat sungguhan (Http::fake()) --
 * hanya memverifikasi bentuk request yang dikirim aplikasi, supaya tidak
 * ikut membebani rate limit SatuSehat saat test dijalankan.
 */
class SatuSehatOAuthRequestFormatTest extends TestCase
{
    use DatabaseTransactions;

    private function buatConfig(): void
    {
        // ConfigSatuSehat::config() mencari baris id=1 secara spesifik
        // (firstOrNew(['id' => 1])) -- 'id' bukan fillable, dan di
        // lingkungan test AUTO_INCREMENT MySQL tidak ikut mundur saat
        // transaksi test lain di-rollback, jadi updateOrCreate(['id' => 1])
        // bisa diam-diam membuat baris ber-id lain kalau id=1 sudah pernah
        // "terpakai" sebelumnya. Hapus dulu, lalu set id=1 via assignment
        // langsung supaya config() konsisten menemukannya.
        ConfigSatuSehat::query()->delete();

        $cfg = new ConfigSatuSehat;
        $cfg->id = 1;
        $cfg->is_active = true;
        $cfg->environment = 'sandbox';
        $cfg->sandbox_client_id = 'client-id-uji';
        $cfg->sandbox_client_secret = 'client-secret-uji';
        $cfg->save();

        ConfigSatuSehat::clearCache();
    }

    public function test_get_access_token_mengirim_kredensial_di_body_bukan_header(): void
    {
        $this->buatConfig();

        Http::fake([
            '*' => Http::response(['access_token' => 'token-palsu-uji'], 200),
        ]);

        $token = app(SatuSehatIhsService::class)->getAccessToken();

        $this->assertSame('token-palsu-uji', $token);

        Http::assertSent(function (Request $request) {
            $url = $request->url();
            $body = $request->body();

            $urlBenar = str_contains($url, 'grant_type=client_credentials');
            $bodyBerisiKredensial = str_contains($body, 'client_id=client-id-uji')
                && str_contains($body, 'client_secret=client-secret-uji');
            $tidakPakaiBasicAuthHeader = ! $request->hasHeader('Authorization')
                || ! str_starts_with($request->header('Authorization')[0] ?? '', 'Basic');

            return $urlBenar && $bodyBerisiKredensial && $tidakPakaiBasicAuthHeader;
        });
    }

    public function test_get_access_token_melempar_exception_jika_server_menolak(): void
    {
        $this->buatConfig();

        Http::fake([
            '*' => Http::response([
                'resourceType' => 'OperationOutcome',
                'issue' => [[
                    'severity' => 'invalid',
                    'code' => 'value',
                    'details' => ['text' => 'The user or system was not able to be authenticated (either client_id or client_secret combination is unacceptable)'],
                ]],
            ], 401),
        ]);

        $this->expectException(\RuntimeException::class);

        app(SatuSehatIhsService::class)->getAccessToken();
    }

    // ── Cache token lintas request (fix rate-limit 429 di endpoint accesstoken) ──

    /**
     * Sebelum perbaikan ini, token CUMA di-cache di property instance --
     * setiap instance SatuSehatIhsService baru (mis. tiap klik "Get IHS"
     * terpisah, tiap request PHP baru) selalu minta token baru ke SatuSehat,
     * memboroskan kuota endpoint accesstoken yang rate limit-nya ketat
     * (dibuktikan manual: Postman kena 429 di percobaan generate token
     * production PERTAMA setelah aplikasi dipakai testing berulang).
     */
    public function test_token_dicache_lintas_instance_service_tidak_minta_baru_tiap_kali(): void
    {
        $this->buatConfig();

        // Sequence 2 respons berbeda dalam SATU Http::fake() -- kalau cache
        // benar-benar dipakai, instance kedua TIDAK akan pernah sampai minta
        // item sequence kedua ('token-kedua-seharusnya-tidak-dipakai').
        Http::fake([
            '*/accesstoken*' => Http::sequence()
                ->push(['access_token' => 'token-pertama', 'expires_in' => 3600], 200)
                ->push(['access_token' => 'token-kedua-seharusnya-tidak-dipakai'], 200),
        ]);

        $token1 = (new SatuSehatIhsService)->getAccessToken();
        $this->assertSame('token-pertama', $token1);

        // Instance BARU (bukan instance yang sama) -- mensimulasikan request
        // PHP terpisah (klik "Get IHS" lain kali).
        $token2 = (new SatuSehatIhsService)->getAccessToken();

        $this->assertSame('token-pertama', $token2, 'Instance baru harus reuse token dari cache, bukan minta baru ke SatuSehat');
        Http::assertSentCount(1); // cuma 1x panggilan ke accesstoken dari kedua instance di atas
    }

    public function test_reset_token_menghapus_cache_sehingga_token_baru_diminta_ulang(): void
    {
        $this->buatConfig();

        Http::fake([
            '*/accesstoken*' => Http::sequence()
                ->push(['access_token' => 'token-lama'], 200)
                ->push(['access_token' => 'token-baru'], 200),
        ]);

        $service = new SatuSehatIhsService;
        $this->assertSame('token-lama', $service->getAccessToken());

        $service->resetToken();

        $token = (new SatuSehatIhsService)->getAccessToken();

        $this->assertSame('token-baru', $token, 'Setelah resetToken(), cache harus ikut terhapus -- bukan cuma property instance');
        Http::assertSentCount(2); // kalau cache tidak ikut dihapus, hanya 1x request yg terjadi (item sequence kedua tidak pernah diminta)
    }

    public function test_token_tersimpan_di_cache_key_per_environment(): void
    {
        $this->buatConfig(); // environment = 'sandbox'

        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-uji', 'expires_in' => 3600], 200),
        ]);

        (new SatuSehatIhsService)->getAccessToken();

        $this->assertSame('token-uji', Cache::get('satusehat.access_token.sandbox'));
        $this->assertNull(Cache::get('satusehat.access_token.production'), 'Cache key production tidak boleh ikut terisi oleh token sandbox');
    }

    public function test_token_tanpa_expires_in_tetap_tersimpan_dengan_fallback_ttl(): void
    {
        $this->buatConfig();

        // Response tanpa field expires_in sama sekali -- pastikan tidak error
        // dan tetap pakai fallback TTL (3000 detik, lihat komentar service).
        Http::fake([
            '*/accesstoken*' => Http::response(['access_token' => 'token-tanpa-expires'], 200),
        ]);

        $token = (new SatuSehatIhsService)->getAccessToken();

        $this->assertSame('token-tanpa-expires', $token);
        $this->assertSame('token-tanpa-expires', Cache::get('satusehat.access_token.sandbox'));
    }
}

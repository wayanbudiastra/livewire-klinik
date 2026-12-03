<?php

namespace Tests\Feature;

use App\Models\ConfigSatuSehat;
use App\Services\SatuSehat\SatuSehatIhsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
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

        $cfg = new ConfigSatuSehat();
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
}

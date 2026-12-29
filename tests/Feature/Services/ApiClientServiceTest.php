<?php

namespace Tests\Feature\Services;

use App\Services\Pricing\ApiClientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApiClientServiceTest extends TestCase
{
    use RefreshDatabase;

    public static function sslVerificationSettings(): array
    {
        return [
            'verification enabled' => [true],
            'verification disabled' => [false],
        ];
    }

    #[DataProvider('sslVerificationSettings')]
    public function test_persian_request_respects_ssl_verification_setting(bool $verifySsl): void
    {
        config([
            'zioto-pricing.persian_api.url' => 'https://persianapi.example/prices',
            'zioto-pricing.persian_api.verify_ssl' => $verifySsl,
            'zioto-pricing.persian_api.enabled' => true,
            'zioto-pricing.tala_api.enabled' => false,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://persianapi.example/prices' => function ($request, array $options) use ($verifySsl) {
                $this->assertSame($verifySsl, $options['verify']);

                return Http::response(['result' => [['key' => 137120, 'price' => '244259000']]]);
            },
        ]);

        app(ApiClientService::class)->getAllPrices(forceRefresh: true);

        Http::assertSentCount(1);
    }
}

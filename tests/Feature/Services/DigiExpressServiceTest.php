<?php

namespace Tests\Feature\Services;

use App\Services\DigiExpressService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use UnexpectedValueException;

class DigiExpressServiceTest extends TestCase
{
    public function test_city_sync_authenticates_and_reads_the_documented_cities_endpoint(): void
    {
        config()->set('services.digiexpress.base_url', 'https://api-demo.digiexpress.ir');
        config()->set('services.digiexpress.username', 'merchant-user');
        config()->set('services.digiexpress.password', 'merchant-password');
        Http::preventStrayRequests();
        Http::fake([
            'api-demo.digiexpress.ir/api/customers/auth/login' => Http::response([
                'status_code' => 200,
                'data' => [
                    'access_token' => 'access-token',
                    'refresh_token' => 'refresh-token',
                ],
            ]),
            'api-demo.digiexpress.ir/api/cities' => Http::response([
                'status_code' => 200,
                'data' => [
                    'cities' => [[
                        'id' => 119,
                        'name' => 'یزد',
                        'state_id' => 31,
                        'state_name' => 'یزد',
                        'latitude' => 31.8974,
                        'longitude' => 54.3569,
                    ]],
                ],
            ]),
        ]);

        $cities = app(DigiExpressService::class)->getCities();

        $this->assertSame(119, $cities[0]['id']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api-demo.digiexpress.ir/api/customers/auth/login'
            && $request['username'] === 'merchant-user'
            && $request['password'] === 'merchant-password'
        );
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api-demo.digiexpress.ir/api/cities'
            && $request->header('Authorization') === ['access-token']
        );
    }

    public function test_label_rejects_a_successful_http_response_when_the_parcel_is_not_ready(): void
    {
        config()->set('services.digiexpress.base_url', 'https://demo-label.digiexpress.test');
        config()->set('services.digiexpress.username', 'merchant-user');
        config()->set('services.digiexpress.password', 'merchant-password');
        Http::preventStrayRequests();
        Http::fake([
            'demo-label.digiexpress.test/api/customers/auth/login' => Http::response(['data' => ['access_token' => 'test-token']]),
            'demo-label.digiexpress.test/api/v2/parcels/parcel-1/label' => Http::sequence()
                ->push("%PDF-1.3\n", 200, ['Content-Type' => 'application/pdf'])
                ->push(['error' => 'Parcel with code parcel-1 has status AwaitingCandidateRoutes and is not ready to get label yet.'], 200),
        ]);

        $service = app(DigiExpressService::class);
        $this->assertSame("%PDF-1.3\n", $service->label('parcel-1'));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('لیبل این بسته هنوز آماده نیست.');
        $service->label('parcel-1');
    }
}

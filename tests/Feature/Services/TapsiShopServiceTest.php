<?php

namespace Tests\Feature\Services;

use App\Models\Setting;
use App\Services\TapsiShopService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class TapsiShopServiceTest extends TestCase
{
    use RefreshDatabase;

    private TapsiShopService $service;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.stores.redis' => ['driver' => 'array', 'serialize' => false]]);

        config([
            'tapsi.base_url' => 'https://vendorgw.tapsi.shop/web/hub/vendors/v1',
            'tapsi.auth_token' => 'test-token',
            'tapsi.chunk_size' => 30,
            'tapsi.delay_between_chunks' => 0,
        ]);

        $this->service = new TapsiShopService;
    }

    public function test_order_details_retry_a_temporary_connection_timeout(): void
    {
        config(['tapsi.order_retry_delay' => 0]);
        $attempts = 0;
        Http::preventStrayRequests();
        Http::fake(['*/orders/123' => function () use (&$attempts) {
            $attempts++;
            if ($attempts === 1) {
                throw new ConnectionException('Temporary timeout');
            }

            return Http::response(['success' => true, 'data' => ['items' => []]]);
        }]);

        $this->assertTrue($this->service->getOrderDetails('123')['success']);
        $this->assertSame(2, $attempts);
        Http::assertSent(fn (Request $request) => $request->header('TapsiShop.Hub.Authorization') === ['test-token']
            && $request->header('Tapsi-Shop-Hub-Authorization') === ['test-token']);
    }

    public function test_calculate_tapsi_price_applies_markup(): void
    {
        config([
            'tapsi.markup_threshold' => 50_000_000,
            'tapsi.markup_below_threshold' => 2,
            'tapsi.markup_above_threshold' => 1,
        ]);

        $belowThreshold = $this->service->calculateTapsiPrice(10_000_000);
        $this->assertSame(10_200_000, $belowThreshold);
        $this->assertSame(2, $this->service->markupPercentFor(10_000_000));

        $aboveThreshold = $this->service->calculateTapsiPrice(60_000_000);
        $this->assertSame(60_600_000, $aboveThreshold);
        $this->assertSame(1, $this->service->markupPercentFor(60_000_000));

        $atThreshold = $this->service->calculateTapsiPrice(50_000_000);
        $this->assertSame(50_500_000, $atThreshold);

        // Reset config to defaults
        config([
            'tapsi.markup_threshold' => 500_000_000,
            'tapsi.markup_below_threshold' => 2,
            'tapsi.markup_above_threshold' => 1,
        ]);
    }

    public function test_send_batch_splits_products_into_chunks(): void
    {
        $requests = [];
        Log::spy();

        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request;

            return Http::response(['success' => true], 200);
        });

        $products = collect(range(1, 40))
            ->map(fn (int $i) => [
                'id' => "SKU-{$i}",
                'price' => 1000,
                'specialprice' => 1000,
                'stock' => 1,
                'referenceCode' => "ref-{$i}",
            ])
            ->all();

        $result = $this->service->sendBatch($products);

        $this->assertTrue($result);
        $this->assertCount(2, $requests);
        $this->assertCount(30, $requests[0]->data()['products']);
        $this->assertCount(10, $requests[1]->data()['products']);
        $this->assertNotNull(Cache::store('redis')->get('dashboard:last_successful_tapsi_price_push_at'));
        Log::shouldHaveReceived('debug')->with('[TapsiShop] Splitting products into batches', [
            'total' => 40,
            'chunks' => 2,
            'chunk_size' => 30,
        ])->once();
        Log::shouldHaveReceived('debug')->with('[TapsiShop] Batch synced', ['count' => 30])->once();
        Log::shouldHaveReceived('debug')->with('[TapsiShop] Batch synced', ['count' => 10])->once();
    }

    public function test_send_batch_does_not_record_price_push_when_response_is_not_200(): void
    {
        Http::fake(['*' => Http::response(['success' => true], 201)]);

        $this->service->sendBatch([[
            'id' => 'SKU-1',
            'price' => 1000,
            'specialprice' => 1000,
            'stock' => 1,
            'referenceCode' => 'ref-1',
        ]]);

        $this->assertNull(Cache::store('redis')->get('dashboard:last_successful_tapsi_price_push_at'));
    }

    public function test_send_batch_refreshes_token_once_and_retries_on_401(): void
    {
        $requests = [];
        $isFirstProductsCall = true;

        Http::fake(function (Request $request) use (&$requests, &$isFirstProductsCall) {
            $requests[] = $request;

            if (str_ends_with($request->url(), '/refresh-token')) {
                return Http::response(['success' => true, 'data' => ['token' => 'new-token']], 200);
            }

            if ($isFirstProductsCall) {
                $isFirstProductsCall = false;

                return Http::response(['success' => false], 401);
            }

            return Http::response(['success' => true], 200);
        });

        $result = $this->service->sendBatch([[
            'id' => 'SKU-1',
            'price' => 1000,
            'specialprice' => 1000,
            'stock' => 1,
            'referenceCode' => 'ref-1',
        ]]);

        $this->assertTrue($result);
        $this->assertCount(3, $requests);
        $this->assertSame(['new-token'], $requests[2]->header('TapsiShop.Hub.Authorization'));
        $this->assertSame(['new-token'], $requests[2]->header('Tapsi-Shop-Hub-Authorization'));
    }

    public function test_send_batch_aborts_on_failed_chunk(): void
    {
        $requests = [];

        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request;

            return Http::response(['success' => false, 'messages' => [['message' => 'Rejected']]], 400);
        });

        $products = collect(range(1, 40))
            ->map(fn (int $i) => [
                'id' => "SKU-{$i}",
                'price' => 1000,
                'specialprice' => 1000,
                'stock' => 1,
                'referenceCode' => "ref-{$i}",
            ])
            ->all();

        $result = $this->service->sendBatch($products);

        $this->assertFalse($result);
        $this->assertCount(1, $requests);
    }

    public function test_send_batch_returns_false_when_token_missing(): void
    {
        config(['tapsi.auth_token' => '']);

        Http::fake();

        $result = $this->service->sendBatch([[
            'id' => 'SKU-1',
            'price' => 1000,
            'specialprice' => 1000,
            'stock' => 1,
            'referenceCode' => 'ref-1',
        ]]);

        $this->assertFalse($result);
        $this->assertCount(0, Http::recorded());
    }

    public function test_env_token_takes_precedence_over_legacy_database_token(): void
    {
        Setting::create([
            'key' => 'tapsi_shop_outgoing_auth_token',
            'value' => 'db-token',
            'type' => 'string',
            'category' => 'tapsi',
            'label' => 'Tapsi Shop Outgoing Auth Token',
        ]);

        config(['tapsi.auth_token' => 'env-token']);

        $requests = [];
        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request;

            return Http::response(['success' => true], 200);
        });

        $result = $this->service->sendBatch([[
            'id' => 'SKU-1',
            'price' => 1000,
            'specialprice' => 1000,
            'stock' => 1,
            'referenceCode' => 'ref-1',
        ]]);

        $this->assertTrue($result);
        $this->assertSame(['env-token'], $requests[0]->header('TapsiShop.Hub.Authorization'));
    }

    public function test_env_token_is_used_when_database_token_is_empty(): void
    {
        config(['tapsi.auth_token' => 'env-token']);

        $requests = [];
        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request;

            return Http::response(['success' => true], 200);
        });

        $result = $this->service->sendBatch([[
            'id' => 'SKU-1',
            'price' => 1000,
            'specialprice' => 1000,
            'stock' => 1,
            'referenceCode' => 'ref-1',
        ]]);

        $this->assertTrue($result);
        $this->assertSame(['env-token'], $requests[0]->header('TapsiShop.Hub.Authorization'));
    }
}

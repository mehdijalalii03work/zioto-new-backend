<?php

namespace Tests\Feature\Services;

use App\Models\Setting;
use App\Services\PriceBoardService;
use App\Services\TokenikoDirectSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Product\Models\Product;
use Tests\TestCase;

class TokenikoDirectSyncTest extends TestCase
{
    use RefreshDatabase;

    private TokenikoDirectSyncService $service;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tapsi.enabled' => true,
            'tapsi.base_url' => 'https://vendorgw.tapsi.shop/web/hub/vendors/v1',
            'tapsi.auth_token' => 'test-token',
            'tapsi.chunk_size' => 30,
            'tapsi.delay_between_chunks' => 0,
        ]);

        // These tests assert the "physical - reserved" stock that gets pushed to
        // Tapsi, so the reservation must be counted (the shipped default ignores it).
        Setting::create([
            'key' => 'ignore_reserved_stock',
            'value' => 'false',
            'type' => 'boolean',
            'category' => 'hesabfa',
            'label' => 'نادیده گرفتن رزرو موجودی',
        ]);

        $this->service = app(TokenikoDirectSyncService::class);
    }

    private function product(?string $tokenikoSku, ?string $tapsiId, float $price, int $physical = 5, int $reserved = 1): Product
    {
        return Product::create([
            'name' => 'Product '.uniqid(),
            'slug' => 'product-'.uniqid(),
            'tokeniko_sku' => $tokenikoSku,
            'tapsi_product_id' => $tapsiId,
            'price' => $price,
            'stock_quantity' => $physical,
            'hesabfa_physical_stock' => $physical,
            'hesabfa_reserved_stock' => $reserved,
            'hesabfa_manual_reserved' => 0,
        ]);
    }

    private function fakeTokeniko(array $prices, array &$tapsiRequests): void
    {
        $model = collect($prices)->map(fn (float $sellPrice, string $name) => [
            'Name' => $name,
            'SellPrice' => $sellPrice,
        ])->values()->all();

        Http::fake([
            '*apigateway.tokeniko.com/*' => Http::response(['Model' => $model], 200),
            '*vendorgw.tapsi.shop/*' => function (Request $request) use (&$tapsiRequests) {
                $tapsiRequests[] = $request;

                return Http::response(['success' => true], 200);
            },
        ]);
    }

    public function test_sync_updates_db_and_sends_all_products_to_tapsi(): void
    {
        $changed = $this->product('zioto-gold-bar-1gram-995', 'ZGB5-0001-0', 250_000_000, physical: 5, reserved: 1);
        $unchanged = $this->product('zioto-silver-bar-5gram', 'ZSB9-0005-0', 26_950_000, physical: 5, reserved: 0);

        $tapsiRequests = [];
        $this->fakeTokeniko([
            'zioto-gold-bar-1gram-995' => 300_000_000,
            'zioto-silver-bar-5gram' => 26_950_000,
        ], $tapsiRequests);

        $result = $this->service->sync();

        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $result['updated']);
        $this->assertSame(2, $result['tapsi_sent']);
        $this->assertTrue($result['tapsi_success']);

        $this->assertDatabaseHas('products', ['id' => $changed->id, 'price' => 300_000_000]);
        $this->assertDatabaseHas('products', ['id' => $unchanged->id, 'price' => 26_950_000]);

        $this->assertCount(1, $tapsiRequests);
        $payload = $tapsiRequests[0]->data()['products'];
        $this->assertCount(2, $payload);

        $changedPayload = collect($payload)->firstWhere('id', 'ZGB5-0001-0');
        $this->assertSame(306_000_000, $changedPayload['price']);
        $this->assertSame(2, $changedPayload['stock']);

        $unchangedPayload = collect($payload)->firstWhere('id', 'ZSB9-0005-0');
        $this->assertSame(27_489_000, $unchangedPayload['price']);
        $this->assertSame(3, $unchangedPayload['stock']);
    }

    public function test_sync_sends_products_to_tapsi_even_when_prices_unchanged(): void
    {
        $this->product('zioto-gold-bar-1gram-995', 'ZGB5-0001-0', 300_000_000, physical: 5, reserved: 1);

        $tapsiRequests = [];
        $this->fakeTokeniko(['zioto-gold-bar-1gram-995' => 300_000_000], $tapsiRequests);

        $result = $this->service->sync();

        $this->assertSame('success', $result['status']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame(1, $result['tapsi_sent']);
        $this->assertCount(1, $tapsiRequests);
        $this->assertSame(306_000_000, $tapsiRequests[0]->data()['products'][0]['price']);
    }

    public function test_sync_sends_zero_stock_for_all_products_when_emergency_active(): void
    {
        Setting::create([
            'key' => 'tapsi_emergency_status',
            'value' => 'closed',
            'type' => 'string',
            'category' => 'tapsi',
            'label' => 'Tapsi Emergency Status',
        ]);

        $product = $this->product('zioto-gold-bar-1gram-995', 'ZGB5-0001-0', 300_000_000, physical: 5, reserved: 1);

        $tapsiRequests = [];
        $this->fakeTokeniko(['zioto-gold-bar-1gram-995' => 300_000_000], $tapsiRequests);

        $result = $this->service->sync();

        $this->assertSame('success', $result['status']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame(1, $result['tapsi_sent']);
        $this->assertCount(1, $tapsiRequests);
        $this->assertSame(0, $tapsiRequests[0]->data()['products'][0]['stock']);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'price' => 300_000_000]);
    }

    public function test_sync_updates_products_sharing_the_same_tokeniko_sku(): void
    {
        $this->product('zioto-silver-bar-2.5gram', 'ZSB9-0002-5', 14_080_000);
        $giftPack = $this->product('zioto-silver-bar-2.5gram', 'ZSB9-0002-5-GK', 14_080_000);

        $tapsiRequests = [];
        $this->fakeTokeniko(['zioto-silver-bar-2.5gram' => 15_000_000], $tapsiRequests);

        $result = $this->service->sync();

        $this->assertSame(2, $result['updated']);
        $this->assertSame(2, $result['tapsi_sent']);
        $this->assertDatabaseHas('products', ['id' => $giftPack->id, 'price' => 15_000_000]);
    }

    public function test_sync_returns_failure_when_tokeniko_api_is_unavailable(): void
    {
        $this->product('zioto-gold-bar-1gram-995', 'ZGB5-0001-0', 300_000_000);

        Http::fake([
            '*apigateway.tokeniko.com/*' => Http::response([], 500),
        ]);

        $result = $this->service->sync();

        $this->assertSame('failure', $result['status']);
        $this->assertSame(0, $result['updated']);

        $tapsiCalls = Http::recorded()->filter(
            fn (array $pair) => str_contains($pair[0]->url(), 'vendorgw.tapsi.shop')
        );
        $this->assertCount(0, $tapsiCalls);
    }

    public function test_sync_skips_when_another_sync_holds_the_lock(): void
    {
        $product = $this->product('zioto-gold-bar-1gram-995', 'ZGB5-0001-0', 300_000_000);

        $lock = Cache::lock('tokeniko:direct-sync', 300);
        $lock->get();

        $tapsiRequests = [];
        $this->fakeTokeniko(['zioto-gold-bar-1gram-995' => 310_000_000], $tapsiRequests);

        $result = $this->service->sync();

        $this->assertSame('skipped', $result['status']);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'price' => 300_000_000]);
        $this->assertCount(0, $tapsiRequests);

        $lock->release();
    }

    public function test_command_refreshes_price_board_and_syncs_products(): void
    {
        $this->product('zioto-gold-bar-1gram-995', 'ZGB5-0001-0', 250_000_000);

        $tapsiRequests = [];

        Http::fake([
            '*apigateway.tokeniko.com/*' => Http::response([
                'Model' => [['Name' => 'zioto-gold-bar-1gram-995', 'SellPrice' => 300_000_000]],
            ], 200),
            '*tokeniko.com/*' => Http::response([
                ['name' => 'Gold', 'sellPrice' => 100_000_000],
            ], 200),
            '*vendorgw.tapsi.shop/*' => function (Request $request) use (&$tapsiRequests) {
                $tapsiRequests[] = $request;

                return Http::response(['success' => true], 200);
            },
        ]);

        $this->artisan('tokeniko:sync-direct')
            ->expectsOutputToContain('Updated 1 products in DB.')
            ->expectsOutputToContain('Sent 1 products to Tapsi Shop (success).')
            ->assertExitCode(0);

        $this->assertDatabaseHas('products', ['price' => 300_000_000]);
        $this->assertNotEmpty(Cache::get('priceboard:prices'));
        $this->assertIsString(Cache::get('priceboard:last_sync_at'));
        $this->assertNotNull(app(PriceBoardService::class)->getLastSyncAt());
        $this->assertCount(1, $tapsiRequests);
    }

    public function test_sync_tapsi_sends_only_products_whose_price_or_stock_changed(): void
    {
        $stockChanging = $this->product('zioto-gold-bar-1gram-995', 'ZGB5-0001-0', 300_000_000, physical: 5, reserved: 1);
        $this->product('zioto-silver-bar-5gram', 'ZSB9-0005-0', 26_950_000, physical: 5, reserved: 0);

        $tapsiRequests = [];
        $this->fakeTapsiOnly($tapsiRequests);

        $result = $this->service->syncTapsi();
        $this->assertSame(2, $result['tapsi_sent']);
        $this->assertTrue($result['tapsi_success']);
        $this->assertCount(1, $tapsiRequests);

        $result = $this->service->syncTapsi();
        $this->assertSame(0, $result['tapsi_sent']);
        $this->assertNull($result['tapsi_success']);
        $this->assertNull($result['tapsi_skipped']);
        $this->assertCount(1, $tapsiRequests);

        Product::where('id', $stockChanging->id)->update(['hesabfa_physical_stock' => 3]);

        $result = $this->service->syncTapsi();
        $this->assertSame(1, $result['tapsi_sent']);
        $this->assertCount(2, $tapsiRequests);

        $payload = $tapsiRequests[1]->data()['products'];
        $this->assertCount(1, $payload);
        $this->assertSame('ZGB5-0001-0', $payload[0]['id']);
        $this->assertSame(0, $payload[0]['stock']);
    }

    public function test_sync_tapsi_sends_new_product_without_tokeniko_sku(): void
    {
        $product = $this->product(null, 'ZGB5-100-3', 41_440_000, physical: 26, reserved: 0);

        $tapsiRequests = [];
        $this->fakeTapsiOnly($tapsiRequests);

        $result = $this->service->syncTapsi();

        $this->assertSame(1, $result['tapsi_sent']);
        $this->assertTrue($result['tapsi_success']);
        $this->assertCount(1, $tapsiRequests);
        $this->assertSame([
            'id' => 'ZGB5-100-3',
            'price' => 42_268_800,
            'specialprice' => 42_268_800,
            'stock' => 24,
        ], collect($tapsiRequests[0]->data()['products'][0])->only(['id', 'price', 'specialprice', 'stock'])->all());
        $this->assertSame(42_268_800, Cache::get('tapsi:last_pushed_payload')['products'][$product->id]['price']);
    }

    public function test_direct_sync_does_not_send_product_without_tokeniko_sku(): void
    {
        $this->product(null, 'ZGB5-100-3', 41_440_000, physical: 26, reserved: 0);

        $tapsiRequests = [];
        $this->fakeTokeniko(['zioto-gold-bar-1gram-995' => 300_000_000], $tapsiRequests);

        $result = $this->service->sync();

        $this->assertSame(0, $result['tapsi_sent']);
        $this->assertCount(0, $tapsiRequests);
    }

    public function test_sync_tapsi_pushes_zero_stock_when_emergency_closes(): void
    {
        $this->product('zioto-gold-bar-1gram-995', 'ZGB5-0001-0', 300_000_000, physical: 5, reserved: 1);

        $tapsiRequests = [];
        $this->fakeTapsiOnly($tapsiRequests);

        $this->service->syncTapsi();
        $this->assertCount(1, $tapsiRequests);
        $this->assertSame(2, $tapsiRequests[0]->data()['products'][0]['stock']);

        Setting::create([
            'key' => 'tapsi_emergency_status',
            'value' => 'closed',
            'type' => 'string',
            'category' => 'tapsi',
            'label' => 'Tapsi Emergency Status',
        ]);

        $result = $this->service->syncTapsi();

        $this->assertSame(1, $result['tapsi_sent']);
        $this->assertCount(2, $tapsiRequests);
        $this->assertSame(0, $tapsiRequests[1]->data()['products'][0]['stock']);
    }

    public function test_sync_tapsi_keeps_products_with_two_or_fewer_units_unavailable(): void
    {
        $this->product(null, 'STOCK-2', 10_000, physical: 2, reserved: 0);
        $this->product(null, 'STOCK-3', 10_000, physical: 3, reserved: 0);
        $this->product(null, 'STOCK-4', 10_000, physical: 4, reserved: 0);
        $this->product(null, 'STOCK-7', 10_000, physical: 7, reserved: 0);

        $tapsiRequests = [];
        $this->fakeTapsiOnly($tapsiRequests);

        $result = $this->service->syncTapsi();

        $this->assertSame(4, $result['tapsi_sent']);
        $payload = collect($tapsiRequests[0]->data()['products'])->keyBy('id');
        $this->assertSame(0, $payload['STOCK-2']['stock']);
        $this->assertSame(1, $payload['STOCK-3']['stock']);
        $this->assertSame(2, $payload['STOCK-4']['stock']);
        $this->assertSame(5, $payload['STOCK-7']['stock']);
    }

    public function test_sync_tapsi_skips_when_disabled(): void
    {
        config(['tapsi.enabled' => false]);

        $this->product('zioto-gold-bar-1gram-995', 'ZGB5-0001-0', 300_000_000);

        Http::fake();

        $result = $this->service->syncTapsi();

        $this->assertSame('disabled', $result['tapsi_skipped']);
        $this->assertSame(0, $result['tapsi_sent']);
        $this->assertNull($result['tapsi_success']);
        $this->assertSame(0, $this->recordedTapsiRequests());
    }

    public function test_sync_tapsi_skips_when_auth_token_is_missing(): void
    {
        config(['tapsi.auth_token' => '']);

        $this->product('zioto-gold-bar-1gram-995', 'ZGB5-0001-0', 300_000_000);

        Http::fake();

        $result = $this->service->syncTapsi();

        $this->assertSame('token_missing', $result['tapsi_skipped']);
        $this->assertSame(0, $result['tapsi_sent']);
        $this->assertNull($result['tapsi_success']);
        $this->assertSame(0, $this->recordedTapsiRequests());
    }

    private function fakeTapsiOnly(array &$tapsiRequests): void
    {
        Http::fake([
            '*vendorgw.tapsi.shop/*' => function (Request $request) use (&$tapsiRequests) {
                $tapsiRequests[] = $request;

                return Http::response(['success' => true], 200);
            },
        ]);
    }

    private function recordedTapsiRequests(): int
    {
        return Http::recorded()->filter(
            fn (array $pair) => str_contains($pair[0]->url(), 'vendorgw.tapsi.shop')
        )->count();
    }
}

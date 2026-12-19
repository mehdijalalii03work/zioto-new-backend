<?php

namespace Tests\Feature\Controllers;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Modules\Order\Models\Order;
use Tests\TestCase;

class TapsiWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array', 'serialize' => false]]);
        config(['tapsi.enabled' => true]);
        config(['tapsi.auth_token' => 'test-token-123']);
    }

    private function validPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'orderDetail' => [
                'orderId' => 999999999,
                'changeType' => 1,
                'createdOnTimestamp' => '2026-08-23T11:49:40.36241+03:30',
                'receiverFullName' => 'علی رضایی',
                'customerFullName' => 'علی رضایی',
                'latitude' => 35.77,
                'longitude' => 51.36,
                'deliveryAddress' => 'تهران، خیابان ولیعصر',
                'customerMobile' => '09121234567',
                'customerNationalCode' => '1234567890',
                'receiverMobile' => '09121234567',
                'orderNumber' => '405060999999',
                'customerFirstName' => 'علی',
                'customerLastName' => 'رضایی',
                'storeId' => 1507676090628616192,
            ],
            'items' => [
                [
                    'requestId' => 111111,
                    'orderItemId' => 222222,
                    'orderId' => 999999999,
                    'tapsiShopProductId' => 333333,
                    'productId' => 'ZGB5-0000-5',
                    'quantity' => -1,
                    'changeType' => 1,
                    'createdOnTimestamp' => '2026-08-23T11:49:40.36241+03:30',
                    'receiverFullName' => 'علی رضایی',
                    'customerFullName' => 'علی رضایی',
                    'latitude' => 35.77,
                    'longitude' => 51.36,
                    'deliveryAddress' => 'تهران، خیابان ولیعصر',
                    'finalPrice' => 100000000,
                    'originalPrice' => 100000000,
                    'customerMobile' => '09121234567',
                    'customerNationalCode' => '1234567890',
                    'receiverMobile' => '09121234567',
                    'cityName' => 'تهران',
                    'provinceName' => 'تهران',
                    'postalCode' => '1234567890',
                ],
            ],
        ], $overrides);
    }

    public function test_webhook_creates_order(): void
    {
        $this->postJson('/api/tapsi/webhook', $this->validPayload(), [
            'Tapsi-Shop-Hub-Authorization' => 'test-token-123',
        ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('orders', [
            'platform' => 'tapsi',
            'tapsi_order_id' => '999999999',
            'order_number' => '405060999999',
            'status' => 'pending',
            'payment_status' => 'paid',
            'total_amount' => 100000000,
        ]);
    }

    public function test_webhook_creates_user(): void
    {
        $this->postJson('/api/tapsi/webhook', $this->validPayload(), [
            'Tapsi-Shop-Hub-Authorization' => 'test-token-123',
        ])->assertOk();

        $this->assertDatabaseHas('users', [
            'phone' => '09121234567',
            'name' => 'علی رضایی',
            'first_name' => 'علی',
            'last_name' => 'رضایی',
            'national_code' => '1234567890',
            'platform' => 'tapsi',
        ]);
    }

    public function test_webhook_creates_order_items(): void
    {
        $this->postJson('/api/tapsi/webhook', $this->validPayload(), [
            'Tapsi-Shop-Hub-Authorization' => 'test-token-123',
        ])->assertOk();

        $order = Order::withoutTenantScope()->where('tapsi_order_id', '999999999')->first();
        $this->assertNotNull($order);
        $this->assertCount(1, $order->items);
        $this->assertEquals('ZGB5-0000-5', $order->items[0]->product_name);
        $this->assertEquals(1, $order->items[0]->quantity);
        $this->assertEquals(100000000, $order->items[0]->subtotal);
    }

    public function test_webhook_handles_duplicate(): void
    {
        $payload = $this->validPayload();
        $headers = ['Tapsi-Shop-Hub-Authorization' => 'test-token-123'];

        $this->postJson('/api/tapsi/webhook', $payload, $headers)->assertOk();
        $this->postJson('/api/tapsi/webhook', $payload, $headers)
            ->assertOk()
            ->assertJson(['message' => 'Duplicate']);

        $this->assertEquals(1, Order::withoutTenantScope()->where('tapsi_order_id', '999999999')->count());
    }

    public function test_webhook_rejects_invalid_token(): void
    {
        $this->postJson('/api/tapsi/webhook', $this->validPayload(), [
            'Tapsi-Shop-Hub-Authorization' => 'wrong-token',
        ])->assertStatus(401);

        $this->assertNull(Cache::store('redis')->get('dashboard:last_tapsi_webhook_at'));
    }

    public function test_webhook_accepts_valid_token(): void
    {
        $this->postJson('/api/tapsi/webhook', $this->validPayload(), [
            'Tapsi-Shop-Hub-Authorization' => 'test-token-123',
        ])->assertOk();

        $this->assertNotNull(Cache::store('redis')->get('dashboard:last_tapsi_webhook_at'));
    }

    public function test_documented_header_and_response_are_supported(): void
    {
        $this->postJson('/api/tapsi/webhook', $this->validPayload(), [
            'TapsiShop.Hub.Webhook-Authorization' => 'test-token-123',
        ])->assertOk()->assertJson(['succeed' => true]);
    }

    public function test_cancellation_reduces_existing_order_once(): void
    {
        $headers = ['TapsiShop.Hub.Webhook-Authorization' => 'test-token-123'];
        $this->postJson('/api/tapsi/webhook', $this->validPayload(), $headers)->assertOk();

        $cancellation = $this->validPayload();
        $cancellation['orderDetail']['changeType'] = 2;
        $cancellation['items'][0]['changeType'] = 2;
        $cancellation['items'][0]['quantity'] = 1;
        $cancellation['items'][0]['requestId'] = 111112;

        $this->postJson('/api/tapsi/webhook', $cancellation, $headers)->assertOk()->assertJson(['succeed' => true]);
        $this->postJson('/api/tapsi/webhook', $cancellation, $headers)->assertOk();

        $order = Order::withoutTenantScope()->where('tapsi_order_id', '999999999')->firstOrFail();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame(0, $order->items()->sum('quantity'));
    }

    public function test_webhook_ignores_non_create_event(): void
    {
        $payload = $this->validPayload();
        $payload['orderDetail']['changeType'] = 2;

        $this->postJson('/api/tapsi/webhook', $payload, [
            'Tapsi-Shop-Hub-Authorization' => 'test-token-123',
        ])->assertStatus(409)->assertJson(['succeed' => false]);

        $this->assertDatabaseMissing('orders', [
            'tapsi_order_id' => '999999999',
        ]);
    }

    public function test_webhook_stores_customer_info_in_notes(): void
    {
        $this->postJson('/api/tapsi/webhook', $this->validPayload(), [
            'Tapsi-Shop-Hub-Authorization' => 'test-token-123',
        ])->assertOk();

        $order = Order::withoutTenantScope()->where('tapsi_order_id', '999999999')->first();
        $notes = json_decode($order->notes, true);

        $this->assertEquals('علی رضایی', $notes['customer_name']);
        $this->assertEquals('علی', $notes['customer_first_name']);
        $this->assertEquals('رضایی', $notes['customer_last_name']);
        $this->assertEquals('09121234567', $notes['customer_phone']);
        $this->assertEquals('1234567890', $notes['customer_national_code']);
        $this->assertEquals('تهران', $notes['city']);
        $this->assertEquals('تهران', $notes['province']);
    }

    public function test_webhook_updates_customer_name_on_an_existing_synced_order(): void
    {
        $order = Order::factory()->create([
            'platform' => 'tapsi',
            'tapsi_order_id' => '999999999',
            'order_number' => '405060999999',
            'notes' => json_encode(['existing_note' => 'keep']),
        ]);

        $this->postJson('/api/tapsi/webhook', $this->validPayload(), [
            'Tapsi-Shop-Hub-Authorization' => 'test-token-123',
        ])->assertOk();

        $this->assertSame([
            'existing_note' => 'keep',
            'customer_name' => 'علی رضایی',
        ], json_decode($order->refresh()->notes, true));
    }

    public function test_webhook_completes_existing_tapsi_user_details_for_an_existing_order(): void
    {
        $user = User::factory()->create([
            'name' => 'علی',
            'first_name' => null,
            'last_name' => null,
            'phone' => '09121234567',
            'national_code' => null,
            'platform' => 'tapsi',
        ]);
        Order::factory()->create([
            'platform' => 'tapsi',
            'tapsi_order_id' => '999999999',
            'order_number' => '405060999999',
            'user_id' => $user->id,
        ]);

        $this->postJson('/api/tapsi/webhook', $this->validPayload(), [
            'Tapsi-Shop-Hub-Authorization' => 'test-token-123',
        ])->assertOk();

        $this->assertSame('علی رضایی', $user->refresh()->name);
        $this->assertSame('علی', $user->first_name);
        $this->assertSame('رضایی', $user->last_name);
        $this->assertSame('1234567890', $user->national_code);
    }

    public function test_webhook_returns_400_without_order_detail(): void
    {
        $this->postJson('/api/tapsi/webhook', ['items' => []], [
            'Tapsi-Shop-Hub-Authorization' => 'test-token-123',
        ])->assertStatus(400);
    }

    public function test_webhook_returns_503_when_disabled(): void
    {
        config(['tapsi.enabled' => false]);

        $this->postJson('/api/tapsi/webhook', $this->validPayload(), [
            'Tapsi-Shop-Hub-Authorization' => 'test-token-123',
        ])->assertStatus(503);
    }

    public function test_webhook_accepts_legacy_header_tapsishopauthorization(): void
    {
        $this->postJson('/api/tapsi/webhook', $this->validPayload(), [
            'tapsishopauthorization' => 'test-token-123',
        ])->assertOk();
    }

    public function test_webhook_accepts_legacy_header_tapsishop_hub_webhook_authorization(): void
    {
        $this->postJson('/api/tapsi/webhook', $this->validPayload(), [
            'tapsishop-hub-webhook-authorization' => 'test-token-123',
        ])->assertOk();
    }
}

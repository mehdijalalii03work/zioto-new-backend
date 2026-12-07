<?php

namespace Tests\Feature\Api;

use App\Models\OrderShipping;
use App\Models\ShippingMethod;
use App\Services\DigiExpressWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Order\Models\Order;
use Tests\TestCase;

class DigiExpressWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_rejects_an_invalid_shared_token(): void
    {
        config()->set('services.digiexpress.webhook_token', 'expected-secret');

        $response = $this->postJson('/api/digiexpress/webhook', [
            'shipment_status' => 'InTheRoadBeingDelivering',
            'progress_type' => 'PickedUp',
            'occurred_at' => '2026-11-10 12:00:00',
        ], ['X-DigiExpress-Token' => 'wrong-secret']);

        $response->assertUnauthorized();
        $this->assertDatabaseCount('digiexpress_webhook_events', 0);
    }

    public function test_webhook_persists_a_valid_event_once_even_when_delivered_twice(): void
    {
        config()->set('services.digiexpress.webhook_token', 'expected-secret');
        $payload = [
            'shipping_service_order_id' => 'remote-order-1',
            'shipping_service_shipment_id' => 'remote-shipment-1',
            'shipment_consignor_reference_id' => '21001',
            'occurred_at' => '2026-11-10 12:00:00',
            'shipment_status' => 'InTheRoadBeingDelivering',
            'parcel_status' => 'InTheRoadBeingDelivering',
            'progress_type' => 'PickedUp',
        ];

        $this->postJson('/api/digiexpress/webhook', $payload, [
            'X-DigiExpress-Token' => 'expected-secret',
        ])->assertOk();

        $this->postJson('/api/digiexpress/webhook', $payload, [
            'X-DigiExpress-Token' => 'expected-secret',
        ])->assertOk();

        $this->assertDatabaseCount('digiexpress_webhook_events', 1);
        $this->assertDatabaseHas('digiexpress_webhook_events', [
            'progress_type' => 'PickedUp',
            'shipment_consignor_reference_id' => '21001',
        ]);
    }

    public function test_webhook_accepts_provider_barcode_event_without_status(): void
    {
        config()->set('services.digiexpress.webhook_token', 'expected-secret');

        $payload = [
            'shipping_service_shipment_id' => 'remote-shipment-barcode',
            'shipping_service_parcel_id' => 'remote-parcel-barcode',
            'parcel_shipping_code' => 'TOKN000000000014830_1',
            'provider_barcode' => '051450526119896560003147',
            'progress_type' => 'LastMilestoneProviderBarcode',
            'occurred_at' => '2026-12-07 14:43:06',
        ];

        $this->postJson('/api/digiexpress/webhook', $payload, [
            'X-DigiExpress-Token' => 'expected-secret',
        ])->assertOk()->assertJson(['received' => true]);

        $this->assertDatabaseHas('digiexpress_webhook_events', [
            'progress_type' => 'LastMilestoneProviderBarcode',
            'parcel_shipping_code' => 'TOKN000000000014830_1',
        ]);
    }

    public function test_webhook_rejects_payload_without_status_or_shipment_identity(): void
    {
        config()->set('services.digiexpress.webhook_token', 'expected-secret');

        $this->postJson('/api/digiexpress/webhook', [
            'progress_type' => 'PickedUp',
        ], ['X-DigiExpress-Token' => 'expected-secret'])->assertUnprocessable();

        $this->assertDatabaseCount('digiexpress_webhook_events', 0);
    }

    public function test_final_shipment_delivery_is_mapped_and_can_reconcile_a_previously_processed_event(): void
    {
        config()->set('services.digiexpress.webhook_token', 'expected-secret');

        $shipping = OrderShipping::query()->create([
            'order_id' => Order::factory()->create()->id,
            'shipping_method_id' => ShippingMethod::query()->where('code', 'digiexpress_address')->firstOrFail()->id,
            'shipping_method_name' => 'ارسال به آدرس',
            'shipping_cost' => 0,
            'provider_shipment_id' => 'remote-shipment-1',
        ]);
        $payload = [
            'shipping_service_shipment_id' => 'remote-shipment-1',
            'occurred_at' => '2026-11-30 15:00:00',
            'shipment_status' => 'InTheRoadBeingDelivering',
            'parcel_status' => 'WasDeliveredToRecipient',
            'progress_type' => 'ParcelWasDeliveredToRecipient',
        ];
        $headers = ['X-DigiExpress-Token' => 'expected-secret'];

        $this->postJson('/api/digiexpress/webhook', $payload, $headers)->assertOk();
        $this->assertSame('in_transit', $shipping->refresh()->shipping_status);

        $payload['shipment_status'] = 'WasDeliveredToRecipient';
        $this->postJson('/api/digiexpress/webhook', $payload, $headers)->assertOk();
        $this->assertSame('delivered', $shipping->refresh()->shipping_status);
        $this->assertSame('2026-11-30 15:00:00', $shipping->delivered_at?->toDateTimeString());

        $shipping->update(['shipping_status' => 'processing', 'delivered_at' => null]);
        $this->postJson('/api/digiexpress/webhook', $payload, $headers)->assertOk();
        $this->assertSame('delivered', $shipping->refresh()->shipping_status);
        $this->assertSame('2026-11-30 15:00:00', $shipping->delivered_at?->toDateTimeString());
        $this->assertDatabaseCount('digiexpress_webhook_events', 2);

        $olderPayload = array_replace($payload, [
            'occurred_at' => '2026-11-30 14:00:00',
            'shipment_status' => 'InTheRoadBeingDelivering',
            'parcel_status' => 'InTheRoadBeingDelivering',
            'progress_type' => 'LastMileRideStart',
        ]);
        $this->postJson('/api/digiexpress/webhook', $olderPayload, $headers)->assertOk();

        $events = app(DigiExpressWebhookService::class)->recentEventsForOrder($shipping->order_id);

        $this->assertSame(
            ['WasDeliveredToRecipient', 'InTheRoadBeingDelivering', 'InTheRoadBeingDelivering'],
            $events->pluck('shipment_status')->all(),
        );
        $this->assertSame('LastMileRideStart', $events->last()->progress_type);
    }
}

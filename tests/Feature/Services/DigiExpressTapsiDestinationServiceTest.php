<?php

namespace Tests\Feature\Services;

use App\Models\DigiExpressCity;
use App\Models\OrderShipping;
use App\Models\ShippingMethod;
use App\Services\DigiExpressShipmentService;
use App\Services\DigiExpressTapsiDestinationService;
use App\Support\Platform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Modules\Order\Models\Order;
use Tests\TestCase;

class DigiExpressTapsiDestinationServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_registers_a_tapsi_shipment_with_manual_destination_and_package(): void
    {
        config()->set('services.digiexpress.base_url', 'https://api-demo.digiexpress.ir');
        config()->set('services.digiexpress.username', 'merchant-user');
        config()->set('services.digiexpress.password', 'merchant-password');
        foreach (['weight_grams', 'length_cm', 'width_cm', 'height_cm'] as $field) {
            config()->set('services.digiexpress.parcel_'.$field, null);
        }
        Http::preventStrayRequests();
        Http::fake([
            'api-demo.digiexpress.ir/api/customers/auth/login' => Http::response(['data' => ['access_token' => 'token']]),
            'api-demo.digiexpress.ir/api/v2/shipments' => Http::response(['data' => ['shipment_id' => 'shipment-1']]),
        ]);
        DigiExpressCity::query()->create(['external_id' => '101', 'name' => 'تهران', 'state_id' => '1', 'state_name' => 'تهران']);
        $snapshot = ['city' => 'نامشخص', 'province' => 'تهران', 'address' => 'نشانی اصلی', 'full_name' => 'سارا احمدی', 'phone' => '09120000000', 'postal_code' => '1234567890'];
        $order = Order::factory()->create(['platform' => Platform::TAPSI, 'payment_status' => 'paid', 'user_address_id' => null, 'shipping_address_snapshot' => json_encode($snapshot)]);
        $method = ShippingMethod::query()->where('code', 'digiexpress_address')->firstOrFail();
        OrderShipping::query()->create(['order_id' => $order->id, 'shipping_method_id' => $method->id, 'shipping_method_name' => 'ارسال', 'shipping_cost' => 100000]);

        $shipping = app(DigiExpressShipmentService::class)->register($order, [
            'digi_state_id' => '1',
            'digi_city_id' => '101',
            'address_line' => 'نشانی اصلاح‌شده',
            'weight_grams' => 750,
            'dimensions_cm' => [30, 20, 10],
        ], manual: true);

        $this->assertSame('shipment-1', $shipping->provider_shipment_id);
        $this->assertSame($snapshot, json_decode($order->fresh()->shipping_address_snapshot, true));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api-demo.digiexpress.ir/api/v2/shipments'
            && $request['destination_address']['city_id'] === '101'
            && $request['destination_address']['full_address'] === 'نشانی اصلاح‌شده'
            && $request['max_shipment_capacity_estimation_for_pre_reservation']['parcels_total_estimated_weight_grams'] === 750);
    }

    public function test_it_matches_normalized_city_and_province_and_uses_snapshot(): void
    {
        $city = DigiExpressCity::query()->create(['external_id' => '101', 'name' => 'تهران', 'state_id' => '1', 'state_name' => 'تهران']);
        $order = Order::factory()->create([
            'platform' => Platform::TAPSI,
            'shipping_address_snapshot' => json_encode(['city' => 'تهران', 'province' => 'تهران', 'address' => 'خیابان اول', 'full_name' => 'سارا احمدی', 'phone' => '09120000000']),
        ]);

        $service = app(DigiExpressTapsiDestinationService::class);

        $this->assertSame($city->external_id, $service->matchingCity($order)?->external_id);
        $this->assertSame('خیابان اول', $service->resolve($order, [])->address_line);
    }

    public function test_it_requires_manual_selection_for_ambiguous_or_missing_province(): void
    {
        DigiExpressCity::query()->create(['external_id' => '101', 'name' => 'شهر', 'state_id' => '1', 'state_name' => 'استان']);
        DigiExpressCity::query()->create(['external_id' => '102', 'name' => 'شهر', 'state_id' => '1', 'state_name' => 'استان']);
        $order = Order::factory()->create([
            'platform' => Platform::TAPSI,
            'shipping_address_snapshot' => json_encode(['city' => 'شهر', 'province' => 'استان', 'address' => 'نشانی', 'full_name' => 'سارا احمدی', 'phone' => '09120000000']),
        ]);

        $service = app(DigiExpressTapsiDestinationService::class);

        $this->assertNull($service->matchingCity($order));
        $destination = $service->resolve($order, ['digi_state_id' => '1', 'digi_city_id' => '102', 'address_line' => 'نشانی اصلاح‌شده']);
        $this->assertSame('102', $destination->digi_city_id);
        $this->assertSame('نشانی اصلاح‌شده', $destination->address_line);
        $this->assertSame('نشانی', json_decode($order->fresh()->shipping_address_snapshot, true)['address']);
    }

    public function test_it_rejects_a_city_from_another_province(): void
    {
        DigiExpressCity::query()->create(['external_id' => '101', 'name' => 'تهران', 'state_id' => '1', 'state_name' => 'تهران']);
        $order = Order::factory()->create(['platform' => Platform::TAPSI]);

        $this->expectException(ValidationException::class);
        app(DigiExpressTapsiDestinationService::class)->resolve($order, ['digi_state_id' => '2', 'digi_city_id' => '101']);
    }
}

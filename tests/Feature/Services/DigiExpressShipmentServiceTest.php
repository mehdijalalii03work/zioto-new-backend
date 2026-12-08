<?php

namespace Tests\Feature\Services;

use App\Models\DigiExpressCity;
use App\Models\DigiExpressCityMapping;
use App\Models\OrderNote;
use App\Models\OrderShipping;
use App\Models\ShippingMethod;
use App\Models\UserAddress;
use App\Services\DigiExpressShipmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Modules\Order\Models\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DigiExpressShipmentServiceTest extends TestCase
{
    use RefreshDatabase;

    public static function parcelConfigurations(): array
    {
        return [
            'unset' => [null, null, false, null, null],
            'partial' => ['300', null, false, '12', null],
            'invalid' => ['300', '4.5', false, null, null],
            'complete' => ['300', '4', true, '12', '3'],
            'complete with gold packet' => ['300', '4', true, '12', '3', 'packet', 'gold'],
        ];
    }

    #[DataProvider('parcelConfigurations')]
    public function test_it_registers_once_using_the_configured_parcel_or_estimated_capacity(?string $weight, ?string $height, bool $specified, ?string $plate, ?string $unit, ?string $packaging = null, ?string $characteristic = null): void
    {
        config()->set('services.digiexpress.base_url', 'https://api-demo.digiexpress.ir');
        config()->set('services.digiexpress.username', 'merchant-user');
        config()->set('services.digiexpress.password', 'merchant-password');
        config()->set('services.digiexpress.origin_city_id', '10');
        config()->set('services.digiexpress.origin_address', 'تهران');
        config()->set('services.digiexpress.parcel_weight_grams', $weight);
        config()->set('services.digiexpress.parcel_length_cm', $weight === null ? null : '6');
        config()->set('services.digiexpress.parcel_width_cm', $weight === null ? null : '4');
        config()->set('services.digiexpress.parcel_height_cm', $height);
        config()->set('services.digiexpress.parcel_packaging_type', $packaging);
        config()->set('services.digiexpress.parcel_characteristic', $characteristic);
        Http::preventStrayRequests();
        Http::fake([
            'api-demo.digiexpress.ir/api/customers/auth/login' => Http::response(['data' => ['access_token' => 'token']]),
            'api-demo.digiexpress.ir/api/v2/shipments' => Http::response(['data' => ['shipment_id' => 'shipment-1', 'shipment_code' => 'S-1', 'parcel_summaries' => $specified ? [['parcel_id' => 'parcel-1', 'parcel_code' => 'P-1']] : []]]),
        ]);

        $method = ShippingMethod::query()->where('code', 'digiexpress_address')->firstOrFail();
        $order = Order::factory()->create(['payment_status' => 'paid']);
        $address = UserAddress::factory()->create([
            'user_id' => $order->user_id,
            'district' => 'چیتگر',
            'address_line' => 'خیابان نمونه',
            'plate' => $plate,
            'unit' => $unit,
            'postal_code' => '1234567890',
        ]);
        $order->update(['user_address_id' => $address->id]);
        DigiExpressCity::query()->create(['external_id' => '119', 'name' => 'یزد', 'state_name' => 'یزد']);
        DigiExpressCityMapping::query()->create([
            'city_id' => $address->city_id,
            'digiexpress_city_id' => '119',
            'is_verified' => true,
            'is_destination_enabled' => true,
        ]);
        $shipping = OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $method->id,
            'shipping_method_name' => 'ارسال به آدرس',
            'shipping_cost' => 100000,
        ]);

        $this->freezeSecond();

        $registered = app(DigiExpressShipmentService::class)->register($order, [
            'weight_grams' => 750,
            'dimensions_cm' => [30, 20, 10],
        ]);
        app(DigiExpressShipmentService::class)->register($order);

        $this->assertSame('shipment-1', $registered->provider_shipment_id);
        $this->assertSame(str_pad((string) $order->id, 15, '0', STR_PAD_LEFT), $registered->provider_reference_id);
        $this->assertDatabaseHas('order_shippings', ['id' => $shipping->id, 'shipping_status' => 'processing']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api-demo.digiexpress.ir/api/v2/shipments'
            && $request['consignor_unique_reference_id'] === str_pad((string) $order->id, 15, '0', STR_PAD_LEFT)
            && $request['cargo_ready_date_time'] === now()->format('Y-m-d H:i:s')
            && $request['destination_address']['full_address'] === 'چیتگر، خیابان نمونه'
            && $request['destination_address']['city_id'] === '119'
            && $request['destination_address']['building_number'] === $plate
            && $request['destination_address']['unit'] === $unit
            && $request['destination_address']['postal_code'] === '1234567890'
            && ($specified
                ? ! isset($request['max_shipment_capacity_estimation_for_pre_reservation'])
                    && data_get($request->data(), 'parcels.0.weight_grams') === '300'
                    && data_get($request->data(), 'parcels.0.dimensionsInCMs') === ['6', '4', '4']
                    && data_get($request->data(), 'parcels.0.packaging_type') === ($packaging ?? 'box')
                    && data_get($request->data(), 'parcels.0.characteristics') === [$characteristic ?? 'normal']
                : ! isset($request['parcels'])
                    && data_get($request->data(), 'max_shipment_capacity_estimation_for_pre_reservation.parcels_total_estimated_weight_grams') === 750));
        if ($specified) {
            $this->assertDatabaseHas('digiexpress_parcels', [
                'order_shipping_id' => $shipping->id,
                'provider_parcel_id' => 'parcel-1',
                'parcel_code' => 'P-1',
                'weight_grams' => 300,
            ]);
            $this->assertNull($registered->estimated_capacity_dimensions_cm);
        }
        Http::assertSentCount(2);
    }

    public function test_it_records_cancellation_and_reregisters_with_a_new_numeric_reference(): void
    {
        config()->set('services.digiexpress.base_url', 'https://demo-digiexpress.digikala.com');
        config()->set('services.digiexpress.username', 'merchant-user');
        config()->set('services.digiexpress.password', 'merchant-password');
        config()->set('services.digiexpress.origin_city_id', '10');
        config()->set('services.digiexpress.origin_address', 'تهران');
        Cache::flush();
        Http::preventStrayRequests();

        $newReference = null;
        Http::fake([
            'demo-digiexpress.digikala.com/api/customers/auth/login' => Http::response(['data' => ['access_token' => 'token']]),
            'demo-digiexpress.digikala.com/api/v2/shipments/old-shipment/status/cancel' => Http::response('', 200),
            'demo-digiexpress.digikala.com/api/v2/shipments' => function (Request $request) use (&$newReference) {
                $newReference = $request['consignor_unique_reference_id'];

                return Http::response(['data' => ['shipment_id' => 'new-shipment', 'shipment_code' => 'S-2']]);
            },
        ]);

        $method = ShippingMethod::query()->where('code', 'digiexpress_address')->firstOrFail();
        $order = Order::factory()->create(['payment_status' => 'paid']);
        $address = UserAddress::factory()->create(['user_id' => $order->user_id]);
        $order->update(['user_address_id' => $address->id]);
        DigiExpressCity::query()->create(['external_id' => '119', 'name' => 'یزد', 'state_name' => 'یزد']);
        DigiExpressCityMapping::query()->create([
            'city_id' => $address->city_id,
            'digiexpress_city_id' => '119',
            'is_verified' => true,
            'is_destination_enabled' => false,
        ]);
        $shipping = OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $method->id,
            'shipping_method_name' => 'ارسال به آدرس',
            'shipping_cost' => 100000,
            'provider_shipment_id' => 'old-shipment',
            'provider_reference_id' => '000000000000001',
            'shipping_status' => 'processing',
        ]);

        $shipmentService = app(DigiExpressShipmentService::class);
        $shipmentService->cancel($shipping);

        $this->assertDatabaseHas('order_notes', [
            'order_id' => $order->id,
            'type' => 'digiexpress_shipment_cancelled',
            'is_customer_note' => false,
        ]);
        $this->assertStringContainsString('old-shipment', (string) OrderNote::query()->where('order_id', $order->id)->value('note'));
        $this->assertSame('cancelled', $shipping->fresh()->shipping_status);

        $registered = $shipmentService->register($order, [
            'weight_grams' => 300,
            'dimensions_cm' => [6, 4, 4],
        ], manual: true);

        $this->assertSame('new-shipment', $registered->provider_shipment_id);
        $this->assertSame('processing', $registered->shipping_status);
        $this->assertNotSame('000000000000001', $newReference);
        $this->assertMatchesRegularExpression('/^\d{5,15}$/', (string) $newReference);
        $this->assertStringContainsString('old-shipment', (string) OrderNote::query()->where('order_id', $order->id)->value('note'));
    }

    public function test_it_does_not_record_cancellation_when_digiexpress_rejects_it(): void
    {
        config()->set('services.digiexpress.base_url', 'https://demo-digiexpress.digikala.com');
        config()->set('services.digiexpress.username', 'merchant-user');
        config()->set('services.digiexpress.password', 'merchant-password');
        Cache::flush();
        Http::preventStrayRequests();
        Http::fake([
            'demo-digiexpress.digikala.com/api/customers/auth/login' => Http::response(['data' => ['access_token' => 'token']]),
            'demo-digiexpress.digikala.com/api/v2/shipments/shipment-1/status/cancel' => Http::response(['message' => 'rejected'], 400),
        ]);

        $order = Order::factory()->create();
        $method = ShippingMethod::query()->where('code', 'digiexpress_address')->firstOrFail();
        $shipping = OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $method->id,
            'shipping_method_name' => 'ارسال به آدرس',
            'shipping_cost' => 100000,
            'provider_shipment_id' => 'shipment-1',
            'provider_reference_id' => '000000000000001',
            'shipping_status' => 'processing',
        ]);

        try {
            app(DigiExpressShipmentService::class)->cancel($shipping);
            $this->fail('Expected the provider rejection to be thrown.');
        } catch (RequestException) {
            $this->assertSame('processing', $shipping->fresh()->shipping_status);
            $this->assertDatabaseCount('order_notes', 0);
        }
    }

    public function test_it_rejects_adding_parcels_to_a_cancelled_shipment(): void
    {
        $order = Order::factory()->create();
        $method = ShippingMethod::query()->where('code', 'digiexpress_address')->firstOrFail();
        $shipping = OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $method->id,
            'shipping_method_name' => 'ارسال به آدرس',
            'shipping_cost' => 100000,
            'provider_shipment_id' => 'shipment-1',
            'shipping_status' => 'cancelled',
        ]);

        $this->expectException(ValidationException::class);

        app(DigiExpressShipmentService::class)->addPreparedParcels($shipping, []);
    }
}

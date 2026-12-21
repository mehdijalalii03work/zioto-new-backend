<?php

namespace Tests\Feature;

use App\Jobs\SyncRahkaranInvoice;
use App\Models\City;
use App\Models\OrderShipping;
use App\Models\Province;
use App\Models\RahkaranSerial;
use App\Models\Setting;
use App\Models\UserAddress;
use App\Services\RahkaranInvoiceService;
use App\Services\RahkaranService;
use App\Services\TapsiOrderProjector;
use App\Support\Platform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Modules\Order\Models\Order;
use Modules\Product\Models\Product;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RahkaranInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private function enableInvoicing(): void
    {
        Setting::create(['key' => 'send_invoices_to_rahkaran', 'value' => 'true', 'type' => 'boolean', 'category' => 'accounting', 'label' => 'Rahkaran']);
    }

    private function order(array $attributes = [], array $metals = ['gold', 'silver']): Order
    {
        $order = Order::factory()->create(['status' => 'confirmed', 'payment_status' => 'paid', 'rahkaran_customer_id' => 1, 'total_amount' => count($metals) * 100, 'discount_amount' => 0, ...$attributes]);

        foreach ($metals as $metal) {
            $product = Product::create(['name' => $metal, 'slug' => $metal, 'metal_type' => $metal, 'price' => 100, 'rahkaran_part_ref' => 12, 'rahkaran_unit_ref' => 6]);
            $order->items()->create(['product_id' => $product->id, 'product_name' => $metal, 'product_price' => 100, 'quantity' => 1, 'subtotal' => 100]);
        }

        return $order;
    }

    #[DataProvider('orderNoteOnlyRahkaranErrors')]
    public function test_order_note_only_rahkaran_errors_are_not_logged_or_retried(string $message): void
    {
        $order = Order::factory()->create();
        $invoices = $this->mock(RahkaranInvoiceService::class);
        $invoices->shouldReceive('syncOrder')->once()->withArgs(fn (Order $syncedOrder): bool => $syncedOrder->is($order))
            ->andReturn(['success' => false, 'message' => $message]);
        Log::shouldReceive('error')->never();

        app(SyncRahkaranInvoice::class, ['orderId' => $order->id])->handle($invoices);
    }

    public static function orderNoteOnlyRahkaranErrors(): array
    {
        return [
            'missing national code' => ['کد ملی مشتری برای یافتن حساب راهکاران موجود نیست.'],
            'customer is not linked to sales office' => ['مشتری با مرکز فروش انتخاب شده مرتبط نیست.'],
        ];
    }

    public function test_other_rahkaran_errors_are_logged_without_queue_retry(): void
    {
        $order = Order::factory()->create();
        $message = 'راهکاران موقتاً در دسترس نیست';
        $invoices = $this->mock(RahkaranInvoiceService::class);
        $invoices->shouldReceive('syncOrder')->once()->withArgs(fn (Order $syncedOrder): bool => $syncedOrder->is($order))
            ->andReturn(['success' => false, 'message' => $message]);
        Log::shouldReceive('error')->once()->with('Rahkaran invoice sync failed', [
            'order_id' => $order->id,
            'message' => $message,
        ]);
        app(SyncRahkaranInvoice::class, ['orderId' => $order->id])->handle($invoices);
    }

    public static function routes(): array
    {
        return [
            'ordinary gold' => [[], 'digipay', 'failed', ['gold'], [6], '1'],
            'paid Digipay' => [[], 'digipay', 'paid', ['gold', 'silver'], [29, 30], '1'],
            'paid Smartis' => [[], 'smartis', 'paid', ['gold', 'silver'], [38, 39], '1'],
            'failed Smartis' => [[], 'smartis', 'failed', ['gold'], [6], '1'],
            'paid wallet' => [[], 'wallet', 'paid', ['gold', 'silver'], [5, 6], '2'],
            'failed wallet' => [[], 'wallet', 'failed', ['gold'], [6], '1'],
            'Tapsi takes precedence' => [['tapsi_order_id' => 'T-1', 'status' => 'completed', 'discount_amount' => 10], 'wallet', 'paid', ['gold', 'silver'], [31, 32], '1'],
        ];
    }

    #[DataProvider('routes')]
    public function test_order_is_split_by_sales_channel_and_metal(array $attributes, string $gatewayName, string $paymentStatus, array $metals, array $areas, string $salesType): void
    {
        $this->enableInvoicing();
        $order = $this->order($attributes, $metals);
        $order->payments()->create(['transaction_id' => 'test-digipay', 'gateway' => $gatewayName, 'status' => $paymentStatus, 'amount' => 200]);
        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        foreach ($areas as $area) {
            $gateway->shouldReceive('placeInvoice')->once()->withArgs(fn (array $invoice): bool => $invoice['salesAreaId'] === (string) $area
                && $invoice['items'][0]['description'] === (in_array($area, [5, 30, 32, 38], true) ? 'silver' : 'gold')
                && count($invoice['items']) === 1 && $invoice['items'][0]['salesAreaId'] === (string) $area
                && $invoice['netPrice'] === '100' && $invoice['salesTypeId'] === $salesType)->andReturn(1000 + $area);
        }

        $result = app(RahkaranInvoiceService::class)->syncOrder($order);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame($areas, $order->rahkaranInvoices()->orderBy('sales_area_id')->pluck('sales_area_id')->all());
    }

    public function test_multi_item_invoice_uses_distinct_temporary_item_ids(): void
    {
        $this->enableInvoicing();
        $order = $this->order([], ['silver']);
        $secondItem = $order->items()->firstOrFail()->replicate();
        $order->items()->save($secondItem);

        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        $gateway->shouldReceive('placeInvoice')->once()
            ->withArgs(fn (array $payload): bool => array_column($payload['items'], 'id') === ['-1', '-2'])
            ->andReturn(105);

        $result = app(RahkaranInvoiceService::class)->syncOrder($order);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(['-1', '-2'], array_column($order->rahkaranInvoices()->sole()->payload['items'], 'id'));
    }

    public function test_invoice_date_uses_order_creation_time(): void
    {
        $this->enableInvoicing();
        $orderDate = Carbon::parse('2024-05-15 09:30:00', config('app.timezone'));
        $this->travelTo(Carbon::parse('2025-01-01 12:00:00', config('app.timezone')));
        $order = $this->order(['created_at' => $orderDate], ['gold']);
        $expectedDate = '/Date('.$orderDate->getTimestampMs().$orderDate->format('O').')/';

        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        $gateway->shouldReceive('placeInvoice')->once()
            ->withArgs(fn (array $invoice): bool => $invoice['date'] === $expectedDate)
            ->andReturn(105);

        $result = app(RahkaranInvoiceService::class)->syncOrder($order);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame($expectedDate, $order->rahkaranInvoices()->sole()->payload['date']);
        $this->travelBack();
    }

    public function test_silver_invoice_excludes_tax_already_included_in_the_order_price(): void
    {
        $this->enableInvoicing();
        $order = $this->order();
        $order->items()->where('product_name', 'silver')->firstOrFail()->update([
            'product_price' => 118720000,
            'quantity' => 2,
            'subtotal' => 237440000,
            'taxes' => [['scope' => 'total', 'rate' => 10, 'amount' => 10792727]],
        ]);

        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        $gateway->shouldReceive('placeInvoice')->once()
            ->withArgs(fn (array $payload): bool => $payload['salesAreaId'] === '5'
                && $payload['items'][0]['fee'] === '107927273'
                && $payload['items'][0]['price'] === '215854546'
                && $payload['items'][0]['netPrice'] === '215854546'
                && $payload['price'] === '215854546'
                && $payload['netPrice'] === '215854546')
            ->andReturn(105);
        $gateway->shouldReceive('placeInvoice')->once()
            ->withArgs(fn (array $payload): bool => $payload['salesAreaId'] === '6' && $payload['price'] === '100')
            ->andReturn(106);

        $result = app(RahkaranInvoiceService::class)->syncOrder($order);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame('237440000', $order->items()->where('product_name', 'silver')->firstOrFail()->subtotal);
    }

    #[DataProvider('addressRegions')]
    public function test_address_uses_city_mapping_before_default(?int $cityRef, ?int $defaultRef, ?int $expectedRef): void
    {
        $this->enableInvoicing();
        $province = Province::factory()->create(['name' => 'آذربایجان شرقی']);
        $city = City::factory()->for($province)->create(['name' => 'تبریز']);
        $address = UserAddress::factory()->for($province)->for($city)->create();
        $order = $this->order(['user_address_id' => $address->id], ['gold']);
        config([
            'rahkaran.regional_division_refs' => $cityRef === null ? [] : [$city->id => $cityRef],
            'rahkaran.default_regional_division_ref' => $defaultRef,
        ]);

        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        $lookup = $gateway->shouldReceive('findShippingAddressId')
            ->with(1, $address->full_address, (string) $address->postal_code);
        if ($expectedRef === null) {
            $lookup->once()->andReturnNull();
            $gateway->shouldNotReceive('createCustomerAddress');
            $gateway->shouldNotReceive('placeInvoice');
        } else {
            $lookup->twice()->andReturn(null, 123);
            $gateway->shouldReceive('createCustomerAddress')->once()
                ->withArgs(fn (int $customerId, array $data): bool => $customerId === 1
                    && $data['regional_division_ref'] === $expectedRef
                    && str_starts_with($data['details'], 'آذربایجان شرقی، تبریز، '))
                ->andReturn(509135);
            $gateway->shouldReceive('placeInvoice')->once()
                ->withArgs(fn (array $payload): bool => $payload['addressId'] === '123')
                ->andReturn(106);
        }

        $result = app(RahkaranInvoiceService::class)->syncOrder($order);
        $this->assertSame($expectedRef !== null, $result['success'], $result['message']);
    }

    public static function addressRegions(): array
    {
        return [
            'default' => [null, 41588, 41588],
            'city mapping has priority' => [25, 41588, 25],
            'no configured region' => [null, null, null],
        ];
    }

    public function test_retry_only_sends_the_rejected_invoice_and_keeps_the_original_payload(): void
    {
        $this->enableInvoicing();
        $order = $this->order();
        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        $gateway->shouldReceive('placeInvoice')->once()->withArgs(fn ($payload) => $payload['salesAreaId'] === '5')->andReturn(105);
        $gold = fn ($payload) => $payload['salesAreaId'] === '6' && $payload['netPrice'] === '100';
        $gateway->shouldReceive('placeInvoice')->once()->withArgs($gold)
            ->andThrow(new RequestException(new Response(new \GuzzleHttp\Psr7\Response(422))));
        $gateway->shouldReceive('placeInvoice')->once()->withArgs($gold)->andReturn(106);

        $service = app(RahkaranInvoiceService::class);
        $this->assertFalse($service->syncOrder($order)['success']);
        $this->assertDatabaseHas('rahkaran_invoices', ['sales_area_id' => 5, 'remote_id' => 105]);
        $order->items()->update(['subtotal' => 500]);
        $this->assertTrue($service->syncOrder($order)['success']);
        $this->assertSame('success', $order->refresh()->rahkaran_sync_status);
    }

    public function test_retry_after_serial_rejection_uses_the_existing_invoice_and_group_row(): void
    {
        $this->enableInvoicing();
        config(['rahkaran.tracking_factor_ref' => 9]);
        $order = $this->order();
        $silver = $order->items()->where('product_name', 'silver')->firstOrFail();
        RahkaranSerial::create([
            'product_id' => $silver->product_id,
            'order_item_id' => $silver->id,
            'serial' => 'silver-serial',
            'status' => 'reserved',
        ]);
        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        $gateway->shouldReceive('placeInvoice')->once()->withArgs(fn ($payload) => $payload['salesAreaId'] === '5')->andReturn(105);
        $gateway->shouldReceive('placeInvoice')->once()->withArgs(fn ($payload) => $payload['salesAreaId'] === '6')->andReturn(106);
        $factors = fn (int $id, array $factors): bool => $id === 105
            && count($factors) === 1
            && $factors[0]['_MasterRef'] === 105
            && $factors[0]['Radif'] === 1
            && $factors[0]['AmelKontrolMojodi'] === 'silver-serial';
        $gateway->shouldReceive('addInvoiceTrackingFactors')->once()->withArgs($factors)
            ->andThrow(new RequestException(new Response(new \GuzzleHttp\Psr7\Response(422))));
        $gateway->shouldReceive('addInvoiceTrackingFactors')->once()->withArgs($factors)->andReturnNull();

        $service = app(RahkaranInvoiceService::class);
        $this->assertFalse($service->syncOrder($order)['success']);
        $this->assertDatabaseHas('rahkaran_invoices', ['sales_area_id' => 5, 'remote_id' => 105, 'serial_status' => 'failed']);
        $this->assertTrue($service->syncOrder($order)['success']);
    }

    public function test_ambiguous_submission_requires_force_before_retry(): void
    {
        $this->enableInvoicing();
        $order = $this->order();
        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        $payloadMatches = fn (array $payload): bool => $payload['salesAreaId'] === '5';
        $gateway->shouldReceive('placeInvoice')->once()->withArgs($payloadMatches)->andThrow(new ConnectionException('Connection lost'));
        $gateway->shouldReceive('placeInvoice')->once()->withArgs($payloadMatches)->andReturn(105);
        $gateway->shouldReceive('placeInvoice')->once()
            ->withArgs(fn (array $payload): bool => $payload['salesAreaId'] === '6')
            ->andReturn(106);

        $service = app(RahkaranInvoiceService::class);
        $firstResult = $service->syncOrder($order);
        $retryResult = $service->syncOrder($order);
        $this->assertFalse($firstResult['success']);
        $this->assertFalse($retryResult['success']);
        $this->assertStringContainsString('پاسخ راهکاران دریافت نشد', $firstResult['message']);
        $this->assertSame($firstResult['message'], $retryResult['message']);
        $forcedResult = $service->syncOrder($order, force: true);
        $this->assertTrue($forcedResult['success'], $forcedResult['message']);
        $this->assertTrue($service->syncOrder($order, force: true)['success']);
        $this->assertDatabaseHas('rahkaran_invoices', ['order_id' => $order->id, 'sales_area_id' => 5, 'status' => 'success', 'remote_id' => 105]);
    }

    #[DataProvider('rahkaranHttpErrors')]
    public function test_rahkaran_http_error_is_summarized_in_the_order_error(string $remoteError, string $expectedError): void
    {
        $this->enableInvoicing();
        $order = $this->order();
        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        $gateway->shouldReceive('placeInvoice')->once()
            ->withArgs(fn (array $payload): bool => $payload['salesAreaId'] === '5')
            ->andThrow(new RequestException(new Response(new \GuzzleHttp\Psr7\Response(500, [], $remoteError))));

        $service = app(RahkaranInvoiceService::class);
        $firstResult = $service->syncOrder($order);
        $retryResult = $service->syncOrder($order);

        $this->assertFalse($firstResult['success']);
        $this->assertSame($expectedError, $firstResult['message']);
        $this->assertSame($expectedError, $retryResult['message']);
        $this->assertSame($expectedError, $order->refresh()->rahkaran_sync_error);
        $this->assertDatabaseHas('rahkaran_invoices', [
            'order_id' => $order->id,
            'sales_area_id' => 5,
            'status' => 'reconciliation',
            'last_error' => $expectedError,
        ]);
    }

    public static function rahkaranHttpErrors(): array
    {
        $message = "SystemGroup.Framework.Exceptions.SgException: آدرس مشتری نامعتبر است\r\n   at SystemGroup.Sales.SalesDocument.ServiceHelper.InitializeSalesDocument";

        return [
            'plain text' => [$message, 'آدرس مشتری نامعتبر است'],
            'nested JSON' => [json_encode(['error' => ['message' => $message]], JSON_THROW_ON_ERROR), 'آدرس مشتری نامعتبر است'],
            'empty response' => ['', 'راهکاران برای حوزه 5 پاسخ HTTP 500 بدون پیام خطا برگرداند. نتیجه ثبت نامشخص است.'],
        ];
    }

    public function test_forced_retry_replaces_a_rejected_customer_address_in_pending_invoice_payloads(): void
    {
        $this->enableInvoicing();
        $province = Province::factory()->create(['name' => 'آذربایجان شرقی']);
        $city = City::factory()->for($province)->create(['name' => 'تبریز']);
        $address = UserAddress::factory()->for($province)->for($city)->create(['rahkaran_address_id' => 509134]);
        $order = $this->order(['user_address_id' => $address->id], ['gold']);
        config(['rahkaran.default_regional_division_ref' => 41588]);

        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        $gateway->shouldReceive('findShippingAddressId')->twice()
            ->with(1, $address->full_address, (string) $address->postal_code)
            ->andReturn(2004807, 2004808);
        $gateway->shouldNotReceive('createCustomerAddress');
        $gateway->shouldReceive('placeInvoice')->once()
            ->withArgs(fn (array $payload): bool => $payload['addressId'] === '2004807')
            ->andThrow(new RequestException(new Response(new \GuzzleHttp\Psr7\Response(500, [], 'SystemGroup.Framework.Exceptions.SgException: آدرس مشتری نامعتبر است'))));
        $gateway->shouldReceive('placeInvoice')->once()
            ->withArgs(fn (array $payload): bool => $payload['addressId'] === '2004808')
            ->andReturn(106);

        $service = app(RahkaranInvoiceService::class);
        $this->assertFalse($service->syncOrder($order)['success']);
        $result = $service->syncOrder($order, force: true, refreshCustomerAddress: true);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(2004808, $address->refresh()->rahkaran_address_id);
        $this->assertSame('2004808', $order->rahkaranInvoices()->where('sales_area_id', 6)->firstOrFail()->payload['addressId']);
    }

    public function test_legacy_invoice_and_invalid_discount_never_trigger_submission(): void
    {
        $this->enableInvoicing();
        $legacy = $this->order(['rahkaran_invoice_id' => 123], []);
        $withDiscount = $this->order(['discount_amount' => 201]);
        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        $gateway->shouldNotReceive('placeInvoice');
        $service = app(RahkaranInvoiceService::class);

        $this->assertTrue($service->syncOrder($legacy)['success']);
        $this->assertFalse($service->syncOrder($withDiscount)['success']);
        $this->assertDatabaseCount('rahkaran_invoices', 0);
    }

    public function test_order_discount_is_split_between_sales_invoices_without_losing_a_rial(): void
    {
        $this->enableInvoicing();
        $order = $this->order(['discount_amount' => 11]);
        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        $gateway->shouldReceive('placeInvoice')->twice()
            ->withArgs(function (array $payload): bool {
                $discount = $payload['salesAreaId'] === '6' ? 6 : 5;

                return $payload['reductionAmount'] === (string) $discount
                    && $payload['items'][0]['reductionAmount'] === (string) $discount
                    && $payload['items'][0]['netPrice'] === (string) (100 - $discount)
                    && $payload['netPrice'] === (string) (100 - $discount);
            })->andReturn(105, 106);

        $result = app(RahkaranInvoiceService::class)->syncOrder($order);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(2, $order->rahkaranInvoices()->count());
    }

    public function test_installment_fee_is_excluded_from_rahkaran_invoice(): void
    {
        $this->enableInvoicing();
        $order = $this->order(['notes' => json_encode(['installment_fee' => 40])], ['gold']);
        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        $gateway->shouldReceive('placeInvoice')->once()
            ->withArgs(fn (array $invoice): bool => count($invoice['items']) === 1
                && $invoice['items'][0]['description'] === 'gold'
                && $invoice['netPrice'] === '100'
                && $invoice['items'][0]['netPrice'] === '100')
            ->andReturn(106);

        $result = app(RahkaranInvoiceService::class)->syncOrder($order);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertDatabaseHas('rahkaran_invoices', ['order_id' => $order->id, 'sales_area_id' => 6]);
    }

    #[DataProvider('shippingInvoicePrices')]
    public function test_shipping_cost_is_sent_as_a_service_invoice_item(int $grossShippingCost, int $shippingTax, bool $retry): void
    {
        $this->enableInvoicing();
        $order = $this->order([], ['gold']);
        OrderShipping::create([
            'order_id' => $order->id,
            'shipping_method_id' => 1,
            'shipping_method_name' => 'ارسال',
            'shipping_cost' => $grossShippingCost,
            'tax_amount' => $shippingTax,
        ]);
        $gateway = $this->mock(RahkaranService::class);
        $gateway->shouldReceive('isConfigured')->andReturnTrue();
        if ($retry) {
            $gross = (string) $grossShippingCost;
            $order->rahkaranInvoices()->create([
                'sales_area_id' => 22,
                'status' => 'failed',
                'tracking_factors' => [],
                'payload' => [
                    'salesAreaId' => '22',
                    'price' => $gross,
                    'netPrice' => $gross,
                    'items' => [[
                        'description' => 'هزینه ارسال سفارش '.$order->order_number,
                        'productId' => '122',
                        'unitId' => '6',
                        'quantity' => '1',
                        'fee' => $gross,
                        'price' => $gross,
                        'netPrice' => $gross,
                    ]],
                ],
            ]);
        } else {
            $gateway->shouldReceive('placeInvoice')->once()
                ->withArgs(fn (array $invoice): bool => $invoice['salesAreaId'] === '6'
                    && count($invoice['items']) === 1
                    && $invoice['items'][0]['productId'] === '12')
                ->andReturn(106);
        }
        $gateway->shouldReceive('placeInvoice')->once()
            ->withArgs(fn (array $invoice): bool => $invoice['salesAreaId'] === '22'
                && $invoice['price'] === '1500000'
                && $invoice['netPrice'] === '1500000'
                && count($invoice['items']) === 1
                && $invoice['items'][0]['productId'] === '122'
                && $invoice['items'][0]['unitId'] === '6'
                && $invoice['items'][0]['quantity'] === '1'
                && $invoice['items'][0]['price'] === '1500000'
                && $invoice['items'][0]['netPrice'] === '1500000'
                && $invoice['items'][0]['fee'] === '1500000')
            ->andReturn(122);

        $result = app(RahkaranInvoiceService::class)->syncOrder($order);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertDatabaseHas('rahkaran_invoices', ['order_id' => $order->id, 'sales_area_id' => 22]);
    }

    public static function shippingInvoicePrices(): array
    {
        return [
            'tax included in shipping cost' => [1650000, 150000, false],
            'shipping without tax' => [1500000, 0, false],
            'retry a stored invoice including tax' => [1650000, 150000, true],
        ];
    }

    public function test_completed_tapsi_import_dispatches_after_items_are_saved(): void
    {
        $this->enableInvoicing();
        Bus::fake([SyncRahkaranInvoice::class]);

        $order = app(TapsiOrderProjector::class)->apply(
            ['id' => 'T-100', 'stateCode' => '9', 'finalPrice' => 100],
            ['data' => ['items' => [['orderItemId' => 'item-1', 'name' => 'Gold', 'price' => 100]]]],
        );

        $this->assertSame('completed', $order->status);
        $this->assertSame(1, $order->items()->count());
        Bus::assertDispatched(SyncRahkaranInvoice::class, fn ($job) => $job->orderId === $order->id
            && $job->afterCommit
            && $job->queue === 'rahkaran');
    }

    public function test_existing_tapsi_order_import_does_not_dispatch_rahkaran_invoice(): void
    {
        $this->enableInvoicing();
        Bus::fake([SyncRahkaranInvoice::class]);
        $existingOrder = Order::withoutTenantScope()->create([
            'platform' => Platform::TAPSI,
            'order_number' => 'T-101',
            'status' => 'completed',
            'total_amount' => 100,
            'payment_status' => 'paid',
            'tapsi_order_id' => 'T-101',
        ]);

        $projectedOrder = app(TapsiOrderProjector::class)->apply(
            ['id' => 'T-101', 'stateCode' => '9', 'finalPrice' => 100],
            ['data' => ['items' => [['orderItemId' => 'item-1', 'name' => 'Gold', 'price' => 100]]]],
        );

        $this->assertSame($existingOrder->id, $projectedOrder->id);
        Bus::assertNotDispatched(SyncRahkaranInvoice::class);
    }
}

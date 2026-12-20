<?php

namespace Tests\Feature\Api;

use App\Models\Setting;
use App\Models\User;
use App\Models\UserAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Mockery;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;
use Modules\Product\Models\Product;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Payment as ShetabitPayment;
use Tests\TestCase;

class PaymentControllerInitTest extends TestCase
{
    use RefreshDatabase;

    private function initAsOrderOwner(Order $order, array $data): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$order->user->api_token,
            'X-Platform' => $order->platform,
        ])->postJson('/api/payment/init', $data);
    }

    private function fakeSuccessfulPurchase(string $transactionId): void
    {
        $gateway = Mockery::mock('overload:'.ShetabitPayment::class);
        $gateway->shouldReceive('via')->andReturnSelf();
        $gateway->shouldReceive('callbackUrl')->andReturnSelf();
        $gateway->shouldReceive('purchase')->andReturnUsing(function ($invoice, $callback) use ($transactionId) {
            $callback(null, $transactionId);

            return new class
            {
                public function pay(): object
                {
                    return new class
                    {
                        public function getAction(): string
                        {
                            return 'https://gateway.example.test/pay';
                        }
                    };
                }
            };
        });
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_sib_persists_its_attempt_before_request_and_recovers_without_callback(): void
    {
        config(['payment.drivers.sib' => [
            'checkoutEnabled' => true, 'baseUrl' => 'https://sib.test', 'token' => 'secret',
            'merchantCode' => 'merchant', 'callbackUrl' => '', 'graceMinutes' => 10,
        ]]);
        $order = Order::factory()->create([
            'status' => 'pending', 'payment_status' => 'pending', 'total_amount' => 100000,
        ]);

        Http::fake([
            'https://sib.test/webservice/request' => function ($request) use ($order) {
                $attempt = $order->payments()->sole();
                $this->assertSame(Payment::AWAITING_VERIFICATION, $attempt->status);
                $this->assertSame(20, strlen($request['productId']));

                return Http::response(['result' => true, 'data' => [
                    'paymentUrl' => 'https://sib.test/pay', 'paymentToken' => 'session',
                ]]);
            },
            'https://sib.test/webservice/check' => fn ($request) => Http::response(['result' => true, 'data' => [
                'paymentToken' => 'session', 'productid' => $request['productid'], 'Status' => 1,
                'Amount' => 100000, 'Transaction' => 42, 'Rnn' => '000123',
            ]]),
        ]);

        $payload = ['order_id' => $order->id, 'gateway' => 'sib'];
        $this->initAsOrderOwner($order, $payload)->assertOk()->assertJsonPath('transaction_id', 'session');
        $this->initAsOrderOwner($order, $payload)->assertUnprocessable();
        $this->post("/api/payment/callback/{$order->id}/sib", ['paymentToken' => 'session', 'productId' => 'unmatched'])
            ->assertRedirect();
        Http::assertSentCount(1);

        $this->travel(21)->minutes();
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();
        $this->assertSame('pending', $order->refresh()->status);

        config(['payment.drivers.sib.checkoutEnabled' => false]);
        $this->artisan('payments:reconcile-sib')->assertSuccessful();
        $this->artisan('payments:reconcile-sib')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertSame('confirmed', $order->refresh()->status);
        $this->assertSame('000123', $order->payments()->sole()->gateway_response['reference_id']);
    }

    #[RunInSeparateProcess]
    public function test_init_hides_provider_error_details(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_amount' => 100000,
        ]);

        $gateway = Mockery::mock('overload:'.ShetabitPayment::class);
        $gateway->shouldReceive('via')->andReturnSelf();
        $gateway->shouldReceive('callbackUrl')->andReturnSelf();
        $gateway->shouldReceive('purchase')
            ->andThrow(new PurchaseFailedException('synthetic-provider-diagnostic'));

        $this->initAsOrderOwner($order, [
            'order_id' => $order->id,
            'gateway' => 'parsian',
        ])->assertStatus(500)
            ->assertExactJson([
                'message' => 'خطا در ایجاد درخواست پرداخت',
                'error_code' => 'PAYMENT_FAILED',
            ]);
    }

    public function test_init_keeps_digipay_disabled_until_explicitly_enabled(): void
    {
        config(['payment.drivers.digipay.checkoutEnabled' => false]);
        $order = Order::factory()->create(['status' => 'pending', 'payment_status' => 'pending']);

        $this->initAsOrderOwner($order, ['order_id' => $order->id, 'gateway' => 'digipay'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'GATEWAY_UNAVAILABLE');
    }

    public function test_init_rejects_sadad_without_merchant_credentials(): void
    {
        config([
            'payment.drivers.sadad.checkoutEnabled' => true,
            'payment.drivers.sadad.merchantId' => 'merchant',
            'payment.drivers.sadad.terminalId' => 'terminal',
            'payment.drivers.sadad.key' => '',
        ]);
        $order = Order::factory()->create(['status' => 'pending', 'payment_status' => 'pending']);

        $this->initAsOrderOwner($order, ['order_id' => $order->id, 'gateway' => 'sadad'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'GATEWAY_UNAVAILABLE');
        $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
    }

    public function test_init_rejects_already_paid_order(): void
    {
        $order = Order::factory()->create([
            'payment_status' => 'paid',
            'total_amount' => 100000,
        ]);

        $response = $this->initAsOrderOwner($order, [
            'order_id' => $order->id,
            'gateway' => 'parsian',
        ]);

        $response->assertStatus(422);
        $response->assertJson([
            'error_code' => 'ORDER_ALREADY_PAID',
        ]);
    }

    public function test_init_rejects_cancelled_order(): void
    {
        $order = Order::factory()->create([
            'status' => 'cancelled',
            'payment_status' => 'pending',
            'total_amount' => 100000,
        ]);

        $response = $this->initAsOrderOwner($order, [
            'order_id' => $order->id,
            'gateway' => 'parsian',
        ]);

        $response->assertStatus(422);
        $response->assertJson([
            'error_code' => 'ORDER_NOT_ACTIVE',
        ]);
    }

    public function test_init_rejects_expired_order(): void
    {
        $order = Order::factory()->create([
            'status' => 'expired',
            'payment_status' => 'pending',
            'total_amount' => 100000,
        ]);

        $response = $this->initAsOrderOwner($order, [
            'order_id' => $order->id,
            'gateway' => 'parsian',
        ]);

        $response->assertStatus(422);
        $response->assertJson([
            'error_code' => 'ORDER_NOT_ACTIVE',
        ]);
    }

    #[RunInSeparateProcess]
    public function test_init_retries_immediately_when_previous_payment_is_still_pending(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_amount' => 100000,
        ]);

        Payment::create([
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'transaction_id' => 'existing-txn',
            'amount' => 100000,
            'payment_method' => 'online',
            'gateway' => 'parsian',
            'status' => 'pending',
            'description' => 'در انتظار پرداخت',
        ]);

        $this->fakeSuccessfulPurchase('replacement-txn');

        $response = $this->initAsOrderOwner($order, [
            'order_id' => $order->id,
            'gateway' => 'parsian',
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('payments', [
            'id' => Payment::where('transaction_id', 'existing-txn')->value('id'),
            'status' => 'failed',
        ]);
    }

    #[RunInSeparateProcess]
    public function test_init_retries_immediately_for_abandoned_pending_payment(): void
    {
        $this->travelTo(now()->startOfSecond());
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_amount' => 100000,
        ]);

        $payment = Payment::create([
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'transaction_id' => 'abandoned-txn',
            'amount' => 100000,
            'payment_method' => 'online',
            'gateway' => 'parsian',
            'status' => 'pending',
            'description' => 'در انتظار پرداخت',
        ]);
        $this->fakeSuccessfulPurchase('abandoned-replacement-txn');
        $response = $this->initAsOrderOwner($order, [
            'order_id' => $order->id,
            'gateway' => 'parsian',
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'failed',
        ]);
    }

    #[RunInSeparateProcess]
    public function test_init_allows_new_payment_for_order_with_previous_failed_payment(): void
    {
        Setting::updateOrCreate(['key' => 'zioto_pricing_sales_enabled'], [
            'value' => 'false',
            'type' => 'boolean',
            'category' => 'pricing',
            'label' => 'توقف فروش محصولات',
        ]);
        $product = Product::create([
            'name' => 'محصول سفارش قبلی',
            'slug' => 'old-order-product-'.uniqid(),
            'price' => 100000,
            'stock_quantity' => 10,
        ]);
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'failed',
            'total_amount' => 100000,
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_price' => $product->price,
            'quantity' => 1,
            'subtotal' => $product->price,
        ]);

        Payment::create([
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'transaction_id' => 'failed-txn',
            'amount' => 100000,
            'payment_method' => 'online',
            'gateway' => 'parsian',
            'status' => 'failed',
            'description' => 'پرداخت ناموفق',
        ]);

        $this->fakeSuccessfulPurchase('failed-retry-txn');

        $response = $this->initAsOrderOwner($order, [
            'order_id' => $order->id,
            'gateway' => 'parsian',
        ]);

        $response->assertOk();
    }

    public function test_init_rejects_insufficient_stock(): void
    {
        config(['hesabfa.enable_reserved_stock' => true]);

        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_amount' => 100000,
        ]);

        $product = Product::create([
            'name' => 'شمش بدون موجودی',
            'slug' => 'zero-stock-init-'.uniqid(),
            'price' => 100000,
            'stock_quantity' => 0,
        ]);

        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_price' => $product->price,
            'quantity' => 1,
            'subtotal' => $product->price,
        ]);

        $response = $this->initAsOrderOwner($order, [
            'order_id' => $order->id,
            'gateway' => 'parsian',
        ]);

        $response->assertStatus(422);
        $response->assertJson([
            'error_code' => 'INSUFFICIENT_STOCK',
        ]);
        $response->assertJsonPath('products.0.available', 0);
        $response->assertJsonPath('products.0.requested', 1);
    }

    #[RunInSeparateProcess]
    public function test_init_uses_buyer_phone_not_recipient_phone(): void
    {
        $buyerPhone = '09121234567';
        $recipientPhone = '09999999999';

        $user = User::factory()->create(['phone' => $buyerPhone]);

        $address = UserAddress::factory()->create([
            'user_id' => $user->id,
            'receiver_phone' => $recipientPhone,
        ]);

        $order = Order::factory()->create([
            'user_id' => $user->id,
            'user_address_id' => $address->id,
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_amount' => 100000,
        ]);

        $capturedInvoice = null;

        $mock = Mockery::mock('overload:'.ShetabitPayment::class);
        $mock->shouldReceive('via')->andReturnSelf();
        $mock->shouldReceive('callbackUrl')->andReturnSelf();
        $mock->shouldReceive('purchase')->andReturnUsing(function ($invoice, $callback) use (&$capturedInvoice) {
            $capturedInvoice = $invoice;
            $callback(null, 'test-txn-'.uniqid());

            return new class
            {
                public function pay()
                {
                    return new class
                    {
                        public function getAction()
                        {
                            return 'https://example.com/pay';
                        }
                    };
                }
            };
        });

        $response = $this->initAsOrderOwner($order, [
            'order_id' => $order->id,
            'gateway' => 'parsian',
        ]);

        $response->assertOk();

        $this->assertNotNull($capturedInvoice, 'Invoice should have been captured');
        $this->assertEquals(
            $buyerPhone,
            $capturedInvoice->getDetail('phone'),
            'Payment should use buyer phone, not recipient phone'
        );
        $this->assertNotEquals(
            $recipientPhone,
            $capturedInvoice->getDetail('phone'),
            'Payment should NOT use recipient phone'
        );
    }
}

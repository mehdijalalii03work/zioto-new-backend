<?php

namespace Tests\Feature\Api;

use App\Enums\OrderSmsType;
use App\Jobs\SendOrderSms;
use App\Models\OrderShipping;
use App\Models\ShippingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;
use Modules\Product\Models\Product;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Shetabit\Multipay\Payment as ShetabitPayment;
use Shetabit\Multipay\Receipt;
use Tests\TestCase;

class PaymentControllerCallbackTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function makeOrderWithPendingPayment(string $gateway, int $amount = 100000): array
    {
        $order = Order::factory()->create([
            'total_amount' => $amount,
            'payment_status' => 'pending',
            'status' => 'awaiting_payment',
        ]);

        $payment = Payment::create([
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'transaction_id' => 'test-txn-'.uniqid(),
            'merchant_attempt_id' => (string) Str::uuid(),
            'amount' => $amount,
            'payment_method' => 'online',
            'gateway' => $gateway,
            'status' => 'pending',
            'description' => 'در انتظار پرداخت',
        ]);

        return [$order, $payment];
    }

    public function test_sib_late_success_after_grace_preserves_receipt_without_confirming_order(): void
    {
        config(['payment.drivers.sib' => [
            'baseUrl' => 'https://sib.test', 'token' => 'secret', 'merchantCode' => 'merchant', 'graceMinutes' => 10,
        ]]);
        [$order, $attempt] = $this->makeOrderWithPendingPayment('sib');
        $order->update(['status' => 'pending']);
        $attempt->update(['status' => Payment::AWAITING_VERIFICATION]);

        Http::fake(['https://sib.test/webservice/check' => fn ($request) => Http::response([
            'result' => true,
            'data' => [
                'paymentToken' => $request['paymentToken'], 'productid' => $request['productid'],
                'Status' => 1, 'Amount' => 100000, 'Transaction' => 42, 'Rnn' => 'LATE-REF',
            ],
        ])]);

        $this->travel(31)->minutes();
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();
        $this->assertSame('cancelled', $order->refresh()->status);

        $this->artisan('payments:reconcile-sib')->assertSuccessful();
        $this->artisan('payments:reconcile-sib')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertSame('cancelled', $order->refresh()->status);
        $this->assertSame('failed', $order->payment_status);
        $this->assertSame('LATE-REF', $attempt->refresh()->gateway_response['reference_id']);
        $this->assertTrue($order->orderNotes()->where('note', 'like', '%LATE-REF')->exists());
    }

    #[RunInSeparateProcess]
    public function test_late_success_for_expired_attempt_is_held_for_refund_review(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('parsian');
        $order->update([
            'status' => 'cancelled',
            'payment_status' => 'failed',
            'cancel_reason' => 'عدم پرداخت ظرف ۲۰ دقیقه',
        ]);
        $payment->update(['status' => Payment::EXPIRED]);

        $receipt = new Receipt('parsian', 'LATE-PARSIAN-REF');
        $gateway = Mockery::mock('overload:'.ShetabitPayment::class);
        $gateway->shouldReceive('via')->with('parsian')->andReturnSelf();
        $gateway->shouldReceive('amount')->with($payment->amount)->andReturnSelf();
        $gateway->shouldReceive('transactionId')->with($payment->transaction_id)->andReturnSelf();
        $gateway->shouldReceive('verify')->andReturn($receipt);

        $this->post("/api/payment/callback/{$order->id}/parsian", [
            'Token' => $payment->transaction_id,
        ])->assertRedirectContains('/payment-failed');

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('failed', $order->fresh()->payment_status);
        $this->assertSame(Payment::AWAITING_VERIFICATION, $payment->fresh()->status);
        $this->assertSame('LATE-PARSIAN-REF', $payment->fresh()->gateway_response['reference_id']);
        $this->assertTrue($payment->fresh()->gateway_response['late_success_for_cancelled_order']);
        $this->assertTrue($order->orderNotes()->where('note', 'like', '%LATE-PARSIAN-REF%')->exists());
    }

    public function test_parsian_non_zero_status_leaves_attempt_unchanged(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('parsian');
        Queue::fake([SendOrderSms::class]);

        $response = $this->post("/api/payment/callback/{$order->id}/parsian", [
            'Token' => $payment->transaction_id,
            'OrderId' => '123456',
            'status' => '-138',
        ]);

        $response->assertRedirect();
        $this->assertStringContainsString('/payment-failed', $response->headers->get('Location'));

        $payment->refresh();
        $order->refresh();

        $this->assertSame('pending', $payment->status);
        $this->assertSame('pending', $order->payment_status);
        Queue::assertNotPushed(SendOrderSms::class);
    }

    #[RunInSeparateProcess]
    public function test_sadad_verifies_a_matching_token_and_settles_once(): void
    {
        Queue::fake([SendOrderSms::class]);
        [$order, $payment] = $this->makeOrderWithPendingPayment('sadad');
        $receipt = (new Receipt('sadad', 'sadad-trace-number'))
            ->detail('orderId', crc32($payment->merchant_attempt_id));
        $gateway = Mockery::mock('overload:'.ShetabitPayment::class);
        $gateway->shouldReceive('via')->with('sadad')->andReturnSelf();
        $gateway->shouldReceive('amount')->with($payment->amount)->andReturnSelf();
        $gateway->shouldReceive('transactionId')->with($payment->transaction_id)->andReturnSelf();
        $verificationCalls = 0;
        $gateway->shouldReceive('verify')->andReturnUsing(function () use ($receipt, &$verificationCalls): Receipt {
            $verificationCalls++;

            return $receipt;
        });

        $callbackUrl = "/api/payment/callback/{$order->id}/sadad";
        $this->post($callbackUrl, ['Token' => 'different-token', 'ResCode' => '0'])
            ->assertRedirectContains('/checkout');
        $this->post($callbackUrl, ['Token' => $payment->transaction_id, 'ResCode' => '-1'])
            ->assertRedirectContains('/payment-failed');
        $this->assertSame('pending', $payment->fresh()->status);

        $payload = ['Token' => $payment->transaction_id, 'ResCode' => '0'];
        $this->post($callbackUrl, $payload)->assertRedirectContains('/confirm?order_id='.$order->id);
        $this->post($callbackUrl, $payload)->assertRedirectContains('/confirm?order_id='.$order->id);

        $this->assertSame(1, $verificationCalls);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('paid', $payment->refresh()->status);
        $this->assertSame('sadad-trace-number', $payment->gateway_response['reference_id']);
    }

    #[RunInSeparateProcess]
    public function test_sadad_leaves_payment_unconfirmed_when_the_receipt_has_a_different_order_id(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('sadad');
        $receipt = (new Receipt('sadad', 'unexpected-sadad-trace-number'))
            ->detail('orderId', crc32($payment->merchant_attempt_id) + 1);
        $gateway = Mockery::mock('overload:'.ShetabitPayment::class);
        $gateway->shouldReceive('via')->with('sadad')->andReturnSelf();
        $gateway->shouldReceive('amount')->with($payment->amount)->andReturnSelf();
        $gateway->shouldReceive('transactionId')->with($payment->transaction_id)->andReturnSelf();
        $gateway->shouldReceive('verify')->andReturn($receipt);

        $this->post("/api/payment/callback/{$order->id}/sadad", [
            'Token' => $payment->transaction_id,
            'ResCode' => '0',
        ])->assertRedirectContains('/payment-failed');

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame(Payment::AWAITING_VERIFICATION, $payment->fresh()->status);
    }

    #[RunInSeparateProcess]
    public function test_generic_verify_exception_holds_attempt_for_reconciliation(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('digipay');
        $order->user->update(['phone' => '09120000000']);

        $mock = Mockery::mock('overload:'.ShetabitPayment::class);
        $mock->shouldReceive('via')->andReturnSelf();
        $mock->shouldReceive('amount')->andReturnSelf();
        $mock->shouldReceive('transactionId')->andReturnSelf();
        $mock->shouldReceive('detail')->andReturnSelf();
        $mock->shouldReceive('verify')->andThrow(
            new \RuntimeException('Undefined property: stdClass::$Message')
        );

        $response = $this->post("/api/payment/callback/{$order->id}/digipay", [
            'providerId' => $payment->merchant_attempt_id,
            'trackingCode' => 'synthetic-tracking',
            'type' => 11,
            'result' => 'SUCCESS',
        ]);

        $response->assertRedirect();
        $this->assertStringContainsString('/payment-failed', $response->headers->get('Location'));

        $payment->refresh();
        $order->refresh();

        $this->assertSame(Payment::AWAITING_VERIFICATION, $payment->status);
        $this->assertSame('pending', $order->payment_status);
    }

    #[RunInSeparateProcess]
    public function test_digipay_unsuccessful_callback_does_not_call_verify_or_hold_attempt(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('digipay');
        $gateway = Mockery::mock('overload:'.ShetabitPayment::class);
        $gateway->shouldNotReceive('verify');

        foreach (['FAILURE', 'CANCEL'] as $result) {
            $this->post("/api/payment/callback/{$order->id}/digipay", [
                'providerId' => $payment->merchant_attempt_id,
                'trackingCode' => 'synthetic-tracking',
                'type' => 13,
                'result' => $result,
            ])->assertRedirectContains('/payment-failed');

            $this->assertSame('pending', $payment->fresh()->status);
            $this->assertSame('pending', $order->fresh()->payment_status);
        }
    }

    #[RunInSeparateProcess]
    public function test_successful_verify_marks_order_paid(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('digipay');
        $order->user->update(['phone' => '09120000000']);
        $shippingMethod = ShippingMethod::factory()->pickup()->create();
        OrderShipping::create([
            'order_id' => $order->id,
            'shipping_method_id' => $shippingMethod->id,
            'shipping_method_name' => $shippingMethod->name,
            'shipping_cost' => 0,
        ]);
        Queue::fake([SendOrderSms::class]);

        $receipt = Mockery::mock(Receipt::class);
        $receipt->shouldReceive('getReferenceId')->andReturn('REF-123');
        $receipt->shouldReceive('getDetails')->andReturn([]);

        $mock = Mockery::mock('overload:'.ShetabitPayment::class);
        $mock->shouldReceive('via')->andReturnSelf();
        $mock->shouldReceive('amount')->andReturnSelf();
        $mock->shouldReceive('transactionId')->andReturnSelf();
        $mock->shouldReceive('detail')->andReturnSelf();
        $mock->shouldReceive('verify')->andReturn($receipt);

        $response = $this->post("/api/payment/callback/{$order->id}/digipay", [
            'providerId' => $payment->merchant_attempt_id,
            'trackingCode' => 'synthetic-tracking',
            'type' => 22,
            'result' => 'SUCCESS',
        ]);

        $response->assertRedirect();
        $this->assertStringContainsString('/confirm?order_id='.$order->id, $response->headers->get('Location'));

        $payment->refresh();
        $order->refresh();

        $this->assertSame('paid', $payment->status);
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('confirmed', $order->status);
        $this->assertNotNull($payment->paid_at);
        Queue::assertPushed(SendOrderSms::class, fn (SendOrderSms $job): bool => $job->orderId === $order->id && $job->type === OrderSmsType::Confirmation
        );
    }

    #[RunInSeparateProcess]
    public function test_post_verify_failure_still_persists_paid_status(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('digipay');

        Order::updated(function () {
            throw new \RuntimeException('Simulated Hesabfa/observer failure (e.g. permission denied on log file)');
        });

        $receipt = Mockery::mock(Receipt::class);
        $receipt->shouldReceive('getReferenceId')->andReturn('REF-456');
        $receipt->shouldReceive('getDetails')->andReturn([]);

        $mock = Mockery::mock('overload:'.ShetabitPayment::class);
        $mock->shouldReceive('via')->andReturnSelf();
        $mock->shouldReceive('amount')->andReturnSelf();
        $mock->shouldReceive('transactionId')->andReturnSelf();
        $mock->shouldReceive('detail')->andReturnSelf();
        $mock->shouldReceive('verify')->andReturn($receipt);

        $response = $this->post("/api/payment/callback/{$order->id}/digipay", [
            'providerId' => $payment->merchant_attempt_id,
            'trackingCode' => 'synthetic-tracking',
            'type' => 11,
            'result' => 'SUCCESS',
        ]);

        $response->assertRedirect();
        $this->assertStringContainsString('/confirm?order_id='.$order->id, $response->headers->get('Location'));

        $payment->refresh();
        $order->refresh();

        $this->assertSame('paid', $payment->status, 'پرداخت واقعاً موفق بوده و نباید failed شود فقط چون observer خطا داده.');
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('confirmed', $order->status);
    }

    #[RunInSeparateProcess]
    public function test_successful_verify_with_zero_stock_still_marks_paid(): void
    {
        config(['hesabfa.enable_reserved_stock' => true]);

        [$order, $payment] = $this->makeOrderWithPendingPayment('parsian');

        $product = Product::create([
            'name' => 'شمش بدون موجودی',
            'slug' => 'zero-stock-'.uniqid(),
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

        $receipt = Mockery::mock(Receipt::class);
        $receipt->shouldReceive('getReferenceId')->andReturn('RRN-ZERO-STOCK');
        $receipt->shouldReceive('getDetails')->andReturn([]);

        $mock = Mockery::mock('overload:'.ShetabitPayment::class);
        $mock->shouldReceive('via')->andReturnSelf();
        $mock->shouldReceive('amount')->andReturnSelf();
        $mock->shouldReceive('transactionId')->andReturnSelf();
        $mock->shouldReceive('detail')->andReturnSelf();
        $mock->shouldReceive('verify')->andReturn($receipt);

        $response = $this->post("/api/payment/callback/{$order->id}/parsian", [
            'Token' => $payment->transaction_id,
            'status' => '0',
        ]);

        $response->assertRedirect();
        $this->assertStringContainsString('/confirm?order_id='.$order->id, $response->headers->get('Location'));

        $payment->refresh();
        $order->refresh();

        $this->assertSame('paid', $payment->status, 'پرداخت موفق با موجودی صفر نباید failed شود.');
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('confirmed', $order->status);
    }

    public function test_callback_without_identifier_does_not_claim_attempt(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('parsian');

        $this->post("/api/payment/callback/{$order->id}/parsian", ['status' => '0'])
            ->assertRedirectContains('/checkout');

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_callback_cannot_select_an_attempt_for_another_gateway(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('nopay');

        $this->post("/api/payment/callback/{$order->id}/parsian", ['Token' => $payment->transaction_id])
            ->assertRedirectContains('/checkout');

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_callback_does_not_verify_a_changed_amount(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('parsian');
        $order->update(['total_amount' => 200000]);

        $this->post("/api/payment/callback/{$order->id}/parsian", ['Token' => $payment->transaction_id])
            ->assertRedirectContains('/checkout');

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    #[RunInSeparateProcess]
    public function test_kamanlend_callback_uses_registered_attempt_and_persisted_amount(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('kamanlend');

        $receipt = new Receipt('kamanlend', 'synthetic-reference');
        $gateway = Mockery::mock('overload:'.ShetabitPayment::class);
        $gateway->shouldReceive('via')->with('kamanlend')->andReturnSelf();
        $gateway->shouldReceive('amount')->with($payment->amount)->andReturnSelf();
        $gateway->shouldReceive('transactionId')->with($payment->transaction_id)->andReturnSelf();
        $gateway->shouldReceive('verify')->andReturn($receipt);

        $this->get("/api/payment/callback/{$order->id}/kamanlend?attempt={$payment->merchant_attempt_id}")
            ->assertRedirectContains('/confirm?order_id='.$order->id);

        $this->assertSame('paid', $payment->fresh()->status);
    }

    #[RunInSeparateProcess]
    public function test_callback_holds_verified_receipt_if_order_changes_during_verification(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('parsian');
        $gateway = Mockery::mock('overload:'.ShetabitPayment::class);
        $gateway->shouldReceive('via')->with('parsian')->andReturnSelf();
        $gateway->shouldReceive('amount')->with($payment->amount)->andReturnSelf();
        $gateway->shouldReceive('transactionId')->with($payment->transaction_id)->andReturnSelf();
        $gateway->shouldReceive('verify')->andReturnUsing(function () use ($order): Receipt {
            $order->update(['total_amount' => 200000]);

            return new Receipt('parsian', 'synthetic-reference');
        });

        $this->post("/api/payment/callback/{$order->id}/parsian", ['Token' => $payment->transaction_id])
            ->assertRedirectContains('/payment-failed');

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame(Payment::AWAITING_VERIFICATION, $payment->fresh()->status);
        $this->assertSame('synthetic-reference', $payment->fresh()->gateway_response['reference_id']);
    }

    public function test_expiration_skips_orders_with_an_unresolved_verification(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('parsian');
        $order->forceFill(['status' => 'pending', 'created_at' => now()->subMinutes(30)])->save();
        $payment->update(['status' => Payment::AWAITING_VERIFICATION]);

        $this->artisan('orders:cancel-unpaid')->assertSuccessful();

        $this->assertSame('pending', $order->fresh()->status);
    }

    #[RunInSeparateProcess]
    public function test_duplicate_callback_after_success_does_not_overwrite_paid(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('digipay');

        $receipt = Mockery::mock(Receipt::class);
        $receipt->shouldReceive('getReferenceId')->andReturn('REF-789');
        $receipt->shouldReceive('getDetails')->andReturn([]);

        $mock = Mockery::mock('overload:'.ShetabitPayment::class);
        $mock->shouldReceive('via')->andReturnSelf();
        $mock->shouldReceive('amount')->andReturnSelf();
        $mock->shouldReceive('transactionId')->andReturnSelf();
        $mock->shouldReceive('detail')->andReturnSelf();
        $mock->shouldReceive('verify')->andReturn($receipt);

        $this->post("/api/payment/callback/{$order->id}/digipay", [
            'providerId' => $payment->merchant_attempt_id,
            'trackingCode' => 'synthetic-tracking',
            'type' => 11,
            'result' => 'SUCCESS',
        ]);

        $payment->refresh();

        $this->assertSame('paid', $payment->status);

        $secondResponse = $this->post("/api/payment/callback/{$order->id}/digipay", [
            'providerId' => $payment->merchant_attempt_id,
            'trackingCode' => 'synthetic-tracking',
            'type' => 11,
            'result' => 'SUCCESS',
        ]);

        $secondResponse->assertRedirect();
        $this->assertStringContainsString('/confirm?order_id='.$order->id, $secondResponse->headers->get('Location'));

        $payment->refresh();

        $this->assertSame('paid', $payment->status, 'Duplicate callback must not overwrite paid status');
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    #[RunInSeparateProcess]
    public function test_callback_matches_payment_by_transaction_id_from_request(): void
    {
        $order = Order::factory()->create([
            'total_amount' => 200000,
            'payment_status' => 'pending',
            'status' => 'awaiting_payment',
        ]);

        $payment = Payment::create([
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'transaction_id' => 'parsian-token-999',
            'amount' => 200000,
            'payment_method' => 'online',
            'gateway' => 'parsian',
            'status' => 'pending',
            'description' => 'در انتظار پرداخت',
        ]);

        $receipt = Mockery::mock(Receipt::class);
        $receipt->shouldReceive('getReferenceId')->andReturn('RRN-888');
        $receipt->shouldReceive('getDetails')->andReturn([]);

        $mock = Mockery::mock('overload:'.ShetabitPayment::class);
        $mock->shouldReceive('via')->andReturnSelf();
        $mock->shouldReceive('amount')->andReturnSelf();
        $mock->shouldReceive('transactionId')->andReturnSelf();
        $mock->shouldReceive('detail')->andReturnSelf();
        $mock->shouldReceive('verify')->andReturn($receipt);

        $response = $this->post("/api/payment/callback/{$order->id}/parsian", [
            'Token' => 'parsian-token-999',
            'status' => '0',
        ]);

        $response->assertRedirect();
        $this->assertStringContainsString('/confirm?order_id='.$order->id, $response->headers->get('Location'));

        $payment->refresh();

        $this->assertSame('paid', $payment->status);
    }

    #[RunInSeparateProcess]
    public function test_callback_with_matching_transaction_id_already_paid_redirects_to_confirm(): void
    {
        $order = Order::factory()->create([
            'total_amount' => 300000,
            'payment_status' => 'pending',
            'status' => 'awaiting_payment',
        ]);

        $payment = Payment::create([
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'transaction_id' => 'already-paid-txn',
            'amount' => 300000,
            'payment_method' => 'online',
            'gateway' => 'parsian',
            'status' => 'paid',
            'paid_at' => now(),
            'description' => 'قبلاً پرداخت شده',
        ]);

        $response = $this->post("/api/payment/callback/{$order->id}/parsian", [
            'Token' => 'already-paid-txn',
            'status' => '0',
        ]);

        $response->assertRedirect();
        $this->assertStringContainsString('/confirm?order_id='.$order->id, $response->headers->get('Location'));

        $payment->refresh();

        $this->assertSame('paid', $payment->status);
    }

    public function test_callback_with_unknown_transaction_id_redirects_to_checkout(): void
    {
        $order = Order::factory()->create([
            'total_amount' => 150000,
            'payment_status' => 'pending',
            'status' => 'awaiting_payment',
        ]);

        $response = $this->post("/api/payment/callback/{$order->id}/parsian", [
            'Token' => 'nonexistent-token',
            'status' => '0',
        ]);

        $response->assertRedirect();
        $this->assertStringContainsString('/checkout', $response->headers->get('Location'));
    }

    #[RunInSeparateProcess]
    public function test_bare_callback_resolves_payment_by_tv_token_and_marks_paid(): void
    {
        [$order, $payment] = $this->makeOrderWithPendingPayment('nopay');

        $receipt = Mockery::mock(Receipt::class);
        $receipt->shouldReceive('getReferenceId')->andReturn('REF-NOPAY-1');
        $receipt->shouldReceive('getDetails')->andReturn([]);

        $mock = Mockery::mock('overload:'.ShetabitPayment::class);
        $mock->shouldReceive('via')->andReturnSelf();
        $mock->shouldReceive('amount')->andReturnSelf();
        $mock->shouldReceive('transactionId')->andReturnSelf();
        $mock->shouldReceive('detail')->andReturnSelf();
        $mock->shouldReceive('verify')->andReturn($receipt);

        $response = $this->get("/api/payment/callback?tv={$payment->transaction_id}");

        $response->assertRedirect();
        $this->assertStringContainsString('https://pay.sawiss.com/confirm?order_id='.$order->id, $response->headers->get('Location'));

        $payment->refresh();
        $order->refresh();

        $this->assertSame('paid', $payment->status);
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('confirmed', $order->status);
    }

    public function test_bare_callback_with_unknown_token_redirects_to_checkout(): void
    {
        $response = $this->get('/api/payment/callback?tv=unknown-token');

        $response->assertRedirect();
        $this->assertStringContainsString('/checkout', $response->headers->get('Location'));
    }

    public function test_bare_callback_without_token_redirects_to_checkout(): void
    {
        $response = $this->get('/api/payment/callback');

        $response->assertRedirect();
        $this->assertStringContainsString('/checkout', $response->headers->get('Location'));
    }
}

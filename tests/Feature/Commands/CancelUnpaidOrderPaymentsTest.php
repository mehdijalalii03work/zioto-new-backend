<?php

namespace Tests\Feature\Commands;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;
use Tests\TestCase;

class CancelUnpaidOrderPaymentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_auto_cancel_expires_pending_attempt_and_marks_order_payment_failed(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'created_at' => now()->subMinutes(21),
        ]);
        $payment = $order->payments()->create([
            'user_id' => $order->user_id,
            'platform' => $order->platform,
            'transaction_id' => 'expiry-test-'.uniqid(),
            'amount' => $order->total_amount,
            'gateway' => 'parsian',
            'status' => 'pending',
        ]);

        $this->artisan('orders:cancel-unpaid')->assertSuccessful();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('failed', $order->fresh()->payment_status);
        $this->assertSame(Payment::EXPIRED, $payment->fresh()->status);
    }

    public function test_auto_cancel_preserves_failed_payment_attempt(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'failed',
            'created_at' => now()->subMinutes(21),
        ]);
        $payment = $order->payments()->create([
            'user_id' => $order->user_id,
            'platform' => $order->platform,
            'transaction_id' => 'failed-test-'.uniqid(),
            'amount' => $order->total_amount,
            'gateway' => 'parsian',
            'status' => 'failed',
        ]);

        $this->artisan('orders:cancel-unpaid')->assertSuccessful();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('failed', $order->fresh()->payment_status);
        $this->assertSame('failed', $payment->fresh()->status);
    }

    public function test_auto_cancel_does_not_cancel_an_order_with_a_paid_attempt(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'created_at' => now()->subMinutes(21),
        ]);
        $payment = $order->payments()->create([
            'user_id' => $order->user_id,
            'platform' => $order->platform,
            'transaction_id' => 'paid-test-'.uniqid(),
            'amount' => $order->total_amount,
            'gateway' => 'parsian',
            'status' => 'paid',
        ]);

        $this->artisan('orders:cancel-unpaid')->assertSuccessful();

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_auto_cancel_preserves_refunded_attempt(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'failed',
            'created_at' => now()->subMinutes(21),
        ]);
        $payment = $order->payments()->create([
            'user_id' => $order->user_id,
            'platform' => $order->platform,
            'transaction_id' => 'refund-test-'.uniqid(),
            'amount' => $order->total_amount,
            'gateway' => 'parsian',
            'status' => 'refunded',
        ]);

        $this->artisan('orders:cancel-unpaid')->assertSuccessful();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('refunded', $payment->fresh()->status);
    }

    public function test_historical_reconciliation_defaults_to_dry_run_and_only_changes_auto_cancelled_orders(): void
    {
        $automatic = Order::factory()->create([
            'status' => 'cancelled',
            'payment_status' => 'pending',
            'cancel_reason' => 'عدم پرداخت ظرف ۲۰ دقیقه',
        ]);
        $automaticPayment = $automatic->payments()->create([
            'user_id' => $automatic->user_id,
            'platform' => $automatic->platform,
            'transaction_id' => 'history-test-'.uniqid(),
            'amount' => $automatic->total_amount,
            'gateway' => 'sadad',
            'status' => 'pending',
        ]);
        $processingPayment = $automatic->payments()->create([
            'user_id' => $automatic->user_id,
            'platform' => $automatic->platform,
            'transaction_id' => 'processing-history-'.uniqid(),
            'amount' => $automatic->total_amount,
            'gateway' => 'parsian',
            'status' => 'processing',
        ]);
        $unresolvedPayment = $automatic->payments()->create([
            'user_id' => $automatic->user_id,
            'platform' => $automatic->platform,
            'transaction_id' => 'verify-history-'.uniqid(),
            'amount' => $automatic->total_amount,
            'gateway' => 'parsian',
            'status' => Payment::AWAITING_VERIFICATION,
        ]);
        $manual = Order::factory()->create([
            'status' => 'cancelled',
            'payment_status' => 'pending',
            'cancel_reason' => 'درخواست مشتری',
        ]);
        $manualPayment = $manual->payments()->create([
            'user_id' => $manual->user_id,
            'platform' => $manual->platform,
            'transaction_id' => 'manual-test-'.uniqid(),
            'amount' => $manual->total_amount,
            'gateway' => 'sadad',
            'status' => 'pending',
        ]);

        $this->artisan('orders:reconcile-cancelled-payments')->assertSuccessful();
        $this->assertSame('pending', $automatic->fresh()->payment_status);
        $this->assertSame('pending', $automaticPayment->fresh()->status);

        $this->artisan('orders:reconcile-cancelled-payments', ['--apply' => true])->assertSuccessful();
        $this->assertSame('failed', $automatic->fresh()->payment_status);
        $this->assertSame(Payment::EXPIRED, $automaticPayment->fresh()->status);
        $this->assertSame('processing', $processingPayment->fresh()->status);
        $this->assertSame(Payment::AWAITING_VERIFICATION, $unresolvedPayment->fresh()->status);
        $this->assertSame('pending', $manual->fresh()->payment_status);
        $this->assertSame('pending', $manualPayment->fresh()->status);
    }
}

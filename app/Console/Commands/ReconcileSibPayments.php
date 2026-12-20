<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\PaymentController;
use Illuminate\Console\Command;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;

class ReconcileSibPayments extends Command
{
    protected $signature = 'payments:reconcile-sib';

    protected $description = 'Check unresolved Sib payments';

    public function handle(PaymentController $controller): int
    {
        $attempts = Payment::withoutTenantScope()
            ->where('gateway', 'sib')
            ->where('transaction_id', 'not like', 'sib:%')
            ->whereNull('gateway_response->reference_id');

        (clone $attempts)->where('status', 'processing')
            ->where('updated_at', '<=', now()->subMinutes(2))
            ->update(['status' => Payment::AWAITING_VERIFICATION]);

        foreach ($attempts->where('status', Payment::AWAITING_VERIFICATION)->lazyById() as $payment) {
            $order = Order::withoutTenantScope()->find($payment->order_id);

            if ($order && $order->platform === $payment->platform) {
                $controller->reconcileSibPayment($order, $payment);
            }
        }

        return self::SUCCESS;
    }
}

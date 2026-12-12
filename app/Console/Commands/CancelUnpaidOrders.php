<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;

class CancelUnpaidOrders extends Command
{
    protected $signature = 'orders:cancel-unpaid';

    protected $description = 'Cancel orders that are older than 20 minutes and still unpaid';

    public function handle(): int
    {
        // Scheduled job: must cover orders from ALL platforms.
        $eligibleOrders = Order::withoutTenantScope()
            ->where('status', 'pending')
            ->where(function ($query) {
                $query->where('payment_status', 'pending')
                    ->orWhere('payment_status', 'failed');
            })
            ->where('created_at', '<', now()->subMinutes(20))
            ->whereDoesntHave('payments', fn ($q) => $q->whereIn('status', ['processing', Payment::AWAITING_VERIFICATION]));

        $cancelled = 0;

        foreach ((clone $eligibleOrders)->select('id')->lazyById() as $candidate) {
            $cancelled += (int) DB::transaction(function () use ($eligibleOrders, $candidate): bool {
                $order = Order::withoutTenantScope()->lockForUpdate()->find($candidate->id);

                if (! $order || ! (clone $eligibleOrders)->whereKey($candidate->id)->exists()) {
                    return false;
                }

                return $order->update([
                    'status' => 'cancelled',
                    'cancel_reason' => 'عدم پرداخت ظرف ۲۰ دقیقه',
                ]);
            });
        }

        if ($cancelled > 0) {
            $this->info("{$cancelled} سفارش پرداخت نشده لغو شد.");
        }

        return self::SUCCESS;
    }
}

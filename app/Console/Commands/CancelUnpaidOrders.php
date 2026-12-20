<?php

namespace App\Console\Commands;

use App\Support\InventorySource;
use App\Support\TenantScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;

class CancelUnpaidOrders extends Command
{
    protected $signature = 'orders:cancel-unpaid';

    protected $description = 'Cancel orders that are older than 20 minutes and still unpaid';

    public function handle(): int
    {
        // Scheduled job: must cover orders from ALL platforms.
        $orders = Order::withoutTenantScope()
            ->where('status', 'pending')
            ->where(function ($query): void {
                $query->where('payment_status', 'pending')
                    ->orWhere('payment_status', 'failed');
            })
            ->where('created_at', '<=', now()->subMinutes(20))
            ->whereDoesntHave('payments', fn ($query) => $query->where('status', Payment::AWAITING_VERIFICATION)->where('gateway', '!=', 'sib'))
            ->lazyById();

        $cancelled = 0;

        foreach ($orders as $order) {
            $cancelled += DB::transaction(function () use ($order): int {
                $lockedOrder = Order::withoutTenantScope()->lockForUpdate()->find($order->id);
                if (! $lockedOrder || $lockedOrder->status !== 'pending'
                    || ! in_array($lockedOrder->payment_status, ['pending', 'failed'], true)
                    || $lockedOrder->payments()->withoutGlobalScope(TenantScope::class)
                        ->where('status', Payment::AWAITING_VERIFICATION)->where('gateway', '!=', 'sib')->exists()
                    || $lockedOrder->payments()->withoutGlobalScope(TenantScope::class)->where('status', 'paid')->exists()) {
                    return 0;
                }

                $sibUnresolved = $lockedOrder->payments()->withoutGlobalScope(TenantScope::class)
                    ->where('gateway', 'sib')
                    ->whereIn('status', ['processing', Payment::AWAITING_VERIFICATION])
                    ->exists();

                if ($sibUnresolved && $lockedOrder->created_at->copy()
                    ->addMinutes(20 + config('payment.drivers.sib.graceMinutes'))->isFuture()) {
                    return 0;
                }

                $processing = $lockedOrder->payments()->withoutGlobalScope(TenantScope::class)
                    ->where('gateway', '!=', 'sib')->where('status', 'processing')->latest('updated_at')->first();
                if ($processing && (! InventorySource::usesRahkaranInventory()
                    || $processing->updated_at->gt(now()->subMinutes(5)))) {
                    return 0;
                }

                $orderUpdates = [
                    'status' => 'cancelled',
                    'cancel_reason' => 'عدم پرداخت ظرف ۲۰ دقیقه',
                ];
                if ($lockedOrder->payment_status === 'pending') {
                    $orderUpdates['payment_status'] = 'failed';
                }

                $lockedOrder->update($orderUpdates);
                $lockedOrder->payments()->withoutGlobalScope(TenantScope::class)
                    ->where('status', 'pending')
                    ->update([
                        'status' => Payment::EXPIRED,
                        'description' => 'مهلت پرداخت سفارش به پایان رسید.',
                    ]);
                if ($processing || $sibUnresolved) {
                    $lockedOrder->addNote('نتیجهٔ پرداخت مشخص نشد و نیازمند تطبیق مالی است.', 'payment');
                    Log::warning('Expired order has an unresolved payment', [
                        'order_id' => $lockedOrder->id,
                        'payment_id' => $processing?->id,
                    ]);
                }

                return 1;
            }, attempts: 3);
        }

        if ($cancelled > 0) {
            $this->info("{$cancelled} سفارش پرداخت نشده لغو شد.");
        }

        return self::SUCCESS;
    }
}

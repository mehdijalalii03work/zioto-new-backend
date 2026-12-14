<?php

namespace App\Console\Commands;

use App\Support\TenantScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;

class ReconcileCancelledOrderPayments extends Command
{
    protected $signature = 'orders:reconcile-cancelled-payments {--apply : Apply the safe updates shown by the dry run} {--chunk=500 : Number of orders read per batch}';

    protected $description = 'Report or reconcile payment attempts for automatically cancelled unpaid orders';

    private const CANCEL_REASON = 'عدم پرداخت ظرف ۲۰ دقیقه';

    public function handle(): int
    {
        $summary = DB::table('orders')
            ->leftJoin('payments', 'payments.order_id', '=', 'orders.id')
            ->where('orders.status', 'cancelled')
            ->where('orders.cancel_reason', self::CANCEL_REASON)
            ->select([
                'orders.platform',
                'orders.payment_status as order_payment_status',
                'payments.gateway',
                'payments.status as payment_status',
            ])
            ->selectRaw('COUNT(DISTINCT orders.id) as orders_count')
            ->selectRaw('COUNT(payments.id) as payments_count')
            ->groupBy('orders.platform', 'orders.payment_status', 'payments.gateway', 'payments.status')
            ->orderBy('orders.platform')
            ->orderBy('orders.payment_status')
            ->orderBy('payments.gateway')
            ->orderBy('payments.status')
            ->get();

        $this->info($this->option('apply') ? 'گزارش پیش از اصلاح:' : 'گزارش dry-run؛ هیچ داده‌ای تغییر نکرد:');
        $this->table(
            ['پلتفرم', 'وضعیت پرداخت سفارش', 'درگاه', 'وضعیت تلاش پرداخت', 'تعداد سفارش', 'تعداد پرداخت'],
            $summary->map(fn (object $row): array => [
                $row->platform ?? '—',
                $row->order_payment_status ?? '—',
                $row->gateway ?? '—',
                $row->payment_status ?? 'بدون پرداخت',
                $row->orders_count,
                $row->payments_count,
            ])->all(),
        );

        if (! $this->option('apply')) {
            $this->comment('برای اعمال اصلاحات امن، فرمان را با --apply اجرا کنید.');

            return self::SUCCESS;
        }

        $ordersChanged = 0;
        $paymentsExpired = 0;
        $chunkSize = max(1, (int) $this->option('chunk'));

        Order::withoutTenantScope()
            ->where('status', 'cancelled')
            ->where('cancel_reason', self::CANCEL_REASON)
            ->orderBy('id')
            ->chunkById($chunkSize, function ($orders) use (&$ordersChanged, &$paymentsExpired): void {
                foreach ($orders as $order) {
                    [$orderWasUpdated, $expiredCount] = DB::transaction(function () use ($order): array {
                        $lockedOrder = Order::withoutTenantScope()->lockForUpdate()->find($order->id);
                        if (! $lockedOrder || $lockedOrder->status !== 'cancelled'
                            || $lockedOrder->cancel_reason !== self::CANCEL_REASON
                            || $lockedOrder->payments()->withoutGlobalScope(TenantScope::class)->where('status', 'paid')->exists()) {
                            return [false, 0];
                        }

                        $expiredCount = $lockedOrder->payments()->withoutGlobalScope(TenantScope::class)
                            ->where('status', 'pending')
                            ->update([
                                'status' => Payment::EXPIRED,
                                'description' => 'مهلت پرداخت سفارش به پایان رسید.',
                            ]);

                        $orderWasUpdated = $lockedOrder->payment_status === 'pending';

                        if ($orderWasUpdated) {
                            $lockedOrder->update(['payment_status' => 'failed']);
                        }

                        return [$orderWasUpdated, $expiredCount];
                    }, attempts: 3);

                    $ordersChanged += (int) $orderWasUpdated;
                    $paymentsExpired += $expiredCount;
                }
            });

        $this->info("اصلاح انجام شد: {$ordersChanged} سفارش و {$paymentsExpired} تلاش پرداخت.");
        $this->comment('تلاش‌های processing و awaiting_verify عمداً تغییر نکردند و نیازمند تطبیق مالی هستند.');

        return self::SUCCESS;
    }
}

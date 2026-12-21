<?php

namespace App\Jobs;

use App\Services\RahkaranInvoiceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Order\Models\Order;
use RuntimeException;

class SyncRahkaranInvoice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const ORDER_NOTE_ONLY_ERRORS = [
        'کد ملی مشتری برای یافتن حساب راهکاران موجود نیست.',
        'مشتری با مرکز فروش انتخاب شده مرتبط نیست.',
    ];

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public int $orderId)
    {
        $this->afterCommit();
    }

    public function handle(RahkaranInvoiceService $invoices): void
    {
        $order = Order::withoutTenantScope()->find($this->orderId);
        if (! $order) {
            return;
        }

        $result = $invoices->syncOrder($order);
        if (! $result['success']) {
            if (in_array($result['message'], self::ORDER_NOTE_ONLY_ERRORS, true)) {
                return;
            }

            Log::error('Rahkaran invoice sync failed', ['order_id' => $order->id, 'message' => $result['message']]);
            throw new RuntimeException($result['message']);
        }
    }
}

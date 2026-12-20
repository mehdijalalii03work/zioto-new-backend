<?php

namespace App\Observers;

use App\Services\Pricing\LaborSpendingService;
use Illuminate\Support\Facades\DB;
use Modules\Order\Models\Order;

class OrderLaborSpendingObserver
{
    public function __construct(private readonly LaborSpendingService $laborSpending) {}

    public function created(Order $order): void
    {
        if ($order->payment_status === 'paid') {
            $this->forgetAfterCommit([$order->user_id]);
        }
    }

    public function updated(Order $order): void
    {
        if (! $order->wasChanged(['user_id', 'payment_status', 'total_amount'])) {
            return;
        }

        $this->forgetAfterCommit([$order->getOriginal('user_id'), $order->user_id]);
    }

    public function deleted(Order $order): void
    {
        if ($order->payment_status === 'paid') {
            $this->forgetAfterCommit([$order->user_id]);
        }
    }

    public function restored(Order $order): void
    {
        if ($order->payment_status === 'paid') {
            $this->forgetAfterCommit([$order->user_id]);
        }
    }

    /** @param list<int|string|null> $userIds */
    private function forgetAfterCommit(array $userIds): void
    {
        $userIds = array_values(array_unique(array_filter(array_map(
            static fn (int|string|null $userId): ?int => $userId === null ? null : (int) $userId,
            $userIds,
        ))));

        DB::afterCommit(function () use ($userIds): void {
            foreach ($userIds as $userId) {
                $this->laborSpending->forgetForUser($userId);
            }
        });
    }
}

<?php

namespace App\Services\Pricing;

use Illuminate\Support\Facades\Cache;
use Modules\Order\Models\Order;

class LaborSpendingService
{
    private const PAID_TOTAL_CACHE_TTL_MINUTES = 30;

    public function successfulPaidOrderTotal(int $userId): int
    {
        return Cache::remember(
            $this->cacheKey($userId),
            now()->addMinutes(self::PAID_TOTAL_CACHE_TTL_MINUTES),
            static fn (): int => (int) Order::withoutTenantScope()
                ->where('user_id', $userId)
                ->where('payment_status', 'paid')
                ->sum('total_amount'),
        );
    }

    public function roleForUser(int $userId): string
    {
        return PricingSettings::laborRoleForSpend($this->successfulPaidOrderTotal($userId));
    }

    public function forgetForUser(?int $userId): void
    {
        if ($userId !== null && $userId > 0) {
            Cache::forget($this->cacheKey($userId));
        }
    }

    private function cacheKey(int $userId): string
    {
        return "pricing:labor:successful-paid-order-total:{$userId}";
    }
}

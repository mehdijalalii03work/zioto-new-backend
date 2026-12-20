<?php

namespace Tests\Feature\Services;

use App\Models\User;
use App\Services\Pricing\LaborCalculator;
use App\Services\Pricing\LaborSpendingService;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LaborSpendingServiceTest extends TestCase
{
    use RefreshDatabase;

    public static function roleSpendingBoundaries(): array
    {
        return [
            'zero is basic' => [0, 'basic'],
            'one below pro is basic' => [9999999999, 'basic'],
            'pro boundary is included' => [10000000000, 'pro'],
            'one below premium is pro' => [99999999999, 'pro'],
            'premium boundary is included' => [100000000000, 'premium'],
            'premium upper boundary is included' => [200000000000, 'premium'],
            'luxury begins above premium cap' => [200000000001, 'luxury'],
        ];
    }

    #[DataProvider('roleSpendingBoundaries')]
    public function test_role_is_selected_by_the_customer_total_of_paid_orders(int $totalPaidAmount, string $expectedRole): void
    {
        $user = User::factory()->create();
        Order::factory()->create([
            'user_id' => $user->id,
            'total_amount' => $totalPaidAmount,
            'payment_status' => 'paid',
        ]);

        $role = app(LaborCalculator::class)->getUserLaborRole($user->id);

        $this->assertSame($expectedRole, $role);
    }

    public function test_only_paid_order_totals_are_counted_and_payment_attempts_do_not_duplicate_an_order(): void
    {
        $user = User::factory()->create();
        $paidOrder = Order::factory()->create([
            'user_id' => $user->id,
            'total_amount' => 4000000000,
            'payment_status' => 'paid',
        ]);
        Order::factory()->create([
            'user_id' => $user->id,
            'platform' => 'nopay',
            'total_amount' => 6000000000,
            'payment_status' => 'paid',
        ]);
        Order::factory()->create([
            'user_id' => $user->id,
            'platform' => 'tapsi',
            'total_amount' => 90000000000,
            'payment_status' => 'pending',
        ]);

        foreach (['payment-attempt-1', 'payment-attempt-2'] as $transactionId) {
            Payment::create([
                'user_id' => $user->id,
                'order_id' => $paidOrder->id,
                'platform' => 'main',
                'transaction_id' => $transactionId,
                'amount' => 4000000000,
                'status' => 'paid',
            ]);
        }

        $role = app(LaborCalculator::class)->getUserLaborRole($user->id);

        $this->assertSame('pro', $role);
    }

    public function test_repeated_role_lookups_aggregate_paid_orders_once_per_calculator_instance(): void
    {
        $user = User::factory()->create();
        Order::factory()->create([
            'user_id' => $user->id,
            'total_amount' => 10000000000,
            'payment_status' => 'paid',
        ]);
        app(LaborSpendingService::class)->forgetForUser($user->id);
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $labor = app(LaborCalculator::class);
            $firstRole = $labor->getUserLaborRole($user->id);
            $secondRole = $labor->getUserLaborRole($user->id);
            $aggregateQueries = array_filter(
                DB::getQueryLog(),
                static fn (array $query): bool => str_contains(strtolower($query['query']), 'sum('),
            );
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame('pro', $firstRole);
        $this->assertSame('pro', $secondRole);
        $this->assertCount(1, $aggregateQueries);
    }

    public function test_paid_total_cache_is_invalidated_when_order_payment_amount_owner_or_deletion_changes(): void
    {
        $firstUser = User::factory()->create();
        $secondUser = User::factory()->create();

        $this->assertSame('basic', app(LaborCalculator::class)->getUserLaborRole($firstUser->id));
        $this->assertSame('basic', app(LaborCalculator::class)->getUserLaborRole($secondUser->id));

        $order = Order::factory()->create([
            'user_id' => $firstUser->id,
            'total_amount' => 10000000000,
            'payment_status' => 'paid',
        ]);

        $this->assertSame('pro', app(LaborCalculator::class)->getUserLaborRole($firstUser->id));

        $connection = DB::connection();
        $transactionsManager = app('db.transactions');
        $connection->setTransactionManager(new DatabaseTransactionsManager([]));

        try {
            $order->update(['user_id' => $secondUser->id]);

            $this->assertSame('basic', app(LaborCalculator::class)->getUserLaborRole($firstUser->id));
            $this->assertSame('pro', app(LaborCalculator::class)->getUserLaborRole($secondUser->id));

            $order->update(['total_amount' => 200000000000]);

            $this->assertSame('premium', app(LaborCalculator::class)->getUserLaborRole($secondUser->id));

            $order->update(['payment_status' => 'pending']);

            $this->assertSame('basic', app(LaborCalculator::class)->getUserLaborRole($secondUser->id));

            $order->update(['payment_status' => 'paid']);
            $order->delete();

            $this->assertSame('basic', app(LaborCalculator::class)->getUserLaborRole($secondUser->id));

            $order->restore();

            $this->assertSame('premium', app(LaborCalculator::class)->getUserLaborRole($secondUser->id));
        } finally {
            $connection->setTransactionManager($transactionsManager);
        }
    }
}

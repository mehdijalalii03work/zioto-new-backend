<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Pages\Reports\DuelReport;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;
use Modules\Product\Models\Product;
use Tests\TestCase;

class DuelReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_duel_report_page_exists(): void
    {
        $this->assertTrue(class_exists(DuelReport::class));
        $this->assertSame('heroicon-o-arrows-right-left', DuelReport::getNavigationIcon());
    }

    public function test_duel_report_separates_main_platform_orders_and_tapsi_shop_orders(): void
    {
        $this->createOrder('main', 'parsian', 100000);
        $this->createOrder('main', 'sadad', 150000);
        $this->createOrder('main', 'digipay', 200000);
        $this->createOrder('main', 'smartis', 500000);
        $this->createOrder('main', 'kamanlend', 600000);
        $this->createOrder('main', 'nopay', 700000);
        $this->createOrder('tapsi', 'parsian', 300000, 'completed', '9');
        $this->createOrder('tapsi', 'digipay', 400000, 'completed', '9');

        $component = Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(DuelReport::class)
            ->call('loadReport')
            ->assertSee('فروش نقدی پارسیان از سایت زیوتو')
            ->assertSee('فروش نقدی سداد از سایت زیوتو')
            ->assertSee('فروش نقدی از سایت زیوتو')
            ->assertSee('فروش اقساطی دیجی‌پی از سایت زیوتو')
            ->assertSee('فروش اقساطی اسمارتیز از سایت زیوتو')
            ->assertSee('فروش اقساطی کمان‌لند از سایت زیوتو')
            ->assertSee('فروش نوپی از سایت زیوتو')
            ->assertSee('فروش تپسی‌شاپ');

        $reports = $component->get('reports');

        $this->assertSame(100000, (int) $reports['parsian']->first()['total_rial']);
        $this->assertSame(150000, (int) $reports['sadad']->first()['total_rial']);
        $this->assertSame(250000, (int) $reports['site']->first()['total_rial']);
        $this->assertSame(700000, (int) $reports['tapsi']->first()['total_rial']);
        $this->assertSame(200000, (int) $reports['digipay']->first()['total_rial']);
        $this->assertSame(500000, (int) $reports['smartis']->first()['total_rial']);
        $this->assertSame(600000, (int) $reports['kamanlend']->first()['total_rial']);
        $this->assertSame(700000, (int) $reports['nopay']->first()['total_rial']);
    }

    public function test_digipay_order_with_multiple_payments_is_excluded_from_the_site_table(): void
    {
        $order = $this->createOrder('main', 'parsian', 100000);

        Payment::create([
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'transaction_id' => 'duel-digipay-'.uniqid(),
            'amount' => 100000,
            'payment_method' => 'online',
            'gateway' => 'digipay',
            'status' => 'paid',
        ]);

        $reports = Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(DuelReport::class)
            ->call('loadReport')
            ->get('reports');

        $this->assertCount(0, $reports['site']);
        $this->assertSame(100000, (int) $reports['digipay']->first()['total_rial']);
    }

    public function test_smartis_order_with_multiple_payments_is_excluded_from_the_site_table(): void
    {
        $order = $this->createOrder('main', 'parsian', 100000);

        Payment::create([
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'transaction_id' => 'duel-smartis-'.uniqid(),
            'amount' => 100000,
            'payment_method' => 'online',
            'gateway' => 'smartis',
            'status' => 'paid',
        ]);

        $reports = Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(DuelReport::class)
            ->call('loadReport')
            ->get('reports');

        $this->assertCount(0, $reports['site']);
        $this->assertSame(100000, (int) $reports['smartis']->first()['total_rial']);
    }

    public function test_failed_gateway_retry_does_not_duplicate_order_across_cash_gateway_tables(): void
    {
        $order = $this->createOrder('main', 'parsian', 100000);

        Payment::create([
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'transaction_id' => 'duel-sadad-'.uniqid(),
            'amount' => 100000,
            'payment_method' => 'online',
            'gateway' => 'sadad',
            'status' => 'failed',
        ]);

        $reports = Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(DuelReport::class)
            ->call('loadReport')
            ->get('reports');

        $parsianTotal = (int) $reports['parsian']->sum('total_rial');
        $sadadTotal = (int) $reports['sadad']->sum('total_rial');
        $siteTotal = (int) $reports['site']->sum('total_rial');

        $this->assertSame($siteTotal, $parsianTotal + $sadadTotal);
        $this->assertSame(100000, $parsianTotal);
        $this->assertSame(0, $sadadTotal);
    }

    public function test_smartis_total_uses_final_order_amount_including_charges(): void
    {
        $order = $this->createOrder('main', 'smartis', 1000000);
        $order->update(['total_amount' => 1140000]);

        $component = Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(DuelReport::class)
            ->call('loadReport')
            ->assertSee('مبلغ نهایی سفارش‌ها (ریال)');

        $row = $component->get('reports')['smartis']->first();

        $this->assertSame(1140000, (int) $row['total_rial']);
        $this->assertSame(1000000, (int) $row['bar_rial']);
    }

    public function test_duel_report_includes_pending_tapsi_but_excludes_pending_and_other_platform_site_orders(): void
    {
        $this->createOrder('tapsi', 'parsian', 600000, 'pending', '4');
        $this->createOrder('main', 'parsian', 700000, 'pending');
        $this->createOrder('partner', 'parsian', 800000);

        $reports = Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(DuelReport::class)
            ->call('loadReport')
            ->get('reports');

        $this->assertCount(0, $reports['site']);
        $this->assertSame(600000, (int) $reports['tapsi']->first()['total_rial']);
    }

    private function createOrder(string $platform, string $gateway, int $amount, string $status = 'completed', ?string $tapsiStatus = null): Order
    {
        $order = Order::factory()->create([
            'platform' => $platform,
            'status' => $status,
            'total_amount' => $amount,
            'tapsi_order_status_id' => $tapsiStatus,
        ]);

        Payment::create([
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'transaction_id' => 'duel-'.uniqid(),
            'amount' => $amount,
            'payment_method' => 'online',
            'gateway' => $gateway,
            'status' => 'paid',
        ]);

        $product = Product::create([
            'name' => 'شمش طلا '.uniqid(),
            'slug' => 'duel-report-'.uniqid(),
            'price' => $amount,
            'stock_quantity' => 10,
            'metal_type' => 'gold',
            'form' => 'shammesh',
            'weight' => 1,
        ]);

        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_price' => $amount,
            'quantity' => 1,
            'subtotal' => $amount,
        ]);

        return $order;
    }
}

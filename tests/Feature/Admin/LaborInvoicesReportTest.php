<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Pages\Reports\LaborInvoicesReport;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Order\Models\Order;
use Modules\Product\Models\Product;
use Tests\TestCase;

class LaborInvoicesReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_report_includes_item_labor_cost_in_daily_total_and_green_column(): void
    {
        $this->assertSame('گزارش اجرت و فاکتورها', LaborInvoicesReport::getNavigationLabel());

        $user = User::factory()->create()->assignRole(Role::Admin->value);
        $product = Product::create([
            'name' => 'شمش طلا',
            'slug' => 'gold-bar-report-test',
            'metal_type' => 'gold',
            'form' => 'shammesh',
            'weight' => 2,
            'price' => 100000,
        ]);
        $order = Order::factory()->create([
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_price' => 120000,
            'quantity' => 2,
            'subtotal' => 240000,
            'labor_cost' => 10000,
        ]);

        $component = Livewire::actingAs($user, 'web')
            ->test(LaborInvoicesReport::class)
            ->assertSee('فیلترها')
            ->call('loadReport')
            ->assertSee('اجرت (ریال)')
            ->assertSee('200,000')
            ->assertSeeHtml('background-color: greenyellow');

        $this->assertSame(200000.0, (float) $component->get('report')->first()['labor_rial']);
    }

    public function test_daily_total_uses_final_order_amount_including_charges(): void
    {
        $product = Product::create([
            'name' => 'شمش طلا',
            'slug' => 'gold-bar-final-total-test',
            'metal_type' => 'gold',
            'form' => 'shammesh',
            'weight' => 1,
            'price' => 1000000,
        ]);
        $order = Order::factory()->create([
            'status' => 'completed',
            'total_amount' => 1140000,
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_price' => 1000000,
            'quantity' => 1,
            'subtotal' => 1000000,
        ]);

        $component = Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(LaborInvoicesReport::class)
            ->call('loadReport')
            ->assertSee('مبلغ نهایی سفارش‌ها (ریال)');

        $row = $component->get('report')->first();

        $this->assertSame(1140000, (int) $row['total_rial']);
        $this->assertSame(1000000, (int) $row['bar_rial']);
    }

    public function test_labor_invoice_report_filters_by_platform_and_defaults_to_all_platforms(): void
    {
        $this->createOrder('main', 'پلتفرم زیوتو', 100000);
        $this->createOrder('tapsi', 'پلتفرم تپسی', 250000);

        $component = Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(LaborInvoicesReport::class)
            ->assertSee('پلتفرم')
            ->assertSet('platform', 'all')
            ->call('loadReport');

        $this->assertSame(350000, (int) $component->get('report')->sum('total_rial'));

        $component->set('platform', 'tapsi')->call('loadReport');

        $this->assertSame(250000, (int) $component->get('report')->sum('total_rial'));
    }

    private function createOrder(string $platform, string $productName, int $amount): void
    {
        $order = Order::factory()->create([
            'platform' => $platform,
            'status' => 'completed',
            'total_amount' => $amount,
        ]);

        $product = Product::create([
            'name' => $productName,
            'slug' => 'labor-platform-'.uniqid(),
            'price' => $amount,
            'stock_quantity' => 1,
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
    }
}

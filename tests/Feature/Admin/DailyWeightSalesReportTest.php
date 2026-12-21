<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Pages\Reports\DailyWeightSalesReport;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Order\Models\Order;
use Modules\Product\Models\Product;
use Tests\TestCase;

class DailyWeightSalesReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_daily_report_groups_sales_by_date_and_product_category(): void
    {
        $this->assertSame(3, DailyWeightSalesReport::getNavigationSort());

        $order = Order::factory()->create([
            'platform' => 'main',
            'status' => 'completed',
            'total_amount' => 1000000,
        ]);

        $this->addProductItem($order, 'شمش', 'gold', 'shammesh', 2, 1.5, 400000);
        $this->addProductItem($order, 'زیورآلات', 'gold', 'saachmeh', 1, 0.5, 100000);
        $this->addProductItem($order, 'پلاک', 'gold', 'pelak', 2, 0.25, 200000);
        $this->addProductItem($order, 'نقره', 'silver', null, 3, 20, 300000);

        $component = Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(DailyWeightSalesReport::class)
            ->assertSee('فیلترها')
            ->assertSee('پلتفرم')
            ->assertSet('platform', 'all')
            ->call('loadReport');

        $component->assertSee('گزارش روزانه؛ شمش طلا، پلاک و نقره')
            ->assertDontSee('زیورآلات ۷۵۰');

        $report = $component->get('report');

        $this->assertCount(1, $report);
        $this->assertSame(8, $report[0]['total_items']);
        $this->assertSame(2, $report[0]['categories']['gold_bar']['quantity']);
        $this->assertArrayNotHasKey('gold_750', $report[0]['categories']);
        $this->assertSame(2, $report[0]['categories']['plaque']['quantity']);
        $this->assertSame(3, $report[0]['categories']['silver']['quantity']);
        $this->assertSame(1000000.0, $component->get('dailySummary')['total_rial']);

        $component->call('togglePresentation')
            ->assertSee('گزارش شمش طلا')
            ->assertSee('جمع این گروه');

        $component->call('selectCategory', 'silver')
            ->assertSee('گزارش نقره')
            ->assertSee('300,000');
    }

    public function test_daily_report_exports_an_excel_file(): void
    {
        $this->createSimpleOrder();

        Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(DailyWeightSalesReport::class)
            ->call('exportExcel')
            ->assertFileDownloaded();
    }

    public function test_daily_report_filters_sales_by_platform(): void
    {
        $this->createSimpleOrder('main', 100000);
        $this->createSimpleOrder('tapsi', 250000);

        $component = Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(DailyWeightSalesReport::class)
            ->call('loadReport');

        $this->assertSame(350000, (int) $component->get('report')->sum('total_rial'));

        $component->set('platform', 'tapsi')->call('loadReport');

        $this->assertSame(250000, (int) $component->get('report')->sum('total_rial'));
    }

    private function createSimpleOrder(string $platform = 'main', int $amount = 100000): void
    {
        $order = Order::factory()->create([
            'platform' => $platform,
            'status' => 'completed',
            'total_amount' => $amount,
        ]);

        $this->addProductItem($order, 'شمش', 'gold', 'shammesh', 1, 1, $amount);
    }

    private function addProductItem(Order $order, string $name, string $metalType, ?string $form, int $quantity, float $weight, int $amount): void
    {
        $product = Product::create([
            'name' => $name,
            'slug' => 'daily-weight-'.uniqid(),
            'price' => $amount,
            'stock_quantity' => 10,
            'metal_type' => $metalType,
            'form' => $form,
            'weight' => $weight,
        ]);

        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $name,
            'product_price' => $amount,
            'quantity' => $quantity,
            'subtotal' => $amount,
        ]);
    }
}

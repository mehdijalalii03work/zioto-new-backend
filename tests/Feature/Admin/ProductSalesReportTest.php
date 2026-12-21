<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Pages\Reports\ProductSalesReport;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Order\Models\Order;
use Modules\Product\Models\Product;
use Tests\TestCase;

class ProductSalesReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_product_sales_report_can_filter_by_platform(): void
    {
        $this->createOrderWithProduct('main', 'محصول زیوتو');
        $this->createOrderWithProduct('tapsi', 'محصول تپسی');

        Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(ProductSalesReport::class)
            ->assertSee('فیلترها')
            ->assertSee('پلتفرم')
            ->set('platform', 'main')
            ->call('loadReport')
            ->assertSee('محصول زیوتو')
            ->assertDontSee('محصول تپسی');
    }

    private function createOrderWithProduct(string $platform, string $productName): void
    {
        $order = Order::factory()->create([
            'platform' => $platform,
            'status' => 'completed',
        ]);

        $product = Product::create([
            'name' => $productName,
            'slug' => 'product-sales-'.uniqid(),
            'price' => 100000,
            'stock_quantity' => 1,
            'metal_type' => 'gold',
            'form' => 'shammesh',
            'weight' => 1,
        ]);

        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_price' => 100000,
            'quantity' => 1,
            'subtotal' => 100000,
        ]);
    }
}

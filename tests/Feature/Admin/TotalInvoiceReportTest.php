<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Pages\Reports\TotalInvoiceReport;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Order\Models\Order;
use Modules\Product\Models\Product;
use Tests\TestCase;

class TotalInvoiceReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_total_invoice_report_defaults_to_all_platforms_and_filters_when_selected(): void
    {
        $this->createOrderWithProduct('main', 'محصول زیوتو');
        $this->createOrderWithProduct('tapsi', 'محصول تپسی');

        $component = Livewire::actingAs(User::factory()->create()->assignRole(Role::Admin->value), 'web')
            ->test(TotalInvoiceReport::class)
            ->assertSee('فیلترها')
            ->assertSee('پلتفرم')
            ->assertSet('platform', 'all')
            ->call('loadReport');

        $this->assertSame(2, (int) $component->get('report')->sum('invoice_count'));

        $component->set('platform', 'tapsi')->call('loadReport');

        $this->assertSame(1, (int) $component->get('report')->sum('invoice_count'));
    }

    private function createOrderWithProduct(string $platform, string $productName): void
    {
        $order = Order::factory()->create([
            'platform' => $platform,
            'status' => 'completed',
        ]);

        $product = Product::create([
            'name' => $productName,
            'slug' => 'total-invoice-report-'.uniqid(),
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

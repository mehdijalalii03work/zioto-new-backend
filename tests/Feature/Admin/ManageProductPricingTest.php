<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Pages\Products\ManageProductPricing;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Product\Models\Product;
use Tests\TestCase;

class ManageProductPricingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    private function product(): Product
    {
        return Product::create([
            'name' => 'شمش طلا ۰/۵ گرم',
            'slug' => 'gold-bar-05',
            'price_type' => 'dynamic',
            'price_board_item' => 'Gold9999_Sell',
            'weight' => '0.50',
            'price' => 1,
        ]);
    }

    public function test_labor_percent_is_shown_and_saved_as_coefficient(): void
    {
        $product = $this->product();
        $user = User::factory()->create()->assignRole(Role::Admin->value);

        $component = Livewire::actingAs($user, 'web')
            ->test(ManageProductPricing::class)
            ->assertSuccessful()
            // Pin the tab: the default active period follows the wall clock.
            ->call('setPeriod', 'daily')
            // The default coefficient (1.0) is presented as 100%.
            ->assertSet("values.{$product->id}.daily.basic", 100)
            ->assertSee("wire:model=\"values.{$product->id}.daily.basic\"", false)
            ->call('setPeriod', 'nightly')
            ->assertSet('activePeriod', 'nightly')
            ->call('setPeriod', 'daily')
            ->call('toggleEdit')
            ->set("values.{$product->id}.daily.basic", 7.7)
            ->call('save');

        $matrix = $product->fresh()->labor_coefficients;

        $this->assertEqualsWithDelta(0.077, $matrix['daily']['basic'] ?? null, 1e-9);
        // Cells left untouched keep the 100% default.
        $this->assertEqualsWithDelta(1.0, $matrix['daily']['pro'] ?? null, 1e-9);
        $this->assertEqualsWithDelta(1.0, $matrix['nightly']['basic'] ?? null, 1e-9);
        $this->assertFalse($component->get('isEditing'));
    }

    public function test_labor_percent_preserves_precision_for_price_calibration(): void
    {
        $product = $this->product();
        $user = User::factory()->create()->assignRole(Role::Admin->value);

        Livewire::actingAs($user, 'web')
            ->test(ManageProductPricing::class)
            ->call('toggleEdit')
            ->set("values.{$product->id}.daily.basic", 2.3000967)
            ->call('save');

        $this->assertSame(0.023000967, $product->fresh()->labor_coefficients['daily']['basic']);
    }

    public function test_page_renders_the_matrix_table(): void
    {
        $this->product();
        $user = User::factory()->create()->assignRole(Role::Admin->value);

        $this->actingAs($user, 'web')
            ->get('/admin/products/manage-pricing')
            ->assertOk()
            ->assertSee('درصد اجرت هر محصول')
            ->assertSee('وزن (گرم)')
            ->assertSee('شمش طلا ۰/۵ گرم')
            ->assertSee('روزانه')
            ->assertSee('مشتری سطح پایه')
            ->assertSee('٪');
    }

    public function test_non_numeric_values_keep_the_stored_coefficient(): void
    {
        $product = $this->product();
        $product->update(['labor_coefficients' => ['daily' => ['basic' => 0.077]]]);

        $user = User::factory()->create()->assignRole(Role::Admin->value);

        Livewire::actingAs($user, 'web')
            ->test(ManageProductPricing::class)
            ->call('toggleEdit')
            ->set("values.{$product->id}.daily.basic", '')
            ->call('save');

        $matrix = $product->fresh()->labor_coefficients;

        $this->assertEqualsWithDelta(0.077, $matrix['daily']['basic'] ?? null, 1e-9);
    }

    public function test_daily_and_nightly_values_are_saved_independently(): void
    {
        $product = $this->product();
        $user = User::factory()->create()->assignRole(Role::Admin->value);

        Livewire::actingAs($user, 'web')
            ->test(ManageProductPricing::class)
            ->call('toggleEdit')
            ->set("values.{$product->id}.daily.basic", 7.7)
            ->call('setPeriod', 'nightly')
            ->set("values.{$product->id}.nightly.basic", 8.5)
            ->call('save');

        $matrix = $product->fresh()->labor_coefficients;

        $this->assertEqualsWithDelta(0.077, $matrix['daily']['basic'] ?? null, 1e-9);
        $this->assertEqualsWithDelta(0.085, $matrix['nightly']['basic'] ?? null, 1e-9);
    }

    public function test_each_period_renders_distinct_cell_keys(): void
    {
        $product = $this->product();
        $user = User::factory()->create()->assignRole(Role::Admin->value);

        $component = Livewire::actingAs($user, 'web')
            ->test(ManageProductPricing::class)
            ->call('setPeriod', 'daily')
            ->assertSee('wire:key="cell-'.$product->id.'-daily-basic"', false)
            ->call('setPeriod', 'nightly')
            ->assertSee('wire:key="cell-'.$product->id.'-nightly-basic"', false)
            ->assertDontSee('wire:key="cell-'.$product->id.'-daily-basic"', false);

        $component->call('setPeriod', 'daily')
            ->assertSee('wire:key="cell-'.$product->id.'-daily-basic"', false);
    }

    public function test_bulk_nightly_percent_fills_nightly_from_daily(): void
    {
        $product = $this->product();
        $user = User::factory()->create()->assignRole(Role::Admin->value);

        Livewire::actingAs($user, 'web')
            ->test(ManageProductPricing::class)
            ->call('toggleEdit')
            ->set("values.{$product->id}.daily.basic", 10)
            ->set('bulkNightlyPercent', '20')
            ->call('applyBulkNightlyPercent')
            ->assertSet("values.{$product->id}.nightly.basic", 12.0)
            ->assertSet("values.{$product->id}.daily.basic", 10)
            ->call('save');

        $matrix = $product->fresh()->labor_coefficients;

        $this->assertEqualsWithDelta(0.10, $matrix['daily']['basic'] ?? null, 1e-9);
        $this->assertEqualsWithDelta(0.12, $matrix['nightly']['basic'] ?? null, 1e-9);
    }

    public function test_bulk_nightly_percent_rejects_invalid_input(): void
    {
        $product = $this->product();
        $user = User::factory()->create()->assignRole(Role::Admin->value);

        Livewire::actingAs($user, 'web')
            ->test(ManageProductPricing::class)
            ->call('toggleEdit')
            ->set("values.{$product->id}.daily.basic", 10)
            ->set('bulkNightlyPercent', 'abc')
            ->call('applyBulkNightlyPercent')
            ->assertSet("values.{$product->id}.nightly.basic", 100);
    }

    public function test_bulk_role_percentages_fill_every_role_from_basic_for_all_products_and_periods(): void
    {
        $firstProduct = $this->product();
        $secondProduct = Product::create([
            'name' => 'شمش طلا ۱ گرم',
            'slug' => 'gold-bar-1',
            'price_type' => 'dynamic',
            'price_board_item' => 'Gold9999_Sell',
            'weight' => '1.00',
            'price' => 1,
            'labor_coefficients' => [
                'daily' => ['basic' => 0.2],
                'nightly' => ['basic' => 0.4],
            ],
        ]);
        $firstProduct->update(['labor_coefficients' => [
            'daily' => ['basic' => 0.1],
            'nightly' => ['basic' => 0.3],
        ]]);
        $user = User::factory()->create()->assignRole(Role::Admin->value);

        $component = Livewire::actingAs($user, 'web')
            ->test(ManageProductPricing::class)
            ->call('toggleEdit')
            ->assertSet('bulkRolePercentages.pro', '100')
            ->assertSet('bulkRolePercentages.premium', '100')
            ->assertSet('bulkRolePercentages.luxury', '100')
            ->set('bulkRolePercentages.pro', '95')
            ->set('bulkRolePercentages.premium', '90')
            ->set('bulkRolePercentages.luxury', '85')
            ->call('applyBulkRolePercentages')
            ->assertSet("values.{$firstProduct->id}.daily.pro", 9.5)
            ->assertSet("values.{$firstProduct->id}.nightly.premium", 27.0)
            ->assertSet("values.{$secondProduct->id}.daily.luxury", 17.0)
            ->assertSet("values.{$secondProduct->id}.nightly.pro", 38.0)
            ->set("values.{$firstProduct->id}.daily.pro", 8.25)
            ->call('save');

        $this->assertSame(0.0825, $firstProduct->fresh()->labor_coefficients['daily']['pro']);
        $this->assertSame(0.27, $firstProduct->fresh()->labor_coefficients['nightly']['premium']);
        $this->assertSame(0.17, $secondProduct->fresh()->labor_coefficients['daily']['luxury']);
        $this->assertSame(0.38, $secondProduct->fresh()->labor_coefficients['nightly']['pro']);
        $this->assertSame([
            'pro' => '95',
            'premium' => '90',
            'luxury' => '85',
        ], Setting::getValue('zioto_pricing_labor_role_percentages'));
        $this->assertFalse($component->get('isEditing'));

        Livewire::actingAs($user, 'web')
            ->test(ManageProductPricing::class)
            ->assertSet('bulkRolePercentages.pro', '95')
            ->assertSet('bulkRolePercentages.premium', '90')
            ->assertSet('bulkRolePercentages.luxury', '85');
    }

    public function test_bulk_role_percentages_reject_invalid_input_without_changing_values(): void
    {
        $product = $this->product();
        $user = User::factory()->create()->assignRole(Role::Admin->value);

        Livewire::actingAs($user, 'web')
            ->test(ManageProductPricing::class)
            ->call('toggleEdit')
            ->set("values.{$product->id}.daily.pro", 42)
            ->set('bulkRolePercentages.pro', '1001')
            ->call('applyBulkRolePercentages')
            ->assertNotified('خطا')
            ->assertSet("values.{$product->id}.daily.pro", 42);
    }

    public function test_page_renders_bulk_percent_inputs_for_non_default_roles_only(): void
    {
        $this->product();
        $user = User::factory()->create()->assignRole(Role::Admin->value);

        Livewire::actingAs($user, 'web')
            ->test(ManageProductPricing::class)
            ->call('toggleEdit')
            ->assertSee('درصد نقش‌ها نسبت به پایه')
            ->assertSee('مقدارهای فعلی نقش‌ها را در جدول جایگزین می‌کنند')
            ->assertSee('bulkRolePercentages.pro')
            ->assertSee('bulkRolePercentages.premium')
            ->assertSee('bulkRolePercentages.luxury')
            ->assertDontSee('bulkRolePercentages.basic');
    }
}

<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Pages\Pricing\LaborSettingsPage;
use App\Models\Setting;
use App\Models\User;
use App\Services\Pricing\LaborCalculator;
use App\Services\Pricing\PricingSettings;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Order\Models\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LaborSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public static function invalidTimePeriods(): array
    {
        return [
            'nightly period removed' => [[
                ['slug' => 'daily', 'name' => 'روزانه', 'start' => '11:00', 'end' => '18:00'],
            ]],
            'nightly period renamed' => [[
                ['slug' => 'daily', 'name' => 'روزانه', 'start' => '11:00', 'end' => '18:00'],
                ['slug' => 'night', 'name' => 'شبانه', 'start' => '18:00', 'end' => '11:00'],
            ]],
        ];
    }

    #[DataProvider('invalidTimePeriods')]
    public function test_admin_cannot_remove_or_rename_the_nightly_period(array $timePeriods): void
    {
        $user = User::factory()->create()->assignRole(Role::Admin->value);
        $originalPeriods = [
            ['slug' => 'daily', 'name' => 'روزانه', 'start' => '11:00', 'end' => '18:00'],
            ['slug' => 'nightly', 'name' => 'شبانه', 'start' => '18:00', 'end' => '11:00'],
        ];

        Setting::create([
            'key' => 'zioto_pricing_time_periods',
            'value' => json_encode($originalPeriods),
            'type' => 'json',
            'category' => 'pricing',
            'label' => 'بازه‌های زمانی',
        ]);

        Livewire::actingAs($user, 'web')
            ->test(LaborSettingsPage::class)
            ->fillForm(['time_periods' => $timePeriods])
            ->call('save')
            ->assertNotified('شناسه بازه nightly الزامی است');

        $this->assertSame(json_encode($originalPeriods), Setting::where('key', 'zioto_pricing_time_periods')->value('value'));
    }

    public function test_admin_can_change_spending_ranges_and_the_new_ranges_apply_immediately(): void
    {
        $roles = PricingSettings::DEFAULT_LABOR_ROLES;
        $roles[0]['spending_to'] = 20000000000;
        $roles[1]['spending_from'] = 20000000000;
        $user = User::factory()->create()->assignRole(Role::Admin->value);
        $customer = User::factory()->create();
        Order::factory()->create([
            'user_id' => $customer->id,
            'total_amount' => 15000000000,
            'payment_status' => 'paid',
        ]);

        Livewire::actingAs($user, 'web')
            ->test(LaborSettingsPage::class)
            ->fillForm(['labor_roles' => $roles])
            ->call('save')
            ->assertNotified('نقش‌ها و بازه‌ها ذخیره شد');

        $this->assertSame(20000000000, PricingSettings::laborRoles()[0]['spending_to']);
        $this->assertSame('basic', app(LaborCalculator::class)->getUserLaborRole($customer->id));
    }

    public function test_admin_cannot_save_spending_ranges_with_a_gap_or_overlap(): void
    {
        $user = User::factory()->create()->assignRole(Role::Admin->value);

        foreach (['gap', 'overlap'] as $case) {
            $roles = PricingSettings::DEFAULT_LABOR_ROLES;

            if ($case === 'gap') {
                $roles[1]['spending_from'] = 10000000001;
            } else {
                $roles[0]['spending_to_operator'] = '<=';
            }

            Livewire::actingAs($user, 'web')
                ->test(LaborSettingsPage::class)
                ->fillForm(['labor_roles' => $roles])
                ->call('save')
                ->assertNotified('بازه‌های سطح اجرت معتبر نیستند');

            $this->assertFalse(Setting::where('key', 'zioto_pricing_labor_roles')->exists());
        }
    }

    public function test_labor_roles_form_exposes_dynamic_spending_range_controls(): void
    {
        $user = User::factory()->create()->assignRole(Role::Admin->value);

        Livewire::actingAs($user, 'web')
            ->test(LaborSettingsPage::class)
            ->assertSee('عملگر شروع')
            ->assertSee('از (ریال)')
            ->assertSee('عملگر پایان')
            ->assertSee('تا (ریال)');
    }
}

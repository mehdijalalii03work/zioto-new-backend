<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\TapsiIntegrationActivity;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class TapsiIntegrationActivityWidgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
        config(['cache.stores.redis' => ['driver' => 'array', 'serialize' => false]]);
        config(['sms.smsir.api_key' => 'test-key']);
    }

    public function test_admin_sees_tapsi_activity_dates_with_time_before_jalali_date(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        Cache::store('redis')->put('dashboard:last_successful_tapsi_price_push_at', '2026-12-19T16:20:06+03:30');
        Cache::store('redis')->put('dashboard:last_tapsi_webhook_at', '2026-12-19T16:20:06+03:30');
        Http::fake(['api.sms.ir/v1/credit' => Http::response([
            'status' => 1,
            'message' => 'موفق',
            'data' => 1417,
        ])]);

        Livewire::actingAs($admin, 'web')
            ->test(TapsiIntegrationActivity::class)
            ->assertSee('16:20 1405/09/28')
            ->assertDontSee('16:20:06')
            ->assertSee('1,417 پیامک')
            ->assertSeeInOrder([
                'اعتبار باقی‌مانده',
                'آخرین ارسال موفق قیمت به تپسی‌شاپ',
                'آخرین فراخوانی وب‌هوک تپسی‌شاپ',
            ]);
    }

    public function test_dashboard_subheading_shows_persian_jalali_weekday_and_date(): void
    {
        Carbon::setTestNow('2026-12-19 12:00:00');

        $this->assertSame('شنبه ۲۸ آذر ۱۴۰۵', app(Dashboard::class)->getSubheading());

        Carbon::setTestNow();
    }

    public function test_tapsi_timestamps_from_a_different_day_are_highlighted_red(): void
    {
        Carbon::setTestNow('2026-12-19 12:00:00');
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        Cache::store('redis')->put('dashboard:last_successful_tapsi_price_push_at', '2026-12-18T16:20:06+03:30');
        Cache::store('redis')->put('dashboard:last_tapsi_webhook_at', '2026-12-19T10:20:06+03:30');
        Http::fake(['api.sms.ir/v1/credit' => Http::response(['status' => 1, 'data' => 1417])]);

        Livewire::actingAs($admin, 'web')
            ->test(TapsiIntegrationActivity::class)
            ->assertSee('fi-color-danger')
            ->assertSee('fi-color-primary');

        Carbon::setTestNow();
    }
}

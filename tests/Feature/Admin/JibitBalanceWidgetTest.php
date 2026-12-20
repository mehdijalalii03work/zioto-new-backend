<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\JibitBalance;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class JibitBalanceWidgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
        config([
            'services.jibit_ppg.api_key' => 'jibit-test-api-key',
            'services.jibit_ppg.secret_key' => 'jibit-test-secret-key',
            'sms.smsir.api_key' => 'smsir-test-key',
        ]);
    }

    public function test_widget_fetches_and_displays_the_jibit_waw_balance(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.sms.ir/v1/credit' => Http::response(['status' => 1, 'data' => 912]),
            'napi.jibit.ir/ppg/v3/tokens' => Http::response(['accessToken' => 'jibit-access-token']),
            'napi.jibit.ir/ppg/v3/balances' => Http::response(['balances' => [
                ['balanceType' => 'STL', 'amount' => 999999, 'currency' => 'IRR'],
                ['balanceType' => 'WAW', 'amount' => 14309900, 'currency' => 'IRR'],
                ['balanceType' => 'WLT', 'amount' => 0, 'currency' => 'IRR'],
            ]]),
        ]);

        Livewire::test(JibitBalance::class)
            ->assertSuccessful()
            ->assertSee('912 پیامک')
            ->assertSee('موجودی جی‌بیت')
            ->assertSee('1,430,990 تومان');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://napi.jibit.ir/ppg/v3/tokens'
            && $request->method() === 'POST'
            && $request['apiKey'] === 'jibit-test-api-key'
            && $request['secretKey'] === 'jibit-test-secret-key'
        );
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://napi.jibit.ir/ppg/v3/balances'
            && $request->hasHeader('Authorization', 'Bearer jibit-access-token')
        );
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.sms.ir/v1/credit');
    }

    public function test_widget_shows_unavailable_when_jibit_rejects_token_request(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.sms.ir/v1/credit' => Http::response(['status' => 1, 'data' => 912]),
            'napi.jibit.ir/ppg/v3/tokens' => Http::response(['message' => 'unauthorized'], 401),
        ]);

        Livewire::test(JibitBalance::class)
            ->assertSuccessful()
            ->assertSee('912 پیامک')
            ->assertSee('در دسترس نیست')
            ->assertSee('درخواست توکن API درگاه جی‌بیت رد شد (HTTP 401).');

        Http::assertSentCount(2);
    }

    public function test_widget_explains_when_jibit_api_cannot_be_reached(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.sms.ir/v1/credit' => Http::response(['status' => 1, 'data' => 912]),
            'napi.jibit.ir/ppg/v3/tokens' => Http::failedConnection(),
        ]);

        Livewire::test(JibitBalance::class)
            ->assertSuccessful()
            ->assertSee('912 پیامک')
            ->assertSee('اتصال به API جی‌بیت برقرار نشد؛ دسترسی شبکه و IP سرور را بررسی کنید.');
    }

    public function test_widget_does_not_call_jibit_without_credentials(): void
    {
        config([
            'services.jibit_ppg.api_key' => null,
            'services.jibit_ppg.secret_key' => null,
        ]);
        Http::preventStrayRequests();
        Http::fake(['api.sms.ir/v1/credit' => Http::response(['status' => 1, 'data' => 912])]);

        Livewire::test(JibitBalance::class)
            ->assertSuccessful()
            ->assertSee('912 پیامک')
            ->assertSee('در دسترس نیست')
            ->assertSee('کلیدهای PPG جی‌بیت در تنظیمات محیطی پروژه پیدا نشدند.');

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'napi.jibit.ir'));
    }

    public function test_widget_is_registered_on_the_admin_dashboard(): void
    {
        $this->assertSame(['@lg' => 2, '@2xl' => 2], app(Dashboard::class)->getColumns());

        $admin = User::factory()->create()->assignRole(Role::Admin->value);

        $this->actingAs($admin, 'web')
            ->get(route('filament.admin.pages.dashboard'))
            ->assertOk()
            ->assertSee(JibitBalance::class, false);
    }
}

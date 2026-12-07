<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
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
        ]);
    }

    public function test_widget_fetches_and_displays_the_jibit_default_wallet_balance(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'napi.jibit.ir/ppg/v3/tokens' => Http::response(['accessToken' => 'jibit-access-token']),
            'napi.jibit.ir/ppg/v3/balances' => Http::response(['balances' => [
                ['balanceType' => 'STL', 'amount' => 999999, 'currency' => 'IRR'],
                ['balanceType' => 'WLT', 'amount' => 66636000, 'currency' => 'IRR'],
            ]]),
        ]);

        Livewire::test(JibitBalance::class)
            ->assertSuccessful()
            ->assertSee('موجودی کیف پول')
            ->assertSee('66,636,000 ریال');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://napi.jibit.ir/ppg/v3/tokens'
            && $request->method() === 'POST'
            && $request['apiKey'] === 'jibit-test-api-key'
            && $request['secretKey'] === 'jibit-test-secret-key'
        );
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://napi.jibit.ir/ppg/v3/balances'
            && $request->hasHeader('Authorization', 'Bearer jibit-access-token')
        );
    }

    public function test_widget_shows_unavailable_when_jibit_rejects_token_request(): void
    {
        Http::preventStrayRequests();
        Http::fake(['napi.jibit.ir/ppg/v3/tokens' => Http::response(['message' => 'unauthorized'], 401)]);

        Livewire::test(JibitBalance::class)
            ->assertSuccessful()
            ->assertSee('در دسترس نیست');

        Http::assertSentCount(1);
    }

    public function test_widget_does_not_call_jibit_without_credentials(): void
    {
        config([
            'services.jibit_ppg.api_key' => null,
            'services.jibit_ppg.secret_key' => null,
        ]);
        Http::preventStrayRequests();
        Http::fake();

        Livewire::test(JibitBalance::class)
            ->assertSuccessful()
            ->assertSee('در دسترس نیست');

        Http::assertNothingSent();
    }

    public function test_widget_is_registered_on_the_admin_dashboard(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);

        $this->actingAs($admin, 'web')
            ->get(route('filament.admin.pages.dashboard'))
            ->assertOk()
            ->assertSee(JibitBalance::class, false);
    }
}

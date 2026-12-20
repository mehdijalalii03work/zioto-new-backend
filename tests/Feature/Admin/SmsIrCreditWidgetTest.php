<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Widgets\JibitBalance;
use App\Filament\Widgets\SmsIrCredit;
use App\Filament\Widgets\TapsiIntegrationActivity;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class SmsIrCreditWidgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
        config(['sms.smsir.api_key' => 'smsir-test-key']);
    }

    public function test_widget_shows_remaining_sms_credit_from_sms_ir(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.sms.ir/v1/credit' => Http::response([
            'status' => 1,
            'message' => 'موفق',
            'data' => 1234.5,
        ])]);

        Livewire::test(SmsIrCredit::class)
            ->assertSuccessful()
            ->assertSee('اعتبار باقی‌مانده')
            ->assertSee('1,235 پیامک');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.sms.ir/v1/credit'
            && $request->hasHeader('x-api-key', 'smsir-test-key')
        );
    }

    public function test_widget_shows_an_unavailable_state_when_sms_ir_fails(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.sms.ir/v1/credit' => Http::response(['message' => 'error'], 503)]);

        Livewire::test(SmsIrCredit::class)
            ->assertSuccessful()
            ->assertSee('در دسترس نیست')
            ->assertSee('تنظیمات اتصال یا وضعیت سرویس SMS.ir را بررسی کنید');
    }

    public function test_widget_does_not_call_sms_ir_when_the_api_key_is_missing(): void
    {
        config(['sms.smsir.api_key' => null]);
        Http::preventStrayRequests();
        Http::fake();

        Livewire::test(SmsIrCredit::class)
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
            ->assertSee(TapsiIntegrationActivity::class, false)
            ->assertSee(JibitBalance::class, false)
            ->assertDontSee(SmsIrCredit::class, false);
    }
}

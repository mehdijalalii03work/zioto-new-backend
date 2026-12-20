<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Widgets\ParspackInvoices;
use App\Models\GmailConnection;
use App\Models\ParspackInvoice;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ParspackInvoicesWidgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_admin_sees_unpaid_parspack_invoice_count_and_total(): void
    {
        config([
            'services.parspack_gmail.client_id' => 'gmail-client',
            'services.parspack_gmail.client_secret' => 'gmail-secret',
            'services.parspack_gmail.sender' => 'billing@parspack.com',
        ]);
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        GmailConnection::query()->create(['email' => 'admin@example.com', 'refresh_token' => 'refresh-token']);
        ParspackInvoice::query()->create([
            'invoice_number' => '34086992',
            'gmail_message_id' => 'message-unpaid',
            'amount_toman' => 108900,
            'status' => 'unpaid',
        ]);
        ParspackInvoice::query()->create([
            'invoice_number' => '34086993',
            'gmail_message_id' => 'message-paid',
            'amount_toman' => 99000,
            'status' => 'paid',
        ]);

        Livewire::actingAs($admin, 'web')
            ->test(ParspackInvoices::class)
            ->assertSuccessful()
            ->assertSee('1 فاکتور')
            ->assertSee('108,900 تومان');
    }

    public function test_widget_explains_when_gmail_oauth_settings_are_missing(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);

        Livewire::actingAs($admin, 'web')
            ->test(ParspackInvoices::class)
            ->assertSuccessful()
            ->assertSee('تنظیمات اتصال کامل نیست')
            ->assertSee('تنظیمات Gmail OAuth و آدرس فرستنده');
    }

    public function test_connect_route_shows_filament_notice_when_oauth_settings_are_missing(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);

        $this->actingAs($admin, 'web')
            ->get(route('admin.parspack.gmail.connect'))
            ->assertRedirect('/admin')
            ->assertSessionHas('filament.notifications.mailbox');
    }

    public function test_non_admin_cannot_start_gmail_connection(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'web')
            ->get(route('admin.parspack.gmail.connect'))
            ->assertForbidden();
    }

    public function test_guest_is_redirected_to_filament_login_when_opening_gmail_connection(): void
    {
        $this->get(route('admin.parspack.gmail.connect'))
            ->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_admin_connection_callback_rejects_mismatched_oauth_state(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        Http::preventStrayRequests();

        $this->actingAs($admin, 'web')
            ->withSession(['parspack_gmail_oauth_state' => 'expected-state'])
            ->get(route('admin.parspack.gmail.callback', ['state' => 'invalid-state', 'code' => 'oauth-code']))
            ->assertForbidden();
    }
}

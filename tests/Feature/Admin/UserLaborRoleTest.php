<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UserLaborRoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    /**
     * Automatic spending-based labor roles are no longer manually editable.
     */
    public function test_admin_user_form_does_not_expose_manual_labor_role_selection(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $customer = User::factory()->create();

        $component = Livewire::actingAs($admin, 'web')
            ->test(EditUser::class, ['record' => $customer->getKey()])
            ->assertSee('سطح اجرت بر اساس مجموع سفارش‌های پرداخت‌شده تعیین می‌شود.')
            ->instance();

        $this->assertNull($component->getSchema('form')->getComponentByStatePath('labor_role', withHidden: true));
    }
}

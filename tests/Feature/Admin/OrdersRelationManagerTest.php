<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\RelationManagers\OrdersRelationManager;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Order\Models\Order;
use Tests\TestCase;

class OrdersRelationManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_order_status_is_displayed_in_persian(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $user = User::factory()->create();
        Order::factory()->create(['user_id' => $user->id, 'status' => 'confirmed']);

        Livewire::actingAs($admin, 'web')
            ->test(OrdersRelationManager::class, ['ownerRecord' => $user, 'pageClass' => ViewUser::class])
            ->assertSee('تایید شده');
    }
}

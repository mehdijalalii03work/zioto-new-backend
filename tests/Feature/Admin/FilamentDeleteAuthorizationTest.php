<?php

namespace Tests\Feature\Admin;

use App\Enums\Permission;
use App\Enums\Role;
use App\Filament\Pages\Hesabfa\HesabfaSyncLogs;
use App\Filament\Resources\BlogPosts\Pages\EditBlogPost;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Blog\Models\BlogPost;
use Modules\Product\Models\Product;
use Spatie\Permission\Models\Role as RoleModel;
use Tests\TestCase;

class FilamentDeleteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_non_admin_with_delete_permission_cannot_see_or_invoke_bulk_delete(): void
    {
        $manager = User::factory()->create()->assignRole(Role::Manager->value);
        $manager->givePermissionTo(Permission::ProductView->value, Permission::ProductDelete->value);
        $product = Product::create([
            'name' => 'Product for deletion authorization',
            'slug' => 'product-for-deletion-authorization',
            'status' => 'draft',
            'visibility' => 'private',
            'price' => 10000,
        ]);

        $component = Livewire::actingAs($manager, 'web')
            ->test(ListProducts::class)
            ->assertTableBulkActionHidden('delete');

        $component->mountTableBulkAction('delete', [$product])
            ->callMountedTableBulkAction();

        $this->assertModelExists($product);
    }

    public function test_admin_can_invoke_bulk_delete(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $product = Product::create([
            'name' => 'Product for admin deletion',
            'slug' => 'product-for-admin-deletion',
            'status' => 'draft',
            'visibility' => 'private',
            'price' => 10000,
        ]);

        Livewire::actingAs($admin, 'web')
            ->test(ListProducts::class)
            ->assertTableBulkActionVisible('delete')
            ->callTableBulkAction('delete', [$product]);

        $this->assertModelMissing($product);
    }

    public function test_admin_can_still_restore_a_soft_deleted_user(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $deletedUser = User::factory()->create();
        $deletedUser->delete();

        Livewire::actingAs($admin, 'web')
            ->test(ListUsers::class)
            ->filterTable('trashed', ['value' => false])
            ->assertCanSeeTableRecords([$deletedUser])
            ->assertTableActionVisible('restore', $deletedUser)
            ->assertTableActionVisible('forceDelete', $deletedUser);
    }

    public function test_non_admin_can_still_restore_but_cannot_force_delete_a_user(): void
    {
        $manager = User::factory()->create()->assignRole(Role::Manager->value);
        $manager->givePermissionTo('customer.view', 'customer.delete');
        $deletedUser = User::factory()->create();
        $deletedUser->delete();

        Livewire::actingAs($manager, 'web')
            ->test(ListUsers::class)
            ->filterTable('trashed', ['value' => false])
            ->assertCanSeeTableRecords([$deletedUser])
            ->assertTableActionVisible('restore', $deletedUser)
            ->assertTableActionHidden('forceDelete', $deletedUser)
            ->assertTableBulkActionVisible('restore')
            ->assertTableBulkActionHidden('forceDelete');
    }

    public function test_non_admin_with_delete_permission_cannot_see_or_invoke_record_delete(): void
    {
        $manager = User::factory()->create()->assignRole(Role::Manager->value);
        $manager->givePermissionTo(
            Permission::BlogPostView->value,
            Permission::BlogPostEdit->value,
            Permission::BlogPostDelete->value,
        );
        $post = BlogPost::factory()->create();

        $component = Livewire::actingAs($manager, 'web')
            ->test(EditBlogPost::class, ['record' => $post->getKey()])
            ->assertActionHidden('delete');

        $component->call('mountAction', 'delete')
            ->call('callMountedAction');

        $this->assertModelExists($post);
    }

    public function test_non_admin_with_sync_permission_cannot_delete_hesabfa_logs(): void
    {
        $manager = User::factory()->create()->assignRole(Role::Manager->value);
        $manager->givePermissionTo(Permission::HesabfaView->value, Permission::HesabfaSync->value);

        Livewire::actingAs($manager, 'web')
            ->test(HesabfaSyncLogs::class)
            ->assertActionHidden('deleteOldLogs')
            ->call('deleteOldLogs', 0)
            ->assertForbidden();
    }

    public function test_bulk_delete_does_not_remove_the_admin_role(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $adminRole = RoleModel::findByName(Role::Admin->value, 'web');

        Livewire::actingAs($admin, 'web')
            ->test(ListRoles::class)
            ->assertTableActionHidden('delete', $adminRole)
            ->callTableBulkAction('delete', [$adminRole]);

        $this->assertModelExists($adminRole);

        Livewire::actingAs($admin, 'web')
            ->test(EditRole::class, ['record' => $adminRole->getKey()])
            ->assertActionHidden('delete');
    }
}

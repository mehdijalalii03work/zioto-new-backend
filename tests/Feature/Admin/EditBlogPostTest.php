<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Resources\BlogPosts\Pages\EditBlogPost;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Blog\Models\BlogPost;
use Tests\TestCase;

class EditBlogPostTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_clear_the_public_cache_for_the_edited_post(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $post = BlogPost::factory()->published()->create([
            'slug' => 'gold-and-silver-bars-guide',
        ]);
        config([
            'services.blog_revalidation.url' => 'https://sawiss.com/api/revalidate',
            'services.blog_revalidation.secret' => 'test-blog-revalidation-secret',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://sawiss.com/api/revalidate' => Http::response(['revalidated' => true]),
        ]);

        Livewire::actingAs($admin, 'web')
            ->test(EditBlogPost::class, ['record' => $post->getKey()])
            ->callAction('clearPublicPageCache')
            ->assertNotified(Notification::make()
                ->title('کش صفحه برای بازسازی آماده شد')
                ->body('با بازدید بعدی از صفحهٔ عمومی، اطلاعات مقاله تازه‌سازی می‌شود.')
                ->success());

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://sawiss.com/api/revalidate'
            && $request->header('Authorization') === ['Bearer test-blog-revalidation-secret']
            && $request->data()['slug'] === 'gold-and-silver-bars-guide');
    }

    public function test_admin_gets_a_configuration_error_when_the_revalidation_secret_is_missing(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $post = BlogPost::factory()->published()->create([
            'slug' => 'gold-and-silver-bars-guide',
        ]);
        config([
            'services.blog_revalidation.url' => 'https://sawiss.com/api/revalidate',
            'services.blog_revalidation.secret' => null,
        ]);

        Http::preventStrayRequests();

        Livewire::actingAs($admin, 'web')
            ->test(EditBlogPost::class, ['record' => $post->getKey()])
            ->callAction('clearPublicPageCache')
            ->assertNotified(Notification::make()
                ->title('تنظیمات پاک‌کردن کش کامل نیست')
                ->body('BLOG_REVALIDATION_SECRET را در فرانت‌اند و بک‌اند با یک مقدار یکسان تنظیم کنید.')
                ->danger());
    }
}

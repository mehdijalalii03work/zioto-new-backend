<?php

namespace Tests\Feature\Api;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Modules\Product\Models\Product;
use Tests\TestCase;

class ProductControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_and_protected_routes_use_the_same_token_lifetime(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create(['token_created_at' => now()->subHours(719)]);
        $product = Product::create([
            'name' => 'Personalized product',
            'slug' => 'personalized-product',
            'price' => 100000,
            'stock_quantity' => 1,
            'status' => 'published',
            'visibility' => 'public',
        ]);
        $user->wishlists()->attach($product->id);

        $this->withToken($user->api_token)->getJson('/api/products')
            ->assertOk()->assertJsonPath('data.0.is_wishlist', true)->assertHeaderContains('Cache-Control', 'no-store');
        $this->getJson('/api/products/'.$product->slug)
            ->assertOk()->assertJsonPath('data.is_wishlist', true)->assertHeaderContains('Cache-Control', 'no-store');
        $this->getJson('/api/wishlist')->assertOk();

        $this->withHeader('X-Platform', 'nopay')->getJson('/api/products/'.$product->slug)
            ->assertOk()->assertJsonPath('data.is_wishlist', false);
        $this->getJson('/api/wishlist')
            ->assertUnauthorized()->assertJsonPath('error_code', 'TOKEN_INVALID');
        $this->withHeader('X-Platform', 'main');

        foreach ([now()->subHours(720), null, now()->addMinute()] as $issuedAt) {
            $user->update(['token_created_at' => $issuedAt]);
            $this->getJson('/api/products')->assertOk()->assertJsonPath('data.0.is_wishlist', false);
            $this->getJson('/api/products/'.$product->slug)->assertOk()->assertJsonPath('data.is_wishlist', false);
            $this->getJson('/api/wishlist')->assertUnauthorized()->assertJsonPath('error_code', 'TOKEN_EXPIRED');
        }

        $user->update(['api_token_hash' => null, 'token_created_at' => now()]);
        $this->getJson('/api/products/'.$product->slug)->assertOk()->assertJsonPath('data.is_wishlist', false);
        $this->getJson('/api/wishlist')->assertUnauthorized()->assertJsonPath('error_code', 'TOKEN_INVALID');
    }

    public function test_plaintext_cleanup_preserves_active_token_and_hides_credentials(): void
    {
        $user = User::factory()->create();
        $token = $user->api_token;
        $migration = require database_path('migrations/2026_12_12_000001_clear_plaintext_api_tokens.php');
        $migration->up();

        $user->refresh();
        $this->assertNull($user->api_token);
        $this->assertSame(hash('sha256', $token), $user->api_token_hash);
        foreach (['api_token', 'api_token_hash', 'token_created_at'] as $field) {
            $this->assertArrayNotHasKey($field, $user->toArray());
        }

        $this->withToken($token)->getJson('/api/wishlist')->assertOk();
    }

    public function test_product_detail_only_returns_allowlisted_html(): void
    {
        $product = Product::create([
            'name' => 'HTML fixture',
            'slug' => 'html-fixture',
            'description' => '<h2 style="color:red">Title</h2><p><strong>Keep</strong></p><img src="/fixture.png" onload="void 0">',
            'price' => 100000,
            'stock_quantity' => 1,
            'status' => 'published',
            'visibility' => 'public',
        ]);

        $html = $this->getJson('/api/products/'.$product->slug)->assertOk()->json('data.full_desc');
        $this->assertStringContainsString('<strong>Keep</strong>', $html);
        $this->assertStringNotContainsString('onload', $html);
        $this->assertStringNotContainsString('style=', $html);
        $this->assertStringContainsString('/fixture.png', $html);
    }

    public function test_product_price_mode_switch_does_not_reuse_the_other_modes_api_cache(): void
    {
        Product::create([
            'name' => 'محصول دارای SKU توکنیکو',
            'slug' => 'tokeniko-priced-product',
            'tokeniko_sku' => 'tokeniko-sku-1',
            'price' => 100000,
            'stock_quantity' => 1,
            'status' => 'published',
            'visibility' => 'public',
        ]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('data.0.price', 100000);

        Cache::put('tokeniko:shop_prices', ['tokeniko-sku-1' => '250000'], 60);
        Setting::updateOrCreate(['key' => 'zioto_pricing_tokeniko_product_prices_enabled'], [
            'value' => 'true',
            'type' => 'boolean',
            'category' => 'pricing',
            'label' => 'قیمت مستقیم توکنیکو',
        ]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('data.0.price', 250000);
    }

    public function test_products_response_exposes_the_current_sales_switch(): void
    {
        Product::create([
            'name' => 'محصول نمایشی توقف فروش',
            'slug' => 'sales-closed-product',
            'price' => 100000,
            'stock_quantity' => 1,
            'status' => 'published',
            'visibility' => 'public',
        ]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('sales_enabled', true)
            ->assertJsonPath('data.0.purchasable', true);

        Setting::updateOrCreate(['key' => 'zioto_pricing_sales_enabled'], [
            'value' => 'false',
            'type' => 'boolean',
            'category' => 'pricing',
            'label' => 'توقف فروش محصولات',
        ]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('sales_enabled', false)
            ->assertJsonPath('data.0.purchasable', false)
            ->assertJsonPath('data.0.unavailable_reason', 'sales_closed');

        $this->getJson('/api/products/sales-closed-product')
            ->assertOk()
            ->assertJsonPath('sales_enabled', false)
            ->assertJsonPath('data.purchasable', false)
            ->assertJsonPath('data.unavailable_reason', 'sales_closed');

        Setting::updateOrCreate(['key' => 'zioto_pricing_sales_enabled'], [
            'value' => 'true',
            'type' => 'boolean',
            'category' => 'pricing',
            'label' => 'توقف فروش محصولات',
        ]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('sales_enabled', true)
            ->assertJsonPath('data.0.purchasable', true)
            ->assertJsonPath('data.0.unavailable_reason', null);
    }

    public function test_product_list_omits_detail_only_fields(): void
    {
        Product::create([
            'name' => 'محصول فهرست',
            'slug' => 'product-list-payload',
            'price' => 100000,
            'stock_quantity' => 1,
            'description' => '<p>توضیح کامل محصول</p>',
            'status' => 'published',
            'visibility' => 'public',
        ]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'product-list-payload')
            ->assertJsonMissingPath('data.0.desc')
            ->assertJsonMissingPath('data.0.full_desc')
            ->assertJsonMissingPath('data.0.image_responsive')
            ->assertJsonMissingPath('data.0.image_srcset')
            ->assertJsonPath('data.0.image', null);
    }

    public function test_product_detail_keeps_description_fields(): void
    {
        Product::create([
            'name' => 'محصول جزئیات',
            'slug' => 'product-detail-description',
            'price' => 100000,
            'stock_quantity' => 1,
            'description' => '<p>توضیح کامل محصول</p>',
            'status' => 'published',
            'visibility' => 'public',
        ]);

        $this->getJson('/api/products/product-detail-description')
            ->assertOk()
            ->assertJsonPath('data.desc', 'توضیح کامل محصول')
            ->assertJsonPath('data.full_desc', '<p>توضیح کامل محصول</p>');
    }

    public function test_record_view_returns_no_content_when_tracking_is_disabled(): void
    {
        config(['product-analytics.view_tracking_enabled' => false]);

        $this->postJson('/api/products/product-view-disabled/view', [
            'visitor_id' => (string) str()->uuid(),
        ])->assertNoContent();
    }

    public function test_record_view_returns_no_content_and_increments_the_product_view_count(): void
    {
        config(['product-analytics.view_tracking_enabled' => true]);

        $product = Product::create([
            'name' => 'محصول بازدید شده',
            'slug' => 'product-view-count',
            'price' => 100000,
            'stock_quantity' => 1,
            'status' => 'published',
            'visibility' => 'public',
            'views_count' => 0,
        ]);

        $this->postJson('/api/products/product-view-count/view', [
            'visitor_id' => (string) str()->uuid(),
        ])->assertNoContent();

        $this->assertSame(1, $product->fresh()->views_count);
    }
}

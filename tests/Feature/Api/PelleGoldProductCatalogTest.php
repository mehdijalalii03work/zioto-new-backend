<?php

namespace Tests\Feature\Api;

use App\Models\Brand;
use App\Services\Pricing\DynamicPriceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductCategory;
use Modules\Product\Models\ProductImage;
use Tests\TestCase;

class PelleGoldProductCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.pelle_gold.api_token' => 'pelle-gold-test-token']);
    }

    public function test_returns_401_when_partner_token_is_missing_or_invalid(): void
    {
        $this->getJson('/api/pellegold/products')
            ->assertUnauthorized()
            ->assertJsonPath('error_code', 'TOKEN_INVALID');

        $this->withToken('incorrect-token')
            ->getJson('/api/pellegold/products')
            ->assertUnauthorized()
            ->assertJsonPath('error_code', 'TOKEN_INVALID');
    }

    public function test_returns_503_when_partner_api_token_is_not_configured(): void
    {
        config(['services.pelle_gold.api_token' => null]);

        $this->withToken('any-token')
            ->getJson('/api/pellegold/products')
            ->assertServiceUnavailable()
            ->assertJsonPath('error_code', 'PARTNER_API_UNAVAILABLE');
    }

    public function test_returns_only_partner_catalog_fields_with_numeric_pack_weight_and_stock(): void
    {
        $category = ProductCategory::create([
            'name' => 'زیورآلات',
            'slug' => 'jewelry',
        ]);
        $brand = Brand::create([
            'name' => 'Zioto',
            'slug' => 'zioto',
            'is_active' => true,
        ]);
        $product = $this->createProduct([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'پلاک طلا',
            'slug' => 'gold-pendant',
            'metal_type' => 'gold',
            'ayar' => '750',
            'weight' => 2.5,
            'pack_size' => 3,
            'price' => 123456,
            'stock_quantity' => 12,
        ]);
        $this->createProduct([
            'name' => 'محصول خصوصی',
            'slug' => 'private-product',
            'visibility' => 'private',
        ]);
        $this->createProduct([
            'name' => 'محصول پیش‌نویس',
            'slug' => 'draft-product',
            'status' => 'draft',
        ]);
        ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'products/gold-pendant.webp',
            'is_primary' => true,
        ]);
        Cache::forget('pelle-gold:product-catalog:v2');

        $response = $this->withToken('pelle-gold-test-token')
            ->getJson('/api/pellegold/products')
            ->assertOk();

        $response->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.name', 'پلاک طلا')
            ->assertJsonPath('data.0.slug', 'gold-pendant')
            ->assertJsonPath('data.0.brand_slug', 'zioto')
            ->assertJsonPath('data.0.cat_slug', 'jewelry')
            ->assertJsonPath('data.0.metal_type', 'gold')
            ->assertJsonPath('data.0.ayar', '750')
            ->assertJsonPath('data.0.pack_size', 3)
            ->assertJsonPath('data.0.price', 123456)
            ->assertJsonPath('data.0.stock', true)
            ->assertJsonPath('data.0.weight', 7.5)
            ->assertJsonPath('data.0.image', asset('storage/products/gold-pendant.webp'));

        $this->assertSame([
            'id', 'name', 'slug', 'image', 'brand_slug', 'cat_slug', 'metal_type',
            'ayar', 'pack_size', 'price', 'stock', 'weight',
        ], array_keys($response->json('data.0')));
        $response->assertJsonPath('meta.currency', 'IRR')
            ->assertJsonPath('meta.weight_unit', 'g');
        $this->assertIsArray(Cache::get('pelle-gold:product-catalog:v2'));

        $this->getJson('/api/pellegold/products')->assertOk();
    }

    public function test_filters_by_final_display_price_inclusively(): void
    {
        $product = $this->createProduct([
            'name' => 'قیمت پویا',
            'slug' => 'dynamic-priced',
            'price' => 100000,
        ]);
        Cache::forget('pelle-gold:product-catalog:v2');

        $dynamicPrice = $this->mock(DynamicPriceService::class);
        $dynamicPrice->shouldReceive('priceFor')
            ->once()
            ->withArgs(fn (Product $pricedProduct, ?int $userId): bool => $pricedProduct->is($product) && $userId === null)
            ->andReturn(200000);

        $this->withToken('pelle-gold-test-token')
            ->getJson('/api/pellegold/products?min_price=200000&max_price=200000')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.price', 200000);
    }

    public function test_stock_is_true_only_when_inventory_covers_one_full_pack(): void
    {
        $incompletePack = $this->createProduct([
            'name' => 'پک ناقص',
            'slug' => 'incomplete-pack',
            'pack_size' => 5,
            'stock_quantity' => 4,
            'sort_order' => 1,
        ]);
        $completePack = $this->createProduct([
            'name' => 'پک کامل',
            'slug' => 'complete-pack',
            'pack_size' => 5,
            'stock_quantity' => 5,
            'sort_order' => 2,
        ]);
        Cache::forget('pelle-gold:product-catalog:v2');

        $response = $this->withToken('pelle-gold-test-token')
            ->getJson('/api/pellegold/products')
            ->assertOk();

        $response->assertJsonPath('data.0.id', $incompletePack->id)
            ->assertJsonPath('data.0.stock', false)
            ->assertJsonPath('data.1.id', $completePack->id)
            ->assertJsonPath('data.1.stock', true);
    }

    public function test_rejects_price_range_when_minimum_exceeds_maximum(): void
    {
        $this->withToken('pelle-gold-test-token')
            ->getJson('/api/pellegold/products?min_price=200&max_price=100')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('max_price');
    }

    public function test_cursor_pages_keep_products_in_stable_order_without_duplicates(): void
    {
        $first = $this->createProduct(['name' => 'اول', 'slug' => 'first', 'sort_order' => 1]);
        $second = $this->createProduct(['name' => 'دوم', 'slug' => 'second', 'sort_order' => 2]);
        $third = $this->createProduct(['name' => 'سوم', 'slug' => 'third', 'sort_order' => 3]);
        Cache::forget('pelle-gold:product-catalog:v2');

        $firstPage = $this->withToken('pelle-gold-test-token')
            ->getJson('/api/pellegold/products?per_page=2')
            ->assertOk();

        $cursor = $firstPage->json('meta.next_cursor');
        $this->assertIsString($cursor);
        $firstPageIds = array_column($firstPage->json('data'), 'id');

        $secondPage = $this->getJson('/api/pellegold/products?per_page=2&cursor='.urlencode($cursor))
            ->assertOk();
        $secondPageIds = array_column($secondPage->json('data'), 'id');

        $this->assertSame([$first->id, $second->id], $firstPageIds);
        $this->assertSame([$third->id], $secondPageIds);
        $this->assertSame([], array_values(array_intersect($firstPageIds, $secondPageIds)));

        $previousCursor = $secondPage->json('meta.prev_cursor');
        $this->assertIsString($previousCursor);

        $previousPage = $this->getJson('/api/pellegold/products?per_page=2&cursor='.urlencode($previousCursor))
            ->assertOk();

        $this->assertSame($firstPageIds, array_column($previousPage->json('data'), 'id'));
    }

    public function test_rejects_invalid_cursor(): void
    {
        $this->withToken('pelle-gold-test-token')
            ->getJson('/api/pellegold/products?cursor=not-a-valid-cursor')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cursor');
    }

    public function test_rejects_page_sizes_above_one_hundred(): void
    {
        $this->withToken('pelle-gold-test-token')
            ->getJson('/api/pellegold/products?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');
    }

    /** @param array<string, mixed> $attributes */
    private function createProduct(array $attributes = []): Product
    {
        $product = Product::create(array_merge([
            'name' => 'محصول تست',
            'slug' => 'test-product-'.str()->random(8),
            'price' => 100000,
            'stock_quantity' => 10,
            'status' => 'published',
            'visibility' => 'public',
        ], $attributes));

        Cache::forget('pelle-gold:product-catalog:v2');

        return $product;
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Pricing\DynamicPriceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Modules\Product\Models\Product;

class PelleGoldProductController extends Controller
{
    private const CATALOG_CACHE_KEY = 'pelle-gold:product-catalog:v2';

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'min_price' => ['sometimes', 'numeric', 'min:0'],
            'max_price' => ['sometimes', 'numeric', 'min:0'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'cursor' => ['sometimes', 'string', 'max:512'],
        ]);

        $minimumPrice = isset($validated['min_price']) ? (float) $validated['min_price'] : null;
        $maximumPrice = isset($validated['max_price']) ? (float) $validated['max_price'] : null;

        if ($minimumPrice !== null && $maximumPrice !== null && $minimumPrice > $maximumPrice) {
            throw ValidationException::withMessages([
                'max_price' => ['حداکثر قیمت باید برابر یا بیشتر از حداقل قیمت باشد.'],
            ]);
        }

        $cursor = null;
        if (isset($validated['cursor'])) {
            $cursor = Cursor::fromEncoded($validated['cursor']);
            if (
                $cursor === null
                || ! is_numeric($cursor->parameter('sort_order'))
                || ! is_numeric($cursor->parameter('id'))
            ) {
                throw ValidationException::withMessages([
                    'cursor' => ['نشانگر صفحه‌بندی معتبر نیست.'],
                ]);
            }
        }

        $perPage = (int) ($validated['per_page'] ?? 50);
        $products = $this->catalogProducts()
            ->filter(function (array $product) use ($minimumPrice, $maximumPrice): bool {
                $price = $product['price'];

                if ($price === null && ($minimumPrice !== null || $maximumPrice !== null)) {
                    return false;
                }

                return ($minimumPrice === null || $price >= $minimumPrice)
                    && ($maximumPrice === null || $price <= $maximumPrice);
            });

        if ($cursor !== null) {
            $cursorSortOrder = (int) $cursor->parameter('sort_order');
            $cursorId = (int) $cursor->parameter('id');
            $pointsToNextItems = $cursor->pointsToNextItems();

            $products = $products->filter(function (array $product) use ($cursorSortOrder, $cursorId, $pointsToNextItems): bool {
                $sortOrderComparison = $product['sort_order'] <=> $cursorSortOrder;
                $comparison = $sortOrderComparison !== 0
                    ? $sortOrderComparison
                    : ($product['id'] <=> $cursorId);

                return $pointsToNextItems ? $comparison > 0 : $comparison < 0;
            });

            if (! $pointsToNextItems) {
                $products = $products->reverse();
            }
        }

        $paginationQuery = array_intersect_key($validated, array_flip(['min_price', 'max_price', 'per_page']));
        $paginator = new CursorPaginator(
            $products->take($perPage + 1)->values(),
            $perPage,
            $cursor,
            [
                'path' => $request->url(),
                'query' => $paginationQuery,
                'parameters' => ['sort_order', 'id'],
            ],
        );

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (array $product): array => $this->publicProduct($product))
                ->values(),
            'meta' => [
                'per_page' => $paginator->perPage(),
                'currency' => 'IRR',
                'weight_unit' => 'g',
                'next_cursor' => $paginator->nextCursor()?->encode(),
                'prev_cursor' => $paginator->previousCursor()?->encode(),
            ],
            'links' => [
                'next' => $paginator->nextPageUrl(),
                'prev' => $paginator->previousPageUrl(),
            ],
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function catalogProducts(): Collection
    {
        $catalog = Cache::remember(self::CATALOG_CACHE_KEY, now()->addSeconds(30), function (): array {
            $dynamicPrice = app(DynamicPriceService::class);

            return Product::publiclyListed()
                ->select([
                    'id', 'category_id', 'brand_id', 'name', 'slug', 'price', 'price_type',
                    'price_board_item', 'weight', 'pack_size', 'tokeniko_sku', 'labor_coefficients',
                    'metal_type', 'ayar', 'stock_quantity', 'sort_order', 'hesabfa_exclude_from_sync',
                    'hesabfa_physical_stock', 'hesabfa_reserved_stock', 'hesabfa_manual_reserved',
                    'rahkaran_physical_stock', 'rahkaran_reserved_stock', 'rahkaran_serial_tracked',
                ])
                ->with([
                    'category:id,slug',
                    'brand:id,slug',
                    'images' => fn ($query) => $query
                        ->select('id', 'product_id', 'image_path', 'is_primary', 'sort_order')
                        ->orderByDesc('is_primary')
                        ->orderBy('sort_order'),
                    'baseProduct:id,stock_quantity,hesabfa_exclude_from_sync,hesabfa_physical_stock,hesabfa_reserved_stock,hesabfa_manual_reserved,rahkaran_physical_stock,rahkaran_reserved_stock,rahkaran_serial_tracked',
                ])
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(function (Product $product) use ($dynamicPrice): array {
                    $image = $product->images->first();
                    $weight = $product->weight === null ? null : (float) $product->weight * $product->pack_size;
                    $price = $dynamicPrice->priceFor($product, null) ?? $product->price;

                    return [
                        'id' => (int) $product->id,
                        'name' => $product->name,
                        'slug' => $product->slug,
                        'image' => $image ? asset('storage/'.$image->image_path) : null,
                        'brand_slug' => $product->brand?->slug,
                        'cat_slug' => $product->category?->slug,
                        'metal_type' => $product->metal_type?->value,
                        'ayar' => $product->ayar?->value,
                        'pack_size' => $product->pack_size,
                        'price' => $price === null ? null : (int) round((float) $price),
                        'stock' => $product->sellable_stock > 0,
                        'weight' => $weight,
                        'sort_order' => (int) $product->sort_order,
                    ];
                })
                ->all();
        });

        return collect($catalog);
    }

    /** @param array<string, mixed> $product
     * @return array<string, mixed>
     */
    private function publicProduct(array $product): array
    {
        unset($product['sort_order']);

        return $product;
    }
}

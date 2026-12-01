<?php

namespace Tests\Feature\Observers;

use App\Observers\HesabfaObserver;
use App\Services\HesabfaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Order\Models\Order;
use Modules\Product\Models\Product;
use Tests\TestCase;

class HesabfaInvoiceGiftRemovalTest extends TestCase
{
    use RefreshDatabase;

    private function orderWithProductAmount(int $amountInToman, string $createdAt): Order
    {
        $product = Product::create([
            'name' => 'محصول تست',
            'slug' => 'bf-test-'.uniqid(),
            'sku' => 'BF-'.uniqid(),
            'price' => $amountInToman * 10,
        ]);
        $order = Order::factory()->create([
            'created_at' => Carbon::parse($createdAt, 'Asia/Tehran'),
            'discount_amount' => 2_000_000,
            'total_amount' => $amountInToman * 10 - 2_000_000,
            'payment_method' => 'online',
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_price' => $amountInToman * 10,
            'quantity' => 1,
            'subtotal' => $amountInToman * 10,
        ]);

        return $order->load('items.product');
    }

    public function test_invoice_items_never_include_black_friday_gifts(): void
    {
        config([
            'hesabfa.black_friday_half_gram_gift_item_code' => 'HALF',
            'hesabfa.black_friday_one_gram_gift_item_code' => 'ONE',
            'hesabfa.discount_item_code' => 'DISCOUNT',
        ]);
        $order = $this->orderWithProductAmount(40_000_000, '2026-11-25 12:00:00');
        $hesabfa = $this->createMock(HesabfaService::class);
        $hesabfa->method('findItemBySku')->willReturn(['Code' => 'PRODUCT']);
        $observer = new HesabfaObserver($hesabfa);
        $items = (new \ReflectionMethod(HesabfaObserver::class, 'buildInvoiceItems'))->invoke($observer, $order);

        $this->assertSame(['PRODUCT', 'DISCOUNT'], array_column($items, 'itemCode'));
        $this->assertSame([1, 2], array_column($items, 'rowNumber'));
        $this->assertSame((int) $order->total_amount, array_sum(array_map(
            static fn (array $item): int => $item['quantity'] * $item['unitPrice'] + $item['tax'] - $item['discount'],
            $items
        )));
    }

    public function test_gift_codes_do_not_block_invoice_validation(): void
    {
        $order = $this->orderWithProductAmount(20_000_000, '2026-11-25 12:00:00');
        $hesabfa = $this->createMock(HesabfaService::class);
        $hesabfa->method('getItemByCode')->willReturn(['Code' => 'DISCOUNT']);
        $observer = new HesabfaObserver($hesabfa);
        $validate = new \ReflectionMethod(HesabfaObserver::class, 'preValidateInvoiceItems');

        config(['hesabfa.black_friday_one_gram_gift_item_code' => 'UNKNOWN']);

        $this->assertTrue($validate->invoke($observer, $order)['success']);
    }
}

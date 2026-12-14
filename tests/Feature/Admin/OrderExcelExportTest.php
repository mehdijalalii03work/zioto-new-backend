<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Orders\Exports\OrderExcelExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;
use Tests\TestCase;

class OrderExcelExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_query_export_streams_an_xlsx_file(): void
    {
        $order = Order::factory()->create([
            'payment_method' => 'installment',
            'tapsi_order_number' => 'TAPSI-ORDER-9876',
            'platform' => 'main',
            'shipping_address_snapshot' => json_encode([
                'full_name' => 'گیرنده تپسی',
                'phone' => '09120000000',
                'address' => 'تهران، خیابان ولیعصر، پلاک ۱۰',
                'city' => 'تهران',
                'postal_code' => '1234567890',
            ], JSON_UNESCAPED_UNICODE),
        ]);
        Payment::query()->create([
            'order_id' => $order->id,
            'transaction_id' => 'excel-export-'.uniqid(),
            'payment_method' => 'installment',
            'status' => 'paid',
            'gateway' => 'digipay',
        ]);

        $response = app(OrderExcelExport::class)->exportFromQuery(Order::query());

        ob_start();
        $response->sendContent();
        $contents = ob_get_clean();

        $this->assertIsString($contents);
        $this->assertStringStartsWith('PK', $contents);
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->headers->get('Content-Type'),
        );

        $temporaryFile = tempnam(sys_get_temp_dir(), 'orders-export-');
        file_put_contents($temporaryFile, $contents);

        try {
            $archive = new \ZipArchive;
            $this->assertSame(true, $archive->open($temporaryFile));

            $sheet = $archive->getFromName('xl/worksheets/sheet1.xml');
            $this->assertIsString($sheet);
            $this->assertStringContainsString('rightToLeft="true"', $sheet);
            $this->assertStringContainsString('<pane', $sheet);
            $this->assertStringContainsString('<autoFilter ref="A1:T2"/>', $sheet);
            $this->assertStringContainsString('<c r="C2"', $sheet);
            $this->assertStringContainsString('دیجی‌پی', $sheet);
            $this->assertStringContainsString('شماره سفارش تپسی‌شاپ', $sheet);
            $this->assertStringContainsString('TAPSI-ORDER-9876', $sheet);
            $this->assertStringContainsString('کدپستی: 1234567890، تهران | تهران، خیابان ولیعصر، پلاک ۱۰', $sheet);
            $this->assertStringContainsString('گیرنده تپسی', $sheet);
            $archive->close();
        } finally {
            unlink($temporaryFile);
        }
    }
}

<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Orders\Exports\OrderExcelExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Order\Models\Order;
use Tests\TestCase;

class OrderExcelExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_query_export_streams_an_xlsx_file(): void
    {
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
    }
}

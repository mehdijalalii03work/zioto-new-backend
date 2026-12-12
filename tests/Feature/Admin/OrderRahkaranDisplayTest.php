<?php

namespace Tests\Feature\Admin;

use App\Enums\Permission;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Order\Models\Order;
use Tests\TestCase;

class OrderRahkaranDisplayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create()->givePermissionTo(Permission::OrderView->value), 'web');
    }

    public function test_successful_invoices_show_their_areas_and_serial_requirements(): void
    {
        $order = Order::factory()->create(['rahkaran_sync_status' => 'success']);
        foreach ([5 => 501285, 6 => 501286, 22 => 501287] as $area => $remoteId) {
            $order->rahkaranInvoices()->create([
                'sales_area_id' => $area,
                'remote_id' => $remoteId,
                'status' => 'success',
                'serial_status' => 'success',
                'payload' => [],
                'tracking_factors' => $area === 22 ? [] : [['Radif' => 1]],
            ]);
        }

        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertSeeText('هر ۳ فاکتور ثبت شد')
            ->assertSeeText('نقره · ۵')
            ->assertSeeText('طلا · ۶')
            ->assertSeeText('هزینه حمل · ۲۲')
            ->assertSeeText('501287')
            ->assertSeeText('نیاز ندارد')
            ->assertDontSeeText('خطای آخر')
            ->assertDontSeeText('خطای ارسال');
    }

    public function test_partial_submission_shows_the_rahkaran_error_on_its_invoice(): void
    {
        $error = 'آدرس مشتری نامعتبر است';
        $order = Order::factory()->create(['rahkaran_sync_status' => 'failed', 'rahkaran_sync_error' => $error]);
        $order->rahkaranInvoices()->createMany([
            ['sales_area_id' => 5, 'remote_id' => 501285, 'status' => 'success', 'payload' => [], 'tracking_factors' => []],
            ['sales_area_id' => 6, 'status' => 'reconciliation', 'last_error' => $error, 'payload' => [], 'tracking_factors' => []],
        ]);

        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertSeeText('۱ از ۲ فاکتور ثبت شد')
            ->assertSeeText('نیاز به تطبیق')
            ->assertSeeText($error)
            ->assertDontSeeText('خطای ارسال');
    }
}

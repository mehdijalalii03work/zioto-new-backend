<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Tables\OrdersTable;
use App\Models\City;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserAddress;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Order\Models\Order;
use Morilog\Jalali\Jalalian;
use Tests\TestCase;

class OrderDateFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    private function admin(): User
    {
        return User::factory()->create()->assignRole(Role::Admin->value);
    }

    public function test_orders_table_has_jalali_created_at_filter(): void
    {
        $this->actingAs($this->admin(), 'web');

        Livewire::actingAs(User::first(), 'web')
            ->test(ListOrders::class)
            ->assertTableFilterExists('created_at');
    }

    public function test_orders_table_has_bulk_action_to_send_orders_to_rahkaran(): void
    {
        Setting::query()->create([
            'key' => 'send_invoices_to_rahkaran',
            'value' => 'true',
            'type' => 'boolean',
            'category' => 'accounting',
            'label' => 'ارسال فاکتور به راهکاران',
        ]);

        Livewire::actingAs($this->admin(), 'web')
            ->test(ListOrders::class)
            ->assertTableBulkActionExists('sync_to_rahkaran');
    }

    public function test_orders_can_be_filtered_by_rahkaran_invoice_status(): void
    {
        $admin = $this->admin();
        $registered = Order::factory()->create(['rahkaran_sync_status' => 'success']);
        $failed = Order::factory()->create([
            'rahkaran_sync_status' => 'failed',
            'rahkaran_sync_error' => 'خطای راهکاران',
        ]);
        $unregistered = Order::factory()->create(['rahkaran_sync_status' => 'processing']);
        $unregistered->rahkaranInvoices()->create([
            'sales_area_id' => 1,
            'status' => 'pending',
            'serial_status' => 'pending',
            'payload' => [],
            'tracking_factors' => [],
        ]);
        $noRequest = Order::factory()->create();

        Livewire::actingAs($admin, 'web')
            ->test(ListOrders::class)
            ->assertTableFilterExists('rahkaran_invoice_status')
            ->filterTable('rahkaran_invoice_status', 'registered')
            ->assertCanSeeTableRecords([$registered])
            ->assertCanNotSeeTableRecords([$failed, $unregistered, $noRequest])
            ->filterTable('rahkaran_invoice_status', 'error')
            ->assertCanSeeTableRecords([$failed])
            ->assertCanNotSeeTableRecords([$registered, $unregistered, $noRequest])
            ->filterTable('rahkaran_invoice_status', 'unregistered')
            ->assertCanSeeTableRecords([$unregistered])
            ->assertCanNotSeeTableRecords([$registered, $failed, $noRequest])
            ->filterTable('rahkaran_invoice_status', 'no_request')
            ->assertCanSeeTableRecords([$noRequest])
            ->assertCanNotSeeTableRecords([$registered, $failed, $unregistered]);
    }

    public function test_orders_can_be_filtered_by_city(): void
    {
        $admin = $this->admin();
        $tehran = City::factory()->create(['name' => 'تهران']);
        $karaj = City::factory()->create(['name' => 'کرج']);
        $tehranAddress = UserAddress::factory()->create(['city_id' => $tehran->id]);
        $karajAddress = UserAddress::factory()->create(['city_id' => $karaj->id]);
        $tehranOrder = Order::factory()->create(['user_address_id' => $tehranAddress->id]);
        $karajOrder = Order::factory()->create(['user_address_id' => $karajAddress->id]);
        $tapsiOrder = Order::factory()->create([
            'platform' => 'tapsi',
            'shipping_address_snapshot' => json_encode(['city' => $tehran->name], JSON_UNESCAPED_UNICODE),
        ]);

        Livewire::actingAs($admin, 'web')
            ->test(ListOrders::class)
            ->assertTableFilterExists('city')
            ->filterTable('city', (string) $tehran->id)
            ->assertCanSeeTableRecords([$tehranOrder, $tapsiOrder])
            ->assertCanNotSeeTableRecords([$karajOrder]);
    }

    public function test_orders_can_be_filtered_by_amount_prefix(): void
    {
        $admin = $this->admin();
        $matchingOrder = Order::factory()->create(['total_amount' => 235_760]);
        $matchingLongerAmount = Order::factory()->create(['total_amount' => 2_357_600]);
        $nonMatchingOrder = Order::factory()->create(['total_amount' => 123_576]);

        Livewire::actingAs($admin, 'web')
            ->test(ListOrders::class)
            ->assertTableFilterExists('total_amount')
            ->filterTable('total_amount', ['starts_with' => '235760'])
            ->assertCanSeeTableRecords([$matchingOrder, $matchingLongerAmount])
            ->assertCanNotSeeTableRecords([$nonMatchingOrder]);
    }

    public function test_tapsi_order_list_displays_customer_name_from_order_notes(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create(['name' => 'مشتری تپسی']);
        $order = Order::factory()->for($customer)->create([
            'platform' => 'tapsi',
            'notes' => json_encode(['customer_name' => 'سارا احمدی'], JSON_UNESCAPED_UNICODE),
        ]);

        Livewire::actingAs($admin, 'web')
            ->test(ListOrders::class)
            ->assertCanSeeTableRecords([$order])
            ->assertSee('سارا احمدی');
    }

    public function test_created_at_filter_with_gregorian_range(): void
    {
        $admin = $this->admin();

        $old = Order::factory()->create([
            'status' => 'confirmed',
            'created_at' => Carbon::parse('2025-01-10 10:00:00'),
        ]);
        $middle = Order::factory()->create([
            'status' => 'confirmed',
            'created_at' => Carbon::parse('2025-03-15 10:00:00'),
        ]);
        $new = Order::factory()->create([
            'status' => 'confirmed',
            'created_at' => Carbon::parse('2025-06-20 10:00:00'),
        ]);

        Livewire::actingAs($admin, 'web')
            ->test(ListOrders::class)
            ->filterTable('created_at', [
                'from' => '2025-03-01',
                'until' => '2025-03-31',
            ])
            ->assertCanSeeTableRecords([$middle])
            ->assertCanNotSeeTableRecords([$old, $new]);
    }

    public function test_created_at_filter_with_jalali_range(): void
    {
        $admin = $this->admin();

        $targetDay = Carbon::parse('2025-03-15 10:00:00');

        $inside = Order::factory()->create([
            'status' => 'confirmed',
            'created_at' => $targetDay,
        ]);
        $outside = Order::factory()->create([
            'status' => 'confirmed',
            'created_at' => Carbon::parse('2025-06-20 10:00:00'),
        ]);

        $jalaliDay = Jalalian::fromCarbon($targetDay)->format('Y/m/d');

        Livewire::actingAs($admin, 'web')
            ->test(ListOrders::class)
            ->filterTable('created_at', [
                'from' => $jalaliDay,
                'until' => $jalaliDay,
            ])
            ->assertCanSeeTableRecords([$inside])
            ->assertCanNotSeeTableRecords([$outside]);
    }

    public function test_parse_filter_date_supports_both_calendars(): void
    {
        $this->assertTrue(
            OrdersTable::parseFilterDate('2025-03-15')?->isSameDay(Carbon::parse('2025-03-15'))
        );

        $jalali = Jalalian::fromCarbon(Carbon::parse('2025-03-15'))->format('Y/m/d');

        $this->assertTrue(
            OrdersTable::parseFilterDate($jalali)?->isSameDay(Carbon::parse('2025-03-15'))
        );

        $this->assertNull(OrdersTable::parseFilterDate(null));
        $this->assertNull(OrdersTable::parseFilterDate('not-a-date'));
    }
}

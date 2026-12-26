<?php

namespace Tests\Feature\Admin;

use App\Enums\Permission;
use App\Enums\Role;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\City;
use App\Models\DigiExpressCity;
use App\Models\DigiExpressCityMapping;
use App\Models\DigiExpressWebhookEvent;
use App\Models\OrderShipping;
use App\Models\Province;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Models\UserAddress;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Order\Models\Order;
use Tests\TestCase;

class OrderViewAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    private function order(): Order
    {
        return Order::factory()->create();
    }

    public function test_view_only_user_cannot_see_order_header_actions(): void
    {
        $viewer = User::factory()->create()
            ->givePermissionTo(Permission::OrderView->value);
        $order = $this->order();

        Livewire::actingAs($viewer, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertActionHidden('changeStatus')
            ->assertActionHidden('syncToHesabfa')
            ->assertActionHidden('edit');
    }

    public function test_admin_sees_order_header_actions(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $order = $this->order();

        Livewire::actingAs($admin, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertActionVisible('changeStatus')
            ->assertActionVisible('syncToHesabfa')
            ->assertActionVisible('edit');
    }

    public function test_digiexpress_logistics_actions_are_visible_when_provider_data_identifies_the_shipment(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $order = $this->order();
        $legacyMethod = ShippingMethod::factory()->create([
            'code' => 'legacy_tipax',
            'name' => 'تیپاکس',
        ]);
        OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $legacyMethod->id,
            'shipping_method_name' => $legacyMethod->name,
            'shipping_cost' => 1650000,
            'carrier_code' => 'digiexpress',
            'provider_shipment_id' => 'dx-shipment-test',
            'provider_reference_id' => 'dx-reference-test',
        ]);

        Livewire::actingAs($admin, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertSee('لجستیک')
            ->assertActionVisible(TestAction::make('recoverDigiExpressEvents')->schemaComponent('orderLogisticsActions', 'infolist'));
    }

    public function test_admin_can_move_an_unregistered_tapsi_order_with_snapshot_address_to_digiexpress(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $user = User::factory()->create([
            'name' => 'محمد رضایی',
            'first_name' => 'محمد',
            'last_name' => 'رضایی',
            'phone' => '09123456789',
        ]);
        $province = Province::factory()->create(['name' => 'اصفهان', 'slug' => 'isfahan']);
        $city = City::factory()->create([
            'name' => 'اصفهان',
            'slug' => 'isfahan',
            'province_id' => $province->id,
        ]);
        DigiExpressCity::query()->create([
            'external_id' => 'dx-isfahan-tapsi-transfer',
            'name' => 'اصفهان',
            'state_id' => (string) $province->id,
            'state_name' => 'اصفهان',
        ]);
        DigiExpressCityMapping::query()->create([
            'city_id' => $city->id,
            'digiexpress_city_id' => 'dx-isfahan-tapsi-transfer',
            'is_verified' => true,
            'is_destination_enabled' => true,
        ]);
        $order = Order::factory()->for($user)->create([
            'platform' => 'tapsi',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'shipping_address_snapshot' => json_encode([
                'full_name' => 'محمد رضایی',
                'phone' => '09123456789',
                'address' => 'خیابان نمونه، پلاک ۱۲',
                'city' => 'اصفهان',
                'province' => 'اصفهان',
                'postal_code' => '8144415569',
            ], JSON_UNESCAPED_UNICODE),
            'notes' => json_encode([
                'receiver_name' => 'محمد رضایی',
                'receiver_phone' => '09123456789',
                'city' => 'اصفهان',
                'province' => 'اصفهان',
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $legacyMethod = ShippingMethod::factory()->create([
            'id' => 80,
            'code' => 'legacy_tapsi',
            'name' => 'تپسی‌شاپ',
        ]);
        $shipping = OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $legacyMethod->id,
            'shipping_method_name' => 'تپسی شاپ',
            'shipping_cost' => 0,
            'tracking_number' => 'CR-4051001169865',
        ]);
        $digiExpressMethod = ShippingMethod::query()->where('code', 'digiexpress_address')->firstOrFail();
        $changeAction = TestAction::make('changeShippingMethod')->schemaComponent('orderLogisticsActions', 'infolist');

        Livewire::actingAs($admin, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertActionVisible($changeAction)
            ->callAction($changeAction, [
                'shipping_method_id' => $digiExpressMethod->id,
                'reason' => 'انتقال سفارش تپسی‌شاپ به دیجی‌اکسپرس',
            ])
            ->assertActionVisible(TestAction::make('registerDigiExpressShipment')->schemaComponent('orderLogisticsActions', 'infolist'));

        $updatedShipping = $shipping->fresh();
        $this->assertSame($digiExpressMethod->id, $updatedShipping->shipping_method_id);
        $this->assertSame($digiExpressMethod->name, $updatedShipping->shipping_method_name);
        $this->assertNull($updatedShipping->tracking_number);
        $updatedOrder = $order->fresh();
        $this->assertNotNull($updatedOrder->user_address_id);
        $this->assertDatabaseHas('user_addresses', [
            'id' => $updatedOrder->user_address_id,
            'city_id' => $city->id,
            'platform' => 'tapsi',
        ]);
        $this->assertSame(
            $city->id,
            UserAddress::withoutTenantScope()->findOrFail($updatedOrder->user_address_id)->city_id,
        );
        $this->assertStringContainsString(
            'CR-4051001169865',
            $order->orderNotes()->where('type', 'shipping_method_changed')->where('is_customer_note', false)->value('note'),
        );
    }

    public function test_admin_cannot_move_a_tracked_tapsi_order_without_verified_city_mapping(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $user = User::factory()->create();
        $province = Province::factory()->create(['name' => 'اصفهان', 'slug' => 'isfahan']);
        City::factory()->create([
            'name' => 'اصفهان',
            'slug' => 'isfahan',
            'province_id' => $province->id,
        ]);
        $order = Order::factory()->for($user)->create([
            'platform' => 'tapsi',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'shipping_address_snapshot' => json_encode([
                'address' => 'خیابان نمونه، پلاک ۱۲',
                'city' => 'اصفهان',
                'province' => 'اصفهان',
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $legacyMethod = ShippingMethod::factory()->create(['id' => 81, 'code' => 'legacy_tapsi']);
        OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $legacyMethod->id,
            'shipping_method_name' => 'تپسی شاپ',
            'shipping_cost' => 0,
            'tracking_number' => 'CR-unmapped-city',
        ]);
        Livewire::actingAs($admin, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertDontSee('لجستیک');
    }

    public function test_admin_can_change_unregistered_shipping_method_to_digiexpress_without_changing_shipping_cost(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $order = $this->order();
        $address = UserAddress::factory()->create();
        $order->update(['user_address_id' => $address->id]);
        DigiExpressCity::query()->create([
            'external_id' => 'test-city-14685',
            'name' => 'شهر آزمون',
            'state_id' => '1',
            'state_name' => 'استان آزمون',
        ]);
        DigiExpressCityMapping::query()->create([
            'city_id' => $address->city_id,
            'digiexpress_city_id' => 'test-city-14685',
            'is_verified' => true,
            'is_destination_enabled' => true,
        ]);
        $legacyMethod = ShippingMethod::factory()->inactive()->create([
            'code' => 'legacy_tipax',
            'name' => 'تیپاکس',
        ]);
        $digiExpressMethod = ShippingMethod::query()->where('code', 'digiexpress_address')->firstOrFail();
        $shipping = OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $legacyMethod->id,
            'shipping_method_name' => $legacyMethod->name,
            'shipping_cost' => 1650000,
            'tax_amount' => 150000,
        ]);
        $changeAction = TestAction::make('changeShippingMethod')->schemaComponent('orderLogisticsActions', 'infolist');

        Livewire::actingAs($admin, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertActionVisible($changeAction)
            ->callAction($changeAction, [
                'shipping_method_id' => $digiExpressMethod->id,
                'reason' => 'درخواست مشتری برای ارسال با دیجی‌اکسپرس',
            ])
            ->assertActionVisible(TestAction::make('registerDigiExpressShipment')->schemaComponent('orderLogisticsActions', 'infolist'));

        $this->assertSame($digiExpressMethod->id, $shipping->fresh()->shipping_method_id);
        $this->assertSame('ارسال به آدرس (دیجی‌اکسپرس)', $shipping->fresh()->shipping_method_name);
        $this->assertSame('1650000', $shipping->fresh()->shipping_cost);
        $this->assertSame('150000', $shipping->fresh()->tax_amount);
        $this->assertDatabaseHas('order_notes', [
            'order_id' => $order->id,
            'type' => 'shipping_method_changed',
            'is_customer_note' => false,
        ]);
        $this->assertStringContainsString('درخواست مشتری برای ارسال با دیجی‌اکسپرس', $order->orderNotes()->where('type', 'shipping_method_changed')->value('note'));
    }

    public function test_admin_can_choose_manual_tipax_when_digiexpress_is_disabled_for_destination(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $order = $this->order();
        $address = UserAddress::factory()->create();
        $order->update(['user_address_id' => $address->id]);
        $this->disableDigiExpressForAddress($address);
        $currentMethod = ShippingMethod::factory()->pickup()->create(['code' => 'legacy_pickup']);
        $tipaxMethod = ShippingMethod::factory()->create(['code' => 'tipax', 'name' => 'تیپاکس']);
        $shipping = OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $currentMethod->id,
            'shipping_method_name' => $currentMethod->name,
            'shipping_cost' => 0,
        ]);
        $changeAction = TestAction::make('changeShippingMethod')->schemaComponent('orderLogisticsActions', 'infolist');

        Livewire::actingAs($admin, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->callAction($changeAction, [
                'shipping_method_id' => $tipaxMethod->id,
                'reason' => 'انتخاب دستی روش جایگزین',
            ]);

        $this->assertSame($tipaxMethod->id, $shipping->fresh()->shipping_method_id);
        $this->assertSame('0', $shipping->fresh()->shipping_cost);
    }

    public function test_admin_can_select_digiexpress_when_verified_mapping_is_disabled_in_checkout(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $order = $this->order();
        $address = UserAddress::factory()->create();
        $order->update(['user_address_id' => $address->id]);
        $this->disableDigiExpressForAddress($address);
        $currentMethod = ShippingMethod::factory()->pickup()->create(['code' => 'legacy_pickup']);
        $digiExpressMethod = ShippingMethod::query()->where('code', 'digiexpress_address')->firstOrFail();
        $shipping = OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $currentMethod->id,
            'shipping_method_name' => $currentMethod->name,
            'shipping_cost' => 0,
        ]);
        $changeAction = TestAction::make('changeShippingMethod')->schemaComponent('orderLogisticsActions', 'infolist');

        Livewire::actingAs($admin, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->callAction($changeAction, [
                'shipping_method_id' => $digiExpressMethod->id,
                'reason' => 'تست مقصد غیرفعال',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame($digiExpressMethod->id, $shipping->fresh()->shipping_method_id);
    }

    public function test_shipping_method_cannot_be_changed_after_tracking_is_assigned(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $order = $this->order();
        $method = ShippingMethod::factory()->create(['code' => 'legacy_courier']);
        $shipping = OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $method->id,
            'shipping_method_name' => $method->name,
            'shipping_cost' => 200000,
            'tracking_number' => 'TRACK-123',
        ]);

        Livewire::actingAs($admin, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertDontSee('تغییر روش ارسال');

        $this->assertSame($method->id, $shipping->fresh()->shipping_method_id);
    }

    public function test_user_without_shipping_permission_cannot_change_shipping_method(): void
    {
        $viewer = User::factory()->create()
            ->givePermissionTo(Permission::OrderView->value);
        $order = $this->order();
        $method = ShippingMethod::factory()->create(['code' => 'legacy_courier']);
        OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $method->id,
            'shipping_method_name' => $method->name,
            'shipping_cost' => 200000,
        ]);

        Livewire::actingAs($viewer, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertDontSee('تغییر روش ارسال');
    }

    private function disableDigiExpressForAddress(UserAddress $address): void
    {
        $externalCityId = 'disabled-'.$address->city_id;

        DigiExpressCity::query()->create([
            'external_id' => $externalCityId,
            'name' => 'شهر غیرفعال آزمون',
            'state_id' => '1',
            'state_name' => 'استان آزمون',
        ]);
        DigiExpressCityMapping::query()->create([
            'city_id' => $address->city_id,
            'digiexpress_city_id' => $externalCityId,
            'is_verified' => true,
            'is_destination_enabled' => false,
        ]);
    }

    public function test_operator_without_hesabfa_sync_cannot_see_sync_action(): void
    {
        $operator = User::factory()->create()
            ->givePermissionTo(Permission::OrderView->value, Permission::OrderEdit->value);
        $order = $this->order();

        Livewire::actingAs($operator, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertActionVisible('changeStatus')
            ->assertActionVisible('edit')
            ->assertActionHidden('syncToHesabfa');
    }

    public function test_admin_sees_reregister_action_and_internal_note_for_cancelled_digiexpress_shipment(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $order = $this->order();
        $method = ShippingMethod::query()->where('code', 'digiexpress_address')->firstOrFail();
        OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $method->id,
            'shipping_method_name' => 'ارسال به آدرس',
            'shipping_cost' => 100000,
            'provider_shipment_id' => 'cancelled-shipment-123',
            'provider_reference_id' => '000000000000001',
            'shipping_status' => 'cancelled',
        ]);
        $order->addNote(
            'مرسولهٔ دیجی‌اکسپرس لغو شد | شناسه مرسوله: cancelled-shipment-123 | شناسه مرجع: 000000000000001',
            'digiexpress_shipment_cancelled',
            false,
        );

        foreach (['InTheRoadBeingDelivering', 'WasDeliveredToRecipient'] as $status) {
            DigiExpressWebhookEvent::query()->create([
                'fingerprint' => hash('sha256', $status),
                'shipping_service_shipment_id' => 'cancelled-shipment-123',
                'progress_type' => 'ParcelWasDeliveredToRecipient',
                'shipment_status' => $status,
                'parcel_status' => 'WasDeliveredToRecipient',
                'payload' => [],
                'processed_at' => now(),
            ]);
        }

        Livewire::actingAs($admin, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertSee('ثبت مجدد در دیجی‌اکسپرس')
            ->assertSee('cancelled-shipment-123')
            ->assertSee('تحویل بسته به گیرنده')
            ->assertSee('تحویل کل مرسوله به گیرنده')
            ->assertSee('ParcelWasDeliveredToRecipient')
            ->assertDontSee('افزودن بسته‌های آماده‌شده');
    }

    public function test_provider_cancellation_rejection_shows_notification_without_changing_shipment(): void
    {
        config()->set('services.digiexpress.base_url', 'https://demo-digiexpress.digikala.com');
        config()->set('services.digiexpress.username', 'merchant-user');
        config()->set('services.digiexpress.password', 'merchant-password');
        Cache::flush();
        Http::preventStrayRequests();
        Http::fake([
            'demo-digiexpress.digikala.com/api/customers/auth/login' => Http::response(['data' => ['access_token' => 'token']]),
            'demo-digiexpress.digikala.com/api/v2/shipments/shipment-1015/status/cancel' => Http::response([
                'error_code' => 1015,
                'message' => 'Cancelling Shipment With Parcels Having These Statuses Is Not Possible: CancellingShipment',
            ], 400),
        ]);

        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $order = $this->order();
        $method = ShippingMethod::query()->where('code', 'digiexpress_address')->firstOrFail();
        $shipping = OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $method->id,
            'shipping_method_name' => 'ارسال به آدرس',
            'shipping_cost' => 100000,
            'provider_shipment_id' => 'shipment-1015',
            'provider_reference_id' => '000000000000101',
            'shipping_status' => 'processing',
        ]);

        Livewire::actingAs($admin, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->callAction(TestAction::make('cancelDigiExpressShipment')->schemaComponent('orderLogisticsActions', 'infolist'));

        Notification::assertNotified('لغو مرسوله در دیجی‌اکسپرس انجام نشد');
        $this->assertSame('processing', $shipping->fresh()->shipping_status);
        $this->assertDatabaseCount('order_notes', 0);
    }

    public function test_order_event_history_translates_known_codes_and_uses_persian_fallbacks(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $order = $this->order();
        $shippingMethod = ShippingMethod::query()->where('code', 'digiexpress_address')->firstOrFail();

        OrderShipping::query()->create([
            'order_id' => $order->id,
            'shipping_method_id' => $shippingMethod->id,
            'shipping_method_name' => 'ارسال به آدرس',
            'shipping_cost' => 0,
            'provider_reference_id' => (string) $order->id,
        ]);

        foreach ([
            ['ParcelFoundCandidateRouteForSelection', 'AwaitingForRouteSelectionAmongFoundOnes'],
            ['ParcelRequestedInitialRoute', 'AwaitingRegistration'],
            ['UnmappedProviderEvent', 'UnmappedProviderStatus'],
        ] as [$progressType, $status]) {
            DigiExpressWebhookEvent::query()->create([
                'fingerprint' => hash('sha256', $progressType),
                'shipment_consignor_reference_id' => (string) $order->id,
                'progress_type' => $progressType,
                'shipment_status' => $status,
                'payload' => [],
                'processed_at' => now(),
            ]);
        }

        Livewire::actingAs($admin, 'web')
            ->test(ViewOrder::class, ['record' => $order->getKey()])
            ->assertSee('مسیرهای پیشنهادی برای بسته پیدا شد')
            ->assertSee('درخواست بررسی مسیر اولیهٔ بسته')
            ->assertSee('در انتظار ثبت')
            ->assertSee('به‌روزرسانی وضعیت ارسال')
            ->assertSee('وضعیت جدید');
    }
}

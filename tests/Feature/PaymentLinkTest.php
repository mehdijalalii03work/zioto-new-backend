<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Filament\Pages\PaymentLinks;
use App\Models\PaymentLink;
use App\Models\User;
use App\Services\PaymentLinkService;
use App\Services\SadadLinks;
use App\Services\SmsIrService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

class PaymentLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->freezeTime();
        config(['payment.links' => ['enabled' => true, 'api' => 'https://test.example/api', 'prefix' => 'https://test.example/p/', 'return_url' => 'https://shop.example/return', 'date_format' => 'Y-m-d H:i:s', 'paid_status' => 'paid', 'expired_status' => 'expired', 'template' => 123],
            'payment.drivers.sadad.key' => base64_encode(str_repeat('a', 24)), 'payment.drivers.sadad.terminalId' => '123', 'payment.drivers.sadad.merchantId' => '12', 'sms.smsir.api_key' => 'test']);
        $this->mock(SmsIrService::class)->shouldReceive('sendPaymentLink')->andReturn(true);
    }

    public function test_simulated_sadad_contract_and_expiry(): void
    {
        Http::fake(['*/GeneratePurchaseLink' => Http::response(['ResCode' => '0', 'Result' => 'abcd']),
            '*/LinkInquiry*' => Http::sequence()->pushStatus(503)->push(['ResCode' => 0, 'Result' => ['TerminalId' => '123', 'OrderId' => 1, 'Amount' => 12345000, 'LinkTransaction' => null, 'AllowPayment' => false, 'LinkStatus' => 'expired']])]);
        $service = app(PaymentLinkService::class);
        $link = $service->issue('Sara', 'Test', '09120000000', 12345000, 1);
        Http::assertSent(fn (Request $r): bool => $r['MerchantId'] === '12' && $r['TerminalId'] === '123' && $r['Amount'] === 12345000 && $r['LinkExpDate'] === now('Asia/Tehran')->addMinutes(15)->format('Y-m-d H:i:s') && $r['IsAutoVerify'] === true && $r['LinkType'] === 1);
        $this->assertNotNull($link->sent_at);
        $this->travel(16)->minutes();
        $service->sync($link);
        $this->assertSame('pending', $link->status);
        try {
            $service->issue('Ali', 'Test', $link->mobile, 123, 2);
            $this->fail('Duplicate request accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('mobile', $e->errors());
        }
        $service->sync($link);
        $this->assertSame('expired', $link->status);
        $this->assertNull($link->open_mobile);
    }

    public function test_late_payment_and_refund(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
        $seller = User::factory()->create()->assignRole(Role::Operator->value);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => Role::Financial->value, 'guard_name' => 'web']);
        $finance = User::factory()->create()->assignRole(Role::Financial->value);
        Http::fake(['*/GeneratePurchaseLink' => Http::response(['ResCode' => '0', 'Result' => 'abc']),
            '*/LinkInquiry*' => Http::response(['ResCode' => 0, 'Result' => ['TerminalId' => '123', 'OrderId' => 1, 'Amount' => 1000, 'LinkTransaction' => ['ResponseCode' => 0, 'TransactionStatus' => 'paid', 'TransactionTime' => now('Asia/Tehran')->addMinutes(16)->format('Y-m-d H:i:s'), 'RetrivalRefNo' => 'abc']]])]);
        $page = Livewire::actingAs($seller, 'web')->test(PaymentLinks::class)->set('firstName', 'Sara')->set('lastName', 'Test')->set('mobile', '۰۹۱۲۰۰۰۰۰۰۰')->set('amount', '۱٬۰۰۰')->call('issue')->assertHasNoErrors();
        $this->travel(17)->minutes();
        $page->call('check', 1)->assertSee('پرداخت دیرهنگام')->call('review', 1, false)->call('review', 1, true);
        $this->assertSame('refund', PaymentLink::first()->status);
        Livewire::actingAs($finance, 'web')->test(PaymentLinks::class)->set('refunds.1', 'R1')->call('refund', 1)->assertHasNoErrors();
        $this->assertDatabaseHas('payment_links', ['status' => 'refunded', 'open_mobile' => null, 'finance_id' => $finance->id, 'reviewer_id' => $seller->id]);
    }

    public function test_disabled_gateway_does_not_reserve_mobile(): void
    {
        config(['payment.links.enabled' => false]);
        try {
            app(PaymentLinkService::class)->issue('Sara', 'Test', '09120000000', 1000, 1);
            $this->fail('Disabled gateway issued a link');
        } catch (ValidationException) {
            $this->assertDatabaseCount('payment_links', 0);
            Http::assertNothingSent();
        }
    }

    public function test_lost_response_blocks_second_generation(): void
    {
        Http::fake(['*/GeneratePurchaseLink' => Http::failedConnection()]);
        $service = app(PaymentLinkService::class);
        $link = $service->issue('Sara', 'Test', '09120000000', 1000, 1);
        $this->travel(20)->minutes();
        $service->sync($link);
        $this->assertSame('pending', $link->status);
        $this->assertSame($link->mobile, $link->open_mobile);
        $this->expectException(ValidationException::class);
        $service->issue('Sara', 'Test', $link->mobile, 1100, 2);
    }

    public function test_payment_time_controls_delivery_even_when_inquiry_arrives_later(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
        $seller = User::factory()->create()->assignRole(Role::Operator->value);
        $answers = Http::sequence();
        foreach ([1 => 14, 2 => 15] as $id => $minutes) {
            $answers->push(['ResCode' => 0, 'Result' => ['TerminalId' => '123', 'OrderId' => $id, 'Amount' => 1000, 'LinkTransaction' => ['ResponseCode' => 0, 'TransactionStatus' => 'paid', 'TransactionTime' => now('Asia/Tehran')->addMinutes($minutes)->format('Y-m-d H:i:s'), 'RetrivalRefNo' => 'ref'.$id]]]);
        }
        Http::fake(['*/GeneratePurchaseLink' => Http::response(['ResCode' => '0', 'Result' => 'abc']), '*/LinkInquiry*' => $answers]);
        $service = app(PaymentLinkService::class);
        $first = $service->issue('Sara', 'Test', '09120000001', 1000, $seller->id);
        $second = $service->issue('Ali', 'Test', '09120000002', 1000, $seller->id);
        $this->travel(18)->minutes();
        $service->sync($first);
        $service->sync($second);
        $this->assertSame('paid', $first->status);
        $this->assertNull($first->open_mobile);
        $this->assertSame('late', $second->status);
        $page = Livewire::actingAs($seller, 'web')->test(PaymentLinks::class);
        $page->call('review', $second->id, true)->call('review', $second->id, false);
        $this->assertSame('approved', $second->refresh()->status);
        $this->assertNull($second->open_mobile);
        $page->call('refund', $second->id)->assertForbidden();
    }

    public function test_logs_identify_gateway_failures_without_customer_or_link_data(): void
    {
        $handler = new TestHandler;
        Log::channel('payment_links')->getLogger()->setHandlers([$handler]);
        Http::fake(['*/GeneratePurchaseLink' => Http::response(['ResCode' => 0, 'Result' => 'privateToken']),
            '*/LinkInquiry*' => Http::response(['ResCode' => 42, 'Message' => 'privateMessage https://secret.example/token 09120000000'], 503)]);
        $service = app(PaymentLinkService::class);
        $link = $service->issue('Sara', 'Test', '09120000000', 1000, 1);
        $service->sync($link);
        $records = collect($handler->getRecords());
        $failure = $records->firstWhere('message', 'sadad.inquiry.invalid');
        $this->assertNotNull($failure);
        $this->assertSame($link->id, $failure->context['payment_link_id']);
        $this->assertSame(503, $failure->context['http_status']);
        $this->assertSame('42', $failure->context['provider_code']);
        $this->assertSame('[redacted] [redacted] [redacted]', $failure->context['provider_message']);
        $this->assertTrue($handler->hasInfo('sms.accepted'));
        $this->assertTrue($handler->hasWarning('inquiry.result'));
        foreach (['09120000000', 'privateToken', 'privateMessage', 'Sara', config('payment.drivers.sadad.key')] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($handler->getRecords(), JSON_THROW_ON_ERROR));
        }
    }

    public function test_admin_real_link_without_sms_and_read_only_inquiry(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        config(['payment.links.enabled' => false, 'payment.links.test_enabled' => true, 'payment.links.prefix' => null, 'payment.links.expired_status' => null, 'payment.links.paid_status' => null, 'payment.links.template' => null, 'sms.smsir.api_key' => null]);
        $this->mock(SmsIrService::class)->shouldNotReceive('sendPaymentLink');
        Http::fake(['*/GeneratePurchaseLink' => Http::response(['ResCode' => 0, 'Result' => 'abcToken']),
            '*/LinkInquiry*' => Http::response(['ResCode' => 0, 'Result' => ['TerminalId' => '123', 'OrderId' => 1, 'Amount' => 10000, 'LinkStatus' => 2, 'AllowPayment' => false, 'LinkTransaction' => ['TransactionStatus' => 5, 'ResponseCode' => 0, 'RetrivalRefNo' => 'hiddenReference']]])]);
        $page = Livewire::actingAs($admin, 'web')->test(PaymentLinks::class)->set('testAmount', '۱۰٬۰۰۰')->set('testMobile', '۰۹۱۲۰۰۰۰۰۰۰')->call('issueTest')->assertHasNoErrors()->assertSee('abcToken');
        $link = PaymentLink::firstOrFail();
        $this->assertTrue($link->is_test);
        $this->assertNull($link->open_mobile);
        $this->assertNull($link->sent_at);
        config(['payment.links.prefix' => 'https://test.example/p/']);
        $page->call('inspectTest', $link->id)->assertSet('inquiries.1.query.TransactionStatus', '5')->assertSet('inquiries.1.header.TransactionStatus', '5')->assertSee('https://test.example/p/abcToken')->assertDontSee('hiddenReference');
        $this->assertSame('active', $link->refresh()->status);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request['ReturnUrl'] === 'https://shop.example/return' && $request['Amount'] === 10000 && $request['Mobile'] === '09120000000');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->hasHeader('LinkString', 'abcToken') && ! str_contains($request->url(), 'LinkString='));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && str_contains($request->url(), 'LinkString=abcToken'));
        $this->post('/api/payment/link/return', ['ResCode' => 0])->assertOk();
        $this->get('/api/payment/link/return')->assertOk();
        $this->assertSame('active', $link->refresh()->status);
        $operator = User::factory()->create()->assignRole(Role::Operator->value);
        Livewire::actingAs($operator, 'web')->test(PaymentLinks::class)->assertDontSee('abcToken')->assertDontSee('تست مدیر')->call('inspectTest', $link->id)->assertForbidden();
        Livewire::actingAs($operator, 'web')->test(PaymentLinks::class)->call('issueTest')->assertForbidden();
        config(['payment.links.test_enabled' => false]);
        Livewire::actingAs($admin, 'web')->test(PaymentLinks::class)->assertDontSee('abcToken')->call('issueTest')->assertForbidden();
        Http::assertSentCount(3);
    }

    public function test_unexpected_generate_result_logs_shape_without_values(): void
    {
        $handler = new TestHandler;
        Log::channel('payment_links')->getLogger()->setHandlers([$handler]);
        Http::fake(['*/GeneratePurchaseLink' => Http::response(['ResCode' => 0, 'Result' => ['Unexpected' => 'privateSecretToken', 'OrderId' => 1]])]);
        $link = app(PaymentLinkService::class)->issue('Sara', 'Test', '09120000000', 1000, 1);
        $record = collect($handler->getRecords())->firstWhere('message', 'sadad.generate.result_shape');
        $this->assertSame('null', $record->context['link_type']);
        $this->assertSame('array', $record->context['result_type']);
        $this->assertSame(['Unexpected', 'OrderId'], $record->context['result_keys']);
        $this->assertStringNotContainsString('privateSecretToken', json_encode($handler->getRecords(), JSON_THROW_ON_ERROR));
        $this->assertSame('pending', $link->status);
    }

    public function test_nested_link_is_accepted_for_admin_test(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $this->actingAs($admin);
        config(['payment.links.test_enabled' => true]);
        Http::fake(['*/GeneratePurchaseLink' => Http::response(['ResCode' => 0, 'Result' => ['Link' => 'https://lp.sadadpsp.ir/exampleToken']])]);
        $link = app(PaymentLinkService::class)->issue('Test', 'Admin', '09120000000', 1000, $admin->id, true);
        $this->assertSame('active', $link->status);
        $this->assertSame('https://lp.sadadpsp.ir/exampleToken', $link->testUrl());
        $this->assertNull($link->sent_at);
        Http::fake(['*/LinkInquiry*' => Http::response(['ResCode' => 0, 'Result' => []])]);
        $handler = new TestHandler;
        Log::channel('payment_links')->getLogger()->setHandlers([$handler]);
        config(['payment.links.log_inquiry_curl' => true]);
        app(SadadLinks::class)->inspectTest($link);
        $record = collect($handler->getRecords())->firstWhere('message', 'sadad.inquiry.curl');
        $this->assertNotNull($record);
        $this->assertStringContainsString('LinkString=exampleToken', $record->context['curl']);
        $this->assertStringContainsString('Content-Type: application/json', $record->context['curl']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'LinkString=exampleToken'));
    }
}

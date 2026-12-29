<?php

namespace Tests\Feature;

use App\Services\MessageDeliveryService;
use App\Services\SmsIrService;
use App\Support\OtpChallenge;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BaleDeliveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'sms.bale.enabled' => true,
            'sms.bale.service_messages_enabled' => true,
            'sms.bale.api_key' => 'test-key',
            'sms.bale.bot_id' => 123,
            'cache.default' => 'array',
        ]);
    }

    public function test_bale_retries_with_the_same_request_id(): void
    {
        Http::fakeSequence()
            ->push(['error_data' => [['code' => 2]]], 500)
            ->push(['error_data' => [['code' => 2]]], 500)
            ->push(['message_id' => 'message-1', 'error_data' => null]);

        $result = app(MessageDeliveryService::class)->sendOtp('09121234567', '01234', 'bale', 'stable-id');

        $this->assertSame('accepted', $result);
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => $request['request_id'] === 'stable-id'
            && $request['phone_number'] === '989121234567'
            && $request['message_data']['otp_message']['otp'] === '01234');
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('stable-id', $request['request_id']);
        }
    }

    public function test_missing_bale_account_allows_manual_otp_switch_with_same_code(): void
    {
        Http::fake(['safir.bale.ai/*' => Http::response(['error_data' => [['code' => 17]]])]);
        $this->mock(SmsIrService::class, function ($mock) use (&$sentCode) {
            $mock->shouldReceive('sendVerificationCode')->once()
                ->withArgs(function ($phone, $code) use (&$sentCode) {
                    $sentCode = $code;

                    return $phone === '09121234567';
                })->andReturn(true);
        });

        $this->postJson('/api/auth/send-otp', ['phone' => '09121234567', 'channel' => 'bale'])
            ->assertStatus(503)->assertJsonPath('error_code', 'BALE_FALLBACK_AVAILABLE');
        $key = 'otp:login:main:09121234567';
        $original = Cache::get($key);
        $this->travel(20)->seconds();
        $this->postJson('/api/auth/send-otp', [
            'phone' => '09121234567', 'channel' => 'sms', 'switch_channel' => true,
        ])->assertOk()->assertJsonPath('expires_in', 120);
        $this->assertSame($original['code'], $sentCode);
        $this->assertGreaterThan($original['expires_at'], Cache::get($key)['expires_at']);
        $extendedExpiry = Cache::get($key)['expires_at'];
        $this->travel(10)->seconds();
        $this->assertSame($original['code'], OtpChallenge::switchChannel($key, 'bale'));
        $this->assertSame($extendedExpiry, Cache::get($key)['expires_at']);
        Http::assertSentCount(1);
    }

    public function test_service_falls_back_once_and_remembers_acceptance(): void
    {
        Http::fake(['safir.bale.ai/*' => Http::response(['error_data' => [['code' => 17]]])]);
        $calls = 0;
        $sendSms = function () use (&$calls): bool {
            $calls++;

            return true;
        };
        $delivery = app(MessageDeliveryService::class);
        $this->assertTrue($delivery->sendService('09121234567', 'test', 'bale', 'event-1', $sendSms));
        $this->assertTrue($delivery->sendService('09121234567', 'test', 'bale', 'event-1', $sendSms));
        $this->assertSame(1, $calls);
        Http::assertSentCount(1);
    }

    public function test_service_uses_sms_when_bale_is_disabled(): void
    {
        config(['sms.bale.enabled' => false]);
        Http::fake();
        $this->assertTrue(app(MessageDeliveryService::class)->sendService(
            '09121234567', 'test', 'bale', 'event-2', fn (): bool => true,
        ));
        Http::assertNothingSent();
        $this->getJson('/api/messaging/capabilities')->assertOk()->assertJsonPath('bale_enabled', false);
        $this->postJson('/api/auth/send-otp', ['phone' => '09121234567', 'channel' => 'bale'])
            ->assertStatus(422)->assertJsonPath('error_code', 'BALE_DISABLED');
    }

    public function test_unknown_service_delivery_falls_back_after_two_retries(): void
    {
        Http::fake(['safir.bale.ai/*' => Http::response(['error_data' => [['code' => 2]]], 500)]);
        $calls = 0;
        $delivery = app(MessageDeliveryService::class);
        $this->assertTrue($delivery->sendService('09121234567', 'test', 'bale', 'event-3', function () use (&$calls): bool {
            $calls++;

            return true;
        }));
        $this->assertSame(1, $calls);
        Http::assertSentCount(3);
        $ids = collect(Http::recorded())->map(fn ($pair) => $pair[0]['request_id'])->unique();
        $this->assertCount(1, $ids);
    }

    public function test_accepted_bale_service_never_sends_sms(): void
    {
        Http::fake(['safir.bale.ai/*' => Http::response(['message_id' => 'accepted', 'error_data' => null])]);
        $this->assertTrue(app(MessageDeliveryService::class)->sendService(
            '09121234567', 'test', 'bale', 'event-4', function (): bool {
                $this->fail('SMS must not be sent after Bale accepts the message.');
            },
        ));
        Http::assertSentCount(1);
    }

    public function test_bale_can_be_enabled_for_otp_only(): void
    {
        config(['sms.bale.service_messages_enabled' => false]);
        Http::fake(['safir.bale.ai/*' => Http::response(['message_id' => 'otp', 'error_data' => null])]);

        $this->getJson('/api/messaging/capabilities')
            ->assertOk()
            ->assertJsonPath('bale_enabled', true)
            ->assertJsonPath('bale_service_messages_enabled', false);

        $this->assertSame('accepted', app(MessageDeliveryService::class)
            ->sendOtp('09121234567', '01234', 'bale', 'otp-id'));

        $smsCalls = 0;
        $this->assertTrue(app(MessageDeliveryService::class)->sendService(
            '09121234567', 'service message', 'bale', 'otp-only-event',
            function () use (&$smsCalls): bool {
                $smsCalls++;

                return true;
            },
        ));
        $this->assertSame(1, $smsCalls);
        Http::assertSentCount(1);
    }

    public function test_login_can_switch_in_both_directions_without_renewing_twice(): void
    {
        Http::fake(['safir.bale.ai/*' => Http::response(['message_id' => 'accepted', 'error_data' => null])]);
        $this->mock(SmsIrService::class, function ($mock) {
            $mock->shouldReceive('sendVerificationCode')->twice()->andReturn(true);
        });

        $phone = '09121234567';
        $key = 'otp:login:main:'.$phone;
        $this->postJson('/api/auth/send-otp', ['phone' => $phone, 'channel' => 'sms'])->assertOk();
        $original = Cache::get($key);
        $this->travel(20)->seconds();
        $this->postJson('/api/auth/send-otp', [
            'phone' => $phone, 'channel' => 'bale', 'switch_channel' => true,
        ])->assertOk()->assertJsonPath('expires_in', 120);
        $expiry = Cache::get($key)['expires_at'];
        $this->travel(10)->seconds();
        $this->postJson('/api/auth/send-otp', [
            'phone' => $phone, 'channel' => 'sms', 'switch_channel' => true,
        ])->assertOk()->assertJsonPath('expires_in', 110);
        $this->assertSame($original['code'], Cache::get($key)['code']);
        $this->assertSame($expiry, Cache::get($key)['expires_at']);
        Http::assertSentCount(1);
    }
}

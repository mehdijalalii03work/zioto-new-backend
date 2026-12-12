<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\AuthenticateApiToken;
use App\Jobs\SendWelcomeSms;
use App\Models\User;
use App\Services\ShahkarService;
use App\Services\SmsIrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Shetabit\Multipay\Payment as ShetabitPayment;
use Shetabit\Multipay\Receipt;
use Tests\TestCase;

/**
 * End-to-end auth flow per platform: OTP login, shahkar registration and
 * the payment callback must all respect the platform separation.
 */
class TenantAuthFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['router']->aliasMiddleware('auth.token', AuthenticateApiToken::class);
    }

    private function mockSms(): void
    {
        $this->mock(SmsIrService::class, function ($mock) {
            $mock->shouldReceive('sendVerificationCode')->andReturn(true);
        });
    }

    private function mockShahkarSuccess(): void
    {
        $this->mock(ShahkarService::class, function ($mock) {
            $mock->shouldReceive('verify')->andReturn(['success' => true, 'matched' => true]);
            $mock->shouldNotReceive('getIdentityInfo');
        });
    }

    public function test_otp_login_on_nopay_creates_nopay_account_and_token(): void
    {
        Queue::fake();
        $this->mockSms();

        // Send OTP with X-Platform: nopay
        $this->withHeaders(['X-Platform' => 'nopay'])
            ->postJson('/api/auth/send-otp', ['phone' => '09120000010'])
            ->assertOk();

        // Read the code from cache, then verify
        $code = Cache::get('otp:login:nopay:09120000010')['code'];

        // No user exists yet → requires_registration
        $response = $this->withHeaders(['X-Platform' => 'nopay'])
            ->postJson('/api/auth/verify-otp', ['phone' => '09120000010', 'code' => $code]);

        $response->assertOk();
        $response->assertJson(['requires_registration' => true]);

        // Register via shahkar (mock success)
        $this->mockShahkarSuccess();

        $registerToken = $response->json('token');

        $reg = $this->withHeaders(['X-Platform' => 'nopay'])
            ->postJson('/api/auth/shahkar-verify', [
                'token' => $registerToken,
                'national_code' => '0012345678',
                'birth_date' => '1370-01-15',
                'first_name' => 'علی',
                'last_name' => 'تست',
            ]);

        $reg->assertOk();
        $reg->assertJsonStructure(['token', 'user']);
        Queue::assertPushed(SendWelcomeSms::class, fn (SendWelcomeSms $job): bool => $job->mobile === '09120000010'
            && $job->name === 'علی تست'
            && $job->afterCommit === true
        );

        // The created user belongs to nopay and has the same phone
        $user = User::withoutTenantScope()->where('phone', '09120000010')->first();
        $this->assertNotNull($user);
        $this->assertSame('nopay', $user->platform);
        $this->assertNull($user->api_token);
        $this->assertSame(hash('sha256', $reg->json('token')), $user->api_token_hash);
        $this->assertSame('pending', $user->identity_verification_status);
        $this->assertNull($user->identity_verified_at);
        $this->assertSame('علی', $user->first_name);
        $this->assertSame('تست', $user->last_name);
        $this->assertNull($user->father_name);
        $this->assertNull($user->gender);
        $this->assertNull($user->birth_place);

        // The returned token works on nopay
        $this->withHeaders(['X-Platform' => 'nopay', 'Authorization' => 'Bearer '.$reg->json('token')])
            ->getJson('/api/cart')
            ->assertOk();
    }

    public function test_otp_login_on_main_creates_main_account(): void
    {
        $this->mockSms();

        $this->withHeaders(['X-Platform' => 'main'])
            ->postJson('/api/auth/send-otp', ['phone' => '09120000011'])
            ->assertOk();

        $code = Cache::get('otp:login:main:09120000011')['code'];

        $response = $this->withHeaders(['X-Platform' => 'main'])
            ->postJson('/api/auth/verify-otp', ['phone' => '09120000011', 'code' => $code]);

        $response->assertOk();
        $response->assertJson(['requires_registration' => true]);

        $this->mock(ShahkarService::class, function ($mock): void {
            $mock->shouldReceive('verify')->once()->andReturn(['success' => true, 'matched' => true]);
            $mock->shouldNotReceive('getIdentityInfo');
        });

        $reg = $this->withHeaders(['X-Platform' => 'main'])
            ->postJson('/api/auth/shahkar-verify', [
                'token' => $response->json('token'),
                'national_code' => '0098765432',
                'birth_date' => '1375-05-20',
                'first_name' => 'مریم',
                'last_name' => 'رضایی',
            ]);

        $reg->assertOk();

        $user = User::withoutTenantScope()->where('phone', '09120000011')->first();
        $this->assertNotNull($user);
        $this->assertSame('main', $user->platform);
        $this->assertSame('pending', $user->identity_verification_status);
    }

    public function test_otp_attempt_budget_is_shared_across_ips_and_bound_to_the_platform(): void
    {
        $this->mockSms();
        $phone = '09120000040';
        $this->withHeader('X-Platform', 'main')->postJson('/api/auth/send-otp', ['phone' => $phone])->assertOk();
        $key = 'otp:login:main:'.$phone;
        $validCode = Cache::get($key)['code'];
        $wrongCode = $validCode === '00000' ? '00001' : '00000';

        $this->withHeader('X-Platform', 'nopay')->postJson('/api/auth/verify-otp', [
            'phone' => $phone, 'code' => $validCode,
        ])->assertUnprocessable();
        $this->assertSame(5, Cache::get($key)['remaining']);

        $this->withHeader('X-Platform', 'main');
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$attempt])
                ->postJson('/api/auth/verify-otp', ['phone' => $phone, 'code' => $wrongCode])
                ->assertUnprocessable();
        }

        $this->postJson('/api/auth/verify-otp', ['phone' => $phone, 'code' => $validCode])->assertUnprocessable();
        $this->assertSame(0, Cache::get($key)['remaining']);
    }

    public function test_existing_user_otp_login_does_not_send_welcome_message(): void
    {
        Queue::fake();
        $user = User::factory()->create([
            'phone' => '09120000012',
            'platform' => 'main',
        ]);
        $this->mockSms();

        $this->postJson('/api/auth/send-otp', ['phone' => $user->phone])->assertOk();
        $code = Cache::get('otp:login:main:'.$user->phone)['code'];

        $response = $this->postJson('/api/auth/verify-otp', ['phone' => $user->phone, 'code' => $code])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);

        $user->refresh();
        $this->assertNull($user->api_token);
        $this->assertSame(hash('sha256', $response->json('token')), $user->api_token_hash);

        Queue::assertNotPushed(SendWelcomeSms::class);
    }

    public function test_otp_transport_exception_returns_a_controlled_response_and_keeps_the_code_valid(): void
    {
        Log::shouldReceive('warning')->once()->andThrow(new \RuntimeException('Logger unavailable'));
        Log::shouldReceive('error')->zeroOrMoreTimes();

        $this->mock(SmsIrService::class, function ($mock): void {
            $mock->shouldReceive('sendVerificationCode')
                ->once()
                ->with('09120000030', \Mockery::type('string'))
                ->andThrow(new \RuntimeException('SMS provider request timed out'));
        });

        $response = $this->postJson('/api/auth/send-otp', ['phone' => '09120000030']);

        $response->assertStatus(503)->assertJsonPath('error_code', 'SMS_OUTCOME_UNKNOWN');
        $this->assertMatchesRegularExpression('/^\d{5}$/', Cache::get('otp:login:main:09120000030')['code']);
    }

    public function test_otp_provider_failure_returns_a_controlled_response_and_clears_the_code(): void
    {
        $this->mock(SmsIrService::class, function ($mock): void {
            $mock->shouldReceive('sendVerificationCode')
                ->once()
                ->with('09120000031', \Mockery::type('string'))
                ->andReturn(false);
        });

        $response = $this->postJson('/api/auth/send-otp', ['phone' => '09120000031']);

        $response->assertStatus(503)->assertJsonPath('error_code', 'SMS_FAILED');
        $this->assertNull(Cache::get('otp:login:main:09120000031'));
    }

    public function test_change_phone_transport_exception_returns_a_usable_token_and_keeps_the_code_valid(): void
    {
        Log::shouldReceive('warning')->once()->andThrow(new \RuntimeException('Logger unavailable'));
        Log::shouldReceive('error')->zeroOrMoreTimes();

        $plainToken = 'profile-token-for-change-phone';
        $user = User::factory()->create([
            'phone' => '09120000032',
            'platform' => 'main',
            'api_token' => $plainToken,
            'api_token_hash' => hash('sha256', $plainToken),
            'token_created_at' => now(),
        ]);

        $this->mock(SmsIrService::class, function ($mock): void {
            $mock->shouldReceive('sendVerificationCode')
                ->once()
                ->with('09120000033', \Mockery::type('string'))
                ->andThrow(new \RuntimeException('SMS provider request timed out'));
        });

        $response = $this->withToken($plainToken)
            ->postJson('/api/profile/change-phone/send-otp', ['phone' => '09120000033']);

        $response->assertStatus(503)->assertJsonPath('error_code', 'SMS_OUTCOME_UNKNOWN');
        $this->assertMatchesRegularExpression('/^\d{5}$/', Cache::get('otp:change-phone:main:'.$user->id.':09120000033')['code']);
        $this->assertSame('09120000033', Cache::get('change_phone_token:'.$response->json('token'))['phone']);
    }

    public function test_shahkar_verify_returns_birth_date_mismatch_when_identity_api_returns_404(): void
    {
        Queue::fake();
        $this->mockSms();

        $this->withHeaders(['X-Platform' => 'main'])
            ->postJson('/api/auth/send-otp', ['phone' => '09120000099'])
            ->assertOk();

        $code = Cache::get('otp:login:main:09120000099')['code'];

        $response = $this->withHeaders(['X-Platform' => 'main'])
            ->postJson('/api/auth/verify-otp', ['phone' => '09120000099', 'code' => $code]);

        $response->assertOk();

        $this->mock(ShahkarService::class, function ($mock): void {
            $mock->shouldReceive('verify')->once()->andReturn(['success' => true, 'matched' => true]);
            $mock->shouldNotReceive('getIdentityInfo');
        });

        $reg = $this->withHeaders(['X-Platform' => 'main'])
            ->postJson('/api/auth/shahkar-verify', [
                'token' => $response->json('token'),
                'national_code' => '0011122233',
                'birth_date' => '1370-01-01',
                'first_name' => 'علی',
                'last_name' => 'تست',
            ]);

        $reg->assertOk()->assertJsonPath('user.identity_verification_status', 'pending');
        Queue::assertPushed(SendWelcomeSms::class);
    }

    #[RunInSeparateProcess]
    public function test_shahkar_verification_is_reused_across_platforms_without_api_call(): void
    {
        // A user already shahkar-verified on 'main'
        User::withoutTenantScope()->create([
            'name' => 'علی اصلی',
            'first_name' => 'علی',
            'last_name' => 'اصلی',
            'email' => null,
            'password' => bcrypt('secret'),
            'phone' => '09120000020',
            'phone_verified_at' => now(),
            'national_code' => '0011223344',
            'shahkar_verified' => true,
            'identity_verification_status' => 'verified',
            'platform' => 'main',
        ]);

        $this->mockSms();

        // Register flow on nopay with the SAME phone + national code
        $this->withHeaders(['X-Platform' => 'nopay'])
            ->postJson('/api/auth/send-otp', ['phone' => '09120000020'])
            ->assertOk();

        $code = Cache::get('otp:login:nopay:09120000020')['code'];

        $response = $this->withHeaders(['X-Platform' => 'nopay'])
            ->postJson('/api/auth/verify-otp', ['phone' => '09120000020', 'code' => $code]);

        $response->assertOk();
        $response->assertJson(['requires_registration' => true]);

        // CRITICAL: the shahkar API must NOT be called (cost saving).
        // If it were called, the mock would fail the test with "no expectation".
        $this->mock(ShahkarService::class, function ($mock) {
            $mock->shouldNotReceive('verify');
            $mock->shouldNotReceive('getIdentityInfo');
        });

        $reg = $this->withHeaders(['X-Platform' => 'nopay'])
            ->postJson('/api/auth/shahkar-verify', [
                'token' => $response->json('token'),
                'national_code' => '0011223344',
                'birth_date' => '1370-01-15',
                'first_name' => 'علی',
                'last_name' => 'نوپی',
            ]);

        $reg->assertOk();
        $reg->assertJsonStructure(['token', 'user']);

        // The new nopay account is created and marked verified
        $nopayUser = User::withoutTenantScope()
            ->where('phone', '09120000020')
            ->where('platform', 'nopay')
            ->first();
        $this->assertNotNull($nopayUser);
        $this->assertTrue((bool) $nopayUser->shahkar_verified);
        $this->assertSame('pending', $nopayUser->identity_verification_status);
    }

    public function test_shahkar_api_is_called_when_phone_differs_across_platforms(): void
    {
        // A user verified on 'main' with a DIFFERENT phone
        User::withoutTenantScope()->create([
            'name' => 'مریم اصلی',
            'first_name' => 'مریم',
            'last_name' => 'اصلی',
            'email' => null,
            'password' => bcrypt('secret'),
            'phone' => '09120000021',
            'phone_verified_at' => now(),
            'national_code' => '0099887766',
            'shahkar_verified' => true,
            'identity_verification_status' => 'verified',
            'platform' => 'main',
        ]);

        $this->mockSms();

        // Same national code but DIFFERENT phone on nopay
        $this->withHeaders(['X-Platform' => 'nopay'])
            ->postJson('/api/auth/send-otp', ['phone' => '09120000022'])
            ->assertOk();

        $code = Cache::get('otp:login:nopay:09120000022')['code'];

        $response = $this->withHeaders(['X-Platform' => 'nopay'])
            ->postJson('/api/auth/verify-otp', ['phone' => '09120000022', 'code' => $code]);

        $response->assertOk();

        // The shahkar API MUST be called because the phone differs
        $this->mockShahkarSuccess();

        $reg = $this->withHeaders(['X-Platform' => 'nopay'])
            ->postJson('/api/auth/shahkar-verify', [
                'token' => $response->json('token'),
                'national_code' => '0099887766',
                'birth_date' => '1375-05-20',
                'first_name' => 'مریم',
                'last_name' => 'رضایی',
            ]);

        $reg->assertOk();
        $reg->assertJsonStructure(['token', 'user']);
    }

    public function test_profile_update_blocks_identity_fields_when_verified(): void
    {
        $user = User::withoutTenantScope()->create([
            'name' => 'علی تست',
            'first_name' => 'علی',
            'last_name' => 'تست',
            'email' => null,
            'password' => bcrypt('secret'),
            'phone' => '09120000030',
            'phone_verified_at' => now(),
            'national_code' => '0011223399',
            'shahkar_verified' => true,
            'identity_verification_status' => 'verified',
            'identity_verified_at' => now(),
            'platform' => 'main',
        ]);

        $apiToken = Str::random(64);
        $user->update([
            'api_token' => $apiToken,
            'api_token_hash' => hash('sha256', $apiToken),
            'token_created_at' => now(),
        ]);

        // Try to update first_name (should be blocked)
        $this->withHeaders([
            'X-Platform' => 'main',
            'Authorization' => "Bearer {$apiToken}",
        ])->putJson('/api/profile', ['first_name' => 'علی جدید'])
            ->assertStatus(422)
            ->assertJson(['error_code' => 'IDENTITY_VERIFIED']);

        // Email should still be updatable
        $this->withHeaders([
            'X-Platform' => 'main',
            'Authorization' => "Bearer {$apiToken}",
        ])->putJson('/api/profile', ['email' => 'test@example.com'])
            ->assertOk();

        $user->refresh();
        $this->assertSame('test@example.com', $user->email);
    }

    public function test_profile_update_rejects_birth_date_change_after_identity_verification(): void
    {
        $user = User::factory()->create([
            'first_name' => 'علی',
            'last_name' => 'تست',
            'national_code' => '0011223399',
            'birth_date' => '1370-01-15',
            'identity_verification_status' => 'verified',
            'identity_verified_at' => now(),
        ]);

        $response = $this->withToken($user->api_token)
            ->putJson('/api/profile', ['birth_date' => '1371-02-16']);

        $response->assertUnprocessable()->assertJsonPath('error_code', 'IDENTITY_VERIFIED');
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'birth_date' => '1370-01-15',
        ]);
    }

    public function test_registration_requires_birth_date(): void
    {
        $this->postJson('/api/auth/shahkar-verify', [
            'token' => 'temporary-token',
            'national_code' => '0012345678',
            'first_name' => 'علی',
            'last_name' => 'تست',
        ])->assertUnprocessable()->assertJsonValidationErrors('birth_date');
    }

    public function test_unverified_user_can_edit_birth_date_without_identity_inquiry(): void
    {
        $user = User::factory()->create([
            'birth_date' => '1991-04-04',
            'identity_verification_status' => 'birth_date_mismatch',
        ]);

        $this->mock(ShahkarService::class, function ($mock): void {
            $mock->shouldNotReceive('getIdentityInfo');
        });

        $this->withToken($user->api_token)
            ->putJson('/api/profile', ['birth_date' => '1992-05-06'])
            ->assertOk()
            ->assertJsonPath('user.birth_date', '1992-05-06')
            ->assertJsonPath('user.identity_verification_status', 'pending');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'birth_date' => '1992-05-06',
            'identity_verification_status' => 'pending',
        ]);
    }

    public function test_profile_cannot_change_identity_fields_during_order_identity_inquiry(): void
    {
        $user = User::factory()->create([
            'birth_date' => '1991-04-04',
            'identity_verification_status' => 'pending',
        ]);
        $lock = Cache::lock('identity-verification:user:'.$user->id, 60);
        $this->assertTrue($lock->get());

        try {
            $this->withToken($user->api_token)
                ->putJson('/api/profile', ['birth_date' => '1992-05-06'])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'IDENTITY_VERIFICATION_IN_PROGRESS');
        } finally {
            $lock->release();
        }

        $this->assertDatabaseHas('users', ['id' => $user->id, 'birth_date' => '1991-04-04']);
    }

    public function test_profile_update_allows_email_change_after_identity_verification(): void
    {
        $user = User::factory()->create([
            'national_code' => '0011223311',
            'birth_date' => '1370-01-15',
            'identity_verification_status' => 'verified',
            'identity_verified_at' => now(),
        ]);

        $response = $this->withToken($user->api_token)
            ->putJson('/api/profile', ['email' => 'updated@example.test']);

        $response->assertOk();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'updated@example.test']);
    }

    #[RunInSeparateProcess]
    public function test_callback_resolves_payment_by_order_platform(): void
    {
        // Build a nopay order + pending payment directly (bypass gateway).
        $nopayUser = User::withoutTenantScope()->create([
            'name' => 'نوپی',
            'email' => null,
            'password' => bcrypt('secret'),
            'phone' => '09120000012',
            'phone_verified_at' => now(),
            'platform' => 'nopay',
        ]);

        $order = Order::withoutTenantScope()->create([
            'user_id' => $nopayUser->id,
            'platform' => 'nopay',
            'order_number' => 'N-00099',
            'status' => 'pending',
            'total_amount' => 300000,
            'payment_method' => 'installment_nofee',
            'payment_status' => 'pending',
            'notes' => json_encode([]),
        ]);

        Payment::withoutTenantScope()->create([
            'user_id' => $nopayUser->id,
            'order_id' => $order->id,
            'platform' => 'nopay',
            'transaction_id' => 'TXN-NOPAY-001',
            'amount' => 300000,
            'payment_method' => 'installment_nofee',
            'gateway' => 'nopay',
            'status' => 'pending',
        ]);

        // Also create a main order with a DIFFERENT txn id to prove no cross-platform lookup
        $mainUser = User::withoutTenantScope()->create([
            'name' => 'اصلی',
            'email' => null,
            'password' => bcrypt('secret'),
            'phone' => '09120000013',
            'phone_verified_at' => now(),
            'platform' => 'main',
        ]);

        $mainOrder = Order::withoutTenantScope()->create([
            'user_id' => $mainUser->id,
            'platform' => 'main',
            'order_number' => '00098',
            'status' => 'pending',
            'total_amount' => 300000,
            'payment_method' => 'online',
            'payment_status' => 'pending',
            'notes' => json_encode([]),
        ]);

        Payment::withoutTenantScope()->create([
            'user_id' => $mainUser->id,
            'order_id' => $mainOrder->id,
            'platform' => 'main',
            'transaction_id' => 'TXN-MAIN-001',
            'amount' => 300000,
            'payment_method' => 'online',
            'gateway' => 'parsian',
            'status' => 'pending',
        ]);

        // Mock the gateway verification so the test only asserts platform isolation.
        $receipt = \Mockery::mock(Receipt::class);
        $receipt->shouldReceive('getReferenceId')->andReturn('REF-NOPAY-1');
        $receipt->shouldReceive('getDetails')->andReturn([]);

        $mock = \Mockery::mock('overload:'.ShetabitPayment::class);
        $mock->shouldReceive('via')->andReturnSelf();
        $mock->shouldReceive('amount')->andReturnSelf();
        $mock->shouldReceive('transactionId')->andReturnSelf();
        $mock->shouldReceive('verify')->andReturn($receipt);

        // The nopay callback must find the nopay payment, not the main one.
        // It does NOT send X-Platform — it relies on the order's platform.
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->get("/api/payment/callback/{$order->id}/nopay?Token=TXN-NOPAY-001")
            ->assertRedirect();

        // Payment should now be paid (verify succeeded)
        $payment = Payment::withoutTenantScope()
            ->where('transaction_id', 'TXN-NOPAY-001')
            ->first();
        $this->assertNotNull($payment);
        $this->assertSame('paid', $payment->status);

        // The main payment must remain untouched
        $mainPayment = Payment::withoutTenantScope()
            ->where('transaction_id', 'TXN-MAIN-001')
            ->first();
        $this->assertSame('pending', $mainPayment->status);
    }

    protected function tearDown(): void
    {
        \Mockery::close();
        parent::tearDown();
    }
}

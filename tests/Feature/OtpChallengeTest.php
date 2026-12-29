<?php

namespace Tests\Feature;

use App\Support\OtpChallenge;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class OtpChallengeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
    }

    public function test_incorrect_code_with_unreadable_legacy_expiry_is_rejected(): void
    {
        $expiry = unserialize('O:7:"Unknown":0:{}', ['allowed_classes' => false]);
        Cache::put('otp:test', [
            'code' => '12345',
            'remaining' => 5,
            'expires_at' => $expiry,
        ], 120);

        $this->assertFalse(OtpChallenge::consume('otp:test', '00000'));
        $this->assertSame(0, OtpChallenge::remainingSeconds('otp:test'));
    }

    public function test_incorrect_code_preserves_readable_legacy_expiry(): void
    {
        $this->travelTo(now()->startOfSecond());
        Cache::put('otp:test', [
            'code' => '12345',
            'remaining' => 5,
            'expires_at' => now()->addSeconds(60),
        ], 60);

        $this->assertFalse(OtpChallenge::consume('otp:test', '00000'));
        $this->assertSame(4, Cache::get('otp:test')['remaining']);
        $this->assertSame(60, OtpChallenge::remainingSeconds('otp:test'));
        $this->assertTrue(OtpChallenge::consume('otp:test', '12345'));
    }
}

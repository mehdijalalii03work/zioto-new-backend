<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

class OtpChallenge
{
    private const LIFETIME_SECONDS = 180;

    private const MAX_ATTEMPTS = 5;

    public static function issue(string $key): ?string
    {
        $code = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);

        return Cache::lock($key.':lock', 10)->get(function () use ($key, $code): ?string {
            $expiresAt = now()->addSeconds(self::LIFETIME_SECONDS);

            return Cache::add($key, ['code' => $code, 'remaining' => self::MAX_ATTEMPTS, 'expires_at' => $expiresAt], $expiresAt)
                ? $code
                : null;
        }) ?: null;
    }

    public static function consume(string $key, string $code): bool
    {
        return Cache::lock($key.':lock', 10)->get(function () use ($key, $code): bool {
            $challenge = Cache::get($key);
            if (! is_array($challenge) || $challenge['remaining'] <= 0) {
                return false;
            }

            if (hash_equals($challenge['code'], $code)) {
                Cache::forget($key);

                return true;
            }

            $challenge['remaining']--;
            Cache::put($key, $challenge, $challenge['expires_at']);

            return false;
        }) === true;
    }

    public static function discard(string $key, string $code): void
    {
        Cache::lock($key.':lock', 10)->get(function () use ($key, $code): void {
            if ((Cache::get($key)['code'] ?? null) === $code) {
                Cache::forget($key);
            }
        });
    }
}

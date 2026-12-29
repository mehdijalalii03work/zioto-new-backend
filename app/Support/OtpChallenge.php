<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

class OtpChallenge
{
    public const LIFETIME_SECONDS = 120;

    private const MAX_ATTEMPTS = 5;

    public static function issue(string $key, string $channel = 'sms'): ?string
    {
        $code = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);

        return Cache::lock($key.':lock', 10)->get(function () use ($key, $code, $channel): ?string {
            $expiresAt = now()->timestamp + self::LIFETIME_SECONDS;

            return Cache::add($key, ['code' => $code, 'remaining' => self::MAX_ATTEMPTS, 'expires_at' => $expiresAt, 'channel' => $channel, 'switched' => false], self::LIFETIME_SECONDS)
                ? $code
                : null;
        }) ?: null;
    }

    public static function switchChannel(string $key, string $channel): ?string
    {
        return Cache::lock($key.':lock', 10)->get(function () use ($key, $channel): ?string {
            $challenge = Cache::get($key);
            if (! is_array($challenge) || self::expiryTimestamp($challenge) <= now()->timestamp
                || ($challenge['channel'] ?? 'sms') === $channel
                || $challenge['remaining'] <= 0) {
                return null;
            }

            $challenge['channel'] = $channel;
            if (! ($challenge['switched'] ?? false)) {
                $challenge['switched'] = true;
                $challenge['expires_at'] = now()->timestamp + self::LIFETIME_SECONDS;
            }
            Cache::put($key, $challenge, max(1, self::expiryTimestamp($challenge) - now()->timestamp));

            return $challenge['code'];
        });
    }

    public static function restoreChannel(string $key, string $code, string $channel): void
    {
        Cache::lock($key.':lock', 10)->get(function () use ($key, $code, $channel): void {
            $challenge = Cache::get($key);
            if (! is_array($challenge) || $challenge['code'] !== $code || $challenge['channel'] !== $channel) {
                return;
            }

            $challenge['channel'] = $channel === 'sms' ? 'bale' : 'sms';
            Cache::put($key, $challenge, max(1, self::expiryTimestamp($challenge) - now()->timestamp));
        });
    }

    private static function expiryTimestamp(array $challenge): int
    {
        $expiry = $challenge['expires_at'] ?? null;

        if (is_int($expiry)) {
            return $expiry;
        }

        // Older cache entries may contain a serialized Carbon object.
        return $expiry instanceof \DateTimeInterface ? $expiry->getTimestamp() : 0;
    }

    public static function remainingSeconds(string $key): int
    {
        $challenge = Cache::get($key);

        return is_array($challenge)
            ? max(0, self::expiryTimestamp($challenge) - now()->timestamp)
            : 0;
    }

    public static function consume(string $key, string $code): bool
    {
        return Cache::lock($key.':lock', 10)->get(function () use ($key, $code): bool {
            $challenge = Cache::get($key);
            if (! is_array($challenge) || self::expiryTimestamp($challenge) <= now()->timestamp || $challenge['remaining'] <= 0) {
                return false;
            }

            if (hash_equals($challenge['code'], $code)) {
                Cache::forget($key);

                return true;
            }

            $challenge['remaining']--;
            Cache::put($key, $challenge, max(1, self::expiryTimestamp($challenge) - now()->timestamp));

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

<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PaymentLinkLog
{
    /** @param array<string, mixed> $context */
    public static function write(string $event, ?int $id, array $context = [], string $level = 'info'): void
    {
        try {
            Log::channel('payment_links')->log($level, $event, ['payment_link_id' => $id] + $context);
        } catch (Throwable) {
            // A log failure must never trigger another payment or SMS request.
        }
    }

    public static function response(string $event, ?int $id, Response $response, bool $ok, string $field): void
    {
        self::write($event, $id, [
            'http_status' => $response->status(),
            'provider_code' => self::code($response->json($field)),
            'duration_ms' => round(($response->handlerStats()['total_time'] ?? 0) * 1000),
            'valid_json' => is_array($response->json()),
            'provider_message' => ! $ok && str_starts_with($event, 'sadad.')
                ? self::providerMessage($response->json('Message'))
                : null,
        ], $ok ? 'info' : 'warning');
    }

    private static function providerMessage(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $message = strip_tags($value);
        $message = preg_replace('~https?://\S+|[A-Za-z0-9_+/=-]{12,}|[\p{N}]{5,}~u', '[redacted]', $message) ?? '';

        return mb_substr(trim(preg_replace('/[\p{C}\s]+/u', ' ', $message) ?? ''), 0, 300);
    }

    public static function code(mixed $value): ?string
    {
        return (is_string($value) || is_int($value)) && preg_match('/^[A-Za-z0-9_-]{1,24}$/D', (string) $value) ? (string) $value : null;
    }
}

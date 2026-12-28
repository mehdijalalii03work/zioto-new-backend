<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class MessageDeliveryService
{
    public function __construct(private readonly BaleService $bale) {}

    /** @return 'accepted'|'not_registered'|'unknown'|'failed' */
    public function sendOtp(string $phone, string $code, string $channel, string $requestId): string
    {
        if ($channel === 'bale') {
            return $this->bale->send($phone, ['otp_message' => ['otp' => $code]], $requestId);
        }

        return app(SmsIrService::class)->sendVerificationCode($phone, $code) ? 'accepted' : 'failed';
    }

    public function channelForPhone(string $phone): string
    {
        $channels = User::withoutTenantScope()->where('phone', $phone)
            ->pluck('service_message_channel')->unique()->values();

        return $channels->count() === 1 && $channels->first() === 'bale' ? 'bale' : 'sms';
    }

    /**
     * Deliver a service message under a stable event identifier.
     *
     * @param  Closure(): bool  $sendSms
     */
    public function sendService(string $phone, string $text, string $channel, string $eventId, Closure $sendSms): bool
    {
        $key = 'message-delivery:'.hash('sha256', $eventId);

        return Cache::lock($key.':lock', 45)->block(20, function () use ($key, $phone, $text, $channel, $sendSms): bool {
            $state = Cache::get($key, []);
            if (($state['accepted'] ?? false) === true) {
                return true;
            }

            $state['request_id'] ??= (string) Str::uuid();
            Cache::put($key, $state, 86400);

            if ($channel === 'bale' && $this->bale->serviceMessagesEnabled() && ! isset($state['fallback'])) {
                $result = $this->bale->send($phone, ['message' => ['text' => $text]], $state['request_id']);
                if ($result === 'accepted') {
                    $state['accepted'] = true;
                    Cache::put($key, $state, 86400);

                    return true;
                }
                // A definite configuration or input error should remain visible to the caller.
                if (! in_array($result, ['not_registered', 'unknown'], true)) {
                    return false;
                }
                $state['fallback'] = true;
                Cache::put($key, $state, 86400);
            }

            if (! $sendSms()) {
                return false;
            }
            $state['accepted'] = true;
            Cache::put($key, $state, 86400);

            return true;
        });
    }
}

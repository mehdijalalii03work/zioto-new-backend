<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class BaleService
{
    public function enabled(): bool
    {
        return (bool) config('sms.bale.enabled');
    }

    public function serviceMessagesEnabled(): bool
    {
        return $this->enabled() && (bool) config('sms.bale.service_messages_enabled');
    }

    /**
     * @param  array<string, mixed>  $message
     * @return 'accepted'|'not_registered'|'unknown'|'failed'
     */
    public function send(string $phone, array $message, string $requestId): string
    {
        if (! $this->enabled() || ! config('sms.bale.api_key') || ! config('sms.bale.bot_id')) {
            return 'failed';
        }

        $phone = preg_replace('/\D/', '', $phone);
        if (preg_match('/^09\d{9}$/', $phone)) {
            $phone = '98'.substr($phone, 1);
        }
        if (! preg_match('/^989\d{9}$/', $phone)) {
            return 'failed';
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $response = Http::connectTimeout(2)->timeout(5)->acceptJson()
                    ->withHeaders(['api-access-key' => config('sms.bale.api_key')])
                    ->post('https://safir.bale.ai/api/v3/send_message', [
                        'request_id' => $requestId,
                        'bot_id' => (int) config('sms.bale.bot_id'),
                        'phone_number' => $phone,
                        'message_data' => $message,
                    ]);
                $errors = $response->json('error_data');
                if ($response->successful() && is_string($response->json('message_id')) && empty($errors)) {
                    return 'accepted';
                }
                $code = $errors[0]['code'] ?? null;
                if ((int) $code === 17) {
                    return 'not_registered';
                }
                if ($code !== null && (int) $code !== 2 && (int) $code !== 3) {
                    return 'failed';
                }
                if (! $response->serverError() && $response->status() !== 429 && $code === null) {
                    return $response->successful() ? 'unknown' : 'failed';
                }
            } catch (ConnectionException) {
                // A timeout may occur after the provider accepted the request.
            }
            if ($attempt < 2) {
                usleep(200000 * ($attempt + 1));
            }
        }

        return 'unknown';
    }
}

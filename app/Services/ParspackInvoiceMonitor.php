<?php

namespace App\Services;

use App\Models\GmailConnection;
use App\Models\ParspackInvoice;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class ParspackInvoiceMonitor
{
    public function isConfigured(): bool
    {
        return filled(config('services.parspack_gmail.client_id'))
            && filled(config('services.parspack_gmail.client_secret'))
            && filled(config('services.parspack_gmail.sender'));
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.parspack_gmail.client_id'),
            'redirect_uri' => route('admin.parspack.gmail.callback'),
            'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/gmail.readonly',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);
    }

    public function connect(string $authorizationCode): GmailConnection
    {
        $token = Http::asForm()
            ->connectTimeout(5)
            ->timeout(15)
            ->post('https://oauth2.googleapis.com/token', [
                'code' => $authorizationCode,
                'client_id' => config('services.parspack_gmail.client_id'),
                'client_secret' => config('services.parspack_gmail.client_secret'),
                'redirect_uri' => route('admin.parspack.gmail.callback'),
                'grant_type' => 'authorization_code',
            ])
            ->throw()
            ->json();

        if (blank($token['refresh_token'] ?? null)) {
            throw new RuntimeException('Google did not return a refresh token. Revoke the existing grant and connect again.');
        }

        $profile = Http::withToken($token['access_token'])
            ->connectTimeout(5)
            ->timeout(15)
            ->get('https://gmail.googleapis.com/gmail/v1/users/me/profile')
            ->throw()
            ->json();

        $connection = GmailConnection::query()->first() ?? new GmailConnection;
        $connection->fill([
            'email' => $profile['emailAddress'] ?? null,
            'refresh_token' => $token['refresh_token'],
            'history_id' => $profile['historyId'] ?? null,
            'last_error' => null,
        ]);
        $connection->save();
        try {
            $this->renewWatch($connection);
        } catch (Throwable) {
            $connection->update(['last_error' => 'اعلان Push گوگل تنظیم نشد؛ همگام‌سازی زمان‌بندی‌شده فعال است.']);
        }

        return $connection;
    }

    public function renewWatch(?GmailConnection $connection = null): void
    {
        $connection ??= GmailConnection::query()->first();
        if (! $connection || blank(config('services.parspack_gmail.pubsub_topic'))) {
            return;
        }

        $accessToken = $this->refreshAccessToken($connection);
        $response = Http::withToken($accessToken)
            ->connectTimeout(5)
            ->timeout(15)
            ->post('https://gmail.googleapis.com/gmail/v1/users/me/watch', [
                'topicName' => config('services.parspack_gmail.pubsub_topic'),
            ])
            ->throw()
            ->json();

        $connection->update([
            'watch_expires_at' => isset($response['expiration'])
                ? now()->setTimestamp((int) floor(((int) $response['expiration']) / 1000))
                : null,
            'last_error' => null,
        ]);
    }

    public function sync(): int
    {
        $connection = GmailConnection::query()->first();
        if (! $connection) {
            return 0;
        }

        if (! $this->isConfigured()) {
            $connection->update(['last_error' => 'تنظیمات OAuth و آدرس فرستنده ایمیل کامل نیست.']);

            return 0;
        }

        try {
            $accessToken = $this->refreshAccessToken($connection);
            $history = $connection->last_synced_at && $connection->history_id
                ? $this->listHistory($accessToken, $connection->history_id)
                : null;
            $messages = $history['messages'] ?? $this->listMessages(
                $accessToken,
                'from:'.config('services.parspack_gmail.sender').($connection->last_synced_at
                    ? ' after:'.max(0, $connection->last_synced_at->subMinutes(10)->timestamp)
                    : ' newer_than:90d'),
            );
            $parsedMessages = [];
            foreach ($messages as $message) {
                $parsedMessages[] = $this->getMessage($accessToken, $message['id']);
            }
            usort($parsedMessages, fn (array $left, array $right): int => (int) ($left['internalDate'] ?? 0) <=> (int) ($right['internalDate'] ?? 0));

            $processed = 0;
            foreach ($parsedMessages as $message) {
                $invoice = $this->parseInvoice($message);
                if ($invoice === null) {
                    continue;
                }

                $record = ParspackInvoice::query()->firstOrNew(['invoice_number' => $invoice['invoice_number']]);
                if ($record->exists) {
                    $invoice['amount_toman'] ??= $record->amount_toman;
                    $invoice['service_name'] ??= $record->service_name;
                    $invoice['issued_at'] = $record->issued_at ?? $invoice['issued_at'];
                    if ($record->status === 'paid') {
                        $invoice['status'] = 'paid';
                        $invoice['paid_at'] = $record->paid_at;
                    }
                }
                $record->fill($invoice);
                $record->save();
                $processed++;
            }

            $latestHistoryId = $history['history_id'] ?? null;
            if ($connection->history_id === null || ($connection->last_synced_at && $history === null)) {
                $latestHistoryId = $this->getProfileHistoryId($accessToken);
            }
            $connection->update([
                'last_synced_at' => now(),
                'history_id' => $latestHistoryId ?? $connection->history_id,
                'last_error' => null,
            ]);

            return $processed;
        } catch (Throwable $exception) {
            $connection->update(['last_error' => 'همگام‌سازی ایمیل انجام نشد؛ اتصال Google را بررسی کنید.']);
            throw $exception;
        }
    }

    private function refreshAccessToken(GmailConnection $connection): string
    {
        $token = Http::asForm()
            ->connectTimeout(5)
            ->timeout(15)
            ->post('https://oauth2.googleapis.com/token', [
                'client_id' => config('services.parspack_gmail.client_id'),
                'client_secret' => config('services.parspack_gmail.client_secret'),
                'refresh_token' => $connection->refresh_token,
                'grant_type' => 'refresh_token',
            ])
            ->throw()
            ->json();

        if (blank($token['access_token'] ?? null)) {
            throw new RuntimeException('Google did not return an access token.');
        }

        return $token['access_token'];
    }

    /** @return list<array{id: string}> */
    private function listMessages(string $accessToken, string $query): array
    {
        $messages = [];
        $pageToken = null;

        do {
            $response = Http::withToken($accessToken)
                ->connectTimeout(5)
                ->timeout(15)
                ->get('https://gmail.googleapis.com/gmail/v1/users/me/messages', array_filter([
                    'q' => $query,
                    'maxResults' => 100,
                    'pageToken' => $pageToken,
                ]))
                ->throw()
                ->json();

            $messages = array_merge($messages, $response['messages'] ?? []);
            $pageToken = $response['nextPageToken'] ?? null;
        } while ($pageToken);

        return $messages;
    }

    /** @return array<string, mixed> */
    private function getMessage(string $accessToken, string $messageId): array
    {
        return Http::withToken($accessToken)
            ->connectTimeout(5)
            ->timeout(15)
            ->get("https://gmail.googleapis.com/gmail/v1/users/me/messages/{$messageId}", ['format' => 'full'])
            ->throw()
            ->json();
    }

    /** @return array{messages: list<array{id: string}>, history_id: ?string}|null */
    private function listHistory(string $accessToken, string $historyId): ?array
    {
        $messages = [];
        $pageToken = null;
        $latestHistoryId = null;

        do {
            $response = Http::withToken($accessToken)
                ->connectTimeout(5)
                ->timeout(15)
                ->get('https://gmail.googleapis.com/gmail/v1/users/me/history', array_filter([
                    'startHistoryId' => $historyId,
                    'historyTypes' => 'messageAdded',
                    'pageToken' => $pageToken,
                ]));

            if ($response->status() === 404) {
                return null;
            }
            $response->throw();
            $data = $response->json();
            $latestHistoryId = $data['historyId'] ?? $latestHistoryId;
            foreach ($data['history'] ?? [] as $record) {
                $messages = array_merge($messages, array_column($record['messagesAdded'] ?? [], 'message'));
            }
            $pageToken = $data['nextPageToken'] ?? null;
        } while ($pageToken);

        return ['messages' => collect($messages)->unique('id')->values()->all(), 'history_id' => $latestHistoryId];
    }

    private function getProfileHistoryId(string $accessToken): ?string
    {
        $response = Http::withToken($accessToken)
            ->connectTimeout(5)
            ->timeout(15)
            ->get('https://gmail.googleapis.com/gmail/v1/users/me/profile')
            ->throw()
            ->json();

        return $response['historyId'] ?? null;
    }

    /** @return array<string, mixed>|null */
    private function parseInvoice(array $message): ?array
    {
        $payload = $message['payload'] ?? [];
        $headers = collect($payload['headers'] ?? [])->mapWithKeys(
            fn (array $header): array => [mb_strtolower($header['name']) => $header['value'] ?? ''],
        );
        preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $headers['from'] ?? '', $senderMatch);
        if (mb_strtolower($senderMatch[0] ?? '') !== mb_strtolower((string) config('services.parspack_gmail.sender'))) {
            return null;
        }

        $text = $this->extractText($payload);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $text = strtr($text, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        if (! preg_match('/(?:فاکتور\s*شماره|شماره\s*فاکتور|invoice\s*(?:number|#)?)\s*[:#]?\s*(\d{5,})/iu', $text, $numberMatch)) {
            return null;
        }

        preg_match('/(?:کل|مبلغ\s*کل|جمع\s*کل)\s*[:：]?\s*(?:(?:T|تومان|ریال)\s*)?([\d,٬]+)\s*(?:T|تومان|ریال)?/iu', $text, $amountMatch);
        $isPaid = preg_match('/پرداخت\s*(?:شد|شده|گردید|موفق)|رسید\s*پرداخت|payment\s*(?:successful|received)/iu', ($headers['subject'] ?? '').' '.$text) === 1;
        $internalDate = isset($message['internalDate']) ? (int) $message['internalDate'] : null;

        preg_match('/((?:CDN|CloudHosting|Hosting)[^\r\n]{0,180})/iu', $text, $serviceMatch);

        return [
            'invoice_number' => $numberMatch[1],
            'gmail_message_id' => $message['id'],
            'subject' => $headers['subject'] ?? null,
            'service_name' => isset($serviceMatch[1]) ? trim($serviceMatch[1]) : null,
            'amount_toman' => isset($amountMatch[1]) ? (int) preg_replace('/\D/', '', $amountMatch[1]) : null,
            'status' => $isPaid ? 'paid' : 'unpaid',
            'issued_at' => $internalDate ? now()->setTimestamp((int) floor($internalDate / 1000)) : null,
            'paid_at' => $isPaid && $internalDate ? now()->setTimestamp((int) floor($internalDate / 1000)) : null,
        ];
    }

    private function extractText(array $part): string
    {
        $data = $part['body']['data'] ?? null;
        $text = is_string($data) ? base64_decode(strtr($data, '-_', '+/')) ?: '' : '';

        foreach ($part['parts'] ?? [] as $child) {
            $text .= ' '.$this->extractText($child);
        }

        return $text;
    }
}

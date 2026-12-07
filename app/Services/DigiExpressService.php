<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use UnexpectedValueException;

class DigiExpressService
{
    /** @return list<array<string, mixed>> */
    public function getCities(): array
    {
        $cities = $this->send('GET', '/api/cities')->json('data.cities');

        if (! is_array($cities)) {
            throw new RuntimeException('پاسخ فهرست شهرهای دیجی‌اکسپرس معتبر نیست.');
        }

        return $cities;
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function registerShipment(array $payload): array
    {
        return $this->send('POST', '/api/v2/shipments', $payload)->json() ?? [];
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function addParcel(string $shipmentId, array $payload): array
    {
        return $this->send('POST', '/api/v2/shipments/'.rawurlencode($shipmentId).'/parcels', $payload)->json() ?? [];
    }

    public function label(string $parcelIdOrCode): string
    {
        $response = $this->send(
            'GET',
            '/api/v2/parcels/'.rawurlencode($parcelIdOrCode).'/label',
            headers: ['Accept' => 'application/pdf'],
        );
        $contents = $response->body();

        if (str_starts_with($contents, '%PDF-')) {
            return $contents;
        }

        $error = $response->json('error');
        if (is_string($error) && str_contains($error, 'is not ready to get label yet')) {
            throw new UnexpectedValueException('لیبل این بسته هنوز آماده نیست. پس از مشخص‌شدن مسیر ارسال، دوباره تلاش کنید.');
        }

        throw new UnexpectedValueException('دیجی‌اکسپرس فایل PDF لیبل را برنگرداند.');
    }

    /** @return array<string, mixed> */
    public function cancelShipment(string $shipmentIdOrReference): array
    {
        return $this->send('PUT', '/api/v2/shipments/'.rawurlencode($shipmentIdOrReference).'/status/cancel')->json() ?? [];
    }

    /** @param list<string> $shipmentIdsOrReferences
     * @return array<string, mixed>
     */
    public function webhookFeed(array $shipmentIdsOrReferences): array
    {
        return $this->send('POST', '/api/v2/shipments/webhook-feed-request', [
            'shipment_ids_or_shipment_consignor_reference_ids' => $shipmentIdsOrReferences,
        ])->json() ?? [];
    }

    private function send(string $method, string $path, array $payload = [], array $headers = [], bool $retryAfterUnauthorized = true): Response
    {
        $url = $this->baseUrl().'/'.ltrim($path, '/');
        $requestHeaders = $headers + ['Authorization' => $this->accessToken()];
        $logger = Log::channel('digiexpress');
        $logger->info('DigiExpress outbound request', [
            'method' => strtoupper($method),
            'url' => $url,
            'headers' => $requestHeaders,
            'payload' => $payload,
            'curl' => $this->curlCommand($method, $url, $requestHeaders, $payload),
            'attempt' => $retryAfterUnauthorized ? 1 : 2,
        ]);

        try {
            $response = $this->request($method, $url, $requestHeaders, $payload);
        } catch (ConnectionException $exception) {
            $logger->error('DigiExpress request connection failed', [
                'curl' => $this->curlCommand($method, $url, $requestHeaders, $payload),
                'exception' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $this->logResponse($method, $url, $response);

        if ($response->unauthorized() && $retryAfterUnauthorized) {
            Cache::forget($this->tokenCacheKey());

            return $this->send($method, $path, $payload, $headers, retryAfterUnauthorized: false);
        }

        if ($response->failed()) {
            $logger->error('DigiExpress request failed', [
                'curl' => $this->curlCommand($method, $url, $requestHeaders, $payload),
                'response_status' => $response->status(),
                'response_body' => $response->body(),
            ]);
        }

        return $response->throw();
    }

    /** @param array<string, string> $headers
     * @param  array<string, mixed>  $payload
     */
    private function curlCommand(string $method, string $url, array $headers, array $payload): string
    {
        $command = ['curl', '--location', '--request', strtoupper($method), '--url', $url];

        foreach ($headers as $name => $value) {
            $command[] = '--header';
            $command[] = $name.': '.$value;
        }

        if (! array_key_exists('Content-Type', $headers) && (strtoupper($method) !== 'GET' || $payload !== [])) {
            $command[] = '--header';
            $command[] = 'Content-Type: application/json';
        }

        if ($payload !== []) {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $command[] = '--data-raw';
            $command[] = $body;
        }

        return implode(' ', array_map('escapeshellarg', $command));
    }

    private function logResponse(string $method, string $url, Response $response): void
    {
        $body = $response->body();
        $contentType = strtolower((string) $response->header('Content-Type'));
        $bodyForLog = str_contains($contentType, 'application/pdf') || ! mb_check_encoding($body, 'UTF-8')
            ? 'base64:'.base64_encode($body)
            : $body;

        Log::channel('digiexpress')->info('DigiExpress inbound response', [
            'method' => strtoupper($method),
            'url' => $url,
            'status' => $response->status(),
            'headers' => $response->headers(),
            'body' => $bodyForLog,
        ]);
    }

    private function request(string $method, string $url, array $headers, array $payload): Response
    {
        $request = Http::connectTimeout(5)->timeout(25)->withHeaders($headers);

        return $method === 'GET'
            ? $request->get($url, $payload)
            : $request->{$method}($url, $payload);
    }

    private function accessToken(): string
    {
        return Cache::remember($this->tokenCacheKey(), now()->addMinutes(50), function (): string {
            $username = (string) config('services.digiexpress.username');
            $password = (string) config('services.digiexpress.password');

            if ($username === '' || $password === '') {
                throw new RuntimeException('اعتبارنامه دیجی‌اکسپرس در تنظیمات سرور کامل نیست.');
            }

            $url = $this->baseUrl().'/api/customers/auth/login';
            $payload = [
                'username' => $username,
                'password' => $password,
            ];
            $logger = Log::channel('digiexpress');
            $logger->info('DigiExpress outbound authentication request', [
                'method' => 'POST',
                'url' => $url,
                'payload' => $payload,
                'curl' => $this->curlCommand('POST', $url, [], $payload),
            ]);

            try {
                $response = Http::connectTimeout(5)->timeout(25)->post($url, $payload);
            } catch (ConnectionException $exception) {
                $logger->error('DigiExpress authentication connection failed', [
                    'curl' => $this->curlCommand('POST', $url, [], $payload),
                    'exception' => $exception->getMessage(),
                ]);

                throw $exception;
            }

            $this->logResponse('POST', $url, $response);
            $response->throw();

            $token = $response->json('data.access_token');

            if (! is_string($token) || $token === '') {
                throw new RuntimeException('دیجی‌اکسپرس توکن دسترسی معتبری برنگرداند.');
            }

            return $token;
        });
    }

    private function tokenCacheKey(): string
    {
        return 'digiexpress:access_token:'.sha1($this->baseUrl());
    }

    private function baseUrl(): string
    {
        $baseUrl = trim((string) config('services.digiexpress.base_url'));

        if ($baseUrl === '') {
            throw new RuntimeException('آدرس پایه دیجی‌اکسپرس در تنظیمات سرور تعیین نشده است.');
        }

        return rtrim($baseUrl, '/');
    }
}

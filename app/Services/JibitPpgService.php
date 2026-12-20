<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class JibitPpgService
{
    private const BASE_URL = 'https://napi.jibit.ir/ppg';

    private ?string $apiKey;

    private ?string $secretKey;

    private ?string $failureReason = null;

    public function __construct()
    {
        $this->apiKey = config('services.jibit_ppg.api_key');
        $this->secretKey = config('services.jibit_ppg.secret_key');
    }

    /**
     * @return array{amount: int, currency: string}|null
     */
    public function getWalletBalance(): ?array
    {
        if (blank($this->apiKey) || blank($this->secretKey)) {
            $this->failureReason = 'کلیدهای PPG جی‌بیت در تنظیمات محیطی پروژه پیدا نشدند.';

            return null;
        }

        try {
            $tokenResponse = Http::connectTimeout(10)
                ->timeout(15)
                ->acceptJson()
                ->post(self::BASE_URL.'/v3/tokens', [
                    'apiKey' => $this->apiKey,
                    'secretKey' => $this->secretKey,
                ]);

            $accessToken = $tokenResponse->json('accessToken');

            if (! $tokenResponse->successful() || ! is_string($accessToken) || blank($accessToken)) {
                $this->failureReason = 'درخواست توکن API درگاه جی‌بیت رد شد (HTTP '.$tokenResponse->status().').';

                return null;
            }

            $balanceResponse = Http::connectTimeout(10)
                ->timeout(15)
                ->acceptJson()
                ->withToken($accessToken)
                ->get(self::BASE_URL.'/v3/balances');

            if (! $balanceResponse->successful()) {
                $this->failureReason = 'دریافت موجودی از API درگاه جی‌بیت ناموفق بود (HTTP '.$balanceResponse->status().').';

                return null;
            }

            $balances = $balanceResponse->json('balances');
            $wallet = collect(is_array($balances) ? $balances : [])
                ->first(fn (array $balance): bool => ($balance['balanceType'] ?? null) === 'WLT');

            if (! is_array($wallet) || ! is_numeric($wallet['amount'] ?? null) || blank($wallet['currency'] ?? null)) {
                $this->failureReason = 'موجودی کیف پول اصلی در پاسخ جی‌بیت پیدا نشد.';

                return null;
            }

            return [
                'amount' => (int) $wallet['amount'],
                'currency' => (string) $wallet['currency'],
            ];
        } catch (ConnectionException $exception) {
            $this->failureReason = 'اتصال به API جی‌بیت برقرار نشد؛ دسترسی شبکه و IP سرور را بررسی کنید.';
            Log::warning('Jibit wallet balance request failed', ['exception' => $exception->getMessage()]);

            return null;
        } catch (Throwable $exception) {
            $this->failureReason = 'دریافت موجودی از جی‌بیت با خطا مواجه شد.';
            Log::warning('Jibit wallet balance request failed', ['exception' => $exception->getMessage()]);

            return null;
        }
    }

    public function getFailureReason(): ?string
    {
        return $this->failureReason;
    }
}

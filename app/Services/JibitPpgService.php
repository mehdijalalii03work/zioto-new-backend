<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class JibitPpgService
{
    private const BASE_URL = 'https://napi.jibit.ir/ppg';

    private ?string $apiKey;

    private ?string $secretKey;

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
            return null;
        }

        try {
            $tokenResponse = Http::connectTimeout(3)
                ->timeout(5)
                ->acceptJson()
                ->post(self::BASE_URL.'/v3/tokens', [
                    'apiKey' => $this->apiKey,
                    'secretKey' => $this->secretKey,
                ]);

            $accessToken = $tokenResponse->json('accessToken');

            if (! $tokenResponse->successful() || ! is_string($accessToken) || blank($accessToken)) {
                return null;
            }

            $balanceResponse = Http::connectTimeout(3)
                ->timeout(5)
                ->acceptJson()
                ->withToken($accessToken)
                ->get(self::BASE_URL.'/v3/balances');

            if (! $balanceResponse->successful()) {
                return null;
            }

            $balances = $balanceResponse->json('balances');
            $wallet = collect(is_array($balances) ? $balances : [])
                ->first(fn (array $balance): bool => ($balance['balanceType'] ?? null) === 'WLT');

            if (! is_array($wallet) || ! is_numeric($wallet['amount'] ?? null) || blank($wallet['currency'] ?? null)) {
                return null;
            }

            return [
                'amount' => (int) $wallet['amount'],
                'currency' => (string) $wallet['currency'],
            ];
        } catch (Throwable $exception) {
            Log::warning('Jibit wallet balance request failed', ['exception' => $exception->getMessage()]);

            return null;
        }
    }
}

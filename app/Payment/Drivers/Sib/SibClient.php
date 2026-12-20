<?php

namespace App\Payment\Drivers\Sib;

use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

final readonly class SibClient
{
    public function __construct(
        private string $baseUrl,
        private string $token,
        private string $merchantCode,
    ) {}

    /** @return array{paymentToken: string, paymentUrl: string} */
    public function requestPayment(string $productId, int $amount, string $callbackUrl): array
    {
        $data = $this->post('/webservice/request', [
            'token' => $this->token,
            'merchantCode' => $this->merchantCode,
            'productId' => $productId,
            'amount' => $amount,
            'callbackUrl' => $callbackUrl,
        ]);

        $paymentUrl = $data['paymentUrl'] ?? null;
        $paymentToken = $data['paymentToken'] ?? null;

        if (! is_string($paymentToken) || $paymentToken === '' || ! is_string($paymentUrl)
            || filter_var($paymentUrl, FILTER_VALIDATE_URL) === false
            || parse_url($paymentUrl, PHP_URL_SCHEME) !== 'https') {
            throw new UnexpectedValueException('Sib returned an invalid payment session.');
        }

        return ['paymentToken' => $paymentToken, 'paymentUrl' => $paymentUrl];
    }

    /** @return array{amount: int, transaction: int, reference: string}|null */
    public function checkPayment(string $productId, string $paymentToken, int $amount): ?array
    {
        $data = $this->post('/webservice/check', [
            'Token' => $this->token,
            'merchantCode' => $this->merchantCode,
            'productid' => $productId,
            'paymentToken' => $paymentToken,
        ]);

        if (($data['paymentToken'] ?? null) !== $paymentToken || ($data['productid'] ?? null) !== $productId) {
            throw new UnexpectedValueException('Sib returned a different payment identity.');
        }

        if (($data['Status'] ?? null) !== 1) {
            return null;
        }

        if (($data['Amount'] ?? null) !== $amount || ! is_int($data['Transaction'] ?? null)
            || ! is_string($data['Rnn'] ?? null) || $data['Rnn'] === '') {
            throw new UnexpectedValueException('Sib returned an inconsistent payment receipt.');
        }

        return ['amount' => $amount, 'transaction' => $data['Transaction'], 'reference' => $data['Rnn']];
    }

    /**
     * @param  array<string, int|string>  $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        $response = Http::acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(3)
            ->timeout(10)
            ->post(rtrim($this->baseUrl, '/').$path, $payload);

        if (! $response->successful()) {
            throw new UnexpectedValueException('Sib returned an unsuccessful HTTP response.');
        }

        $data = $response->json('data');
        if ($response->json('result') !== true || ! is_array($data)) {
            throw new UnexpectedValueException('Sib did not confirm the requested operation.');
        }

        return $data;
    }
}

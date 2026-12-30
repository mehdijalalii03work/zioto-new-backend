<?php

namespace App\Services;

use App\Models\PaymentLink;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SadadLinks
{
    public function ensureConfigured(bool $test = false): void
    {
        $settings = config('payment.links');
        $flag = $test ? 'test_enabled' : 'enabled';
        $rules = [
            'api' => 'required|url:https', 'return_url' => 'required|url:https',
            'date_format' => 'required|string',
        ];
        if (! $test) {
            $rules += ['prefix' => 'required|url:https', 'expired_status' => 'required', 'paid_status' => 'required', 'template' => 'required|integer|min:1',
            ];
        }
        $validator = Validator::make($settings, $rules);
        if (! $settings[$flag] || $validator->fails() || (! $test && ! config('sms.smsir.api_key')) || ! config('payment.drivers.sadad.merchantId') || ! config('payment.drivers.sadad.terminalId') || strlen((string) base64_decode((string) config('payment.drivers.sadad.key'), true)) !== 24) {
            $missing = [];
            foreach ([$flag, ...array_keys($rules), 'merchantId', 'terminalId', 'key'] as $field) {
                if (blank(config('payment.drivers.sadad.'.$field, $settings[$field] ?? null)) || ($field === $flag && ! $settings[$field])) {
                    $missing[] = $field;
                }
            }
            if (! $test && ! config('sms.smsir.api_key')) {
                $missing[] = 'sms_api_key';
            }
            PaymentLinkLog::write('configuration.invalid', null, ['test' => $test, 'missing' => $missing, 'invalid_fields' => array_keys($validator->errors()->toArray()), 'key_valid' => strlen((string) base64_decode((string) config('payment.drivers.sadad.key'), true)) === 24], 'warning');
            throw ValidationException::withMessages(['mobile' => 'تنظیمات لینک سداد و پیامک را بررسی کنید.']);
        }
    }

    public function generate(PaymentLink $request): ?string
    {
        $terminal = config('payment.drivers.sadad.terminalId');
        $key = base64_decode((string) config('payment.drivers.sadad.key'), true);
        $signature = openssl_encrypt($terminal.';'.$request->id, 'DES-EDE3', $key, OPENSSL_RAW_DATA);
        if ($signature === false) {
            PaymentLinkLog::write('sadad.signature_failed', $request->id, [], 'error');

            return null;
        }
        PaymentLinkLog::write('sadad.generate.started', $request->id, ['expires_at' => $request->expires_at->toIso8601String()]);
        $response = Http::timeout(10)->post(rtrim(config('payment.links.api'), '/').'/GeneratePurchaseLink', [
            'MerchantId' => config('payment.drivers.sadad.merchantId'),
            'TerminalId' => $terminal, 'OrderId' => $request->id, 'Amount' => $request->amount, 'Mobile' => $request->mobile,
            'SignData' => base64_encode($signature), 'LinkExpDate' => $request->expires_at->timezone('Asia/Tehran')->format(config('payment.links.date_format')),
            'ReturnUrl' => config('payment.links.return_url'), 'LinkType' => 1, 'IsAutoVerify' => true,
        ]);
        $result = $response->json('Result');
        $token = is_array($result) ? ($result['Link'] ?? null) : $result;
        if ($response->successful() && in_array($response->json('ResCode'), [0, '0'], true) && is_string($token) && filter_var($token, FILTER_VALIDATE_URL) && str_starts_with($token, 'https://') && $this->allowedLinkHost($token)) {
            PaymentLinkLog::response('sadad.generate.success', $request->id, $response, true, 'ResCode');

            return $token;
        }
        if (! $response->successful() || ! in_array($response->json('ResCode'), [0, '0'], true) || ! is_string($token) || ! preg_match('/^[a-zA-Z0-9_+=\/-]+$/D', $token)) {
            PaymentLinkLog::write('sadad.generate.result_shape', $request->id, [
                'link_host' => is_string($token) && str_starts_with($token, 'https://') && filter_var($token, FILTER_VALIDATE_URL)
                    ? parse_url($token, PHP_URL_HOST)
                    : null,
                'link_type' => get_debug_type($token),
                'link_length' => is_string($token) ? strlen($token) : null,
                'link_is_https_url' => is_string($token) && str_starts_with($token, 'https://') && filter_var($token, FILTER_VALIDATE_URL) !== false,
                'link_host_allowed' => is_string($token) && str_starts_with($token, 'https://') && $this->allowedLinkHost($token),
                'result_type' => get_debug_type($result),
                'result_keys' => is_array($result) ? array_values(array_filter(array_map(
                    static fn ($key): ?string => is_string($key) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/D', $key) ? $key : null,
                    array_slice(array_keys($result), 0, 20)
                ))) : [],
                'is_https_url' => is_string($result) && str_starts_with($result, 'https://') && filter_var($result, FILTER_VALIDATE_URL) !== false,
                'string_length' => is_string($result) ? strlen($result) : null,
            ], 'warning');
            PaymentLinkLog::response('sadad.generate.invalid', $request->id, $response, false, 'ResCode');

            return null;
        }

        PaymentLinkLog::response('sadad.generate.success', $request->id, $response, true, 'ResCode');

        return $token;
    }

    private function allowedLinkHost(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === 'lp.sadadpsp.ir' || $host === 'shaparak.ir' || str_ends_with($host, '.shaparak.ir');
    }

    /** @return array<string,mixed>|null */
    public function inquiry(PaymentLink $request): ?array
    {
        $response = $this->fetchInquiry($request);
        $result = $response->json('Result');
        if (! $response->successful() || ! in_array($response->json('ResCode'), [0, '0'], true) || ! is_array($result)
            || (string) ($result['OrderId'] ?? '') !== (string) $request->id
            || (string) ($result['Amount'] ?? '') !== (string) $request->amount
            || (string) ($result['TerminalId'] ?? '') !== (string) config('payment.drivers.sadad.terminalId')) {
            PaymentLinkLog::response('sadad.inquiry.invalid', $request->id, $response, false, 'ResCode');
            PaymentLinkLog::write('sadad.inquiry.validation', $request->id, [
                'order_matches' => (string) ($result['OrderId'] ?? '') === (string) $request->id,
                'amount_matches' => (string) ($result['Amount'] ?? '') === (string) $request->amount,
                'terminal_matches' => (string) ($result['TerminalId'] ?? '') === (string) config('payment.drivers.sadad.terminalId'),
            ], 'warning');

            return null;
        }

        PaymentLinkLog::response('sadad.inquiry.success', $request->id, $response, true, 'ResCode');

        return $result;
    }

    private function fetchInquiry(PaymentLink $request, bool $header = false): Response
    {
        $link = $request->link;
        if (str_starts_with($link, 'https://') && $this->allowedLinkHost($link)) {
            $link = ltrim((string) parse_url($link, PHP_URL_PATH), '/');
        }

        $client = Http::timeout(8)->withoutRedirecting()->withHeaders(['Content-Type' => 'application/json']);
        if (config('payment.links.log_inquiry_curl')) {
            $client->beforeSending(function (Request $outgoing) use ($request): void {
                $parts = ['curl', '--request', escapeshellarg($outgoing->method()), '--url', escapeshellarg($outgoing->url())];
                foreach ($outgoing->headers() as $name => $values) {
                    foreach ($values as $value) {
                        $parts[] = '--header';
                        $parts[] = escapeshellarg($name.': '.$value);
                    }
                }
                if ($outgoing->body() !== '') {
                    $parts[] = '--data-raw';
                    $parts[] = escapeshellarg($outgoing->body());
                }
                PaymentLinkLog::write('sadad.inquiry.curl', $request->id, ['curl' => implode(' ', $parts)]);
            });
        }

        $url = rtrim(config('payment.links.api'), '/').'/LinkInquiry';
        if ($header) {
            return $client->withHeaders(['LinkString' => $link])->get($url);
        }

        return $client->get($url, ['LinkString' => $link]);
    }

    /** @return array<string,string|int|bool|null> */
    public function inspectTest(PaymentLink $request, bool $header = false): array
    {
        abort_unless($request->is_test && config('payment.links.test_enabled') && auth()->user()?->isAdmin(), 403);
        $response = $this->fetchInquiry($request, $header);
        $result = $response->json('Result');
        $transaction = $result['LinkTransaction'] ?? null;
        $summary = [
            'placement' => $header ? 'header' : 'query',
            'HTTP' => $response->status(),
            'redirect_path' => $response->redirect() ? parse_url((string) $response->header('Location'), PHP_URL_PATH) : null,
            'JSON response' => is_array($response->json()),
            'response_bytes' => strlen($response->body()),
            'ResCode' => PaymentLinkLog::code($response->json('ResCode')),
            'LinkStatus' => PaymentLinkLog::code($result['LinkStatus'] ?? null),
            'AllowPayment' => is_bool($result['AllowPayment'] ?? null) ? $result['AllowPayment'] : PaymentLinkLog::code($result['AllowPayment'] ?? null),
            'LinkExpDate' => $result['LinkExpDate'] ?? null,
            'TransactionStatus' => PaymentLinkLog::code($transaction['TransactionStatus'] ?? null),
            'ResponseCode' => PaymentLinkLog::code($transaction['ResponseCode'] ?? null),
            'TransactionTime' => $transaction['TransactionTime'] ?? null,
            'OrderId matches' => (string) ($result['OrderId'] ?? '') === (string) $request->id,
            'Amount matches' => (string) ($result['Amount'] ?? '') === (string) $request->amount,
            'TerminalId matches' => (string) ($result['TerminalId'] ?? '') === (string) config('payment.drivers.sadad.terminalId'),
        ];
        foreach (['LinkExpDate', 'TransactionTime'] as $field) {
            if (! is_string($summary[$field]) || ! preg_match('/^[0-9T: +.\/-]{1,40}$/D', $summary[$field])) {
                $summary[$field] = null;
            }
        }
        if (! $response->successful()) {
            PaymentLinkLog::response('sadad.test.inquiry.invalid', $request->id, $response, false, 'ResCode');
        }
        PaymentLinkLog::write('test.inquiry', $request->id, $summary);

        return $summary;
    }
}

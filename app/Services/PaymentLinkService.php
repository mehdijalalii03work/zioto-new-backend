<?php

namespace App\Services;

use App\Models\PaymentLink;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class PaymentLinkService
{
    public function __construct(private SadadLinks $gateway, private SmsIrService $sms, private MessageDeliveryService $delivery) {}

    public function issue(string $firstName, string $lastName, string $mobile, int $amount, int $seller, bool $test = false): PaymentLink
    {
        PaymentLinkLog::write('issue.requested', null, ['seller_id' => $seller]);
        if ($test) {
            abort_unless(auth()->user()?->isAdmin() && auth()->id() === $seller, 403);
        }
        $this->gateway->ensureConfigured($test);
        try {
            $link = PaymentLink::create(['first_name' => $firstName, 'last_name' => $lastName, 'mobile' => $mobile, 'is_test' => $test, 'open_mobile' => $test ? null : $mobile, 'amount' => $amount, 'seller_id' => $seller, 'status' => 'issuing', 'expires_at' => now()->startOfSecond()->addMinutes(15)]);
        } catch (UniqueConstraintViolationException) {
            PaymentLinkLog::write('issue.duplicate', PaymentLink::where('open_mobile', $mobile)->value('id'), ['seller_id' => $seller], 'warning');
            throw ValidationException::withMessages(['mobile' => 'این شماره درخواست باز دارد. وضعیت درخواست قبلی را بررسی کنید.']);
        }
        try {
            $token = $this->gateway->generate($link);
        } catch (ConnectionException) {
            PaymentLinkLog::write('sadad.generate.connection_failed', $link->id, [], 'error');
            $token = null;
        }
        if ($token === null) {
            $link->update(['status' => 'pending']);
            PaymentLinkLog::write('issue.pending', $link->id, ['requires_manual_followup' => true], 'warning');

            return $link;
        }
        $link->update(['link' => $token, 'status' => 'active']);
        if (! $test) {
            $this->send($link);
        }

        return $link;
    }

    public function send(PaymentLink $link): void
    {
        if ($link->is_test) {
            return;
        }
        $this->gateway->ensureConfigured();
        $acquired = Cache::lock('payment-link-sms:'.$link->id, 60)->get(function () use ($link): void {
            $link->refresh();
            if ($link->status !== 'active' || $link->expires_at->isPast() || $link->sent_at?->gt(now()->subMinute())) {
                PaymentLinkLog::write('sms.skipped', $link->id, ['status' => $link->status, 'expired' => $link->expires_at->isPast()]);

                return;
            }
            PaymentLinkLog::write('sms.started', $link->id);
            $url = str_starts_with($link->link, 'https://') ? $link->link : config('payment.links.prefix').$link->link;
            $expiry = $link->expires_at->timezone('Asia/Tehran')->format('H:i:s');
            $eventId = 'payment-link:'.$link->id.':'.($link->sent_at?->timestamp ?? 'initial');
            if ($this->delivery->sendService(
                $link->mobile, "لینک پرداخت مبلغ {$link->amount} تا ساعت {$expiry}: {$url}",
                $this->delivery->channelForPhone($link->mobile), $eventId,
                fn (): bool => $this->sms->sendPaymentLink($link->mobile, $url, $link->amount, $expiry, $link->id),
            )) {
                $link->update(['sent_at' => now()]);
                PaymentLinkLog::write('sms.accepted', $link->id);
            } else {
                PaymentLinkLog::write('sms.failed', $link->id, [], 'warning');
            }
        });
        if ($acquired === false) {
            PaymentLinkLog::write('sms.locked', $link->id);
        }
    }

    public function sync(PaymentLink $link): void
    {
        if ($link->is_test || ! in_array($link->status, ['active', 'pending'], true) || ! $link->link) {
            return;
        }
        if (! config('payment.links.enabled')) {
            return;
        }
        try {
            $data = $this->gateway->inquiry($link);
        } catch (ConnectionException) {
            PaymentLinkLog::write('sadad.inquiry.connection_failed', $link->id, [], 'error');
            $data = null;
        }
        $changes = ['status' => 'pending'];
        if ($data !== null && array_key_exists('LinkTransaction', $data)) {
            $transaction = $data['LinkTransaction'];
            if ($transaction === null && $link->expires_at->isPast() && ($data['AllowPayment'] ?? null) === false && (string) ($data['LinkStatus'] ?? '') === (string) config('payment.links.expired_status')) {
                $changes = ['status' => 'expired', 'open_mobile' => null];
            } elseif (is_array($transaction) && in_array($transaction['ResponseCode'] ?? null, [0, '0'], true)
                && (string) ($transaction['TransactionStatus'] ?? '') === (string) config('payment.links.paid_status')
                && filled($transaction['RetrivalRefNo'] ?? null) && is_string($transaction['TransactionTime'] ?? null)) {
                $time = \DateTimeImmutable::createFromFormat('!'.config('payment.links.date_format'), $transaction['TransactionTime'], new \DateTimeZone('Asia/Tehran'));
                if ($time && $time >= $link->created_at && $time <= now() && $time->format(config('payment.links.date_format')) === $transaction['TransactionTime']) {
                    $paid = CarbonImmutable::instance($time)->setTimezone(config('app.timezone'));
                    $late = $paid->gte($link->expires_at);
                    $changes = ['status' => $late ? 'late' : 'paid', 'paid_at' => $paid, 'reference' => (string) $transaction['RetrivalRefNo'], 'open_mobile' => $late ? $link->mobile : null];
                }
            } elseif ($transaction === null && ($data['AllowPayment'] ?? null) === true && $link->expires_at->isFuture()) {
                $changes = ['status' => 'active'];
            }
        }
        $before = $link->status;
        PaymentLink::whereKey($link->id)->whereIn('status', ['active', 'pending'])->update($changes);
        $link->refresh();
        if ($before !== $link->status || $link->status === 'pending') {
            PaymentLinkLog::write('inquiry.result', $link->id, [
                'from' => $before, 'to' => $link->status,
                'link_status' => PaymentLinkLog::code($data['LinkStatus'] ?? null),
                'transaction_status' => PaymentLinkLog::code($data['LinkTransaction']['TransactionStatus'] ?? null),
                'response_code' => PaymentLinkLog::code($data['LinkTransaction']['ResponseCode'] ?? null),
                'has_transaction' => isset($data['LinkTransaction']),
                'paid_at' => $link->paid_at?->toIso8601String(),
                'expires_at' => $link->expires_at->toIso8601String(),
            ], in_array($link->status, ['late', 'pending'], true) ? 'warning' : 'info');
        }
    }
}

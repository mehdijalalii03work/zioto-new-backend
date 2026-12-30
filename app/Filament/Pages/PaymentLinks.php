<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Models\PaymentLink;
use App\Services\PaymentLinkLog;
use App\Services\PaymentLinkService;
use App\Services\SadadLinks;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;

class PaymentLinks extends Page
{
    use WithPagination;

    protected string $view = 'filament.pages.payment-links';

    protected static ?string $title = 'لینک پرداخت';

    public string $firstName = '';

    public string $lastName = '';

    public string $mobile = '';

    public string $amount = '';

    public string $search = '';

    public array $refunds = [];

    public string $testAmount = '';

    public string $testMobile = '';

    #[Locked]
    public array $inquiries = [];

    public static function canTest(): bool
    {
        return config('payment.links.test_enabled') && auth()->user()?->isAdmin();
    }

    public function issueTest(PaymentLinkService $service): void
    {
        abort_unless(self::canTest(), 403);
        $this->testAmount = str_replace([',', '٬'], '', $this->digits($this->testAmount));
        $this->testMobile = $this->digits($this->testMobile);
        $this->validate(['testAmount' => 'required|integer|min:1|max:999999999999999', 'testMobile' => 'required|regex:/^09[0-9]{9}$/D']);
        $link = $service->issue('تست', 'مدیر', $this->testMobile, (int) $this->testAmount, auth()->id(), true);
        $this->reset('testAmount', 'testMobile', 'search');
        $this->resetPage();
        Notification::make()->title($link->link ? 'لینک واقعی صادر شد؛ پیامک ارسال نشد' : 'صدور تأیید نشد؛ لاگ سداد را بررسی کنید')->send();
    }

    public function inspectTest(int $id, SadadLinks $gateway): void
    {
        abort_unless(self::canTest(), 403);
        $link = PaymentLink::where('is_test', true)->whereNotNull('link')->findOrFail($id);
        try {
            $this->inquiries[$id] = ['query' => $gateway->inspectTest($link)];
            $this->inquiries[$id]['header'] = $gateway->inspectTest($link, true);
        } catch (ConnectionException) {
            $this->inquiries[$id] = ['error' => 'اتصال به سداد برقرار نشد'];
            PaymentLinkLog::write('test.inquiry.connection_failed', $id, [], 'error');
        }
        $this->inquiries[$id]['checked_at'] = now('Asia/Tehran')->toDateTimeString();
    }

    public static function canAccess(): bool
    {
        return self::canSell() || self::canRefund();
    }

    public static function canSell(): bool
    {
        return auth()->user()?->hasRole([Role::Admin->value, Role::Manager->value, Role::Operator->value]) ?? false;
    }

    public static function canRefund(): bool
    {
        return auth()->user()?->hasRole([Role::Admin->value, Role::Financial->value]) ?? false;
    }

    public function issue(PaymentLinkService $service): void
    {
        abort_unless(self::canSell(), 403);
        $this->firstName = trim($this->firstName);
        $this->lastName = trim($this->lastName);
        $this->mobile = $this->digits($this->mobile);
        $this->amount = str_replace([',', '٬'], '', $this->digits($this->amount));
        $this->validate(['firstName' => 'required|string|max:80', 'lastName' => 'required|string|max:100', 'mobile' => 'required|regex:/^09[0-9]{9}$/D', 'amount' => 'required|integer|min:1|max:999999999999999']);
        $link = $service->issue($this->firstName, $this->lastName, $this->mobile, (int) $this->amount, auth()->id());
        $this->reset('firstName', 'lastName', 'mobile', 'amount', 'search');
        $this->resetPage();
        Notification::make()->title($link->sent_at ? 'پیامک ارسال شد' : 'ارسال تأیید نشد؛ وضعیت درخواست را بررسی کنید')->send();
    }

    private function digits(string $value): string
    {
        return strtr(trim($value), array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'), str_split('01234567890123456789')));
    }

    public function reuse(int $id): void
    {
        abort_unless(self::canSell(), 403);
        $link = PaymentLink::where('is_test', false)->where('status', 'expired')->findOrFail($id);
        $this->firstName = $link->first_name;
        $this->lastName = $link->last_name;
        $this->mobile = $link->mobile;
        $this->amount = '';
        $this->resetValidation();
    }

    public function resend(int $id, PaymentLinkService $service): void
    {
        abort_unless(self::canSell(), 403);
        $link = PaymentLink::where('is_test', false)->findOrFail($id);
        $service->sync($link);
        $service->send($link);
    }

    public function check(int $id, PaymentLinkService $service): void
    {
        abort_unless(self::canAccess(), 403);
        $service->sync(PaymentLink::where('is_test', false)->findOrFail($id));
    }

    public function review(int $id, bool $approve): void
    {
        abort_unless(self::canSell(), 403);
        $changes = ['reviewer_id' => auth()->id(), 'reviewed_at' => now(), 'status' => $approve ? 'approved' : 'refund'];
        if ($approve) {
            $changes['open_mobile'] = null;
        }
        $updated = PaymentLink::where('is_test', false)->whereKey($id)->where('status', 'late')->update($changes);
        PaymentLinkLog::write('seller.review', $id, ['actor_id' => auth()->id(), 'decision' => $changes['status'], 'applied' => (bool) $updated], $updated ? 'info' : 'warning');
    }

    public function refund(int $id): void
    {
        abort_unless(self::canRefund(), 403);
        $this->validate(["refunds.$id" => 'required|string|max:100']);
        $updated = PaymentLink::where('is_test', false)->whereKey($id)->where('status', 'refund')->update(['finance_id' => auth()->id(), 'refund_reference' => trim($this->refunds[$id]), 'status' => 'refunded', 'open_mobile' => null]);
        PaymentLinkLog::write('finance.refund', $id, ['actor_id' => auth()->id(), 'applied' => (bool) $updated], $updated ? 'info' : 'warning');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function requestsList(): LengthAwarePaginator
    {
        abort_unless(self::canAccess(), 403);

        return PaymentLink::query()->when(! self::canTest(), fn ($query) => $query->where('is_test', false))->when($this->search !== '', fn ($query) => $query->where('mobile', $this->digits($this->search)))->latest('id')->paginate(15);
    }
}

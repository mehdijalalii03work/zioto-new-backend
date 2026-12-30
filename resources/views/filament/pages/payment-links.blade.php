<x-filament-panels::page>
    @if ($errors->any())
        <div role="alert">{{ $errors->first() }}</div>
    @endif
    @if ($this::canTest())
        <x-filament::section heading="تست مدیر · پرداخت واقعی بدون پیامک">
            <form wire:submit="issueTest" class="grid gap-4">
                <label>موبایل تست
                    <x-filament::input.wrapper><x-filament::input wire:model="testMobile" required /></x-filament::input.wrapper>
                </label>
                <label>مبلغ واقعی (ریال)
                    <x-filament::input.wrapper><x-filament::input wire:model="testAmount" required /></x-filament::input.wrapper>
                </label>
                <x-filament::button color="warning" type="submit" wire:confirm="این لینک پول واقعی از کارت کسر می‌کند. صادر شود؟">صدور واقعی بدون پیامک</x-filament::button>
            </form>
        </x-filament::section>
    @endif
    @if (config('payment.links.enabled') && $this::canSell())
        <x-filament::section heading="درخواست پرداخت ۱۵ دقیقه‌ای">
            <form wire:submit="issue" class="grid gap-4">
                @foreach (['firstName'=>'نام','lastName'=>'نام خانوادگی','mobile'=>'موبایل مشتری','amount'=>'مبلغ روز (ریال)'] as $field=>$label)
                    <label>{{ $label }}
                        <x-filament::input.wrapper>
                            <x-filament::input wire:model="{{ $field }}" required />
                        </x-filament::input.wrapper>
                    </label>
                @endforeach
                <x-filament::button type="submit" wire:confirm="مبلغ ریالی و شماره موبایل را تأیید می‌کنید؟">صدور و ارسال پیامک</x-filament::button>
            </form>
        </x-filament::section>
    @endif
    <label>جستجو با شماره موبایل
        <x-filament::input.wrapper><x-filament::input wire:model.live.debounce.500ms="search" /></x-filament::input.wrapper>
    </label>
    @php($links = $this->requestsList())
    <div wire:poll.30s class="grid gap-4">
        @foreach ($links as $link)
            <x-filament::section wire:key="link-{{ $link->id }}">
                @if ($link->is_test && $this::canTest())
                    <strong>تست واقعی مدیر · درخواست {{ $link->id }} · {{ number_format($link->amount) }} ریال</strong>
                    <p>پایان مهلت به وقت تهران {{ $link->expires_at->timezone('Asia/Tehran')->format('Y-m-d H:i:s') }}</p>
                    @if ($link->link)
                        @if ($url = $link->testUrl())
                            <a class="underline" href="{{ $url }}" target="_blank" rel="noopener noreferrer">باز کردن درگاه سداد</a>
                        @elseif ($link->expires_at->isFuture())
                            <p>سداد فقط توکن برگرداند. برای باز کردن درگاه، SADAD_LINK_PREFIX را تنظیم کنید.</p>
                            <details><summary>مشاهدهٔ توکن محرمانه</summary><code dir="ltr">{{ $link->link }}</code></details>
                        @else
                            <p>مهلت پرداخت پایان یافته است.</p>
                        @endif
                        <x-filament::button wire:click="inspectTest({{ $link->id }})">استعلام آزمایشی سداد</x-filament::button>
                        @if (isset($this->inquiries[$link->id]))
                            <pre dir="ltr" class="overflow-auto">{{ json_encode($this->inquiries[$link->id], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre>
                        @endif
                    @else
                        <p>صدور تأیید نشد. لاگ درخواست را بررسی کنید.</p>
                    @endif
                    @else
                <strong>{{ $link->first_name }} {{ $link->last_name }} · {{ $link->mobile }} · {{ number_format($link->amount) }} ریال</strong>
                <p>درخواست {{ $link->id }} · پایان مهلت به وقت تهران {{ $link->expires_at->timezone('Asia/Tehran')->format('Y-m-d H:i:s') }}</p>
                <p>{{ $link::LABELS[$link->status] }}</p>
                @if ($link->reference)
                    <p>مرجع پرداخت {{ $link->reference }} · {{ $link->paid_at->timezone('Asia/Tehran')->format('Y-m-d H:i:s') }}</p>
                @endif
                @if ($link->refund_reference)
                    <p>پیگیری بازگشت وجه {{ $link->refund_reference }}</p>
                @endif
                @if ($link->link && in_array($link->status,['active','pending']))
                    <x-filament::button wire:click="check({{ $link->id }})">استعلام</x-filament::button>
                @elseif ($link->status==='pending')
                    <p>صدور نامشخص است. با شناسهٔ درخواست از سداد پیگیری کنید.</p>
                @endif
                @if ($this::canSell())
                    @if ($link->status==='active' && $link->expires_at->isFuture())
                        <p>{{ $link->sent_at ? 'آخرین ارسال پیامک '.$link->sent_at->timezone('Asia/Tehran')->format('H:i:s') : 'ارسال پیامک تأیید نشده' }}</p>
                        <x-filament::button wire:click="resend({{ $link->id }})">ارسال دوباره همان لینک</x-filament::button>
                    @elseif ($link->status==='expired')
                        <x-filament::button wire:click="reuse({{ $link->id }})">استفاده از اطلاعات مشتری با مبلغ جدید</x-filament::button>
                    @elseif ($link->status==='late')
                        <x-filament::button wire:click="review({{ $link->id }},true)" wire:confirm="تحویل کالا تأیید شود؟">تأیید تحویل</x-filament::button>
                        <x-filament::button color="danger" wire:click="review({{ $link->id }},false)" wire:confirm="پرونده به مالی ارجاع شود؟">ارجاع به مالی</x-filament::button>
                    @endif
                @endif
                @if ($this::canRefund() && $link->status==='refund')
                    <x-filament::input.wrapper><x-filament::input placeholder="شماره پیگیری بازگشت وجه" wire:model="refunds.{{ $link->id }}" /></x-filament::input.wrapper>
                    <x-filament::button wire:click="refund({{ $link->id }})" wire:confirm="وجه به مشتری برگشت داده شد؟">ثبت بازگشت وجه</x-filament::button>
                @endif
                @endif
            </x-filament::section>
        @endforeach
    </div>
    {{ $links->links() }}
</x-filament-panels::page>

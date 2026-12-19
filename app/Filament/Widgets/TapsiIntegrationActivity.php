<?php

namespace App\Filament\Widgets;

use App\Services\SmsIrService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Morilog\Jalali\Jalalian;

class TapsiIntegrationActivity extends StatsOverviewWidget
{
    protected int|string|array $columnSpan = 'full';

    protected int|array|null $columns = ['@xl' => 3, '!@lg' => 3];

    public static function canView(): bool
    {
        return Auth::user()?->hasRole('admin') ?? false;
    }

    protected function getStats(): array
    {
        $credit = app(SmsIrService::class)->getCredit();

        return [
            Stat::make(
                'اعتبار باقی‌مانده',
                $credit === null ? 'در دسترس نیست' : number_format($credit).' پیامک',
            )
                ->description('تعداد پیامک قابل ارسال در پنل SMS.ir')
                ->icon('heroicon-m-chat-bubble-left-right')
                ->color($credit === null ? 'gray' : 'primary'),
            Stat::make(
                'آخرین ارسال موفق قیمت به تپسی‌شاپ',
                $this->formatJalaliDate(Cache::store('redis')->get('dashboard:last_successful_tapsi_price_push_at')),
            )
                ->description('آخرین درخواست ارسال موفق قیمت')
                ->icon('heroicon-m-arrow-up-tray')
                ->color($this->isNotToday(Cache::store('redis')->get('dashboard:last_successful_tapsi_price_push_at')) ? 'danger' : 'success'),
            Stat::make(
                'آخرین فراخوانی وب‌هوک تپسی‌شاپ',
                $this->formatJalaliDate(Cache::store('redis')->get('dashboard:last_tapsi_webhook_at')),
            )
                ->description('زمان آخرین درخواست وب‌هوک با token معتبر')
                ->icon('heroicon-m-bolt')
                ->color($this->isNotToday(Cache::store('redis')->get('dashboard:last_tapsi_webhook_at')) ? 'danger' : 'primary'),
        ];
    }

    private function formatJalaliDate(?string $date): string
    {
        return $date ? Jalalian::forge($date)->format('H:i Y/m/d') : 'ثبت نشده';
    }

    private function isNotToday(?string $date): bool
    {
        return filled($date)
            && ! Carbon::parse($date)->isToday();
    }
}

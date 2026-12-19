<?php

namespace App\Filament\Widgets;

use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Morilog\Jalali\Jalalian;

class TapsiIntegrationActivity extends StatsOverviewWidget
{
    protected int|string|array $columnSpan = 1;

    public static function canView(): bool
    {
        return Auth::user()?->hasRole('admin') ?? false;
    }

    protected function getStats(): array
    {
        return [
            Stat::make(
                'آخرین ارسال موفق قیمت به تپسی‌شاپ',
                $this->formatJalaliDate(Cache::store('redis')->get('dashboard:last_successful_tapsi_price_push_at')),
            )
                ->description('آخرین درخواست ارسال موفق قیمت')
                ->icon('heroicon-m-arrow-up-tray')
                ->color('success'),
            Stat::make(
                'آخرین فراخوانی وب‌هوک تپسی‌شاپ',
                $this->formatJalaliDate(Cache::store('redis')->get('dashboard:last_tapsi_webhook_at')),
            )
                ->description('زمان آخرین درخواست وب‌هوک با token معتبر')
                ->icon('heroicon-m-bolt')
                ->color('primary'),
        ];
    }

    private function formatJalaliDate(?string $date): string
    {
        return $date ? Jalalian::forge($date)->format('H:i Y/m/d') : 'ثبت نشده';
    }
}

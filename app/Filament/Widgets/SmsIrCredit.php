<?php

namespace App\Filament\Widgets;

use App\Services\SmsIrService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class SmsIrCredit extends StatsOverviewWidget
{
    protected int|string|array $columnSpan = 1;

    protected ?string $heading = 'موجودی پیامکی';

    protected function getStats(): array
    {
        $credit = app(SmsIrService::class)->getCredit();

        if ($credit === null) {
            return [
                Stat::make('موجودی پیامکی', 'در دسترس نیست')
                    ->description('تنظیمات اتصال یا وضعیت سرویس SMS.ir را بررسی کنید')
                    ->icon('heroicon-m-chat-bubble-left-right')
                    ->color('gray'),
            ];
        }

        $decimals = floor($credit) === $credit ? 0 : 1;

        return [
            Stat::make('اعتبار باقی‌مانده', number_format($credit, $decimals).' پیامک')
                ->description('تعداد پیامک قابل ارسال در پنل SMS.ir')
                ->icon('heroicon-m-chat-bubble-left-right')
                ->color('primary'),
        ];
    }
}

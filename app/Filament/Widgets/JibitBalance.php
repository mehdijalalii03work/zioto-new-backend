<?php

namespace App\Filament\Widgets;

use App\Services\JibitPpgService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class JibitBalance extends StatsOverviewWidget
{
    protected int|string|array $columnSpan = 1;

    protected ?string $heading = 'موجودی جی‌بیت';

    protected function getStats(): array
    {
        $balance = app(JibitPpgService::class)->getWalletBalance();

        if ($balance === null) {
            return [
                Stat::make('موجودی کیف پول', 'در دسترس نیست')
                    ->description('تنظیمات اتصال درگاه جی‌بیت یا وضعیت سرویس را بررسی کنید')
                    ->icon('heroicon-m-wallet')
                    ->color('gray'),
            ];
        }

        $currency = match ($balance['currency']) {
            'IRR' => 'ریال',
            'IRT' => 'تومان',
            default => $balance['currency'],
        };

        return [
            Stat::make('موجودی کیف پول', number_format($balance['amount']).' '.$currency)
                ->description('موجودی کیف پول اصلی در درگاه پرداخت جی‌بیت')
                ->icon('heroicon-m-wallet')
                ->color('primary'),
        ];
    }
}

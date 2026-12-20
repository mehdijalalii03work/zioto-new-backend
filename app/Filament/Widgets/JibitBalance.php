<?php

namespace App\Filament\Widgets;

use App\Services\JibitPpgService;
use App\Services\SmsIrService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class JibitBalance extends StatsOverviewWidget
{
    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'موجودی سرویس‌ها';

    protected int|array|null $columns = ['@xl' => 2, '!@lg' => 1];

    protected function getStats(): array
    {
        $credit = app(SmsIrService::class)->getCredit();
        $stats = [
            Stat::make(
                'اعتبار باقی‌مانده',
                $credit === null ? 'در دسترس نیست' : number_format($credit).' پیامک',
            )
                ->description('تعداد پیامک قابل ارسال در پنل SMS.ir')
                ->icon('heroicon-m-chat-bubble-left-right')
                ->color($credit === null ? 'gray' : 'primary'),
        ];

        $service = app(JibitPpgService::class);
        $balance = $service->getWalletBalance();

        if ($balance === null) {
            $stats[] = Stat::make('موجودی جی‌بیت', 'در دسترس نیست')
                ->description($service->getFailureReason() ?? 'وضعیت اتصال جی‌بیت را بررسی کنید')
                ->icon('heroicon-m-wallet')
                ->color('gray');

            return $stats;
        }

        $amount = $balance['amount'];
        $currency = match ($balance['currency']) {
            'IRR' => 'تومان',
            'IRT' => 'تومان',
            default => $balance['currency'],
        };

        if ($balance['currency'] === 'IRR') {
            $amount = intdiv($amount, 10);
        }

        $stats[] = Stat::make('موجودی جی‌بیت', number_format($amount).' '.$currency)
            ->description('موجودی حساب در درگاه پرداخت جی‌بیت')
            ->icon('heroicon-m-wallet')
            ->color('primary');

        return $stats;
    }
}

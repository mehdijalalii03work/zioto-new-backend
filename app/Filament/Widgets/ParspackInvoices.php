<?php

namespace App\Filament\Widgets;

use App\Models\GmailConnection;
use App\Models\ParspackInvoice;
use App\Services\ParspackInvoiceMonitor;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;
use Morilog\Jalali\Jalalian;

class ParspackInvoices extends StatsOverviewWidget
{
    protected int|string|array $columnSpan = 1;

    protected int|array|null $columns = 1;

    public static function canView(): bool
    {
        return Auth::user()?->hasRole('admin') ?? false;
    }

    protected function getStats(): array
    {
        if (! app(ParspackInvoiceMonitor::class)->isConfigured()) {
            return [Stat::make('پایش فاکتورهای پارس‌پک', 'تنظیمات اتصال کامل نیست')
                ->description('تنظیمات Gmail OAuth و آدرس فرستنده باید روی سرور وارد شوند')
                ->icon('heroicon-m-envelope')
                ->color('warning')];
        }

        $connection = GmailConnection::query()->first();
        if (! $connection) {
            return [Stat::make('فاکتورهای پارس‌پک', 'اتصال Gmail برقرار نیست')
                ->description('برای اتصال ایمیل و شروع پایش کلیک کنید')
                ->icon('heroicon-m-envelope')
                ->color('gray')
                ->url(route('admin.parspack.gmail.connect'))];
        }

        $invoices = ParspackInvoice::query()->where('status', 'unpaid');
        $count = (clone $invoices)->count();
        $amount = (clone $invoices)->sum('amount_toman');
        $lastSync = $connection->last_synced_at
            ? Jalalian::fromCarbon($connection->last_synced_at)->format('H:i Y/m/d')
            : 'هنوز انجام نشده';
        $pushIsActive = filled(config('services.parspack_gmail.pubsub_topic'))
            && $connection->watch_expires_at?->isFuture();
        $syncMode = $pushIsActive ? 'Push فعال' : 'همگام‌سازی دوره‌ای';

        return [Stat::make('فاکتورهای پرداخت‌نشده پارس‌پک', number_format($count).' فاکتور')
            ->description($connection->last_error ?: number_format((int) $amount).' تومان مانده · '.$syncMode.' · آخرین همگام‌سازی '.$lastSync)
            ->icon('heroicon-m-document-text')
            ->color($connection->last_error ? 'danger' : 'primary')];
    }
}

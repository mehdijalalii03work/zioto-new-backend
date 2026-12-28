<?php

use App\Models\PaymentLink;
use App\Services\PaymentLinkService;
use Illuminate\Support\Facades\Schedule;

Schedule::command('priceboard:sync')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/priceboard-sync.log'));

Schedule::command('orders:cancel-unpaid')
    ->everyMinute()
    ->withoutOverlapping(1);

// Schedule::command('pulse:check')
//     ->everyMinute()
//     ->withoutOverlapping(5);

Schedule::command('backup:run')
    ->dailyAt('03:00')
    ->withoutOverlapping();

Schedule::command('pricehistory:prune')
    ->dailyAt('04:00')
    ->withoutOverlapping();

Schedule::command('tapsi:sync-duel --mode=recent')->everyFifteenMinutes()->withoutOverlapping(60)->runInBackground();
Schedule::command('tapsi:sync-duel --mode=backfill')->cron('5,20,35,50 * * * *')->withoutOverlapping(60)->runInBackground();
Schedule::command('tapsi:sync-duel --mode=reconcile')->cron('10,25,40,55 * * * *')->withoutOverlapping(60)->runInBackground();

Schedule::command('parspack:sync-invoices')->everyFifteenMinutes()->withoutOverlapping(10)->runInBackground();
Schedule::command('parspack:renew-gmail-watch')->dailyAt('02:00')->withoutOverlapping(10)->runInBackground();

Schedule::call(function (): void {
    if (! config('payment.links.enabled')) {
        return;
    }
    $service = app(PaymentLinkService::class);
    PaymentLink::where('is_test', false)->whereIn('status', ['active', 'pending'])->whereNotNull('link')
        ->eachById(function (PaymentLink $link) use ($service): void {
            $service->sync($link);
        });
})->name('sadad:sync-links')->everyMinute()->withoutOverlapping();

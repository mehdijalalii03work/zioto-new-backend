<?php

namespace App\Jobs;

use App\Services\ParspackInvoiceMonitor;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncParspackInvoicesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public int $uniqueFor = 900;

    public function uniqueId(): string
    {
        return 'parspack-invoice-mailbox';
    }

    public function handle(ParspackInvoiceMonitor $monitor): void
    {
        $monitor->sync();
    }
}

<?php

namespace App\Console\Commands;

use App\Services\ParspackInvoiceMonitor;
use Illuminate\Console\Command;

class SyncParspackInvoices extends Command
{
    protected $signature = 'parspack:sync-invoices';

    protected $description = 'Synchronize Parspack invoice emails from Gmail';

    public function handle(ParspackInvoiceMonitor $monitor): int
    {
        if (! $monitor->isConfigured()) {
            $this->warn('Parspack Gmail OAuth and sender settings are incomplete.');

            return self::SUCCESS;
        }

        $processed = $monitor->sync();
        $this->info("Processed {$processed} Parspack invoice emails.");

        return self::SUCCESS;
    }
}

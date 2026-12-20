<?php

namespace App\Console\Commands;

use App\Services\ParspackInvoiceMonitor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('parspack:renew-gmail-watch')]
#[Description('Renew Gmail push notifications for the Parspack mailbox')]
class RenewParspackGmailWatch extends Command
{
    public function handle(ParspackInvoiceMonitor $monitor): int
    {
        $monitor->renewWatch();

        return self::SUCCESS;
    }
}

<?php

namespace App\Jobs;

use App\Services\MessageDeliveryService;
use App\Services\SmsIrService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use RuntimeException;

class SendWelcomeSms implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 45;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public ?string $eventId = null;

    public function __construct(public string $mobile, public string $name)
    {
        $this->eventId = (string) Str::uuid();
        $this->afterCommit();
    }

    public function handle(SmsIrService $sms, MessageDeliveryService $delivery): void
    {
        if (! $delivery->sendService(
            $this->mobile, "سلام {$this->name}، به زیوتو خوش آمدید.",
            $delivery->channelForPhone($this->mobile), 'welcome:'.($this->eventId ?? $this->mobile),
            fn (): bool => $sms->sendWelcomeMessage($this->mobile, $this->name),
        )) {
            throw new RuntimeException('SMS.ir failed to send the welcome message.');
        }
    }
}

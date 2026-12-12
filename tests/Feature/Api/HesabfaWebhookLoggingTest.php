<?php

namespace Tests\Feature\Api;

use App\Services\StockSyncService;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use Tests\TestCase;

class HesabfaWebhookLoggingTest extends TestCase
{
    public function test_webhook_logs_only_event_type_and_response_status(): void
    {
        config(['hesabfa.webhook_secret' => 'synthetic-webhook-secret']);

        Log::spy();
        $this->mock(StockSyncService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('updateStockByItemCode')
                ->once()
                ->with('synthetic-item', 12)
                ->andReturn(['success' => true]);
        });

        $payload = ['EventType' => 'ItemQuantityChanged', 'ItemCode' => 'synthetic-item', 'Quantity' => 12];

        $this->postJson('/api/hesabfa/webhook?secret=synthetic-invalid-secret', $payload)
            ->assertUnauthorized();

        $this->postJson('/api/hesabfa/webhook?secret=synthetic-webhook-secret', $payload)
            ->assertOk()
            ->assertExactJson(['success' => true]);

        Log::shouldHaveReceived('warning')->once()->with('Hesabfa webhook: invalid secret');
        Log::shouldHaveReceived('info')->once()->with('Hesabfa webhook processed', [
            'event_type' => 'ItemQuantityChanged',
            'status' => 200,
        ]);

        $this->assertDirectoryDoesNotExist(storage_path('logs/hesabfa-webhooks'));
    }
}

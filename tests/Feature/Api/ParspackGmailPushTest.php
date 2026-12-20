<?php

namespace Tests\Feature\Api;

use App\Jobs\SyncParspackInvoicesJob;
use App\Models\GmailConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ParspackGmailPushTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_pubsub_identity_and_gmail_payload_queue_invoice_sync(): void
    {
        config([
            'services.parspack_gmail.pubsub_audience' => 'https://example.test/api/hooks/parspack/gmail',
            'services.parspack_gmail.pubsub_service_account' => 'push@example.iam.gserviceaccount.com',
        ]);
        GmailConnection::query()->create(['email' => 'admin@example.com', 'refresh_token' => 'refresh-token']);
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/tokeninfo*' => Http::response([
                'aud' => 'https://example.test/api/hooks/parspack/gmail',
                'email' => 'push@example.iam.gserviceaccount.com',
                'email_verified' => 'true',
            ]),
        ]);
        Queue::fake([SyncParspackInvoicesJob::class]);

        $response = $this->withToken('signed-pubsub-identity-token')->postJson('/api/hooks/parspack/gmail', [
            'message' => [
                'data' => base64_encode(json_encode(['emailAddress' => 'admin@example.com', 'historyId' => '123456'])),
                'messageId' => 'pubsub-message-1',
            ],
        ]);

        $response->assertAccepted();
        Queue::assertPushed(SyncParspackInvoicesJob::class);
    }

    public function test_pubsub_request_is_rejected_when_token_audience_does_not_match(): void
    {
        config([
            'services.parspack_gmail.pubsub_audience' => 'https://example.test/api/hooks/parspack/gmail',
            'services.parspack_gmail.pubsub_service_account' => 'push@example.iam.gserviceaccount.com',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/tokeninfo*' => Http::response([
                'aud' => 'https://attacker.test',
                'email' => 'push@example.iam.gserviceaccount.com',
                'email_verified' => 'true',
            ]),
        ]);
        Queue::fake([SyncParspackInvoicesJob::class]);

        $this->withToken('signed-pubsub-identity-token')
            ->postJson('/api/hooks/parspack/gmail', ['message' => ['data' => 'e30=']])
            ->assertUnauthorized();

        Queue::assertNothingPushed();
    }
}

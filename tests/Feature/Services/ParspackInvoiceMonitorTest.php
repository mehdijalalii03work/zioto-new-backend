<?php

namespace Tests\Feature\Services;

use App\Models\GmailConnection;
use App\Models\ParspackInvoice;
use App\Services\ParspackInvoiceMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ParspackInvoiceMonitorTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_records_parspack_preinvoice_as_unpaid_and_converts_amount(): void
    {
        config([
            'services.parspack_gmail.client_id' => 'gmail-client',
            'services.parspack_gmail.client_secret' => 'gmail-secret',
            'services.parspack_gmail.sender' => 'support@parspack.com',
        ]);
        GmailConnection::query()->create([
            'email' => 'admin@example.com',
            'refresh_token' => 'refresh-token',
            'history_id' => '100',
        ]);

        $body = base64_encode('به استحضار می‌رساند فاکتور شماره ۳۴۰۸۶۹۹۲ برای شما صادر گردیده است. CDN-Standard - sawiss.com مبلغ کل: ۱۰۸٬۹۰۰ T');
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'gmail-access-token']),
            'gmail.googleapis.com/gmail/v1/users/me/messages/message-1*' => Http::response([
                'id' => 'message-1',
                'internalDate' => '1796675400000',
                'payload' => [
                    'headers' => [
                        ['name' => 'From', 'value' => 'ParsPack <support@parspack.com>'],
                        ['name' => 'Subject', 'value' => 'پیش فاکتور'],
                    ],
                    'mimeType' => 'text/plain',
                    'body' => ['data' => rtrim(strtr($body, '+/', '-_'), '=')],
                ],
            ]),
            'gmail.googleapis.com/gmail/v1/users/me/messages*' => Http::response(['messages' => [['id' => 'message-1']]]),
        ]);

        $processed = app(ParspackInvoiceMonitor::class)->sync();

        $this->assertSame(1, $processed);
        $this->assertDatabaseHas('parspack_invoices', [
            'invoice_number' => '34086992',
            'gmail_message_id' => 'message-1',
            'amount_toman' => 108900,
            'status' => 'unpaid',
        ]);
        $this->assertNotNull(GmailConnection::query()->firstOrFail()->last_synced_at);
        $this->assertSame('100', GmailConnection::query()->firstOrFail()->history_id);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer gmail-access-token'));
    }

    public function test_incremental_sync_marks_invoice_paid_from_payment_confirmation_email(): void
    {
        config([
            'services.parspack_gmail.client_id' => 'gmail-client',
            'services.parspack_gmail.client_secret' => 'gmail-secret',
            'services.parspack_gmail.sender' => 'support@parspack.com',
        ]);
        GmailConnection::query()->create([
            'email' => 'admin@example.com',
            'refresh_token' => 'refresh-token',
            'history_id' => '100',
            'last_synced_at' => now()->subMinutes(15),
        ]);
        ParspackInvoice::query()->create([
            'invoice_number' => '34086992',
            'gmail_message_id' => 'initial-message',
            'amount_toman' => 108900,
            'status' => 'unpaid',
        ]);
        $body = base64_encode('ایمیل حاضر رسید پرداخت فاکتور شماره 34086992 می باشد. کل: 108,900 T | وضعیت فاکتور : پرداخت شده');
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'gmail-access-token']),
            'gmail.googleapis.com/gmail/v1/users/me/history*' => Http::response([
                'historyId' => '110',
                'history' => [['messagesAdded' => [['message' => ['id' => 'paid-message']]]]],
            ]),
            'gmail.googleapis.com/gmail/v1/users/me/messages/paid-message*' => Http::response([
                'id' => 'paid-message',
                'internalDate' => '1796675400000',
                'payload' => [
                    'headers' => [
                        ['name' => 'From', 'value' => 'ParsPack <support@parspack.com>'],
                        ['name' => 'Subject', 'value' => 'رسید پرداخت فاکتور'],
                    ],
                    'body' => ['data' => rtrim(strtr($body, '+/', '-_'), '=')],
                ],
            ]),
        ]);

        app(ParspackInvoiceMonitor::class)->sync();

        $this->assertDatabaseHas('parspack_invoices', [
            'invoice_number' => '34086992',
            'gmail_message_id' => 'paid-message',
            'status' => 'paid',
            'amount_toman' => 108900,
        ]);
        $this->assertSame('110', GmailConnection::query()->firstOrFail()->history_id);
    }

    public function test_watch_renewal_updates_expiration_without_skipping_unprocessed_history(): void
    {
        config([
            'services.parspack_gmail.client_id' => 'gmail-client',
            'services.parspack_gmail.client_secret' => 'gmail-secret',
            'services.parspack_gmail.sender' => 'billing@parspack.com',
            'services.parspack_gmail.pubsub_topic' => 'projects/project-id/topics/parspack-mail',
        ]);
        $connection = GmailConnection::query()->create([
            'email' => 'admin@example.com',
            'refresh_token' => 'refresh-token',
            'history_id' => '100',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'gmail-access-token']),
            'gmail.googleapis.com/gmail/v1/users/me/watch' => Http::response([
                'historyId' => '120',
                'expiration' => '1798000000000',
            ]),
        ]);

        app(ParspackInvoiceMonitor::class)->renewWatch($connection);

        $this->assertSame('100', $connection->fresh()->history_id);
        $this->assertNotNull($connection->fresh()->watch_expires_at);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://gmail.googleapis.com/gmail/v1/users/me/watch'
            && $request['topicName'] === 'projects/project-id/topics/parspack-mail');
    }
}

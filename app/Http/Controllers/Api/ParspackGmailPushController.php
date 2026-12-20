<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SyncParspackInvoicesJob;
use App\Models\GmailConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class ParspackGmailPushController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $audience = config('services.parspack_gmail.pubsub_audience');
        $serviceAccount = config('services.parspack_gmail.pubsub_service_account');
        $token = $request->bearerToken();
        if (blank($audience) || blank($serviceAccount) || blank($token)) {
            return response()->json(['message' => 'Push authentication is not configured.'], 401);
        }

        $tokenInfo = Http::connectTimeout(3)
            ->timeout(5)
            ->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $token]);

        if (! $tokenInfo->successful()
            || $tokenInfo->json('aud') !== $audience
            || $tokenInfo->json('email') !== $serviceAccount
            || ! filter_var($tokenInfo->json('email_verified'), FILTER_VALIDATE_BOOLEAN)) {
            return response()->json(['message' => 'Invalid Pub/Sub identity token.'], 401);
        }

        $connection = GmailConnection::query()->first();
        if (! $connection) {
            return response()->json(['message' => 'Gmail mailbox is not connected.'], 503);
        }

        $encodedData = $request->input('message.data');
        if (! is_string($encodedData)) {
            return response()->json(['message' => 'Missing Pub/Sub message data.'], 400);
        }

        $normalizedData = strtr($encodedData, '-_', '+/');
        $decodedData = base64_decode($normalizedData.str_repeat('=', (4 - (strlen($normalizedData) % 4)) % 4), true);
        $notification = is_string($decodedData) ? json_decode($decodedData, true) : null;
        if (! is_array($notification)
            || mb_strtolower((string) ($notification['emailAddress'] ?? '')) !== mb_strtolower((string) $connection->email)
            || blank($notification['historyId'] ?? null)) {
            return response()->json(['message' => 'Invalid Gmail notification payload.'], 400);
        }

        SyncParspackInvoicesJob::dispatch();

        return response()->json(['message' => 'Notification accepted.'], 202);
    }
}

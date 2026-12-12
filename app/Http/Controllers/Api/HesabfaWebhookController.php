<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\HesabfaService;
use App\Services\StockSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class HesabfaWebhookController extends Controller
{
    public function __construct(
        private HesabfaService $hesabfa,
        private StockSyncService $stockSync,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $secret = config('hesabfa.webhook_secret');
        if (empty($secret)) {
            Log::warning('Hesabfa webhook: webhook_secret not configured, rejecting request');

            return response()->json(['error' => 'Webhook not configured'], 503);
        }

        $providedSecret = $request->header('X-Webhook-Secret')
            ?? $request->input('secret');

        if ($providedSecret !== $secret) {
            Log::warning('Hesabfa webhook: invalid secret');

            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $data = $request->all();
        $eventType = $data['EventType'] ?? $data['eventType'] ?? null;

        if (! $eventType) {
            return response()->json(['message' => 'No event type']);
        }

        $response = match ($eventType) {
            'ItemQuantityChanged' => $this->handleQuantityChange($data),
            'ItemPriceChanged' => $this->handlePriceChange($data),
            default => response()->json(['message' => "Unhandled event: {$eventType}"]),
        };

        Log::info('Hesabfa webhook processed', [
            'event_type' => match ($eventType) {
                'ItemQuantityChanged', 'ItemPriceChanged' => $eventType,
                default => 'unhandled',
            },
            'status' => $response->getStatusCode(),
        ]);

        return $response;
    }

    public function test(): JsonResponse
    {
        return response()->json([
            'status' => 'ok',
            'message' => 'وب‌هوک حسابفا فعال است',
            'configured' => $this->hesabfa->isConfigured(),
        ]);
    }

    private function handleQuantityChange(array $data): JsonResponse
    {
        $itemCode = $data['ItemCode'] ?? $data['itemCode'] ?? null;
        $quantity = $data['Quantity'] ?? $data['quantity'] ?? null;

        if (! $itemCode || $quantity === null) {
            return response()->json(['error' => 'Missing ItemCode or Quantity'], 400);
        }

        $result = $this->stockSync->updateStockByItemCode((string) $itemCode, (int) $quantity);

        return response()->json($result);
    }

    private function handlePriceChange(array $data): JsonResponse
    {
        $itemCode = $data['ItemCode'] ?? $data['itemCode'] ?? null;
        $price = $data['Price'] ?? $data['price'] ?? null;

        if (! $itemCode || $price === null) {
            return response()->json(['error' => 'Missing ItemCode or Price'], 400);
        }

        $result = $this->stockSync->updatePriceByItemCode((string) $itemCode, (int) $price);

        return response()->json($result);
    }
}

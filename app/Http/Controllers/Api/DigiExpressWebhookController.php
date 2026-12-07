<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DigiExpressWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class DigiExpressWebhookController extends Controller
{
    public function handle(Request $request, DigiExpressWebhookService $webhookService): JsonResponse
    {
        Log::channel('digiexpress')->info('DigiExpress webhook received', [
            'method' => $request->method(),
            'url' => $request->fullUrl(),
            'headers' => $request->headers->all(),
            'raw_body' => $request->getContent(),
            'parsed_body' => $request->all(),
        ]);

        $expectedToken = (string) config('services.digiexpress.webhook_token');
        $providedToken = (string) ($request->header('X-DigiExpress-Token') ?: $request->header('Authorization'));

        if ($expectedToken === '' || $providedToken === '' || ! hash_equals($expectedToken, $providedToken)) {
            return $this->respond($request, ['message' => 'احراز هویت وب‌هوک نامعتبر است'], 401);
        }

        try {
            $payload = $request->validate([
                'progress_type' => ['required', 'string', 'max:150'],
                'shipment_status' => ['nullable', 'string', 'max:100'],
                'parcel_status' => ['nullable', 'string', 'max:100'],
                'occurred_at' => ['nullable', 'date'],
                'shipping_service_order_id' => ['nullable', 'string', 'max:100'],
                'shipping_service_shipment_id' => ['nullable', 'string', 'max:100'],
                'shipment_consignor_reference_id' => ['nullable', 'string', 'max:100'],
                'shipping_service_parcel_id' => ['nullable', 'string', 'max:100'],
                'parcel_shipping_code' => ['nullable', 'string', 'max:100'],
                'provider_barcode' => ['nullable', 'string', 'max:150'],
            ]);
        } catch (ValidationException $exception) {
            Log::channel('digiexpress')->warning('DigiExpress webhook validation failed', [
                'errors' => $exception->errors(),
                'raw_body' => $request->getContent(),
            ]);

            return $this->respond($request, [
                'message' => $exception->getMessage(),
                'errors' => $exception->errors(),
            ], 422);
        }

        if (! filled($payload['shipment_status'] ?? null)
            && ! filled($payload['parcel_status'] ?? null)
            && ! filled($request->input('provider_barcode'))) {
            return $this->respond($request, ['message' => 'وضعیت ارسال، وضعیت پارسل یا بارکد شرکت حمل الزامی است'], 422);
        }
        if (! filled($payload['shipment_consignor_reference_id'] ?? null)
            && ! filled($payload['shipping_service_shipment_id'] ?? null)
            && ! filled($payload['shipping_service_order_id'] ?? null)) {
            return $this->respond($request, ['message' => 'شناسه مرسوله برای تطبیق رخداد الزامی است'], 422);
        }

        try {
            $webhookService->receive($request->all());
        } catch (\Throwable $exception) {
            Log::channel('digiexpress')->error('DigiExpress webhook handler failed', [
                'payload' => $request->all(),
                'exception' => $exception->getMessage(),
            ]);

            return $this->respond($request, ['message' => 'خطا در پردازش وب‌هوک'], 500);
        }

        return $this->respond($request, ['received' => true]);
    }

    /** @param array<string, mixed> $body */
    private function respond(Request $request, array $body, int $status = 200): JsonResponse
    {
        $response = response()->json($body, $status);

        Log::channel('digiexpress')->info('DigiExpress webhook response sent', [
            'method' => $request->method(),
            'url' => $request->fullUrl(),
            'status' => $response->getStatusCode(),
            'headers' => $response->headers->all(),
            'body' => $body,
        ]);

        return $response;
    }
}

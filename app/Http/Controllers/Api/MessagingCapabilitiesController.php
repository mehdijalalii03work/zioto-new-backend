<?php

namespace App\Http\Controllers\Api;

use App\Services\BaleService;
use Illuminate\Http\JsonResponse;

class MessagingCapabilitiesController
{
    public function __invoke(BaleService $bale): JsonResponse
    {
        return response()->json([
            'bale_enabled' => $bale->enabled(),
            'bale_service_messages_enabled' => $bale->serviceMessagesEnabled(),
        ]);
    }
}

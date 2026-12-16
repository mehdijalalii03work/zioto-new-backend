<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePelleGoldToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expectedToken = config('services.pelle_gold.api_token');

        if (! is_string($expectedToken) || $expectedToken === '') {
            return response()->json([
                'message' => 'دسترسی API همکار پیکربندی نشده است',
                'error_code' => 'PARTNER_API_UNAVAILABLE',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $providedToken = $request->bearerToken();
        if (! is_string($providedToken) || ! hash_equals($expectedToken, $providedToken)) {
            return response()->json([
                'message' => 'توکن دسترسی نامعتبر است',
                'error_code' => 'TOKEN_INVALID',
            ], Response::HTTP_UNAUTHORIZED);
        }

        return $next($request);
    }
}

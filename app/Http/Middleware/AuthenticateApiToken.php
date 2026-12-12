<?php

namespace App\Http\Middleware;

use App\Support\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (! $token) {
            return response()->json(['message' => 'توکن احراز هویت ارسال نشده است', 'error_code' => 'TOKEN_MISSING'], 401);
        }

        $user = ApiToken::findUser($request, $token);

        if (! $user) {
            return response()->json(['message' => 'توکن نامعتبر است', 'error_code' => 'TOKEN_INVALID'], 401);
        }

        if (ApiToken::isExpired($user)) {
            return response()->json(['message' => 'توکن منقضی شده است، لطفاً مجدداً وارد شوید', 'error_code' => 'TOKEN_EXPIRED'], 401);
        }

        // Stateless API guard — no session involved.
        Auth::guard('api')->setUser($user);

        return $next($request);
    }
}

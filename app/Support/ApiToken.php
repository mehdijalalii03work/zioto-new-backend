<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

class ApiToken
{
    private const MAX_AGE_HOURS = 72;

    public static function findUser(Request $request, string $token): ?User
    {
        return User::withoutTenantScope()
            ->where('api_token_hash', hash('sha256', $token))
            ->where('platform', Platform::fromRequest($request))
            ->first();
    }

    public static function isExpired(User $user): bool
    {
        $issuedAt = $user->token_created_at;
        $now = now();

        return $issuedAt === null
            || $issuedAt->gt($now)
            || $issuedAt->lte($now->copy()->subHours(self::MAX_AGE_HOURS));
    }

    public static function authenticatedUser(Request $request): ?User
    {
        $token = $request->bearerToken();
        $user = $token ? self::findUser($request, $token) : null;

        return $user && ! self::isExpired($user) ? $user : null;
    }
}

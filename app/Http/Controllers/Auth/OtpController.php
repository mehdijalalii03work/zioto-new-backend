<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\SendOtpRequest;
use App\Http\Requests\Auth\ShahkarVerifyRequest;
use App\Http\Requests\Auth\VerifyOtpRequest;
use App\Http\Resources\UserResource;
use App\Jobs\SendWelcomeSms;
use App\Models\User;
use App\Services\BaleService;
use App\Services\MessageDeliveryService;
use App\Services\ShahkarService;
use App\Support\OtpChallenge;
use App\Support\Platform;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class OtpController extends Controller
{
    private const SHAHKAR_TOKEN_TTL = 1800;

    public function __construct(
        private readonly MessageDeliveryService $delivery,
        private readonly BaleService $bale,
        private readonly ShahkarService $shahkar
    ) {}

    public function send(SendOtpRequest $request): JsonResponse
    {
        $phone = $request->input('phone');
        $platform = Platform::fromRequest($request);
        $key = "otp:login:{$platform}:{$phone}";

        $channel = $request->input('channel', 'sms');
        if ($channel === 'bale' && ! $this->bale->enabled()) {
            return response()->json(['message' => 'ارسال بله غیرفعال است', 'error_code' => 'BALE_DISABLED'], 422);
        }

        $switch = $request->boolean('switch_channel');
        $code = $switch ? OtpChallenge::switchChannel($key, $channel) : OtpChallenge::issue($key, $channel);

        if ($code === null && $switch) {
            return response()->json([
                'message' => 'امکان تغییر مسیر کد وجود ندارد. دوباره درخواست کد کنید',
                'error_code' => 'OTP_SWITCH_UNAVAILABLE',
            ], 422);
        }

        if ($code === null) {
            return response()->json([
                'message' => 'کد تایید قبلی هنوز معتبر است، لطفاً پس از ۱۲۰ ثانیه دوباره تلاش کنید',
                'error_code' => 'OTP_STILL_VALID',
            ], 429);
        }

        try {
            $result = $this->delivery->sendOtp($phone, $code, $channel, (string) Str::uuid());
            $sent = $result === 'accepted';
        } catch (Throwable $exception) {
            if ($switch) {
                OtpChallenge::restoreChannel($key, $code, $channel);
            }
            try {
                Log::warning('OTP SMS delivery outcome is unknown', [
                    'phone_hash' => hash('sha256', $phone),
                    'exception' => $exception::class,
                ]);
            } catch (Throwable) {
                // The API must still return a controlled response if logging fails.
            }

            return response()->json([
                'message' => 'نتیجه ارسال پیامک نامشخص است. اگر کد را دریافت کردید از همان استفاده کنید؛ در غیر این صورت پس از ۱۲۰ ثانیه دوباره تلاش کنید.',
                'error_code' => 'SMS_OUTCOME_UNKNOWN',
            ], 503);
        }

        if ($channel === 'bale' && ! $sent) {
            return response()->json([
                'message' => 'دریافت کد با پیامک امکان‌پذیر است',
                'error_code' => 'BALE_FALLBACK_AVAILABLE',
                'expires_in' => OtpChallenge::remainingSeconds($key),
            ], 503);
        }

        if (! $sent) {
            if ($switch) {
                OtpChallenge::restoreChannel($key, $code, $channel);
            } else {
                OtpChallenge::discard($key, $code);
            }

            return response()->json([
                'message' => 'ارسال پیامک با مشکل مواجه شد، لطفا دقایقی دیگر تلاش کنید',
                'error_code' => 'SMS_FAILED',
            ], 503);
        }

        return response()->json([
            'message' => 'کد تایید با موفقیت ارسال شد',
            'expires_in' => OtpChallenge::remainingSeconds($key),
        ]);
    }

    public function verify(VerifyOtpRequest $request): JsonResponse
    {
        $phone = $request->input('phone');
        $code = $request->input('code');
        $platform = Platform::fromRequest($request);
        $key = "otp:login:{$platform}:{$phone}";

        if (! OtpChallenge::consume($key, $code)) {
            return response()->json([
                'message' => 'کد تایید نامعتبر یا منقضی شده است',
                'error_code' => 'OTP_INVALID',
            ], 422);
        }

        $user = User::withoutTenantScope()->where('phone', $phone)->where('platform', $platform)->first();

        if ($user) {
            $apiToken = Str::random(64);
            $user->update([
                'phone_verified_at' => now(),
                'api_token' => null,
                'api_token_hash' => hash('sha256', $apiToken),
                'token_created_at' => now(),
            ]);
            Auth::guard('api')->setUser($user);

            return response()->json([
                'message' => 'با موفقیت وارد شدید',
                'token' => $apiToken,
                'user' => new UserResource($user),
            ]);
        }

        $token = Str::random(64);
        Cache::put("shahkar_register_token:{$token}", ['phone' => $phone, 'platform' => $platform], self::SHAHKAR_TOKEN_TTL);

        return response()->json([
            'message' => 'کد تایید شد',
            'requires_registration' => true,
            'token' => $token,
        ]);
    }

    public function shahkarVerify(ShahkarVerifyRequest $request): JsonResponse
    {
        $token = $request->input('token');
        $nationalCode = $request->input('national_code');
        $birthDate = $request->input('birth_date');
        $firstName = trim($request->input('first_name'));
        $lastName = trim($request->input('last_name'));

        $platform = Platform::fromRequest($request);
        $key = "shahkar_register_token:{$token}";
        $registerData = Cache::lock($key.':lock', 10)->get(function () use ($key, $platform): ?array {
            $data = Cache::get($key);
            if (! is_array($data) || ($data['platform'] ?? null) !== $platform) {
                return null;
            }

            Cache::forget($key);

            return $data;
        });
        $phone = $registerData['phone'] ?? null;

        if (! $phone) {
            return response()->json([
                'message' => 'توکن نامعتبر یا منقضی شده است، لطفاً مجدداً وارد شوید',
                'error_code' => 'TOKEN_EXPIRED',
            ], 422);
        }

        // The platform is bound to the registration token so a user can
        // register on main and nopay independently with the same phone.
        $existingUser = User::withoutTenantScope()
            ->where('national_code', $nationalCode)
            ->where('platform', $platform)
            ->first();
        if ($existingUser) {
            return response()->json([
                'message' => 'این کد ملی قبلاً ثبت شده است',
                'error_code' => 'NATIONAL_CODE_DUPLICATE',
            ], 422);
        }

        $normalizedMobile = $this->normalizeMobile($phone);

        // Cost saving: if this exact phone + national code was already
        // shahkar-verified on ANOTHER platform, reuse that verification
        // instead of calling the shahkar API again (each call costs money).
        $verifiedOnOtherPlatform = User::withoutTenantScope()
            ->where('national_code', $nationalCode)
            ->where('phone', $normalizedMobile)
            ->where('platform', '!=', $platform)
            ->where('shahkar_verified', true)
            ->exists();

        if (! $verifiedOnOtherPlatform) {
            $result = $this->shahkar->verify($nationalCode, $normalizedMobile);

            if (! $result['success']) {
                $errorCode = $result['reason'] === 'rate_limit' ? 'RATE_LIMITED' : 'SHAHKAR_FAILED';

                return response()->json([
                    'message' => $result['message'] ?? 'خطا در احراز هویت',
                    'error_code' => $errorCode,
                ], 422);
            }

            if (! ($result['matched'] ?? false)) {
                return response()->json([
                    'message' => 'کد ملی و شماره موبایل مطابقت ندارند',
                    'error_code' => 'NATIONAL_CODE_MISMATCH',
                ], 422);
            }
        }

        $apiToken = Str::random(64);

        $user = User::create([
            'name' => $firstName.' '.$lastName,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'father_name' => null,
            'gender' => null,
            'birth_place' => null,
            'phone' => $phone,
            'email' => null,
            'password' => Hash::make(Str::random(32)),
            'phone_verified_at' => now(),
            'national_code' => $nationalCode,
            'shahkar_verified' => true,
            'identity_verification_status' => 'pending',
            'identity_verified_at' => null,
            'birth_date' => $birthDate,
            'platform' => $platform,
            'api_token' => null,
            'api_token_hash' => hash('sha256', $apiToken),
            'token_created_at' => now(),
        ]);

        Auth::guard('api')->setUser($user);

        try {
            SendWelcomeSms::dispatch($user->phone, $user->name);
        } catch (Throwable $exception) {
            try {
                report($exception);
            } catch (Throwable) {
                // A queue or reporting failure must not change the successful registration response.
            }
        }

        return response()->json([
            'message' => 'احراز هویت با موفقیت انجام شد',
            'token' => $apiToken,
            'user' => new UserResource($user),
        ]);
    }

    public function logout(): JsonResponse
    {
        // Token-based (Bearer) auth: logging out means revoking the token.
        // There is no session/cookie to invalidate in this stateless API.
        $user = Auth::user();

        if ($user) {
            $user->update([
                'api_token' => null,
                'api_token_hash' => null,
                'token_created_at' => null,
            ]);
        }

        return response()->json([
            'message' => 'با موفقیت خارج شدید',
        ]);
    }

    private function normalizeMobile(string $phone): string
    {
        $phone = preg_replace('/[^0-9]/', '', $phone);

        if (strlen($phone) === 13 && str_starts_with($phone, '98')) {
            $phone = '0'.substr($phone, 2);
        }

        if (strlen($phone) === 12 && str_starts_with($phone, '+98')) {
            $phone = '0'.substr($phone, 3);
        }

        return $phone;
    }
}

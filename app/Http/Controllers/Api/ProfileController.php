<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\BaleService;
use App\Services\MessageDeliveryService;
use App\Services\ShahkarService;
use App\Support\OtpChallenge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class ProfileController extends Controller
{
    public function __construct(
        private readonly MessageDeliveryService $delivery,
        private readonly ShahkarService $shahkar
    ) {}

    public function show(): JsonResponse
    {
        $user = Auth::user();

        return response()->json([
            'user' => new UserResource($user),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $user = Auth::user();

        $validated = $request->validate([
            'service_message_channel' => ['sometimes', 'string', Rule::in(['sms', 'bale'])],
            'first_name' => ['sometimes', 'string', 'min:2', 'max:50'],
            'last_name' => ['sometimes', 'string', 'min:2', 'max:50'],
            'email' => ['sometimes', 'nullable', 'email', Rule::unique('users')->ignore($user->id)],
            'birth_date' => ['sometimes', 'nullable', 'date', 'before:today'],
        ]);

        if (($validated['service_message_channel'] ?? null) === 'bale' && ! app(BaleService::class)->serviceMessagesEnabled()) {
            return response()->json(['message' => 'بله غیرفعال است', 'error_code' => 'BALE_DISABLED'], 422);
        }

        $identityFields = array_intersect(array_keys($validated), ['first_name', 'last_name', 'birth_date']);
        $identityLock = null;
        if ($identityFields !== []) {
            $identityLock = Cache::lock('identity-verification:user:'.$user->id, 90);
            if (! $identityLock->get()) {
                return response()->json([
                    'message' => 'استعلام هویتی شما در حال انجام است. لطفاً چند لحظه دیگر تلاش کنید',
                    'error_code' => 'IDENTITY_VERIFICATION_IN_PROGRESS',
                ], 409);
            }
        }

        try {
            if ($identityLock !== null) {
                $user->refresh();
            }

            if ($user->isIdentityVerified() && $identityFields !== []) {
                return response()->json([
                    'message' => 'اطلاعات هویتی پس از احراز هویت قابل تغییر نیست',
                    'error_code' => 'IDENTITY_VERIFIED',
                ], 422);
            }

            $data = [];
            if (isset($validated['service_message_channel'])) {
                $data['service_message_channel'] = $validated['service_message_channel'];
            }
            $birthDateChanged = false;

            if ($request->has('first_name')) {
                $data['first_name'] = $validated['first_name'];
            }

            if ($request->has('last_name')) {
                $data['last_name'] = $validated['last_name'];
            }

            $firstName = $validated['first_name'] ?? $user->first_name;
            $lastName = $validated['last_name'] ?? $user->last_name;
            if ($request->has('first_name') || $request->has('last_name')) {
                $data['name'] = trim($firstName.' '.$lastName);
            }

            if ($request->has('email')) {
                $data['email'] = $validated['email'] ?: null;
            }

            if ($request->has('birth_date') && $validated['birth_date'] !== $user->birth_date) {
                $data['birth_date'] = $validated['birth_date'];
                $birthDateChanged = true;
            }

            if ($birthDateChanged) {
                $data['identity_verification_status'] = 'pending';
                $data['identity_verified_at'] = null;
            }

            $user->update($data);

            return response()->json([
                'message' => 'اطلاعات با موفقیت بروزرسانی شد',
                'user' => new UserResource($user->fresh()),
            ]);
        } finally {
            $identityLock?->release();
        }
    }

    public function changePhoneSendOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'regex:/^09\d{9}$/'],
            'channel' => ['sometimes', 'string', Rule::in(['sms', 'bale'])],
            'switch_token' => ['sometimes', 'string', 'size:64'],
        ]);

        $newPhone = $validated['phone'];
        $user = Auth::user();

        if ($newPhone === $user->phone) {
            return response()->json([
                'message' => 'شماره جدید با شماره فعلی یکسان است',
                'error_code' => 'PHONE_SAME',
            ], 422);
        }

        $existingUser = User::withoutTenantScope()
            ->where('phone', $newPhone)
            ->where('platform', $user->platform)
            ->where('id', '!=', $user->id)
            ->first();
        if ($existingUser) {
            return response()->json([
                'message' => 'این شماره تلفن قبلاً ثبت شده است',
                'error_code' => 'PHONE_DUPLICATE',
            ], 422);
        }

        $channel = $validated['channel'] ?? 'sms';
        if ($channel === 'bale' && ! app(BaleService::class)->enabled()) {
            return response()->json(['message' => 'ارسال بله غیرفعال است', 'error_code' => 'BALE_DISABLED'], 422);
        }

        $key = "otp:change-phone:{$user->platform}:{$user->id}:{$newPhone}";
        $switchToken = $validated['switch_token'] ?? null;
        if ($switchToken !== null) {
            $previous = Cache::get("change_phone_token:{$switchToken}");
            if (! is_array($previous) || $previous['phone'] !== $newPhone
                || $previous['user_id'] !== $user->id || $previous['platform'] !== $user->platform
                || $previous['token_hash'] !== $user->api_token_hash) {
                return response()->json(['message' => 'درخواست نامعتبر است', 'error_code' => 'TOKEN_EXPIRED'], 422);
            }
        }
        $code = $switchToken !== null ? OtpChallenge::switchChannel($key, $channel) : OtpChallenge::issue($key, $channel);

        if ($code === null && $switchToken !== null) {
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

        $token = $switchToken ?? Str::random(64);
        $tokenKey = "change_phone_token:{$token}";
        Cache::put($tokenKey, [
            'phone' => $newPhone,
            'user_id' => $user->id,
            'platform' => $user->platform,
            'token_hash' => $user->api_token_hash,
        ], max(1, OtpChallenge::remainingSeconds($key)));

        try {
            $result = $this->delivery->sendOtp($newPhone, $code, $channel, (string) Str::uuid());
            $sent = $result === 'accepted';
        } catch (Throwable $exception) {
            if ($switchToken !== null) {
                OtpChallenge::restoreChannel($key, $code, $channel);
            }
            try {
                Log::warning('Change-phone OTP SMS delivery outcome is unknown', [
                    'phone_hash' => hash('sha256', $newPhone),
                    'exception' => $exception::class,
                ]);
            } catch (Throwable) {
                // The API must still return a controlled response if logging fails.
            }

            return response()->json([
                'message' => 'نتیجه ارسال پیامک نامشخص است. اگر کد را دریافت کردید از همان استفاده کنید؛ در غیر این صورت پس از ۱۲۰ ثانیه دوباره تلاش کنید.',
                'error_code' => 'SMS_OUTCOME_UNKNOWN',
                'token' => $token,
            ], 503);
        }

        if ($channel === 'bale' && ! $sent) {
            return response()->json([
                'message' => 'دریافت کد با پیامک امکان‌پذیر است',
                'fallback_available' => true,
                'token' => $token,
                'expires_in' => OtpChallenge::remainingSeconds($key),
            ]);
        }

        if (! $sent) {
            if ($switchToken !== null) {
                OtpChallenge::restoreChannel($key, $code, $channel);
            } else {
                OtpChallenge::discard($key, $code);
                Cache::forget($tokenKey);
            }

            return response()->json([
                'message' => 'ارسال پیامک با مشکل مواجه شد، لطفا دقایقی دیگر تلاش کنید',
                'error_code' => 'SMS_FAILED',
            ], 503);
        }

        return response()->json([
            'message' => 'کد تایید با موفقیت ارسال شد',
            'token' => $token,
            'expires_in' => OtpChallenge::remainingSeconds($key),
        ]);
    }

    public function changePhoneVerify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'code' => ['required', 'string', 'size:5', 'regex:/^[0-9]{5}$/D'],
        ]);

        $token = $validated['token'];
        $code = $validated['code'];

        $user = Auth::user();
        $tokenKey = "change_phone_token:{$token}";
        $challenge = Cache::get($tokenKey);
        if (! is_array($challenge)
            || $challenge['user_id'] !== $user->id
            || $challenge['platform'] !== $user->platform
            || $challenge['token_hash'] !== $user->api_token_hash) {
            return response()->json([
                'message' => 'توکن نامعتبر یا منقضی شده است، لطفاً مجدداً تلاش کنید',
                'error_code' => 'TOKEN_EXPIRED',
            ], 422);
        }

        $newPhone = $challenge['phone'];
        $otpKey = "otp:change-phone:{$user->platform}:{$user->id}:{$newPhone}";
        if (! OtpChallenge::consume($otpKey, $code)) {
            return response()->json([
                'message' => 'کد تایید نامعتبر یا منقضی شده است',
                'error_code' => 'OTP_INVALID',
            ], 422);
        }

        Cache::forget($tokenKey);

        $normalizedMobile = $this->normalizeMobile($newPhone);
        $result = $this->shahkar->verify($user->national_code, $normalizedMobile);

        if (! $result['success']) {
            return response()->json([
                'message' => $result['message'] ?? 'خطا در احراز هویت',
                'error_code' => 'SHAHKAR_FAILED',
            ], 422);
        }

        if (! ($result['matched'] ?? false)) {
            return response()->json([
                'message' => 'شماره موبایل جدید با کد ملی شما مطابقت ندارد',
                'error_code' => 'PHONE_MISMATCH',
            ], 422);
        }

        $user->update([
            'phone' => $newPhone,
            'phone_verified_at' => now(),
        ]);

        return response()->json([
            'message' => 'شماره تلفن با موفقیت تغییر کرد',
            'user' => [
                'id' => $user->id,
                'phone' => $user->phone,
            ],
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

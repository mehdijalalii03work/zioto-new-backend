<?php

use App\Http\Controllers\Api\AddressController;
use App\Http\Controllers\Api\AgencyRequestController;
use App\Http\Controllers\Api\BlogController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\ContactMessageController;
use App\Http\Controllers\Api\DigiExpressWebhookController;
use App\Http\Controllers\Api\DiscountCodeController;
use App\Http\Controllers\Api\HesabfaWebhookController;
use App\Http\Controllers\Api\LocationController;
use App\Http\Controllers\Api\MessagingCapabilitiesController;
use App\Http\Controllers\Api\OrderSubmitController;
use App\Http\Controllers\Api\ParspackGmailPushController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PelleGoldProductController;
use App\Http\Controllers\Api\PriceBoardController;
use App\Http\Controllers\Api\ProductCategoryController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\RigeController;
use App\Http\Controllers\Api\ShippingController;
use App\Http\Controllers\Api\TapsiWebhookController;
use App\Http\Controllers\Api\TokenikoSilverManualPriceController;
use App\Http\Controllers\Api\WishlistController;
use App\Http\Controllers\Auth\OtpController;
use App\Models\Setting;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Stateless JSON API. Authentication is token-based (auth.token) —
| no session/cookie middleware is needed here.
|
*/

Route::prefix('auth')->group(function () {
    Route::post('/send-otp', [OtpController::class, 'send'])->middleware('throttle:otp');
    Route::post('/verify-otp', [OtpController::class, 'verify'])->middleware('throttle:otp-verify');
    Route::post('/shahkar-verify', [OtpController::class, 'shahkarVerify'])->middleware('throttle:shahkar');
    Route::post('/logout', [OtpController::class, 'logout'])->middleware('auth.token');
});

Route::get('/profile', [ProfileController::class, 'show'])->middleware('auth.token');
Route::put('/profile', [ProfileController::class, 'update'])->middleware('auth.token');
Route::post('/profile/change-phone/send-otp', [ProfileController::class, 'changePhoneSendOtp'])->middleware('auth.token', 'throttle:otp');
Route::post('/profile/change-phone/verify', [ProfileController::class, 'changePhoneVerify'])->middleware('auth.token', 'throttle:phone-change-verify');

Route::middleware('auth.token', 'throttle:30,1')->prefix('addresses')->group(function () {
    Route::get('/', [AddressController::class, 'index']);
    Route::post('/', [AddressController::class, 'store']);
    Route::get('/{address}', [AddressController::class, 'show']);
    Route::put('/{address}', [AddressController::class, 'update']);
    Route::delete('/{address}', [AddressController::class, 'destroy']);
    Route::put('/{address}/default', [AddressController::class, 'setDefault']);
});

Route::prefix('locations')->group(function () {
    Route::get('/provinces', [LocationController::class, 'provinces']);
    Route::get('/provinces/{province}/cities', [LocationController::class, 'cities']);
});

Route::prefix('shipping')->group(function () {
    Route::get('/methods', [ShippingController::class, 'methods'])->middleware('auth.token');
    Route::get('/methods/{id}', [ShippingController::class, 'show']);
    Route::post('/calculate', [ShippingController::class, 'calculate']);
});

Route::get('/orders', [OrderSubmitController::class, 'index'])->middleware('auth.token');
Route::middleware('auth.token', 'throttle:10,1')->post('/orders/verify-identity', [OrderSubmitController::class, 'verifyIdentityForCheckout']);
Route::get('/orders/{orderId}', [OrderSubmitController::class, 'show'])->middleware('auth.token');
Route::get('/orders/{orderId}/notes', [OrderSubmitController::class, 'notes'])->middleware('auth.token');
Route::middleware('auth.token', 'throttle:10,1')->post('/orders', [OrderSubmitController::class, 'store']);
Route::middleware('auth.token', 'throttle:20,1')->post('/discount-codes/validate', [DiscountCodeController::class, 'validate']);

Route::middleware('auth.token')->prefix('wishlist')->group(function () {
    Route::get('/', [WishlistController::class, 'index']);
    Route::post('/', [WishlistController::class, 'store']);
    Route::delete('/{productId}', [WishlistController::class, 'destroy']);
    Route::post('/toggle', [WishlistController::class, 'toggle']);
});

Route::prefix('hesabfa')->group(function () {
    Route::post('/webhook', [HesabfaWebhookController::class, 'handle'])->name('hesabfa.webhook')->middleware('throttle:60,1');
    Route::get('/webhook', [HesabfaWebhookController::class, 'test']);
});

Route::post('/hooks/parspack/gmail', [ParspackGmailPushController::class, 'handle'])
    ->middleware('throttle:120,1')
    ->name('parspack.gmail.push');

Route::prefix('tapsi')->group(function () {
    Route::post('/webhook', [TapsiWebhookController::class, 'handle'])->name('tapsi.webhook')->middleware('throttle:60,1');
    Route::get('/webhook', [TapsiWebhookController::class, 'test']);
});

Route::prefix('digiexpress')->group(function () {
    Route::post('/webhook', [DigiExpressWebhookController::class, 'handle'])
        ->name('digiexpress.webhook')
        ->middleware('throttle:60,1');
});

Route::get('/price-board', [PriceBoardController::class, 'index']);
Route::post('/price-board/refresh', [PriceBoardController::class, 'refresh'])->middleware('throttle:10,1');
Route::post('/tokeniko/pricing/silver9999-manual', TokenikoSilverManualPriceController::class)
    ->name('tokeniko.pricing.silver9999-manual')
    ->middleware('throttle:10,1');

Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{id}', [ProductController::class, 'show']);
Route::post('/products/{id}/view', [ProductController::class, 'recordView'])->middleware('throttle:60,1');
Route::get('/categories', [ProductCategoryController::class, 'index']);
Route::get('/categories/{slug}', [ProductCategoryController::class, 'show']);

Route::middleware(['auth.pelle-gold', 'throttle:60,1'])
    ->get('/pellegold/products', [PelleGoldProductController::class, 'index']);

Route::get('/settings/tax', function () {
    return response()->json([
        'tax_rate' => Setting::getValue('tax_rate', 9),
    ]);
});

Route::prefix('blog')->group(function () {
    Route::get('/posts', [BlogController::class, 'posts']);
    Route::get('/posts/{slugOrId}', [BlogController::class, 'post']);
    Route::get('/categories', [BlogController::class, 'categories']);
});

Route::middleware('throttle:5,1')->post('/contact', [ContactMessageController::class, 'store']);
Route::middleware('throttle:5,1')->post('/agency-requests', [AgencyRequestController::class, 'store']);

Route::middleware('auth.token', 'throttle:60,1')->prefix('cart')->group(function () {
    Route::get('/', [CartController::class, 'index']);
    Route::post('/', [CartController::class, 'store']);
    Route::put('/{productId}', [CartController::class, 'update']);
    Route::delete('/{productId}', [CartController::class, 'destroy']);
    Route::delete('/', [CartController::class, 'clear']);
});

Route::post('/payment/calculate-fee', [PaymentController::class, 'calculateFee'])->middleware('auth.token');

Route::prefix('payment')->group(function () {
    Route::match(['get', 'post'], '/link/return', static fn () => response('به سایت برگشتید. نتیجهٔ پرداخت پس از استعلام سداد مشخص می‌شود.', 200, ['Content-Type' => 'text/plain; charset=UTF-8']))->name('payment.link.return');
    Route::post('/init', [PaymentController::class, 'init'])->middleware('auth.token');
    Route::match(['get', 'post'], '/callback/sadad', [PaymentController::class, 'callbackSadad'])->name('payment.callback.sadad');
    Route::match(['get', 'post'], '/callback', [PaymentController::class, 'callbackByToken'])->name('payment.callback.bare');
    Route::match(['get', 'post'], '/callback/{orderId}/{gateway}', [PaymentController::class, 'callback'])->name('payment.callback');
    Route::get('/status/{orderId}', [PaymentController::class, 'status'])->middleware('auth.token');
});

Route::prefix('rige')->group(function () {
    Route::get('/products', [RigeController::class, 'products'])->middleware('throttle:60,1');
    Route::get('/categories', [RigeController::class, 'categories'])->middleware('throttle:60,1');
    Route::get('/variants/{identifier}', [RigeController::class, 'variants'])->middleware('throttle:60,1');
});

Route::get('/messaging/capabilities', MessagingCapabilitiesController::class);

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CalculateFeeRequest;
use App\Http\Requests\InitPaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Cart;
use App\Models\ShippingMethod;
use App\Models\ShippingRate;
use App\Payment\Drivers\Sib\SibClient;
use App\Services\DiscountCodeService;
use App\Services\InstallmentService;
use App\Services\OrderSmsNotificationService;
use App\Services\Pricing\DynamicPriceService;
use App\Services\Pricing\SalesRestrictionService;
use App\Services\RahkaranInventoryService;
use App\Support\InventorySource;
use App\Support\Platform;
use App\Support\TenantScope;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;
use Modules\Product\Models\Product;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Payment as ShetabitPayment;
use Shetabit\Multipay\Receipt;

class PaymentController extends Controller
{
    public function __construct(
        private readonly DiscountCodeService $discountCodeService,
        private readonly DynamicPriceService $dynamicPrice,
        private readonly SalesRestrictionService $salesRestrictions,
        private readonly OrderSmsNotificationService $orderSmsNotifications,
    ) {}

    public function calculateFee(CalculateFeeRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();

        $baseTotal = 0;
        $totalWeight = 0;
        foreach ($validated['items'] as $item) {
            $product = Product::findOrFail($item['product_id']);
            $unitPrice = $this->dynamicPrice->priceFor($product, $user->id) ?? (float) $product->price;
            $baseTotal += $unitPrice * $item['quantity'];
            $totalWeight += ($product->weight ?? 0) * $product->pack_size * $item['quantity'];
        }

        $address = empty($validated['user_address_id']) ? null : $user->addresses()->find($validated['user_address_id']);
        $shippingCost = $this->calculateShippingCost(
            $validated['shipping_method_id'],
            $totalWeight,
            $baseTotal,
            $address?->province_id,
            $address?->city_id
        );

        $baseTotal += $shippingCost;

        $discountAmount = 0;
        if (filled($validated['discount_code'] ?? null)) {
            $discountResult = $this->discountCodeService->validate(
                $validated['discount_code'],
                $user,
                Platform::fromRequest($request),
            );

            if ($discountResult['error']) {
                return response()->json([
                    'message' => $discountResult['error'],
                    'error_code' => 'DISCOUNT_CODE_INVALID',
                ], 422);
            }

            $discountAmount = min((int) $discountResult['code']->discount_amount, $baseTotal);
            $baseTotal -= $discountAmount;
        }

        $isFeeGateway = InstallmentService::isFeeGateway($validated['gateway']);
        $feeAmount = 0;

        if ($isFeeGateway) {
            $feeAmount = InstallmentService::calculateFee((int) $baseTotal);
        }

        return response()->json([
            'base_total' => (int) $baseTotal,
            'shipping_cost' => $shippingCost,
            'discount_amount' => $discountAmount,
            'fee_amount' => $feeAmount,
            'total_with_fee' => (int) $baseTotal + $feeAmount,
        ]);
    }

    public function init(InitPaymentRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $order = Order::with(['user', 'address'])
            ->where('user_id', $request->user('api')->getAuthIdentifier())
            ->where('platform', $request->user('api')->platform)
            ->findOrFail($validated['order_id']);

        return Cache::lock('payment-init:'.$order->id, 120)->get(
            fn (): JsonResponse => $this->initForOrder($order->refresh(), $validated),
        ) ?: response()->json(['message' => 'درخواست پرداخت قبلاً ثبت شده است', 'error_code' => 'PAYMENT_ALREADY_INITIATED'], 422);
    }

    /** @param array{order_id: int, gateway: string} $validated */
    private function initForOrder(Order $order, array $validated): JsonResponse
    {
        if ($order->payment_status === 'paid') {
            return response()->json(['message' => 'سفارش قبلاً پرداخت شده', 'error_code' => 'ORDER_ALREADY_PAID'], 422);
        }

        if (in_array($order->status, ['cancelled', 'expired'])) {
            return response()->json(['message' => 'سفارش لغو شده یا منقضی شده است', 'error_code' => 'ORDER_NOT_ACTIVE'], 422);
        }

        if ($validated['gateway'] === 'digipay' && ! config('payment.drivers.digipay.checkoutEnabled')) {
            return response()->json(['message' => 'درگاه پرداخت در دسترس نیست', 'error_code' => 'GATEWAY_UNAVAILABLE'], 422);
        }

        if ($validated['gateway'] === 'sadad' && (! config('payment.drivers.sadad.checkoutEnabled')
            || blank(config('payment.drivers.sadad.merchantId'))
            || blank(config('payment.drivers.sadad.terminalId'))
            || blank(config('payment.drivers.sadad.key')))) {
            return response()->json(['message' => 'درگاه پرداخت در دسترس نیست', 'error_code' => 'GATEWAY_UNAVAILABLE'], 422);
        }

        if ($validated['gateway'] === 'sib' && (! config('payment.drivers.sib.checkoutEnabled')
            || config('payment.drivers.sib.graceMinutes') < 1
            || ! config('payment.drivers.sib.baseUrl')
            || ! config('payment.drivers.sib.token')
            || ! config('payment.drivers.sib.merchantCode'))) {
            return response()->json(['message' => 'درگاه پرداخت در دسترس نیست', 'error_code' => 'GATEWAY_UNAVAILABLE'], 422);
        }

        $order->load('items.product:id,name,price,is_nopay,weight,price_board_item,price_type,labor_coefficients,category_id,metal_type,pack_size,tokeniko_sku');

        foreach ($order->items as $orderItem) {
            $product = $orderItem->product;
            if (! $product) {
                continue;
            }

            if (($reason = $this->salesRestrictions->blockedReason($product)) !== null) {
                return response()->json([
                    'message' => $this->salesRestrictions->humanMessage($reason),
                    'error_code' => match ($reason) {
                        'product_disabled' => 'PRODUCT_SALES_DISABLED',
                        'category_disabled' => 'CATEGORY_SALES_DISABLED',
                        'outside_hours' => 'OUTSIDE_SALES_HOURS',
                        default => 'PRODUCT_NOT_PURCHASABLE',
                    },
                ], 422);
            }
        }

        $existingPending = Payment::where('order_id', $order->id)
            ->whereIn('status', ['processing', Payment::AWAITING_VERIFICATION])
            ->first();

        if ($existingPending) {
            return response()->json(['message' => 'درخواست پرداخت قبلاً ثبت شده است', 'error_code' => 'PAYMENT_ALREADY_INITIATED'], 422);
        }

        if ($validated['gateway'] !== 'sib') {
            Payment::where('order_id', $order->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'failed',
                    'gateway_response' => [
                        'error' => 'درخواست پرداخت قبلی با تلاش مجدد مشتری جایگزین شد.',
                    ],
                    'description' => 'درخواست قبلی با تلاش مجدد جایگزین شد',
                    'updated_at' => now(),
                ]);
        }

        if ($validated['gateway'] === 'nopay') {
            $order->load('items.product:id,is_nopay');

            if ($order->items->contains(fn ($item) => ! $item->product?->is_nopay)) {
                return response()->json([
                    'message' => 'برخی محصولات سفارش برای پرداخت اقساطی نوپی در دسترس نیستند',
                    'error_code' => 'PRODUCT_NOT_ELIGIBLE_FOR_NOPAY',
                ], 422);
            }
        }

        if (InventorySource::usesRahkaranInventory()) {
            try {
                $reserved = DB::transaction(function () use ($order): bool {
                    $lockedOrder = Order::withoutTenantScope()->lockForUpdate()->findOrFail($order->id);
                    if ($lockedOrder->status !== 'pending' || $lockedOrder->payment_status === 'paid'
                        || $lockedOrder->created_at->copy()->addMinutes(20)->lte(now())) {
                        return false;
                    }

                    return app(RahkaranInventoryService::class)->reserveForOrder($lockedOrder);
                }, attempts: 3);
            } catch (DomainException $exception) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'error_code' => 'INSUFFICIENT_STOCK',
                ], 422);
            }

            if (! $reserved) {
                return response()->json(['message' => 'مهلت پرداخت سفارش پایان یافته است', 'error_code' => 'ORDER_NOT_ACTIVE'], 422);
            }
        } else {
            $stockCheck = $this->validateOrderStock($order);
            if (! $stockCheck['valid']) {
                return response()->json([
                    'message' => 'موجودی برخی محصولات کافی نیست: '.$stockCheck['product'],
                    'error_code' => 'INSUFFICIENT_STOCK',
                    'products' => $stockCheck['items'] ?? [],
                ], 422);
            }
        }

        if ($validated['gateway'] === 'sib') {
            return $this->startSibPayment($order);
        }

        $nationalCode = $order->user?->national_code ?? '';
        $phone = $order->user?->phone ?? '';

        // Nopay gateway requires the return URL to match the merchant panel's
        // registered URL1 (Silent Response) exactly — no orderId/gateway suffix.
        $invoice = new Invoice;
        $callbackUrl = $validated['gateway'] === 'nopay'
            ? config('payment.drivers.nopay.callbackUrl') ?: route('payment.callback', ['orderId' => $order->id, 'gateway' => 'nopay'])
            : route('payment.callback', ['orderId' => $order->id, 'gateway' => $validated['gateway']]);

        if ($validated['gateway'] === 'sadad') {
            $callbackUrl = route('payment.callback.sadad');
        }

        if ($validated['gateway'] === 'kamanlend') {
            $callbackUrl = route('payment.callback', [
                'orderId' => $order->id,
                'gateway' => 'kamanlend',
                'attempt' => $invoice->getUuid(),
            ]);
        }

        $frontendUrl = $this->frontendUrlFor($validated['gateway']);
        $redirectToFrontend = $frontendUrl.'/confirm?order_id='.$order->id;

        $invoice->amount($order->total_amount)->detail([
            'orderId' => $order->id,
            'orderNumber' => $order->order_number,
            'phone' => $phone,
            'nationalCode' => $nationalCode,
            'description' => 'پرداخت سفارش '.$order->order_number,
            'redirectionUrl' => $redirectToFrontend,
        ]);

        Log::channel('payment')->info('Payment init started', [
            'order_id' => $order->id,
            'gateway' => $validated['gateway'],
            'total_amount' => $order->total_amount,
        ]);

        try {
            $paymentConfig = config('payment');
            $payment = new ShetabitPayment($paymentConfig);
            $payment->via($validated['gateway']);

            $capturedTransactionId = null;

            $form = $payment->callbackUrl($callbackUrl)
                ->purchase($invoice, function ($driver, $transactionId) use (&$capturedTransactionId, $order, $validated, $invoice) {
                    $capturedTransactionId = $transactionId;

                    Payment::create([
                        'user_id' => $order->user_id,
                        'order_id' => $order->id,
                        'platform' => $order->platform,
                        'transaction_id' => $transactionId,
                        'merchant_attempt_id' => $invoice->getUuid(),
                        'amount' => $order->total_amount,
                        'payment_method' => $order->payment_method,
                        'gateway' => $validated['gateway'],
                        'status' => 'pending',
                        'description' => 'در انتظار پرداخت',
                    ]);
                })
                ->pay();

            Log::channel('payment')->info('Payment init success', [
                'order_id' => $order->id,
                'gateway' => $validated['gateway'],
                'transaction_id' => $capturedTransactionId,
            ]);

            return response()->json([
                'payment_url' => $validated['gateway'] === 'sadad'
                    ? url()->query($form->getAction(), $form->getInputs())
                    : $form->getAction(),
                'transaction_id' => $capturedTransactionId,
            ]);

        } catch (PurchaseFailedException $e) {
            $context = [
                'order_id' => $order->id,
                'gateway' => $validated['gateway'],
                'total_amount' => $order->total_amount,
                'exception_type' => $e::class,
            ];

            if ($validated['gateway'] === 'sadad') {
                $context['callback_url'] = $callbackUrl;
                $context['exception_message'] = mb_substr(strip_tags($e->getMessage()), 0, 500);
                $context['exception_code'] = $e->getCode();
            }

            Log::channel('payment')->error('Payment init PurchaseFailedException', $context);

            return response()->json(['message' => 'خطا در ایجاد درخواست پرداخت', 'error_code' => 'PAYMENT_FAILED'], 500);
        } catch (\Exception $e) {
            $context = [
                'order_id' => $order->id,
                'gateway' => $validated['gateway'],
                'total_amount' => $order->total_amount,
                'exception_type' => $e::class,
            ];

            if ($validated['gateway'] === 'sadad') {
                $context['callback_url'] = $callbackUrl;
                $context['exception_message'] = mb_substr(strip_tags($e->getMessage()), 0, 500);
                $context['exception_code'] = $e->getCode();
            }

            Log::channel('payment')->error('Payment init Exception', $context);

            return response()->json(['message' => 'خطای غیرمنتظره هنگام ایجاد درخواست پرداخت', 'error_code' => 'PAYMENT_ERROR'], 500);
        }
    }

    private function startSibPayment(Order $order): JsonResponse
    {
        $invoice = new Invoice;
        $attempt = DB::transaction(function () use ($order, $invoice): ?Payment {
            $lockedOrder = Order::withoutTenantScope()->lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->status !== 'pending' || $lockedOrder->payment_status === 'paid'
                || $lockedOrder->created_at->copy()->addMinutes(20)->lte(now())
                || $lockedOrder->payments()->withoutGlobalScope(TenantScope::class)
                    ->whereIn('status', ['pending', 'processing', Payment::AWAITING_VERIFICATION])->exists()) {
                return null;
            }

            return Payment::create([
                'user_id' => $lockedOrder->user_id,
                'order_id' => $lockedOrder->id,
                'platform' => $lockedOrder->platform,
                'transaction_id' => 'sib:'.$invoice->getUuid(),
                'merchant_attempt_id' => $invoice->getUuid(),
                'amount' => $lockedOrder->total_amount,
                'payment_method' => $lockedOrder->payment_method,
                'gateway' => 'sib',
                'status' => Payment::AWAITING_VERIFICATION,
                'description' => 'در انتظار نتیجه درگاه اعتباری سیب',
            ]);
        }, attempts: 3);

        if (! $attempt) {
            return response()->json(['message' => 'درخواست پرداخت قابل ثبت نیست', 'error_code' => 'PAYMENT_ALREADY_INITIATED'], 422);
        }

        try {
            $session = $this->sibClient()->requestPayment(
                $this->sibProductId($attempt),
                (int) $attempt->amount,
                config('payment.drivers.sib.callbackUrl') ?: route('payment.callback', ['orderId' => $order->id, 'gateway' => 'sib']),
            );

            if (strlen($session['paymentToken']) > 50 || str_starts_with($session['paymentToken'], 'sib:')) {
                throw new \UnexpectedValueException('Sib returned an unsupported token format.');
            }

            $attempt->update(['transaction_id' => $session['paymentToken']]);

            return response()->json([
                'payment_url' => $session['paymentUrl'],
                'transaction_id' => $session['paymentToken'],
            ]);
        } catch (\Throwable $exception) {
            Log::channel('payment')->warning('Sib payment session could not be recorded', [
                'payment_id' => $attempt->id,
                'exception_type' => $exception::class,
            ]);

            return response()->json(['message' => 'نتیجه ایجاد پرداخت مشخص نیست', 'error_code' => 'PAYMENT_FAILED'], 502);
        }
    }

    private function sibClient(): SibClient
    {
        return new SibClient(
            config('payment.drivers.sib.baseUrl'),
            config('payment.drivers.sib.token'),
            config('payment.drivers.sib.merchantCode'),
        );
    }

    private function sibProductId(Payment $payment): string
    {
        return substr(hash('sha256', $payment->merchant_attempt_id), 0, 20);
    }

    public function callbackByToken(Request $request): RedirectResponse
    {
        if ($request->has('paymentToken')) {
            $token = $this->callbackIdentifier($request, 'paymentToken');
            $productId = $this->callbackIdentifier($request, 'productId');

            if ($token !== null && $productId !== null) {
                $attempts = Payment::withoutTenantScope()->where('gateway', 'sib')
                    ->where('transaction_id', $token)->get()
                    ->filter(fn (Payment $payment): bool => $payment->transaction_id === $token
                        && $this->sibProductId($payment) === $productId);

                if ($attempts->count() === 1) {
                    return $this->callback($request, (string) $attempts->first()->order_id, 'sib');
                }
            }

            return redirect($this->frontendUrlFor('sib').'/checkout');
        }

        $token = $this->callbackIdentifier($request, 'tv', 'Token', 'token');
        $checkout = config('app.frontend_url', 'http://localhost:3000').'/checkout';

        Log::channel('payment')->info('Payment callback (bare) received', [
            'method' => $request->method(),
        ]);

        if ($token === null) {
            return redirect($checkout);
        }

        $payments = Payment::withoutTenantScope()
            ->where('gateway', 'nopay')
            ->where('transaction_id', $token)
            ->limit(2)
            ->get();

        if ($payments->count() !== 1) {
            Log::channel('payment')->warning('Payment callback (bare) without a unique matching attempt');

            return redirect($checkout);
        }

        return $this->callback($request, (string) $payments->first()->order_id, 'nopay');
    }

    public function callbackSadad(Request $request): RedirectResponse
    {
        $token = $this->callbackIdentifier($request, 'Token', 'token');
        $checkout = $this->frontendUrlFor('sadad').'/checkout';

        if ($token === null) {
            return redirect($checkout);
        }

        $payments = Payment::withoutTenantScope()
            ->where('gateway', 'sadad')
            ->where('transaction_id', $token)
            ->limit(2)
            ->get();

        if ($payments->count() !== 1 || $payments->first()->transaction_id !== $token) {
            Log::channel('payment')->warning('Sadad callback without a unique matching attempt');

            return redirect($checkout);
        }

        return $this->callback($request, (string) $payments->first()->order_id, 'sadad');
    }

    public function callback(Request $request, string $orderId, string $gateway): RedirectResponse
    {
        $frontendUrl = $this->frontendUrlFor($gateway);
        $order = Order::withoutTenantScope()->findOrFail($orderId);

        $identifier = match ($gateway) {
            'sib' => $this->callbackIdentifier($request, 'paymentToken'),
            'parsian', 'sadad' => $this->callbackIdentifier($request, 'Token', 'token'),
            'nopay' => $this->callbackIdentifier($request, 'tv', 'Token', 'token'),
            'smartis' => $this->callbackIdentifier($request, 'uuid'),
            'kamanlend' => $this->callbackIdentifier($request, 'attempt', 'Token', 'token'),
            'digipay' => $this->callbackIdentifier($request, 'providerId'),
            default => null,
        };
        $identifierColumn = match ($gateway) {
            'digipay' => 'merchant_attempt_id',
            'kamanlend' => $request->has('attempt') ? 'merchant_attempt_id' : 'transaction_id',
            default => 'transaction_id',
        };

        Log::channel('payment')->info('Payment callback received', [
            'order_id' => $orderId,
            'gateway' => $gateway,
            'method' => $request->method(),
        ]);

        if ($identifier === null) {
            return redirect($frontendUrl.'/checkout');
        }

        $attempt = Payment::withoutTenantScope()
            ->where('order_id', $order->id)
            ->where('platform', $order->platform)
            ->where('gateway', $gateway)
            ->where($identifierColumn, $identifier)
            ->first();

        // Require an exact identifier match even on case-insensitive database collations.
        if (! $attempt || (string) $attempt->{$identifierColumn} !== $identifier) {
            Log::channel('payment')->warning('Payment callback without a matching attempt', [
                'order_id' => $order->id,
                'gateway' => $gateway,
            ]);

            return redirect($frontendUrl.'/checkout');
        }

        if ($gateway === 'sib' && ($this->callbackIdentifier($request, 'productId') !== $this->sibProductId($attempt)
            || str_starts_with($attempt->transaction_id, 'sib:'))) {
            return redirect($frontendUrl.'/checkout');
        }

        return $this->verifyPaymentAttempt($request, $order, $attempt, $gateway);
    }

    public function reconcileSibPayment(Order $order, Payment $attempt): void
    {
        $this->verifyPaymentAttempt(new Request, $order, $attempt, 'sib');
    }

    private function verifyPaymentAttempt(Request $request, Order $order, Payment $attempt, string $gateway): RedirectResponse
    {
        $frontendUrl = $this->frontendUrlFor($gateway);

        if ($attempt->status === 'paid') {
            return redirect($frontendUrl.'/confirm?order_id='.$order->id);
        }

        if ($gateway === 'sib' && isset($attempt->gateway_response['reference_id'])) {
            return redirect($frontendUrl.'/payment-failed');
        }

        // A browser-returned cancellation is useful for navigation, never for settlement.
        if ($gateway === 'parsian' && ! in_array($request->input('status'), [null, '0', 0], true)) {
            return redirect($frontendUrl.'/payment-failed');
        }

        if ($gateway === 'sadad' && ! in_array($request->input('ResCode'), ['0', 0], true)) {
            return redirect($frontendUrl.'/payment-failed');
        }

        if ($gateway === 'digipay') {
            $callbackResult = $this->callbackIdentifier($request, 'result');
            $ticketType = $this->callbackIdentifier($request, 'type');

            Log::channel('payment')->info('Digipay callback result', [
                'order_id' => $order->id,
                'payment_id' => $attempt->id,
                'result' => in_array($callbackResult, ['SUCCESS', 'FAILURE', 'CANCEL'], true) ? $callbackResult : null,
                'ticket_type' => in_array($ticketType, ['5', '11', '13', '24'], true) ? $ticketType : null,
            ]);

            if (in_array($callbackResult, ['FAILURE', 'CANCEL'], true)) {
                return redirect($frontendUrl.'/payment-failed');
            }
        }

        $trackingCode = $this->callbackIdentifier($request, 'trackingCode');
        if ($gateway === 'digipay' && $trackingCode === null) {
            return redirect($frontendUrl.'/checkout');
        }

        $claimed = DB::transaction(function () use ($order, $attempt, $gateway): bool {
            $currentOrder = Order::withoutTenantScope()->lockForUpdate()->findOrFail($order->id);
            $isLateExpiredAttempt = $attempt->status === Payment::EXPIRED
                && in_array($currentOrder->status, ['cancelled', 'expired'], true);

            if ($gateway !== 'sib' && ! $isLateExpiredAttempt && ! $this->canSettleAttempt($currentOrder, $attempt)) {
                return false;
            }

            return Payment::withoutTenantScope()->whereKey($attempt->id)
                ->where(function ($query) use ($isLateExpiredAttempt): void {
                    $query->whereIn('status', ['pending', Payment::AWAITING_VERIFICATION]);

                    if ($isLateExpiredAttempt) {
                        $query->orWhere('status', Payment::EXPIRED);
                    }
                })
                ->when($gateway === 'sib', fn ($query) => $query->whereNull('gateway_response->reference_id'))
                ->update(['status' => 'processing']) === 1;
        });

        if (! $claimed) {
            return redirect($frontendUrl.'/checkout');
        }

        $payment = $attempt;

        try {
            if ($gateway === 'sib') {
                $result = $this->sibClient()->checkPayment($this->sibProductId($payment), $payment->transaction_id, (int) $payment->amount);
                if ($result === null) {
                    throw new \UnexpectedValueException('Sib has not confirmed the payment.');
                }

                $receipt = new Receipt('sib', $result['reference']);
                $receipt->detail(['transaction' => $result['transaction']]);
            } else {
                $verifier = (new ShetabitPayment(config('payment')))
                    ->via($payment->gateway)
                    ->amount($payment->amount)
                    ->transactionId($payment->transaction_id);

                if ($gateway === 'digipay') {
                    $verifier->detail([
                        'merchantAttemptId' => $payment->merchant_attempt_id,
                        'trackingCode' => $trackingCode,
                        'ticketType' => $this->callbackIdentifier($request, 'type'),
                    ]);
                }

                $receipt = $verifier->verify();

                // Multipay sends the invoice UUID's CRC32 to Sadad as OrderId.
                if ($gateway === 'sadad'
                    && (string) $receipt->getDetail('orderId') !== (string) crc32($payment->merchant_attempt_id)) {
                    throw new \UnexpectedValueException('Sadad verified a different merchant order ID.');
                }
            }
        } catch (\Throwable $e) {
            Payment::withoutTenantScope()->whereKey($payment->id)
                ->where('status', 'processing')
                ->update(['status' => Payment::AWAITING_VERIFICATION]);

            Log::channel('payment')->warning('Payment verification needs reconciliation', [
                'payment_id' => $payment->id,
                'order_id' => $order->id,
                'gateway' => $gateway,
                'exception_type' => $e::class,
            ]);

            return redirect($frontendUrl.'/payment-failed');
        }

        $settle = function (bool $quiet = false) use ($payment, $order, $receipt, $gateway): bool {
            return DB::transaction(function () use ($payment, $order, $receipt, $gateway, $quiet): bool {
                $currentOrder = Order::withoutTenantScope()->lockForUpdate()->findOrFail($order->id);
                $currentPayment = Payment::withoutTenantScope()->lockForUpdate()->findOrFail($payment->id);

                if ($currentPayment->status !== 'processing') {
                    return false;
                }

                if (! $this->canSettleAttempt($currentOrder, $currentPayment)) {
                    // Preserve late receipts for financial reconciliation without confirming a cancelled order.
                    $currentPayment->update([
                        'status' => Payment::AWAITING_VERIFICATION,
                        'gateway_response' => [
                            'reference_id' => $receipt->getReferenceId(),
                            'late_success_for_cancelled_order' => in_array($currentOrder->status, ['cancelled', 'expired'], true),
                            'details' => $receipt->getDetails(),
                        ],
                    ]);

                    if (in_array($currentOrder->status, ['cancelled', 'expired'], true)) {
                        $currentOrder->addNote('پرداخت دیرهنگام توسط درگاه تأیید شد اما سفارش لغوشده است. بررسی مالی و برگشت وجه لازم است | کد رهگیری: '.$receipt->getReferenceId(), 'payment');
                    } elseif ($gateway === 'sib') {
                        $currentOrder->addNote('پرداخت تأیید شد اما سفارش قابل تأیید نیست. بررسی مالی و برگشت وجه | کد رهگیری: '.$receipt->getReferenceId(), 'payment');
                    }

                    return false;
                }

                if (InventorySource::usesRahkaranInventory()) {
                    try {
                        app(RahkaranInventoryService::class)->reserveForOrder($currentOrder);
                    } catch (DomainException) {
                        $currentPayment->update([
                            'status' => Payment::AWAITING_VERIFICATION,
                            'gateway_response' => ['reference_id' => $receipt->getReferenceId()],
                        ]);
                        $currentOrder->addNote(
                            "پرداخت تأیید شد اما سفارش قابل تأیید نیست. بررسی مالی و برگشت وجه | کد رهگیری: {$receipt->getReferenceId()}",
                            'payment'
                        );

                        return false;
                    }
                }

                $currentPayment->fill([
                    'status' => 'paid',
                    'gateway_response' => [
                        'reference_id' => $receipt->getReferenceId(),
                        'details' => $receipt->getDetails(),
                    ],
                    'paid_at' => now(),
                ]);

                $currentOrder->fill(['payment_status' => 'paid', 'status' => 'confirmed']);

                if ($quiet) {
                    $currentPayment->saveQuietly();
                    $currentOrder->saveQuietly();
                    $this->discountCodeService->redeemUsage($currentOrder->id);
                } else {
                    $stockCheck = $this->validateOrderStock($currentOrder);
                    if (! $stockCheck['valid']) {
                        $currentOrder->addNote("پرداخت موفق بود ولی موجودی کافی نیست و نیاز به بررسی دارد: {$stockCheck['message']}", 'payment');
                    }

                    $currentPayment->save();
                    $currentOrder->save();
                    $currentOrder->addNote(
                        "پرداخت موفقیت آمیز بود. کد رهگیری: {$receipt->getReferenceId()} | درگاه: {$gateway} | مبلغ: ".
                        number_format($currentPayment->amount / 10).' تومان',
                        'payment',
                        true
                    );
                }

                Cart::withoutTenantScope()->where('platform', $currentOrder->platform)
                    ->where('user_id', $currentOrder->user_id)->delete();

                return true;
            });
        };

        try {
            $settled = $settle();
        } catch (\Throwable $e) {
            Log::channel('payment')->critical('Payment post-processing failed after provider verification', [
                'payment_id' => $payment->id,
                'order_id' => $order->id,
                'gateway' => $gateway,
                'reference_id' => $receipt->getReferenceId(),
                'exception_type' => $e::class,
            ]);

            try {
                $settled = $settle(quiet: true);
            } catch (\Throwable $recoveryError) {
                Log::channel('payment')->critical('Verified payment requires manual reconciliation', [
                    'payment_id' => $payment->id,
                    'order_id' => $order->id,
                    'reference_id' => $receipt->getReferenceId(),
                    'exception_type' => $recoveryError::class,
                ]);

                $settled = false;
            }
        }

        if (! $settled) {
            Log::channel('payment')->warning('Verified payment was held for reconciliation', [
                'payment_id' => $payment->id,
                'order_id' => $order->id,
                'reference_id' => $receipt->getReferenceId(),
            ]);

            return redirect($frontendUrl.'/payment-failed');
        }

        try {
            $order->refresh();
        } catch (\Throwable $exception) {
            try {
                report($exception);
            } catch (\Throwable) {
                // A read/reporting failure must not alter the confirmed payment response.
            }

            return redirect($frontendUrl.'/confirm?order_id='.$order->id);
        }

        // Notify only after successful payment and its confirmed order status have been persisted.
        $this->orderSmsNotifications->queueConfirmation($order);
        $this->orderSmsNotifications->queueReceivedHealthMessage($order);

        return redirect($frontendUrl.'/confirm?order_id='.$order->id);
    }

    private function callbackIdentifier(Request $request, string ...$fields): ?string
    {
        foreach ($fields as $field) {
            if ($request->has($field)) {
                $value = $request->input($field);

                if (! is_string($value) && ! is_int($value)) {
                    return null;
                }

                $value = (string) $value;

                return $value !== '' && strlen($value) <= 255 ? $value : null;
            }
        }

        return null;
    }

    private function canSettleAttempt(Order $order, Payment $payment): bool
    {
        return ! in_array($order->status, ['cancelled', 'expired'], true)
            && ! in_array($order->payment_status, ['paid', 'refunded'], true)
            && (string) $payment->amount === (string) $order->total_amount;
    }

    public function status(Request $request, int $orderId): JsonResponse
    {
        $order = Order::where('id', $orderId)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $payment = Payment::where('order_id', $order->id)
            ->latest()
            ->first();

        return response()->json([
            'order_status' => $order->status,
            'payment_status' => $order->payment_status,
            'payment' => $payment ? new PaymentResource($payment) : null,
        ]);
    }

    private function calculateShippingCost(int $shippingMethodId, float $totalWeight, int $cartTotal, ?int $provinceId, ?int $cityId): int
    {
        $method = ShippingMethod::active()->with('rates')->find($shippingMethodId);

        if (! $method || $method->rates->isEmpty() || $method->is_pickup) {
            return 0;
        }

        $rate = $this->findMatchingRate($method, $totalWeight, $cartTotal, $provinceId, $cityId);

        if (! $rate) {
            return 0;
        }

        $shippingCost = (int) $rate->base_rate;

        if ($rate->per_kg_rate && $totalWeight > 0) {
            $extraKg = max(0, ceil($totalWeight / 1000) - 1);
            $shippingCost += $extraKg * (int) $rate->per_kg_rate;
        }

        $freeShipping = false;
        if ($rate->free_shipping_max && $cartTotal <= $rate->free_shipping_max) {
            $shippingCost = 0;
            $freeShipping = true;
        } elseif ($rate->free_shipping_min && $cartTotal >= $rate->free_shipping_min) {
            $shippingCost = 0;
            $freeShipping = true;
        }

        $taxAmount = 0;
        if ($rate->tax_rate && $rate->tax_rate > 0 && ! $freeShipping) {
            $taxAmount = (int) round($shippingCost * $rate->tax_rate / 100);
        }

        return $shippingCost + $taxAmount;
    }

    private function findMatchingRate(ShippingMethod $method, float $totalWeight, int $cartTotal, ?int $provinceId, ?int $cityId): ?ShippingRate
    {
        $rates = $method->rates;

        if ($rates->isEmpty()) {
            return null;
        }

        $rateType = $rates->first()->rate_type;

        return match ($rateType) {
            'flat' => $rates->first(),
            'weight' => $rates
                ->filter(fn (ShippingRate $r) => $r->min_weight <= $totalWeight && (! $r->max_weight || $totalWeight <= $r->max_weight))
                ->sortBy('min_weight')
                ->first(),
            'province' => $rates
                ->filter(fn (ShippingRate $r) => is_null($r->province_id) || (int) $r->province_id === (int) $provinceId)
                ->first(),
            'city' => $rates
                ->filter(fn (ShippingRate $r) => is_null($r->city_id) || (int) $r->city_id === (int) $cityId)
                ->first(),
            'cart_total' => $rates
                ->filter(fn (ShippingRate $r) => $r->min_cart_total <= $cartTotal && (! $r->max_cart_total || $cartTotal <= $r->max_cart_total))
                ->sortBy('min_cart_total')
                ->first(),
            default => $rates->first(),
        };
    }

    private function validateOrderStock(Order $order): array
    {
        $reservedEnabled = config('hesabfa.enable_reserved_stock', false);
        if (! $reservedEnabled) {
            return ['valid' => true];
        }

        $order->load('items.product.baseProduct');
        $insufficient = [];
        $items = [];

        foreach ($order->items as $item) {
            $product = $item->product;
            if (! $product) {
                continue;
            }

            $sellable = $product->sellable_stock;

            if ($item->quantity > $sellable) {
                $insufficient[] = "{$product->name}: موجودی {$sellable}، درخواست {$item->quantity}";
                $items[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'requested' => (int) $item->quantity,
                    'available' => $sellable,
                ];
            }
        }

        if (! empty($insufficient)) {
            return [
                'valid' => false,
                'message' => 'موجودی برخی محصولات کافی نیست: '.implode(' | ', $insufficient),
                'product' => implode(', ', $insufficient),
                'items' => $items,
            ];
        }

        return ['valid' => true];
    }

    private function frontendUrlFor(string $gateway): string
    {
        return $gateway === 'nopay'
            ? config('app.nopay_frontend_url', 'https://pay.sawiss.com')
            : config('app.frontend_url', 'http://localhost:3000');
    }
}

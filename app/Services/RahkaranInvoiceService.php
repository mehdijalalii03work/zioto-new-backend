<?php

namespace App\Services;

use App\Models\HesabfaSyncLog;
use App\Models\RahkaranInvoice;
use App\Support\InventorySource;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;
use RuntimeException;

class RahkaranInvoiceService
{
    public function __construct(
        private RahkaranService $rahkaran,
        private RahkaranInventoryService $inventory,
        private RahkaranSettings $settings,
    ) {}

    public function syncOrder(Order $order, bool $force = false, bool $refreshCustomerAddress = false): array
    {
        $lock = Cache::lock("rahkaran:invoice:{$order->id}", 900);
        if (! $lock->get()) {
            return ['success' => false, 'message' => 'ارسال این سفارش به راهکاران در حال انجام است'];
        }

        try {
            $order->refresh();
            if ($order->payment_status !== 'paid' || ! in_array($order->status, ['confirmed', 'completed'], true)) {
                return ['success' => false, 'message' => 'فقط سفارش پرداخت‌شده و تأییدشده یا تکمیل‌شده به راهکاران ارسال می‌شود'];
            }
            if (! setting('send_invoices_to_rahkaran', false)) {
                return ['success' => false, 'message' => 'ارسال فاکتور به راهکاران غیرفعال است'];
            }

            $invoices = $order->rahkaranInvoices()->orderBy('sales_area_id')->get();
            if ($order->rahkaran_sync_status === 'success' || ($order->rahkaran_invoice_id && $invoices->isEmpty())) {
                return ['success' => true, 'message' => 'سفارش قبلاً به راهکاران ارسال شده'];
            }
            if (! $this->rahkaran->isConfigured()) {
                throw new RuntimeException('تنظیمات اتصال راهکاران کامل نیست');
            }
            if ($order->rahkaran_customer_id) {
                $this->updateExistingCustomerSalesOffices((int) $order->rahkaran_customer_id);
            }
            $order->forceFill(['rahkaran_sync_status' => 'processing', 'rahkaran_sync_error' => null])->saveQuietly();
            $order->load(['items.product.baseProduct', 'items.rahkaranSerials', 'user', 'address', 'shipping']);

            if ($invoices->isEmpty()) {
                $this->prepareInvoices($order);
                $invoices = $order->rahkaranInvoices()->orderBy('sales_area_id')->get();
            } elseif ($force) {
                $rebuildSalesAreas = $invoices
                    ->filter(fn (RahkaranInvoice $invoice): bool => $this->hasRejectedDuplicateProductError($invoice))
                    ->pluck('sales_area_id')
                    ->unique()
                    ->all();

                if ($rebuildSalesAreas !== []) {
                    $this->prepareInvoices($order, $rebuildSalesAreas);
                    $invoices = $order->rahkaranInvoices()->orderBy('sales_area_id')->get();
                }
            }

            if ($force) {
                $this->refreshInvalidCustomerAddress($order, $invoices, $refreshCustomerAddress);
            }

            foreach ($invoices as $invoice) {
                $this->sendInvoice($order, $invoice, $force);
            }

            $this->inventory->finalizeOrder($order);
            $invoiceIds = $invoices->pluck('remote_id')->all();
            $order->forceFill([
                'rahkaran_synced_at' => now(),
                'rahkaran_sync_status' => 'success',
                'rahkaran_sync_error' => null,
            ])->saveQuietly();

            HesabfaSyncLog::query()->create([
                'order_id' => $order->id,
                'sync_type' => 'rahkaran_invoice',
                'status' => 'success',
                'request_data' => ['order_number' => $order->order_number],
                'response_data' => ['invoice_ids' => $invoiceIds, 'customer_id' => $order->rahkaran_customer_id],
            ]);

            return ['success' => true, 'message' => 'فاکتورهای راهکاران ثبت شدند', 'invoice_ids' => $invoiceIds];
        } catch (\Throwable $exception) {
            return $this->fail($order, $this->submissionError($exception));
        } finally {
            $lock->release();
        }
    }

    private function prepareInvoices(Order $order, ?array $replaceSalesAreas = null): void
    {
        $isTapsi = filled($order->tapsi_order_id);
        $gateway = $isTapsi ? null : $order->payments()->where('status', 'paid')->latest('id')->first()?->gateway;
        $channel = $isTapsi ? 'tapsi' : match ($gateway) {
            'digipay', 'smartis' => $gateway,
            default => 'online',
        };
        $salesTypeId = (string) $this->settings->get($gateway === 'wallet' ? 'sales_types.wallet' : 'sales_types.cash');

        if ($order->items->isEmpty()) {
            throw new RuntimeException('سفارش قلمی برای ثبت فاکتور ندارد.');
        }

        $groups = $order->items->groupBy(function ($item) use ($channel): int {
            $metal = $item->product?->metal_type?->value;
            $area = (int) config("rahkaran.sales_areas.{$channel}.{$metal}");
            if ($area <= 0) {
                throw new RuntimeException("حوزه فروش راهکاران برای {$item->product_name} مشخص نیست.");
            }

            return $area;
        });

        $plans = [];
        foreach ($groups as $area => $items) {
            $plans[$area]['payload'] = $this->buildInvoice($order, $items, $area, $salesTypeId);
        }

        if (! $isTapsi && (int) $order->discount_amount !== 0) {
            foreach ($plans as $area => &$plan) {
                $plan['payload'] = $this->withoutSilverTax($order, $area, $plan['payload']);
            }
            unset($plan);
            $this->applyOrderDiscount($plans, (int) $order->discount_amount);
        }

        $shippingCost = max(0, (int) $order->shipping?->shipping_cost - (int) $order->shipping?->tax_amount);
        if ($shippingCost > 0) {
            $servicesArea = (int) config('rahkaran.sales_areas.online.services');
            if ($servicesArea <= 0) {
                throw new RuntimeException('حوزه فروش خدمات راهکاران تنظیم نشده است.');
            }

            $shippingInvoice = $this->buildShippingInvoice($order, $servicesArea, $salesTypeId, $shippingCost);
            if (isset($plans[$servicesArea])) {
                $shippingInvoiceItem = $shippingInvoice['items'][0];
                $shippingInvoiceItem['index'] = count($plans[$servicesArea]['payload']['items']) + 1;
                $plans[$servicesArea]['payload']['items'][] = $shippingInvoiceItem;

                $plans[$servicesArea]['payload']['price'] = (string) ((int) $plans[$servicesArea]['payload']['price'] + $shippingCost);
                $plans[$servicesArea]['payload']['netPrice'] = (string) ((int) $plans[$servicesArea]['payload']['netPrice'] + $shippingCost);
            } else {
                $plans[$servicesArea] = [
                    'payload' => $shippingInvoice,
                    'tracking_factors' => [],
                ];
            }
        }

        if (setting('rahkaran_serial_tracking_enabled', false) || InventorySource::usesRahkaranInventory()) {
            $this->inventory->reserveForOrder($order);
            $order->items->load('rahkaranSerials');
        }
        foreach ($groups as $area => $items) {
            $plans[$area]['tracking_factors'] = $this->buildTrackingFactors($items, $plans[$area]['payload']['items']);
        }

        if ($replaceSalesAreas !== null) {
            $missingSalesAreas = array_diff($replaceSalesAreas, array_map('intval', array_keys($plans)));
            if ($missingSalesAreas !== []) {
                throw new RuntimeException('برای بازسازی فاکتور ناموفق، قلم سفارش در حوزه فروش ذخیره‌شده پیدا نشد.');
            }

            $plans = array_intersect_key($plans, array_flip($replaceSalesAreas));
        }

        $customerId = $order->rahkaran_customer_id
            ? $this->updateExistingCustomerSalesOffices((int) $order->rahkaran_customer_id)
            : $this->findCustomerId($order);
        $addressId = $this->ensureCustomerAddress($order, $customerId);

        DB::transaction(function () use ($order, $plans, $customerId, $addressId, $replaceSalesAreas): void {
            if ($replaceSalesAreas !== null) {
                $order->rahkaranInvoices()
                    ->whereIn('sales_area_id', $replaceSalesAreas)
                    ->whereNull('remote_id')
                    ->delete();
            }

            foreach ($plans as $area => $plan) {
                $plan['payload']['customerId'] = (string) $customerId;
                $plan['payload']['addressId'] = (string) ($addressId ?? '');
                $order->rahkaranInvoices()->create(['sales_area_id' => $area, ...$plan]);
            }
            $order->forceFill(['rahkaran_customer_id' => $customerId])->saveQuietly();
        });
    }

    private function sendInvoice(Order $order, RahkaranInvoice $invoice, bool $force = false): void
    {
        foreach (['status', 'serial_status'] as $stage) {
            if (in_array($invoice->{$stage}, ['submitting', 'reconciliation'], true)) {
                if (! $force) {
                    $message = $invoice->last_error;
                    if (! $message || $message === "نتیجه ثبت حوزه {$invoice->sales_area_id} باید در راهکاران تطبیق داده شود.") {
                        $message = "پیام خطای راهکاران برای تلاش قبلی حوزه {$invoice->sales_area_id} در دسترس نیست. نتیجه ثبت نامشخص است.";
                    }
                    $invoice->update([$stage => 'reconciliation', 'last_error' => $message]);

                    throw new RuntimeException($message);
                }

                $invoice->update([
                    $stage => $stage === 'status' && $invoice->remote_id ? 'success' : 'failed',
                    'last_error' => null,
                ]);
            }
        }

        if (! $invoice->remote_id) {
            $payload = $invoice->payload;
            $orderDate = $this->orderDateForRahkaran($order);
            if (($payload['date'] ?? null) !== $orderDate) {
                $payload['date'] = $orderDate;
                $invoice->update(['payload' => $payload]);
            }

            $this->correctStoredShippingPrice($order, $invoice);
            $this->submit($invoice, 'status', function () use ($order, $invoice): array {
                $payload = $this->withoutSilverTax($order, $invoice->sales_area_id, $invoice->payload);
                $temporaryId = -1;
                foreach (array_keys($payload['items'] ?? []) as $index) {
                    $payload['items'][$index]['id'] = (string) $temporaryId--;
                }
                if ($payload !== $invoice->payload) {
                    $invoice->update(['payload' => $payload]);
                }

                return ['remote_id' => $this->rahkaran->placeInvoice($invoice->payload)];
            });
        }
        if ($invoice->serial_status !== 'success') {
            if ($invoice->tracking_factors === []) {
                $invoice->update(['serial_status' => 'success', 'last_error' => null]);

                return;
            }

            $this->submit($invoice, 'serial_status', function () use ($invoice): array {
                $factors = array_map(fn (array $factor): array => [...$factor, '_MasterRef' => $invoice->remote_id], $invoice->tracking_factors);
                $this->rahkaran->addInvoiceTrackingFactors($invoice->remote_id, $factors);

                return [];
            });
        }
    }

    private function hasRejectedDuplicateProductError(RahkaranInvoice $invoice): bool
    {
        return $invoice->remote_id === null
            && in_array($invoice->status, ['failed', 'reconciliation'], true)
            && str_contains((string) $invoice->last_error, 'کد محصولات تکراری');
    }

    private function applyOrderDiscount(array &$plans, int $discount): void
    {
        $remainingBase = array_sum(array_map(
            fn (array $plan): int => (int) $plan['payload']['price'],
            $plans,
        ));
        if ($discount < 0 || $discount > $remainingBase) {
            throw new RuntimeException('مبلغ تخفیف سفارش با مبلغ اقلام فاکتور راهکاران سازگار نیست.');
        }

        $remainingDiscount = $discount;
        foreach ($plans as &$plan) {
            $invoiceDiscount = 0;
            foreach ($plan['payload']['items'] as &$item) {
                $price = (int) $item['price'];
                $share = $remainingBase > 0 ? (int) round($remainingDiscount * ($price / $remainingBase)) : 0;
                $item['reductionAmount'] = (string) $share;
                $item['netPrice'] = (string) ($price - $share);
                $invoiceDiscount += $share;
                $remainingDiscount -= $share;
                $remainingBase -= $price;
            }
            unset($item);
            $plan['payload']['reductionAmount'] = (string) $invoiceDiscount;
            $plan['payload']['netPrice'] = (string) ((int) $plan['payload']['price'] - $invoiceDiscount);
        }
    }

    private function withoutSilverTax(Order $order, int $area, array $payload): array
    {
        $silverAreas = array_column(config('rahkaran.sales_areas', []), 'silver');
        if (! in_array($area, $silverAreas, true)) {
            return $payload;
        }

        $silverItems = $order->items->filter(fn ($item): bool => $item->product?->metal_type?->value === 'silver')->values();
        foreach ($this->invoiceLineGroups($silverItems) as $index => $lineGroup) {
            $line = $payload['items'][$index] ?? null;
            if ($line === null) {
                continue;
            }

            $feeTotal = 0;
            $subtotal = 0;
            $includedTaxTotal = 0;
            $quantity = 0;
            foreach ($lineGroup as $item) {
                $rate = $item->taxes === null
                    ? (filled($order->tapsi_order_id) ? 0 : (float) setting('tax_silver', 0))
                    : (float) (collect($item->taxes)->firstWhere('scope', 'total')['rate'] ?? 0);
                $baseFee = $rate > 0
                    ? (int) round((int) $item->product_price / (1 + $rate / 100))
                    : (int) $item->product_price;
                $itemQuantity = (int) $item->quantity;
                $basePrice = $baseFee * $itemQuantity;

                $feeTotal += $basePrice;
                $subtotal += (int) $item->subtotal;
                $quantity += $itemQuantity;
                $includedTaxTotal += max(0, (int) $item->subtotal - $basePrice);
            }

            if ($includedTaxTotal <= 0 || (int) $line['price'] !== $subtotal) {
                continue;
            }

            $fee = (int) round($feeTotal / max(1, $quantity));
            $netPrice = $subtotal - $includedTaxTotal;
            $payload['items'][$index] = [...$line, 'fee' => (string) $fee, 'price' => (string) $netPrice, 'netPrice' => (string) ($netPrice - (int) $line['reductionAmount'])];
            $payload['price'] = (string) ((int) $payload['price'] - $includedTaxTotal);
            $payload['netPrice'] = (string) ((int) $payload['netPrice'] - $includedTaxTotal);
        }

        return $payload;
    }

    private function correctStoredShippingPrice(Order $order, RahkaranInvoice $invoice): void
    {
        $tax = (int) $order->shipping?->tax_amount;
        $grossCost = (int) $order->shipping?->shipping_cost;
        if ($tax <= 0 || $tax >= $grossCost) {
            return;
        }

        $payload = $invoice->payload;
        foreach ($payload['items'] ?? [] as $index => $item) {
            if (($item['description'] ?? null) !== 'هزینه ارسال سفارش '.$order->order_number
                || (int) $item['fee'] !== $grossCost
                || (int) $item['price'] !== $grossCost
                || (int) $item['netPrice'] !== $grossCost) {
                continue;
            }

            $baseCost = (string) ($grossCost - $tax);
            $payload['items'][$index] = [...$item, 'fee' => $baseCost, 'price' => $baseCost, 'netPrice' => $baseCost];
            $payload['price'] = (string) ((int) $payload['price'] - $tax);
            $payload['netPrice'] = (string) ((int) $payload['netPrice'] - $tax);

            $invoice->update(['payload' => $payload]);

            return;
        }
    }

    private function submit(RahkaranInvoice $invoice, string $stage, Closure $request): void
    {
        $invoice->update([$stage => 'submitting']);
        try {
            $invoice->update([...$request(), $stage => 'success', 'last_error' => null]);
        } catch (\Throwable $exception) {
            $rejected = $exception instanceof RequestException
                && in_array($exception->response->status(), [400, 401, 403, 404, 422, 429], true);
            $message = $this->submissionError($exception, $invoice->sales_area_id, $rejected);
            $invoice->update([$stage => $rejected ? 'failed' : 'reconciliation', 'last_error' => $message]);

            throw new RuntimeException($message, previous: $exception);
        }
    }

    private function submissionError(\Throwable $exception, ?int $salesAreaId = null, bool $rejected = false): string
    {
        $area = $salesAreaId === null ? '' : " برای حوزه {$salesAreaId}";
        $uncertain = $salesAreaId === null || $rejected ? '' : ' نتیجه ثبت نامشخص است.';

        if ($exception instanceof RequestException) {
            $response = $exception->response;

            return RahkaranService::errorMessage($response->body())
                ?? "راهکاران{$area} پاسخ HTTP {$response->status()} بدون پیام خطا برگرداند.{$uncertain}";
        }

        if ($exception instanceof ConnectionException) {
            return "پاسخ راهکاران دریافت نشد{$area}.{$uncertain}";
        }

        return $exception->getMessage() ?: "خطای داخلی زیوتو هنگام ارسال به راهکاران{$area}.{$uncertain}";
    }

    private function findCustomerId(Order $order): int
    {
        $orderNotes = json_decode((string) $order->notes, true);
        $nationalId = $order->user?->national_code
            ?? $order->address?->receiver_national_code
            ?? data_get($orderNotes, 'customer_national_code');
        if (! $nationalId) {
            throw new RuntimeException('کد ملی مشتری برای یافتن حساب راهکاران موجود نیست.');
        }

        $customerId = $this->rahkaran->findCustomerIdByNationalId($nationalId);
        if ($customerId !== null) {
            return $this->updateExistingCustomerSalesOffices($customerId);
        }

        return $this->rahkaran->findOrCreateCustomerByNationalId($nationalId, $this->customerPayload($order, $nationalId));
    }

    private function updateExistingCustomerSalesOffices(int $customerId): int
    {
        $salesOfficeIds = $this->salesOfficeIdsForNewCustomer();
        if ($salesOfficeIds === []) {
            throw new RuntimeException('شناسه مراکز فروش راهکاران برای به‌روزرسانی مشتری تنظیم نشده است.');
        }

        $this->rahkaran->updateCustomerSalesOffices($customerId, $salesOfficeIds);

        return $customerId;
    }

    private function customerPayload(Order $order, string $nationalId): array
    {
        $user = $order->user;
        $address = $this->shippingAddressData($order);
        if (! $address) {
            throw new RuntimeException('برای ساخت مشتری راهکاران، نشانی سفارش لازم است.');
        }

        $regionalDivisionRef = $address['regional_division_ref'];
        $regionalDivisionRef = filter_var($regionalDivisionRef, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($regionalDivisionRef === false) {
            throw new RuntimeException("ناحیهٔ راهکاران برای شهر {$address['city_name']} تنظیم نشده است.");
        }

        $firstName = $this->normalizePersianText(trim((string) ($user?->first_name ?? '')));
        $lastName = $this->normalizePersianText(trim((string) ($user?->last_name ?? '')));
        if ($firstName === '' && $lastName === '') {
            $receiverName = $this->normalizePersianText(trim((string) ($address['receiver_name'] ?: $user?->name)));
            $nameParts = preg_split('/\s+/u', $receiverName, 2) ?: [];
            $firstName = $nameParts[0] ?? '';
            $lastName = $nameParts[1] ?? '';
        }
        if ($firstName === '' || $lastName === '') {
            throw new RuntimeException('نام و نام خانوادگی مشتری برای ساخت حساب راهکاران کامل نیست.');
        }

        $salesOfficeId = filter_var($this->settings->get('sales_office_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $salesOfficeIds = $this->salesOfficeIdsForNewCustomer();
        $currencyId = filter_var($this->settings->get('currency_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($salesOfficeId === false || $salesOfficeIds === [] || $currencyId === false) {
            throw new RuntimeException('شناسه مرکز فروش و ارز راهکاران باید برای ایجاد مشتری تنظیم شوند.');
        }

        $now = now();
        $date = '/Date('.$now->getTimestampMs().'+0330)/';
        $phone = (string) ($address['phone'] ?: $user?->phone);

        return [
            'Addresses' => [[
                'Details' => $this->normalizePersianText($address['details']),
                'Email' => $user?->email,
                'Fax' => null,
                'IsDefault' => true,
                'Location' => [
                    'Latitude' => $address['latitude'],
                    'Longitude' => $address['longitude'],
                ],
                'Name' => $this->normalizePersianText((string) ($address['name'] ?: 'آدرس اصلی')),
                'RegionalDivisionRef' => $regionalDivisionRef,
                'Tel' => $phone,
                'Type' => 3,
                'ZipCode' => $address['postal_code'],
            ]],
            'CurrencyRef' => $currencyId,
            'DeclarationDate' => $date,
            'EconomicCode' => null,
            'ExchangeCode' => null,
            'IsExportCustomer' => false,
            'Number' => null,
            'Party' => [
                'BirthCertificateNumber' => null,
                'BirthDate' => null,
                'CompanyName' => '',
                'CompanyRegisterationCode' => null,
                'FatherName' => $user?->father_name ? $this->normalizePersianText($user->father_name) : null,
                'FidaRegistration' => null,
                'FirstName' => $firstName,
                'LastName' => $lastName,
                'Mobile' => $phone,
                'NationalID' => $nationalId,
                'Type' => 0,
            ],
            'SalesOfficeIDs' => $salesOfficeIds,
            'SecondCode' => null,
            'Type' => 1,
        ];
    }

    /**
     * @return list<int>
     */
    private function salesOfficeIdsForNewCustomer(): array
    {
        $configuredIds = $this->settings->get('sales_office_ids');
        $values = is_array($configuredIds) ? $configuredIds : explode(',', (string) $configuredIds);
        $ids = [];

        foreach ($values as $value) {
            $id = filter_var(trim((string) $value), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                return [];
            }

            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    private function normalizePersianText(string $text): string
    {
        return strtr($text, [
            'ي' => 'ی',
            'ى' => 'ی',
            'ك' => 'ک',
            'ة' => 'ه',
        ]);
    }

    /**
     * @return array{details: string, postal_code: ?string, phone: ?string, receiver_name: ?string, name: ?string, latitude: ?string, longitude: ?string, regional_division_ref: mixed, city_name: string}|null
     */
    private function shippingAddressData(Order $order): ?array
    {
        $address = $order->address;
        if ($address) {
            $cityName = (string) ($address->city?->name ?? $address->city_id ?? 'نامشخص');

            return [
                'details' => $address->full_address,
                'postal_code' => $address->postal_code,
                'phone' => $address->receiver_phone,
                'receiver_name' => $address->receiver_name,
                'name' => $address->label,
                'latitude' => $address->latitude,
                'longitude' => $address->longitude,
                'regional_division_ref' => ($this->settings->get('regional_division_refs') ?? [])[$address->city_id]
                    ?? $this->settings->get('default_regional_division_ref'),
                'city_name' => $cityName,
            ];
        }

        $snapshot = json_decode((string) $order->shipping_address_snapshot, true);
        if (! is_array($snapshot) || ! filled(data_get($snapshot, 'address'))) {
            return null;
        }

        $cityName = (string) data_get($snapshot, 'city', 'نامشخص');
        $provinceName = (string) data_get($snapshot, 'province', '');
        $details = implode('، ', array_filter([$provinceName, $cityName, (string) data_get($snapshot, 'address')]));

        return [
            'details' => $details,
            'postal_code' => data_get($snapshot, 'postal_code'),
            'phone' => data_get($snapshot, 'phone'),
            'receiver_name' => data_get($snapshot, 'full_name'),
            'name' => 'آدرس تپسی‌شاپ',
            'latitude' => data_get($snapshot, 'latitude'),
            'longitude' => data_get($snapshot, 'longitude'),
            'regional_division_ref' => ($this->settings->get('regional_division_refs') ?? [])[$cityName]
                ?? $this->settings->get('default_regional_division_ref'),
            'city_name' => $cityName,
        ];
    }

    private function ensureCustomerAddress(Order $order, int $customerId): ?int
    {
        $address = $this->shippingAddressData($order);
        if (! $address) {
            return null;
        }

        $details = $address['details'];
        $postalCode = (string) $address['postal_code'];
        $addressId = $this->rahkaran->findShippingAddressId($customerId, $details, $postalCode);
        if ($addressId === null) {
            $regionalDivisionRef = filter_var($address['regional_division_ref'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($regionalDivisionRef === false) {
                throw new RuntimeException("ناحیهٔ راهکاران برای شهر {$address['city_name']} تنظیم نشده است.");
            }

            $createdAddressId = $this->rahkaran->createCustomerAddress($customerId, [
                'regional_division_ref' => $regionalDivisionRef,
                'details' => $details,
                'phone' => (string) $address['phone'],
                'zip_code' => $postalCode,
                'name' => (string) ($address['name'] ?: 'آدرس سفارش سایت'),
            ]);

            $addressId = $this->rahkaran->findShippingAddressId($customerId, $details, $postalCode)
                ?? $createdAddressId;
        }

        if ($addressId === null) {
            throw new RuntimeException('شناسه نشانی ارسال کالا از راهکاران دریافت نشد.');
        }

        $this->rahkaran->ensureDefaultShippingAddress($customerId, $addressId, [
            'details' => $details,
            'phone' => (string) $address['phone'],
            'zip_code' => $postalCode,
        ]);

        if ($order->address) {
            $order->address->forceFill(['rahkaran_address_id' => $addressId])->save();
        }

        return $addressId;
    }

    private function refreshInvalidCustomerAddress(Order $order, Collection $invoices, bool $forceRefresh = false): void
    {
        $pendingInvoices = $invoices->whereNull('remote_id');
        $failedInvoices = $pendingInvoices;
        if ($failedInvoices->isEmpty()) {
            if ($forceRefresh) {
                throw new RuntimeException('فاکتور ارسال‌نشده‌ای برای اصلاح آدرس در راهکاران وجود ندارد.');
            }

            return;
        }

        if (! $this->shippingAddressData($order)) {
            if ($forceRefresh) {
                throw new RuntimeException('آدرس سفارش برای ساخت آدرس معتبر جدید در راهکاران موجود نیست.');
            }

            return;
        }

        $customerId = (int) ($order->rahkaran_customer_id ?: data_get($failedInvoices->first()->payload, 'customerId', 0));
        if ($customerId <= 0) {
            $customerId = $this->findCustomerId($order);
        }

        $addressId = $this->ensureCustomerAddress($order, $customerId);
        if (! $addressId) {
            if ($forceRefresh) {
                throw new RuntimeException('شناسه نشانی ارسال کالا از راهکاران دریافت نشد.');
            }

            return;
        }

        DB::transaction(function () use ($order, $invoices, $customerId, $addressId): void {
            foreach ($invoices->whereNull('remote_id') as $invoice) {
                $payload = $invoice->payload;
                $payload['customerId'] = (string) $customerId;
                $payload['addressId'] = (string) $addressId;
                $invoice->update(['payload' => $payload]);
            }

            $order->forceFill(['rahkaran_customer_id' => $customerId])->saveQuietly();
        });
    }

    private function buildInvoice(Order $order, Collection $group, int $area, string $salesTypeId): array
    {
        $items = [];

        foreach ($this->invoiceLineGroups($group) as $index => $lineGroup) {
            /** @var OrderItem $item */
            $item = $lineGroup->first();
            ['part_ref' => $partRef, 'unit_ref' => $unitRef] = $this->invoiceProductReferences($item);
            $quantity = (int) $lineGroup->sum(fn (OrderItem $lineItem): int => (int) $lineItem->quantity);
            $subtotal = (int) $lineGroup->sum(fn (OrderItem $lineItem): int => (int) $lineItem->subtotal);
            $feeTotal = $lineGroup->sum(fn (OrderItem $lineItem): int => (int) $lineItem->product_price * (int) $lineItem->quantity);
            $fee = (int) round($feeTotal / max(1, $quantity));

            $items[] = [
                'id' => '-1',
                'index' => $index + 1,
                'productId' => (string) $partRef,
                'quantity' => (string) $quantity,
                'salesAreaId' => (string) $area,
                'type' => 1,
                'fee' => (string) $fee,
                'price' => (string) $subtotal,
                'netPrice' => (string) $subtotal,
                'additionAmount' => '0',
                'reductionAmount' => '0',
                'inventoryID' => (string) $this->settings->get('inventory_id'),
                'plantID' => (string) $this->settings->get('plant_id'),
                'unitId' => (string) $unitRef,
                'description' => $item->product_name,
                'productPackQuantity' => '0',
            ];
        }

        $itemsTotal = $group->sum(fn ($item): int => (int) $item->subtotal);

        return $this->invoicePayload($order, $area, $salesTypeId, $items, $itemsTotal);
    }

    private function buildShippingInvoice(Order $order, int $area, string $salesTypeId, int $shippingCost): array
    {
        $partRef = (int) $this->settings->get('shipping_part_ref');
        $unitRef = (int) $this->settings->get('shipping_unit_ref');
        if ($partRef <= 0 || $unitRef <= 0) {
            throw new RuntimeException('شناسه کالا یا واحد هزینه ارسال در تنظیمات راهکاران معتبر نیست.');
        }

        $items = [[
            'id' => '-1',
            'index' => 1,
            'productId' => (string) $partRef,
            'quantity' => '1',
            'salesAreaId' => (string) $area,
            'type' => 1,
            'fee' => (string) $shippingCost,
            'price' => (string) $shippingCost,
            'netPrice' => (string) $shippingCost,
            'additionAmount' => '0',
            'reductionAmount' => '0',
            'inventoryID' => (string) $this->settings->get('inventory_id'),
            'plantID' => (string) $this->settings->get('plant_id'),
            'unitId' => (string) $unitRef,
            'description' => 'هزینه ارسال سفارش '.$order->order_number,
            'productPackQuantity' => '0',
        ]];

        return $this->invoicePayload($order, $area, $salesTypeId, $items, $shippingCost);
    }

    private function invoicePayload(Order $order, int $area, string $salesTypeId, array $items, int $itemsTotal): array
    {
        return [
            'id' => '-1',
            'recipientType' => (int) $this->settings->get('invoice_recipient_type'),
            'customerId' => '',
            'oneTimeCustomerId' => '',
            'salesAreaId' => (string) $area,
            'salesOfficeId' => (string) $this->settings->get('sales_office_id'),
            'salesTypeId' => $salesTypeId,
            'date' => $this->orderDateForRahkaran($order),
            'addressId' => '',
            'currencyId' => (string) $this->settings->get('currency_id'),
            'payerType' => (int) $this->settings->get('invoice_payer_type'),
            'plantId' => (string) $this->settings->get('plant_id'),
            'inventoryId' => (string) $this->settings->get('inventory_id'),
            'price' => (string) $itemsTotal,
            'netPrice' => (string) $itemsTotal,
            'additionAmount' => '0',
            'reductionAmount' => '0',
            'description' => 'سفارش زیوتو '.$order->order_number.' / '.$area,
            'items' => $items,
        ];
    }

    private function orderDateForRahkaran(Order $order): string
    {
        $createdAt = $order->created_at;

        return '/Date('.$createdAt->getTimestampMs().$createdAt->format('O').')/';
    }

    private function buildTrackingFactors(Collection $group, array $invoiceItems): array
    {
        $factorRef = (int) $this->settings->get('tracking_factor_ref');
        $hasAssignedSerials = $group->contains(fn ($item) => $item->rahkaranSerials->isNotEmpty());
        if ($factorRef <= 0 && $hasAssignedSerials) {
            throw new RuntimeException('شناسه عامل کنترل موجودی سریال در تنظیمات راهکاران وارد نشده است.');
        }

        $factors = [];

        foreach ($this->invoiceLineGroups($group) as $rowIndex => $lineGroup) {
            $line = $invoiceItems[$rowIndex];

            foreach ($lineGroup as $item) {
                $serials = $item->rahkaranSerials->pluck('serial')->values();
                $stockProduct = $item->product?->baseProduct ?? $item->product;
                $serialAllocationEnabled = setting('rahkaran_serial_tracking_enabled', false)
                    || InventorySource::usesRahkaranInventory();
                if ($serialAllocationEnabled && $stockProduct?->rahkaran_serial_tracked) {
                    $required = (int) $item->quantity * ($item->product?->pack_size ?? 1);
                    if ($serials->count() < $required) {
                        throw new RuntimeException("برای قلم سفارش {$item->product_name} سریال کافی تخصیص داده نشده است.");
                    }
                }

                foreach ($serials as $serial) {
                    $factors[] = [
                        'ID' => 0,
                        'Radif' => (int) $line['index'],
                        'MahsolRef' => (int) $line['productId'],
                        'VahedRef' => (int) $line['unitId'],
                        'AmelKontrolMojodi' => (string) $serial,
                        'Meghdar' => 1,
                        'Sys__EntityModificationState' => 'New',
                        'sys__entityCode' => $factorRef,
                    ];
                }
            }
        }

        return $factors;
    }

    /**
     * @return Collection<int, Collection<int, OrderItem>>
     */
    private function invoiceLineGroups(Collection $items): Collection
    {
        return $items->groupBy(fn (OrderItem $item): string => $this->invoiceLineKey($item))->values();
    }

    private function invoiceLineKey(OrderItem $item): string
    {
        $references = $this->invoiceProductReferences($item);

        return implode('|', [
            $references['part_ref'],
            $references['unit_ref'],
            1,
            (int) $this->settings->get('inventory_id'),
            (int) $this->settings->get('plant_id'),
            0,
        ]);
    }

    /**
     * @return array{part_ref: int, unit_ref: int}
     */
    private function invoiceProductReferences(OrderItem $item): array
    {
        if (! $item->product) {
            throw new RuntimeException("محصول سفارش {$item->product_name} حذف شده است.");
        }

        $product = $item->product->baseProduct ?? $item->product;
        $partRef = $item->product->rahkaran_part_ref ?? $product->rahkaran_part_ref;
        $unitRefs = $this->settings->get('unit_refs') ?? [];
        $unitRef = $item->product->rahkaran_unit_ref
            ?? $product->rahkaran_unit_ref
            ?? $unitRefs[$item->product->sku]
            ?? $unitRefs[$product->sku]
            ?? null;
        if (! $partRef || ! $unitRef) {
            throw new RuntimeException("شناسهٔ کالا یا واحد راهکاران برای SKU {$item->product->sku} تنظیم نشده است.");
        }

        return ['part_ref' => (int) $partRef, 'unit_ref' => (int) $unitRef];
    }

    private function fail(Order $order, string $message): array
    {
        $order->forceFill(['rahkaran_sync_status' => 'failed', 'rahkaran_sync_error' => $message])->saveQuietly();
        HesabfaSyncLog::query()->create([
            'order_id' => $order->id,
            'sync_type' => 'rahkaran_invoice',
            'status' => 'failed',
            'request_data' => ['order_number' => $order->order_number],
            'error_message' => $message,
        ]);

        return ['success' => false, 'message' => $message];
    }
}

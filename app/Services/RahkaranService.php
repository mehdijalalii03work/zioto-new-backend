<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class RahkaranService
{
    private const string SESSION_COOKIES_CACHE_KEY = 'rahkaran:session-cookies';

    public function __construct(private RahkaranSettings $settings) {}

    public function isConfigured(): bool
    {
        return filter_var($this->settings->get('base_url'), FILTER_VALIDATE_URL) !== false
            && filled($this->settings->get('username'))
            && filled($this->settings->get('password'));
    }

    public function getProductCatalogPage(int $page, int $pageSize): array
    {
        $products = $this->post($this->url('/Sales/ProductManagement/Services/ProductManagementService.svc/GetProducts'), [
            'filter' => ['PageIndex' => $page, 'PageSize' => $pageSize, 'TrackingFactorFilter' => 'All'],
        ])->throw()->json();

        if (! is_array($products) || ! array_is_list($products)) {
            throw new RuntimeException('پاسخ فهرست کالاهای راهکاران معتبر نیست.');
        }

        return $products;
    }

    /** @return list<array<string, mixed>> */
    public function getAllCustomers(): array
    {
        $url = $this->url('/Sales/PartyManagement/Services/PartyManagementService.svc/GetCustomers');
        $response = $this->request()->timeout(120)->get($url);
        if (in_array($response->status(), [401, 403], true)) {
            Cache::forget(self::SESSION_COOKIES_CACHE_KEY);
            $response = $this->request()->timeout(120)->get($url);
        }
        $customers = $this->decode($response->throw()->json());

        if (! is_array($customers) || ! array_is_list($customers)) {
            throw new RuntimeException('پاسخ فهرست مشتریان راهکاران معتبر نیست.');
        }

        return $customers;
    }

    public function getSerialsForPart(int $partRef): array
    {
        return $this->getSerialsForParts([$partRef])[$partRef]
            ?? throw new RuntimeException('کالای راهکاران در پاسخ دریافت سریال پیدا نشد.');
    }

    /**
     * @param  list<int>  $partRefs
     * @return array<int, list<array{Serial: string}>>
     */
    public function getSerialsForParts(array $partRefs): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($partRefs)), 100) as $chunk) {
            $response = $this->post($this->url('/Sales/SalesDocument/Services/SalesDocumentService.svc/products'), [
                'ProductIDs' => $chunk,
                'InventoryID' => (int) $this->settings->get('inventory_id'),
                'CalculateRemaining' => true,
                'IncludeTrackingFactors' => true,
                'PageIndex' => 0,
                'PageSize' => count($chunk),
            ]);
            $products = $this->decode($response->throw()->json());
            if (! is_array($products) || ! array_is_list($products)) {
                throw new RuntimeException('پاسخ دریافت گروهی سریال راهکاران معتبر نیست.');
            }

            foreach ($products as $product) {
                $id = (int) ($product['id'] ?? 0);
                if (! in_array($id, $chunk, true)) {
                    continue;
                }

                $trackingFactors = $product['trackingFactors'] ?? null;
                if (! is_array($trackingFactors)
                    || ! is_array($trackingFactors['structure'] ?? null)
                    || ! is_array($trackingFactors['values'] ?? null)) {
                    continue;
                }

                $result[$id] = $this->serialsFromTrackingFactors($trackingFactors);
            }
        }

        return $result;
    }

    /**
     * @return list<array{Serial: string}>
     */
    private function serialsFromTrackingFactors(array $trackingFactors): array
    {
        $serialIndex = collect($trackingFactors['structure'] ?? [])
            ->search(fn (array $factor): bool => trim((string) ($factor['title'] ?? '')) === 'سریال');
        if ($serialIndex === false) {
            return [];
        }

        $serials = [];
        foreach ($trackingFactors['values'] ?? [] as $record) {
            $serial = trim((string) ($record['values'][$serialIndex] ?? ''));
            if ($serial !== '' && (float) ($record['remaining']['physical'] ?? 0) > 0) {
                $serials[$serial] = ['Serial' => $serial];
            }
        }

        return array_values($serials);
    }

    public function getPartBySerial(string $serial): ?array
    {
        $response = $this->get($this->url('/Logistics/InventorySerialManagement/WebServices/LicenseBasedServices/InventorySerialManagement.svc/PartBySerial/'.rawurlencode($serial)));
        $data = $this->decode($response->throw()->json());

        if (isset($data[0]) && is_array($data[0])) {
            return $data[0];
        }

        return is_array($data) ? $data : null;
    }

    public function getStock(int $partRef, int $inventoryId, int $plantId): float
    {
        $response = $this->post($this->url('/Sales/SalesDocument/Services/SalesDocumentService.svc/productInventoryRemainingValue'), [
            'ProductID' => $partRef,
            'InventoryID' => $inventoryId,
            'PlantID' => $plantId,
        ]);
        $data = $this->decode($response->throw()->json());

        $quantity = $data['ActualRemainingValue'] ?? $data['actualRemainingValue'] ?? $data[0]['ActualRemainingValue'] ?? $data[0]['actualRemainingValue'] ?? null;
        if (! is_numeric($quantity)) {
            throw new RuntimeException('پاسخ تعداد موجودی راهکاران معتبر نیست.');
        }

        return (float) $quantity;
    }

    public function findCustomerIdByNationalId(string $nationalId): ?int
    {
        $nationalId = $this->normalizeNationalId($nationalId);
        if ($nationalId === '') {
            return null;
        }

        $result = $this->callBusinessRule('وب سرویس فراخوانی شناسه مشتری با کد ملی', ['NationalID' => $nationalId]);
        $customerId = $result['CustomerID'] ?? $result[0]['CustomerID'] ?? null;

        return $customerId ? (int) $customerId : null;
    }

    /** @param list<int> $salesOfficeIds */
    public function hasCustomerSalesOffice(int $customerId, int $salesOfficeId): bool
    {
        $response = $this->post($this->url('/Sales/PartyManagement/Services/PartyManagementService.svc/GetCustomerSalesOffices'), [
            'CustomerID' => $customerId,
            'RelatedEntityID' => $salesOfficeId,
        ]);
        $relatedOffices = $this->decode($response->throw()->json());

        foreach (is_array($relatedOffices) ? $relatedOffices : [] as $relatedOffice) {
            if ((int) ($relatedOffice['RelatedEntityRef'] ?? 0) === $salesOfficeId) {
                return true;
            }
        }

        return false;
    }

    public function updateCustomerSalesOffices(int $customerId, array $salesOfficeIds): void
    {
        $serviceUrl = $this->url('/Sales/PartyManagement/Services/PartyManagementService.svc');
        $existingSalesOfficeIds = [];

        foreach (array_values(array_unique($salesOfficeIds)) as $salesOfficeId) {
            $response = $this->post($serviceUrl.'/GetCustomerSalesOffices', [
                'CustomerID' => $customerId,
                'RelatedEntityID' => $salesOfficeId,
            ]);
            $relatedOffices = $this->decode($response->throw()->json());

            foreach (is_array($relatedOffices) ? $relatedOffices : [] as $relatedOffice) {
                $relatedOfficeId = $relatedOffice['RelatedEntityRef'] ?? null;
                if (is_numeric($relatedOfficeId)) {
                    $existingSalesOfficeIds[] = (int) $relatedOfficeId;
                }
            }
        }

        $salesOfficeIds = array_values(array_diff(array_unique($salesOfficeIds), array_unique($existingSalesOfficeIds)));
        if ($salesOfficeIds === []) {
            Log::channel('rahkaran')->info('Rahkaran customer sales offices already up to date', [
                'customer_id' => $customerId,
            ]);

            return;
        }

        $url = $this->url('/Sales/PartyManagement/Services/PartyManagementService.svc/UpdateCustomer');
        $response = $this->post($url, [
            'ID' => $customerId,
            'SalesOfficeIDs' => array_map(
                fn (int $salesOfficeId): array => [
                    'Action' => 1,
                    'NewValue' => $salesOfficeId,
                    'OldValue' => null,
                ],
                array_values(array_unique($salesOfficeIds)),
            ),
        ]);

        Log::channel('rahkaran')->info('Rahkaran customer sales offices update response', [
            'customer_id' => $customerId,
            'http_status' => $response->status(),
            'response_body' => $response->body(),
        ]);

        $response->throw();
    }

    public function findOrCreateCustomerByNationalId(string $nationalId, array $customer): int
    {
        $nationalId = $this->normalizeNationalId($nationalId);
        if ($nationalId === '') {
            throw new RuntimeException('کد ملی مشتری برای ساخت حساب راهکاران معتبر نیست.');
        }

        return Cache::lock('rahkaran:customer:'.hash('sha256', $nationalId), 60)->block(30, function () use ($nationalId, $customer): int {
            $customerId = $this->findCustomerIdByNationalId($nationalId);
            if ($customerId !== null) {
                return $customerId;
            }

            try {
                $response = $this->post($this->url('/Sales/PartyManagement/Services/PartyManagementService.svc/PlaceCustomer'), $customer);
                $result = $this->decode($response->throw()->json());
                $customerId = $result['CustomerID'] ?? $result[0]['CustomerID'] ?? null;
                if (is_numeric($customerId) && (int) $customerId > 0) {
                    return (int) $customerId;
                }
            } catch (\Throwable $exception) {
                // A timeout can happen after Rahkaran has created the customer.
                $customerId = $this->findCustomerIdByNationalId($nationalId);
                if ($customerId !== null) {
                    return $customerId;
                }

                throw $exception;
            }

            $customerId = $this->findCustomerIdByNationalId($nationalId);
            if ($customerId !== null) {
                return $customerId;
            }

            throw new RuntimeException('راهکاران مشتری را ایجاد کرد اما شناسه مشتری برنگرداند.');
        });
    }

    private function normalizeNationalId(string $nationalId): string
    {
        return preg_replace('/\D/u', '', strtr(trim($nationalId), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ])) ?? '';
    }

    public function findShippingAddressId(int $customerId, string $details, string $postalCode): ?int
    {
        $customer = $this->getCustomer($customerId);
        $addressId = null;
        foreach ($customer['Addresses'] ?? [] as $address) {
            if (in_array((int) ($address['Type'] ?? 0), [1, 3], true)
                && trim((string) ($address['Details'] ?? '')) === trim($details)
                && trim((string) ($address['ZipCode'] ?? '')) === trim($postalCode)) {
                $id = (int) ($address['ID'] ?? $address['AddressRef'] ?? 0);
                if ($id > 0) {
                    $addressId = max($addressId ?? 0, $id);
                }
            }
        }

        return $addressId;
    }

    public function ensureDefaultShippingAddress(int $customerId, int $addressId, array $address): void
    {
        $customer = $this->getCustomer($customerId);
        $hasDefaultShippingAddress = collect($customer['Addresses'] ?? [])->contains(
            fn (array $candidate): bool => in_array((int) ($candidate['Type'] ?? 0), [1, 3], true)
                && filter_var($candidate['IsDefault'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
        if ($hasDefaultShippingAddress) {
            return;
        }

        $customerNumber = $customer['Number'] ?? $customer['number'] ?? null;
        if (! filled($customerNumber)) {
            throw new RuntimeException('شماره مشتری برای تعیین آدرس پیش‌فرض راهکاران دریافت نشد.');
        }

        $this->post($this->url('/Sales/PartyManagement/Services/PartyManagementService.svc/UpdateCustomer'), [
            'Number' => (string) $customerNumber,
            'Type' => (int) ($customer['Type'] ?? 1),
            'AddressType' => 1,
            'EconomicCode' => $customer['EconomicCode'] ?? null,
            'ExchangeCode' => $customer['ExchangeCode'] ?? null,
            'SecondCode' => $customer['SecondCode'] ?? null,
            'CurrencyRef' => (int) ($customer['CurrencyRef'] ?? 1),
            'DeclarationDate' => $customer['DeclarationDate'] ?? '/Date('.now()->getTimestampMs().now()->format('O').')/',
            'IsExportCustomer' => (bool) ($customer['IsExportCustomer'] ?? false),
            'AddressRef' => (string) $addressId,
            'IsDefault' => true,
            'AddressDetail' => $address['details'],
            'Addresses' => [[
                'AddressRef' => (string) $addressId,
                'Type' => 1,
                'IsDefault' => true,
                'Details' => $address['details'],
                'AddressDetail' => $address['details'],
                'Phone' => $address['phone'],
                'Tel' => $address['phone'],
                'ZipCode' => $address['zip_code'],
            ]],
            'Email' => $customer['Email'] ?? null,
            'Phone' => $address['phone'],
            'Fax' => null,
            'ZipCode' => $address['zip_code'],
            'Tel' => $address['phone'],
        ])->throw();

        $updatedCustomer = $this->getCustomer($customerId);
        $addressIsDefault = collect($updatedCustomer['Addresses'] ?? [])->contains(
            fn (array $candidate): bool => $this->isTargetShippingAddress($candidate, $addressId, $address)
                && filter_var($candidate['IsDefault'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
        if (! $addressIsDefault) {
            throw new RuntimeException('راهکاران آدرس سفارش را به‌عنوان آدرس پیش‌فرض ارسال ثبت نکرد.');
        }
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array{details: string, phone: string, zip_code: string}  $address
     */
    private function isTargetShippingAddress(array $candidate, int $addressId, array $address): bool
    {
        if (! in_array((int) ($candidate['Type'] ?? 0), [1, 3], true)) {
            return false;
        }

        $candidateId = (int) ($candidate['ID'] ?? $candidate['AddressRef'] ?? 0);
        if ($candidateId > 0) {
            return $candidateId === $addressId;
        }

        return trim((string) ($candidate['Details'] ?? $candidate['AddressDetail'] ?? '')) === trim($address['details'])
            && trim((string) ($candidate['ZipCode'] ?? '')) === trim($address['zip_code']);
    }

    private function getCustomer(int $customerId): array
    {
        $now = now();
        $toDate = '/Date('.$now->getTimestampMs().$now->format('O').')/';
        $response = $this->post($this->url('/Sales/PartyManagement/Services/PartyManagementService.svc/GetCustomerList'), [
            'MasterEntityID' => $customerId,
            'PageIndex' => 1,
            'PageSize' => 1,
            'FromDate' => '/Date(0+0330)/',
            'ToDate' => $toDate,
            'LastModificationDate' => $toDate,
        ]);
        $customers = $this->decode($response->throw()->json());
        $customer = $customers[0] ?? null;
        if ((int) ($customer['ID'] ?? 0) !== $customerId || ! array_key_exists('Addresses', $customer)
            || ($customer['Addresses'] !== null && ! is_array($customer['Addresses']))) {
            throw new RuntimeException('فهرست نشانی‌های مشتری از راهکاران دریافت نشد.');
        }

        return $customer;
    }

    public function createCustomerAddress(int $customerId, array $address): ?int
    {
        return Cache::lock("rahkaran:customer-address:{$customerId}", 120)->block(30, function () use ($customerId, $address): ?int {
            $customer = $this->getCustomer($customerId);
            if ($customer['Addresses'] ?? []) {
                return $this->findShippingAddressId($customerId, $address['details'], $address['zip_code'])
                    ?? $this->createAdditionalCustomerAddress($customerId, $address);
            }

            return $this->createFirstDefaultCustomerAddress($customerId, $address);
        });
    }

    private function createFirstDefaultCustomerAddress(int $customerId, array $address): int
    {
        $change = static fn (int|string $value): array => ['Action' => 1, 'NewValue' => $value, 'OldValue' => null];

        $this->post($this->url('/Sales/PartyManagement/Services/PartyManagementService.svc/UpdateCustomer'), [
            'ID' => $customerId,
            'Addresses' => [[
                'AddressRef' => 0,
                'IsDeleted' => false,
                'CityRef' => $change($address['regional_division_ref']),
                'Details' => $change($address['details']),
                'Name' => $change($address['name']),
                'Tel' => $change($address['phone']),
                'Type' => $change(3),
                'ZipCode' => $change($address['zip_code']),
                'IsDefault' => $change(1),
            ]],
        ])->throw();

        $customer = $this->getCustomer($customerId);
        foreach ($customer['Addresses'] ?? [] as $candidate) {
            $addressId = (int) ($candidate['ID'] ?? $candidate['AddressRef'] ?? 0);
            if ($addressId > 0
                && in_array((int) ($candidate['Type'] ?? 0), [1, 3], true)
                && filter_var($candidate['IsDefault'] ?? false, FILTER_VALIDATE_BOOLEAN)
                && trim((string) ($candidate['Details'] ?? '')) === trim($address['details'])
                && trim((string) ($candidate['ZipCode'] ?? '')) === trim($address['zip_code'])) {
                return $addressId;
            }
        }

        throw new RuntimeException('ثبت اولین آدرس پیش‌فرض ارسال در راهکاران تأیید نشد.');
    }

    private function createAdditionalCustomerAddress(int $customerId, array $address): ?int
    {
        $result = $this->callBusinessRule('ایجاد آدرس جدید برای مشتری', [
            'CustomerID' => $customerId,
            'RegionalDivisionRef' => $address['regional_division_ref'],
            'Details' => $address['details'],
            'Phone' => $address['phone'],
            'ZipCode' => $address['zip_code'],
            'AddressName' => $address['name'],
            'Type' => 1,
        ]);
        $addressId = $result['CustomerAddressID'] ?? null;

        return $addressId ? (int) $addressId : null;
    }

    public function placeInvoice(array $invoice): int
    {
        $response = $this->post($this->url('/Sales/InvoiceManagement/Services/InvoiceManagementService.svc/PlaceInvoice'), $invoice);
        $data = $response->throw()->json();
        if (is_string($data)) {
            $data = json_decode($data, true) ?? $data;
        }

        $invoiceId = is_array($data)
            ? ($data['ID'] ?? $data[0]['ID'] ?? null)
            : $data;
        $successMessage = is_string($data) ? $data : $response->body();
        if (preg_match('/^فاکتور\s+با\s+شناسه\s+([0-9]+)\s+ثبت\s+شد[.،]?$/u', trim($successMessage), $matches) === 1) {
            $invoiceId = $matches[1];
        }

        $invoiceId = is_int($invoiceId) || is_string($invoiceId)
            ? filter_var($invoiceId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($invoiceId === false) {
            throw new RuntimeException(self::errorMessage($response->body()) ?? 'راهکاران شناسه فاکتور را برنگرداند.');
        }

        return $invoiceId;
    }

    public static function errorMessage(string $body): ?string
    {
        $body = trim($body);
        $decoded = json_decode($body, true);
        $message = json_last_error() === JSON_ERROR_NONE ? self::extractErrorMessage($decoded) : $body;
        if ($message !== null && str_contains($message, 'XmlObjectSerializerReadContext')
            && str_contains($message, 'Expecting state')) {
            return 'راهکاران هنگام خواندن ساختار درخواست خطا داد. نام فیلد در پاسخ مشخص نشده است.';
        }

        if ($message === null || str_starts_with(ltrim($message), '<')) {
            return null;
        }

        $message = str_replace(['\\r\\n', '\\n', '\\r', "\r\n", "\r"], "\n", $message);
        $message = preg_split('/\n\s*at\s+/u', $message, 2)[0] ?? $message;
        $message = preg_replace('/^.*?Exception:\s*/u', '', $message, 1) ?? $message;

        $message = trim($message);

        return $message === '' ? null : $message;
    }

    private static function extractErrorMessage(mixed $value): ?string
    {
        if (is_string($value)) {
            return trim($value) !== '' && ! is_numeric($value) ? $value : null;
        }

        if (is_array($value)) {
            foreach (['Message', 'message', 'ExceptionMessage', 'exceptionMessage', 'detail', 'Exception', 'exception', 'Error', 'error'] as $key) {
                if (($message = self::extractErrorMessage($value[$key] ?? null)) !== null) {
                    return $message;
                }
            }
        }

        return null;
    }

    public function addInvoiceTrackingFactors(int $invoiceId, array $factors): void
    {
        $this->callBusinessRule('اضافه کردن عامل کنترل موجودی در فاکتور فروش', [
            'InvoiceID' => $invoiceId,
            'InEtelatTakmiliFaktorItemList' => $factors,
        ]);
    }

    public function testConnection(): array
    {
        $response = $this->get($this->url('/Framework/Services/AuthenticationService.svc/now'));

        $response->throw();

        return ['success' => true, 'server_time' => $response->json()];
    }

    private function callBusinessRule(string $name, array $parameters): array
    {
        $response = $this->post($this->url('/System/BusinessRuleEngine/Service.svc/Call'), [
            'Name' => $name,
            'Parameters' => json_encode($parameters, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);

        $result = $this->decode($response->throw()->json());
        if (is_string($result)) {
            return json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        }

        return is_array($result) ? $result : [];
    }

    private function request(?array $cookies = null): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('تنظیمات اتصال راهکاران کامل نیست.');
        }

        return Http::timeout(30)
            ->acceptJson()
            ->withCookies($cookies ?? $this->sessionCookies(), (string) parse_url((string) $this->settings->get('base_url'), PHP_URL_HOST));
    }

    private function get(string $url): Response
    {
        $response = $this->request()->get($url);
        if (in_array($response->status(), [401, 403], true)) {
            Cache::forget(self::SESSION_COOKIES_CACHE_KEY);
            $response = $this->request()->get($url);
        }

        return $response;
    }

    private function post(string $url, array $payload): Response
    {
        $cookies = $this->sessionCookies();
        $this->logInvoiceRequestAsCurl($url, $payload, $cookies);
        $response = $this->request($cookies)->post($url, $payload);
        if (in_array($response->status(), [401, 403], true)) {
            Cache::forget(self::SESSION_COOKIES_CACHE_KEY);
            $cookies = $this->sessionCookies();
            $this->logInvoiceRequestAsCurl($url, $payload, $cookies);
            $response = $this->request($cookies)->post($url, $payload);
        }

        if ($response->failed() && str_contains($response->body(), 'XmlObjectSerializerReadContext')
            && str_contains($response->body(), 'Expecting state')) {
            Log::channel('rahkaran')->warning('Rahkaran rejected request structure', [
                'operation' => basename((string) parse_url($url, PHP_URL_PATH)),
                'http_status' => $response->status(),
                'field_types' => array_map('gettype', $payload),
                'business_rule' => $payload['Name'] ?? null,
            ]);
        }

        return $response;
    }

    /**
     * @param  array<string, string>  $cookies
     */
    private function logInvoiceRequestAsCurl(string $url, array $payload, array $cookies): void
    {
        if (! config('rahkaran.log_invoice_curl') || ! str_ends_with($url, '/InvoiceManagementService.svc/PlaceInvoice')) {
            return;
        }

        $cookieHeader = collect($cookies)
            ->map(fn (string $value, string $name): string => $name.'='.$value)
            ->implode('; ');
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $curl = 'curl --request POST '.escapeshellarg($url)
            .' --header '.escapeshellarg('Accept: application/json')
            .' --header '.escapeshellarg('Content-Type: application/json')
            .' --cookie '.escapeshellarg($cookieHeader)
            .' --data-raw '.escapeshellarg($body);

        Log::channel('rahkaran')->info($curl);
    }

    /**
     * @return array<string, string>
     */
    private function sessionCookies(): array
    {
        return Cache::remember(self::SESSION_COOKIES_CACHE_KEY, now()->addMinutes(20), function (): array {
            $baseUrl = rtrim((string) $this->settings->get('base_url'), '/');
            $session = Http::timeout(30)->acceptJson()->get($baseUrl.'/Framework/Services/AuthenticationService.svc/session')->throw()->json();
            $encryptedPassword = $this->encryptPassword(
                (string) $session['id'],
                (string) $session['rsa']['M'],
                (string) $session['rsa']['E'],
            );
            $login = Http::timeout(30)->acceptJson()->post($baseUrl.'/Framework/Services/AuthenticationService.svc/login', [
                'sessionId' => $session['id'],
                'username' => $this->settings->get('username'),
                'password' => $encryptedPassword,
            ])->throw();
            $sessionCookie = collect($login->cookies()->toArray())
                ->first(fn (array $cookie): bool => str_starts_with((string) ($cookie['Name'] ?? ''), 'sg-auth'));
            $cookie = $sessionCookie['Value'] ?? null;

            if (! $cookie) {
                throw new RuntimeException('ورود به راهکاران انجام شد اما کوکی نشست دریافت نشد.');
            }

            return [$sessionCookie['Name'] => $cookie];
        });
    }

    private function encryptPassword(string $sessionId, string $modulus, string $exponent): string
    {
        $rsaPublicKey = $this->derSequence(
            $this->derInteger($this->decodeHex($modulus))
                .$this->derInteger($this->decodeHex($exponent)),
        );
        $rsaAlgorithm = hex2bin('300d06092a864886f70d0101010500');
        $subjectPublicKey = "\x03".$this->derLength(strlen($rsaPublicKey) + 1)."\x00".$rsaPublicKey;
        $subjectPublicKeyInfo = $this->derSequence($rsaAlgorithm.$subjectPublicKey);
        $rsaKey = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($subjectPublicKeyInfo), 64, "\n")."-----END PUBLIC KEY-----\n";
        $publicKey = openssl_pkey_get_public($rsaKey);
        if ($publicKey === false) {
            throw new RuntimeException('کلید عمومی RSA دریافتی از راهکاران معتبر نیست.');
        }

        if (! openssl_public_encrypt($sessionId.'**'.$this->settings->get('password'), $encrypted, $publicKey, OPENSSL_PKCS1_PADDING)) {
            throw new RuntimeException('رمزنگاری گذرواژه راهکاران انجام نشد.');
        }

        return strtoupper(bin2hex($encrypted));
    }

    private function decodeHex(string $value): string
    {
        $hex = preg_replace('/\s+/', '', trim($value)) ?? '';
        $hex = preg_replace('/^0x/i', '', $hex) ?? '';
        if ($hex === '' || ! ctype_xdigit($hex)) {
            throw new RuntimeException('پارامترهای کلید عمومی RSA راهکاران قالب هگز معتبر ندارند.');
        }

        if (strlen($hex) % 2 !== 0) {
            $hex = '0'.$hex;
        }

        $bytes = hex2bin($hex);
        if ($bytes === false) {
            throw new RuntimeException('تبدیل پارامترهای کلید عمومی RSA راهکاران انجام نشد.');
        }

        return $bytes;
    }

    private function derSequence(string $value): string
    {
        return "\x30".$this->derLength(strlen($value)).$value;
    }

    private function derInteger(string $value): string
    {
        $value = ltrim($value, "\x00");
        if ($value !== '' && (ord($value[0]) & 0x80)) {
            $value = "\x00".$value;
        }

        return "\x02".$this->derLength(strlen($value)).$value;
    }

    private function derLength(int $length): string
    {
        if ($length < 128) {
            return chr($length);
        }

        $bytes = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($bytes)).$bytes;
    }

    private function decode(mixed $data): mixed
    {
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }

        return is_array($data) ? $data : [];
    }

    private function url(string $path): string
    {
        return rtrim((string) $this->settings->get('base_url'), '/').$path;
    }
}

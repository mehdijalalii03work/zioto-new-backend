<?php

namespace App\Services;

use App\Models\DigiExpressParcel;
use App\Models\OrderNote;
use App\Models\OrderShipping;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Order\Models\Order;
use RuntimeException;

class DigiExpressShipmentService
{
    private const CANCELLATION_NOTE_TYPE = 'digiexpress_shipment_cancelled';

    public function __construct(private readonly DigiExpressService $api) {}

    /** @param array<string, mixed> $preparation */
    public function register(Order $order, array $preparation = [], bool $manual = false): OrderShipping
    {
        $shipping = DB::transaction(function () use ($order, $preparation, $manual): OrderShipping {
            $shipping = OrderShipping::query()->where('order_id', $order->id)->lockForUpdate()->firstOrFail();
            $tapsiDestination = app(DigiExpressTapsiDestinationService::class);
            $usesTapsiSnapshot = $manual && $tapsiDestination->appliesTo($order);
            if ($shipping->shippingMethod?->code !== 'digiexpress_address' && ! $usesTapsiSnapshot) {
                throw ValidationException::withMessages(['shipping' => 'این سفارش با روش ارسال به آدرس ثبت نشده است.']);
            }
            if ($order->payment_status !== 'paid') {
                throw ValidationException::withMessages(['shipping' => 'ثبت مرسوله پس از پرداخت سفارش ممکن است.']);
            }
            $isRetryAfterCancellation = $shipping->shipping_status === 'cancelled';

            if (filled($shipping->provider_shipment_id) && ! $isRetryAfterCancellation) {
                return $shipping;
            }

            if ($isRetryAfterCancellation && filled($shipping->provider_shipment_id)) {
                $this->recordCancellationNote(
                    $shipping,
                    (string) $shipping->provider_shipment_id,
                    $shipping->provider_reference_id,
                    ($shipping->provider_status_updated_at ?? now())->format('Y-m-d H:i:s'),
                );
            }

            if ($usesTapsiSnapshot) {
                $address = $tapsiDestination->resolve($order, $preparation);
                $mapping = (object) ['digiexpress_city_id' => $address->digi_city_id];
            } else {
                $address = $order->address()->first();
                $mapping = app(DigiExpressShippingAvailability::class)->verifiedMapping(
                    $address?->city_id,
                    requireCheckoutEnabled: ! $manual,
                );
                if (! $address || ! $mapping) {
                    throw ValidationException::withMessages(['shipping' => 'برای شهر نشانی سفارش، نگاشت دیجی‌اکسپرس را در بخش «شهرهای دیجی‌اکسپرس» بررسی و تأیید کنید.']);
                }
            }

            $reference = $isRetryAfterCancellation
                ? $this->newUniqueConsignorReferenceId()
                : str_pad((string) $order->id, 15, '0', STR_PAD_LEFT);
            $parcelDefaults = $this->configuredParcel();
            $estimatedMode = $parcelDefaults === null;
            if ($usesTapsiSnapshot && $estimatedMode
                && (! $this->positiveInteger($preparation['weight_grams'] ?? null)
                    || count($preparation['dimensions_cm'] ?? []) !== 3
                    || count(array_filter($preparation['dimensions_cm'] ?? [], fn ($dimension): bool => $this->positiveInteger($dimension) !== null)) !== 3)) {
                throw ValidationException::withMessages(['preparation' => 'وزن و ابعاد معتبر بسته را وارد کنید.']);
            }
            if ($parcelDefaults !== null) {
                $packagingType = config('services.digiexpress.parcel_packaging_type') ?: 'box';
                $characteristic = config('services.digiexpress.parcel_characteristic') ?: 'normal';

                if (! in_array($packagingType, ['box', 'packet'], true) || ! in_array($characteristic, ['normal', 'gold'], true)) {
                    throw ValidationException::withMessages(['parcels' => 'نوع بسته‌بندی یا ماهیت پارسل در تنظیمات دیجی‌اکسپرس معتبر نیست.']);
                }

                $preparation['parcels'] = [[
                    'consignor_reference_id' => $reference.'-1',
                    ...$parcelDefaults,
                    'packaging_type' => $packagingType,
                    'characteristics' => [$characteristic],
                ]];
            } elseif ($this->parcelConfig() !== [null, null, null, null]) {
                Log::channel('digiexpress')->warning('Incomplete or invalid parcel defaults; using estimated capacity', [
                    'order_id' => $order->id,
                ]);
            }
            $payload = $this->shipmentPayload($order, $address, $mapping, $reference, $preparation, $estimatedMode);

            try {
                $response = $this->api->registerShipment($payload);
                $data = data_get($response, 'data', $response);
                $shipmentId = data_get($data, 'shipment_id') ?? data_get($data, 'id') ?? data_get($data, 'shipping_service_shipment_id');
                if (! filled($shipmentId)) {
                    throw new RuntimeException('پاسخ ثبت مرسوله شناسه مرسوله نداشت.');
                }
                $shipping->forceFill([
                    'carrier_code' => 'digiexpress',
                    'provider_shipment_id' => (string) $shipmentId,
                    'provider_reference_id' => $reference,
                    'provider_status' => data_get($data, 'status'),
                    'shipping_status' => 'processing',
                    'provider_error' => null,
                    'estimated_capacity_weight_grams' => $estimatedMode ? (string) $payload['max_shipment_capacity_estimation_for_pre_reservation']['parcels_total_estimated_weight_grams'] : null,
                    'estimated_capacity_dimensions_cm' => $estimatedMode ? $payload['max_shipment_capacity_estimation_for_pre_reservation']['all_parcels_as_single_box_estimated_max_dimensions_cm'] : null,
                ])->save();
                foreach ((array) data_get($data, 'parcel_summaries', []) as $index => $parcel) {
                    $input = $preparation['parcels'][$index] ?? [];
                    DigiExpressParcel::query()->updateOrCreate(
                        ['order_shipping_id' => $shipping->id, 'consignor_reference_id' => (string) (data_get($parcel, 'consignor_reference_id') ?: $reference.'-'.($index + 1))],
                        ['provider_parcel_id' => data_get($parcel, 'parcel_id'), 'parcel_code' => data_get($parcel, 'parcel_code'), 'weight_grams' => (int) data_get($input, 'weight_grams', 1), 'dimensions_cm' => data_get($input, 'dimensionsInCMs', [1, 1, 1]), 'status' => 'registered'],
                    );
                }
            } catch (\Throwable $exception) {
                $shipping->forceFill([
                    'carrier_code' => 'digiexpress',
                    'provider_shipment_id' => $isRetryAfterCancellation ? null : $shipping->provider_shipment_id,
                    'provider_reference_id' => $reference,
                    'provider_status' => null,
                    'shipping_status' => 'manual_review',
                    'provider_error' => mb_substr($exception->getMessage(), 0, 65000),
                ])->save();
                Log::channel('digiexpress')->error('DigiExpress shipment registration failed', [
                    'order_id' => $order->id,
                    'order_shipping_id' => $shipping->id,
                    'provider_reference_id' => $reference,
                    'exception' => $exception->getMessage(),
                ]);

                return $shipping->refresh();
            }

            return $shipping->refresh();
        });

        $context = [
            'order_id' => $order->id,
            'order_shipping_id' => $shipping->id,
            'provider_shipment_id' => $shipping->provider_shipment_id,
            'provider_reference_id' => $shipping->provider_reference_id,
            'shipping_status' => $shipping->shipping_status,
        ];

        if ($shipping->shipping_status === 'manual_review') {
            Log::channel('digiexpress')->warning('DigiExpress shipment requires manual review', $context);
        } else {
            Log::channel('digiexpress')->info('DigiExpress shipment registered', $context);
        }

        return $shipping;
    }

    /** @param list<array{weight_grams:int,dimensions_cm:list<int>,consignor_reference_id?:string}> $parcels */
    public function addPreparedParcels(OrderShipping $shipping, array $parcels): void
    {
        if (in_array($shipping->shipping_status, ['cancelled', 'delivered'], true)) {
            throw ValidationException::withMessages(['parcels' => 'به مرسولهٔ لغوشده یا تحویل‌شده نمی‌توان بسته اضافه کرد.']);
        }

        if (! filled($shipping->provider_shipment_id)) {
            throw ValidationException::withMessages(['parcels' => 'ابتدا مرسوله را ثبت کنید.']);
        }
        Log::channel('digiexpress')->info('DigiExpress parcel registration started', [
            'order_shipping_id' => $shipping->id,
            'provider_shipment_id' => $shipping->provider_shipment_id,
            'parcels' => $parcels,
        ]);
        $response = $this->api->addParcel($shipping->provider_shipment_id, ['parcels' => $parcels]);
        $created = data_get($response, 'data.new_added_parcels', data_get($response, 'new_added_parcels', []));
        foreach ($created as $index => $parcel) {
            $input = $parcels[$index] ?? [];
            DigiExpressParcel::query()->updateOrCreate(
                ['order_shipping_id' => $shipping->id, 'consignor_reference_id' => (string) ($input['consignor_reference_id'] ?? $shipping->provider_reference_id.'-'.($index + 1))],
                ['provider_parcel_id' => data_get($parcel, 'parcel_id'), 'parcel_code' => data_get($parcel, 'parcel_code'), 'weight_grams' => $input['weight_grams'], 'dimensions_cm' => $input['dimensionsInCMs'], 'status' => data_get($parcel, 'status')],
            );
        }

        Log::channel('digiexpress')->info('DigiExpress parcel registration completed', [
            'order_shipping_id' => $shipping->id,
            'provider_shipment_id' => $shipping->provider_shipment_id,
            'provider_response' => $response,
        ]);
    }

    public function downloadParcelLabel(DigiExpressParcel $parcel): string
    {
        if (! filled($parcel->provider_parcel_id) && ! filled($parcel->parcel_code)) {
            throw new RuntimeException('شناسه پارسل برای دریافت لیبل ثبت نشده است.');
        }
        $contents = $this->api->label((string) ($parcel->provider_parcel_id ?: $parcel->parcel_code));
        $path = 'digiexpress/labels/'.$parcel->order_shipping_id.'/'.$parcel->id.'.pdf';
        Storage::disk('local')->put($path, $contents);
        $parcel->forceFill(['label_path' => $path])->save();

        Log::channel('digiexpress')->info('DigiExpress parcel label stored', [
            'order_shipping_id' => $parcel->order_shipping_id,
            'parcel_id' => $parcel->id,
            'provider_parcel_id' => $parcel->provider_parcel_id,
            'parcel_code' => $parcel->parcel_code,
            'label_path' => $path,
            'label_bytes' => strlen($contents),
        ]);

        return $path;
    }

    public function cancel(OrderShipping $shipping): void
    {
        if ($shipping->shipping_status === 'cancelled') {
            return;
        }

        if (! filled($shipping->provider_shipment_id)) {
            throw ValidationException::withMessages(['shipping' => 'مرسوله ثبت‌شده‌ای برای لغو وجود ندارد.']);
        }

        $shipmentId = (string) $shipping->provider_shipment_id;
        $referenceId = $shipping->provider_reference_id;
        $response = $this->api->cancelShipment($shipping->provider_shipment_id);
        $cancelledAt = now();

        DB::transaction(function () use ($shipping, $shipmentId, $referenceId, $cancelledAt): void {
            $lockedShipping = OrderShipping::query()->lockForUpdate()->findOrFail($shipping->id);

            if ($lockedShipping->shipping_status === 'cancelled') {
                return;
            }

            $lockedShipping->forceFill(['shipping_status' => 'cancelled', 'provider_status_updated_at' => $cancelledAt])->save();
            $this->recordCancellationNote($lockedShipping, $shipmentId, $referenceId, $cancelledAt->format('Y-m-d H:i:s'));
        });

        Log::channel('digiexpress')->info('DigiExpress shipment cancellation succeeded', [
            'order_shipping_id' => $shipping->id,
            'provider_shipment_id' => $shipmentId,
            'provider_reference_id' => $referenceId,
            'provider_response' => $response,
        ]);
    }

    private function recordCancellationNote(OrderShipping $shipping, string $shipmentId, ?string $referenceId, string $cancelledAt): void
    {
        $notePrefix = "شناسه مرسوله: {$shipmentId}";

        if (OrderNote::query()
            ->where('order_id', $shipping->order_id)
            ->where('type', self::CANCELLATION_NOTE_TYPE)
            ->where('note', 'like', '%'.$notePrefix.'%')
            ->exists()) {
            return;
        }

        $note = "مرسولهٔ دیجی‌اکسپرس لغو شد | شناسه مرسوله: {$shipmentId} | شناسه مرجع: ".($referenceId ?: '—')." | زمان لغو: {$cancelledAt}";
        $shipping->order()->firstOrFail()->addNote($note, self::CANCELLATION_NOTE_TYPE, false);
    }

    private function newUniqueConsignorReferenceId(): string
    {
        do {
            $referenceId = (string) random_int(100000000000000, 999999999999999);
        } while (OrderShipping::query()->where('provider_reference_id', $referenceId)->exists()
            || OrderNote::query()
                ->where('type', self::CANCELLATION_NOTE_TYPE)
                ->where('note', 'like', '%شناسه مرجع: '.$referenceId.'%')
                ->exists());

        return $referenceId;
    }

    /** @param array<string, mixed> $preparation @return array<string, mixed> */
    private function shipmentPayload(Order $order, object $address, object $mapping, string $reference, array $preparation, bool $estimatedMode): array
    {
        if (filled($address->receiver_name)) {
            $recipientNameParts = preg_split('/\s+/u', trim((string) $address->receiver_name), 2) ?: [];
            $recipientFirstName = $recipientNameParts[0] ?? null;
            $recipientLastName = $recipientNameParts[1] ?? null;
        } else {
            $recipientFirstName = $order->user?->first_name;
            $recipientLastName = $order->user?->last_name;

            if (! filled($recipientFirstName) || ! filled($recipientLastName)) {
                $userNameParts = preg_split('/\s+/u', trim((string) $order->user?->name), 2) ?: [];
                $recipientFirstName = filled($recipientFirstName) ? $recipientFirstName : ($userNameParts[0] ?? null);
                $recipientLastName = filled($recipientLastName) ? $recipientLastName : ($userNameParts[1] ?? null);
            }
        }

        if (! filled($recipientFirstName) || ! filled($recipientLastName)) {
            throw ValidationException::withMessages(['shipping' => 'نام و نام خانوادگی گیرنده برای ثبت مرسوله اجباری است.']);
        }

        $payload = [
            'consignor_unique_reference_id' => $reference,
            'cargo_ready_date_time' => now()->format('Y-m-d H:i:s'),
            'origin_point_id' => config('services.digiexpress.origin_point_id'),
            'origin_address' => [
                'city_id' => (string) config('services.digiexpress.origin_city_id'),
                'full_address' => config('services.digiexpress.origin_address'),
                'building_number' => config('services.digiexpress.origin_building_number'),
                'postal_code' => config('services.digiexpress.origin_postal_code'),
                'latitude' => config('services.digiexpress.origin_latitude'),
                'longitude' => config('services.digiexpress.origin_longitude'),
            ],
            'cargo_submitter_person' => [
                'first_name' => config('services.digiexpress.sender_first_name'),
                'last_name' => config('services.digiexpress.sender_last_name'),
                'national_code' => config('services.digiexpress.sender_national_code'),
                'first_mobile' => config('services.digiexpress.sender_mobile'),
                'phone' => config('services.digiexpress.sender_phone'),
            ],
            'destination_address' => [
                'city_id' => (string) $mapping->digiexpress_city_id,
                'full_address' => implode('، ', array_filter([
                    $address->district,
                    $address->address_line,
                ], fn (?string $part): bool => filled($part))),
                'building_number' => $address->plate,
                'unit' => $address->unit,
                'postal_code' => $address->postal_code,
                'latitude' => $address->latitude,
                'longitude' => $address->longitude,
            ],
            'recipient_person' => [
                'first_name' => $recipientFirstName,
                'last_name' => $recipientLastName,
                'national_code' => $address->receiver_national_code,
                'first_mobile' => $address->receiver_phone ?: $order->user?->phone,
                'phone' => $address->receiver_phone ?: $order->user?->phone,
            ],
            'revive_if_already_registered_and_failed' => true,
        ];

        if ($estimatedMode) {
            $dimensions = $preparation['dimensions_cm'] ?? $this->configuredDimensions();
            $weight = $preparation['weight_grams'] ?? $this->positiveInteger(config('services.digiexpress.estimated_weight_grams')) ?? (int) round($order->items->sum(fn ($item) => (float) $item->weight * (int) $item->quantity));
            if ($weight < 1 || count($dimensions) !== 3 || min($dimensions) < 1) {
                throw ValidationException::withMessages(['preparation' => 'وزن و ابعاد تخمینی بسته باید معتبر باشند.']);
            }
            $payload['max_shipment_capacity_estimation_for_pre_reservation'] = [
                'parcels_total_estimated_weight_grams' => $weight,
                'all_parcels_as_single_box_estimated_max_dimensions_cm' => array_values($dimensions),
                'each_parcel_size_tier' => 'NORMAL',
            ];
        } else {
            $parcels = $preparation['parcels'] ?? [];
            if ($parcels === []) {
                throw ValidationException::withMessages(['parcels' => 'در حالت پارسل مشخص، حداقل یک بسته باید وارد شود.']);
            }
            $payload['parcels'] = array_map(fn (array $parcel): array => $parcel + [
                'content_value_price_rials' => (string) (int) $order->total_amount,
                'characteristics' => ['normal'],
                'packaging_type' => 'box',
                'items_description' => 'سفارش اینترنتی',
            ], $parcels);
        }

        return $payload;
    }

    /** @return array{weight_grams: string, dimensionsInCMs: list<string>}|null */
    public function configuredParcel(): ?array
    {
        [$weight, $length, $width, $height] = array_map($this->positiveInteger(...), $this->parcelConfig());

        if (in_array(null, [$weight, $length, $width, $height], true)) {
            return null;
        }

        return [
            'weight_grams' => (string) $weight,
            'dimensionsInCMs' => [(string) $length, (string) $width, (string) $height],
        ];
    }

    /** @return list<mixed> */
    private function parcelConfig(): array
    {
        return [
            config('services.digiexpress.parcel_weight_grams'),
            config('services.digiexpress.parcel_length_cm'),
            config('services.digiexpress.parcel_width_cm'),
            config('services.digiexpress.parcel_height_cm'),
        ];
    }

    private function positiveInteger(mixed $value): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $integer === false ? null : $integer;
    }

    /** @return list<int> */
    private function configuredDimensions(): array
    {
        return [
            $this->positiveInteger(config('services.digiexpress.estimated_length_cm')) ?? (int) Setting::getValue('digiexpress_estimated_length_cm', 1),
            $this->positiveInteger(config('services.digiexpress.estimated_width_cm')) ?? (int) Setting::getValue('digiexpress_estimated_width_cm', 1),
            $this->positiveInteger(config('services.digiexpress.estimated_height_cm')) ?? (int) Setting::getValue('digiexpress_estimated_height_cm', 1),
        ];
    }
}

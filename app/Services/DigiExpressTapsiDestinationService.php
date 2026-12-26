<?php

namespace App\Services;

use App\Models\DigiExpressCity;
use App\Support\Platform;
use Illuminate\Validation\ValidationException;
use Modules\Order\Models\Order;

class DigiExpressTapsiDestinationService
{
    public function appliesTo(Order $order): bool
    {
        return $order->platform === Platform::TAPSI;
    }

    /** @return array<string, mixed> */
    public function snapshot(Order $order): array
    {
        $snapshot = $order->shipping_address_snapshot;

        return is_array($snapshot) ? $snapshot : (json_decode((string) $snapshot, true) ?: []);
    }

    public function matchingCity(Order $order): ?DigiExpressCity
    {
        $snapshot = $this->snapshot($order);
        $city = $this->normalize($snapshot['city'] ?? null);
        $province = $this->normalize($snapshot['province'] ?? null);

        if ($city === '' || $province === '') {
            return null;
        }

        $matches = DigiExpressCity::query()->get()->filter(fn (DigiExpressCity $candidate): bool => $this->normalize($candidate->name) === $city
            && $this->normalize($candidate->state_name) === $province
            && filled($candidate->state_id));

        return $matches->count() === 1 ? $matches->first() : null;
    }

    public function matchingStateId(Order $order): ?string
    {
        $province = $this->normalize($this->snapshot($order)['province'] ?? null);
        if ($province === '') {
            return null;
        }

        $states = DigiExpressCity::query()->whereNotNull('state_id')->get(['state_id', 'state_name'])
            ->filter(fn (DigiExpressCity $city): bool => $this->normalize($city->state_name) === $province)
            ->pluck('state_id')->unique()->values();

        return $states->count() === 1 ? (string) $states->first() : null;
    }

    /** @param array<string, mixed> $preparation */
    public function resolve(Order $order, array $preparation): object
    {
        $snapshot = $this->snapshot($order);
        $city = isset($preparation['digi_city_id'])
            ? DigiExpressCity::query()->find($preparation['digi_city_id'])
            : $this->matchingCity($order);

        if (! $city || (isset($preparation['digi_state_id']) && (string) $city->state_id !== (string) $preparation['digi_state_id'])) {
            throw ValidationException::withMessages(['shipping' => 'استان و شهر دیجی‌اکسپرس را انتخاب کنید.']);
        }

        $address = trim((string) ($preparation['address_line'] ?? $snapshot['address'] ?? ''));
        if ($address === '' || blank($snapshot['full_name'] ?? null) || blank($snapshot['phone'] ?? null)) {
            throw ValidationException::withMessages(['shipping' => 'اطلاعات گیرنده و نشانی برای ثبت مرسوله کامل نیست.']);
        }

        return (object) [
            'digi_city_id' => $city->external_id,
            'receiver_name' => $snapshot['full_name'],
            'receiver_phone' => $snapshot['phone'],
            'receiver_national_code' => null,
            'district' => null,
            'address_line' => $address,
            'plate' => null,
            'unit' => null,
            'postal_code' => $snapshot['postal_code'] ?? null,
            'latitude' => null,
            'longitude' => null,
        ];
    }

    private function normalize(mixed $value): string
    {
        return preg_replace('/[\s\x{200c}]+/u', '', str_replace(['ي', 'ك'], ['ی', 'ک'], trim((string) $value))) ?? '';
    }
}

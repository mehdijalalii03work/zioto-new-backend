<?php

namespace App\Services;

use App\Models\City;
use App\Models\DigiExpressCityMapping;
use App\Models\Province;
use App\Models\ShippingMethod;

class DigiExpressShippingAvailability
{
    public function verifiedMapping(?int $cityId, bool $requireCheckoutEnabled): ?DigiExpressCityMapping
    {
        if ($cityId === null) {
            return null;
        }

        return DigiExpressCityMapping::query()
            ->where('city_id', $cityId)
            ->where('is_verified', true)
            ->when($requireCheckoutEnabled, fn ($query) => $query->where('is_destination_enabled', true))
            ->whereHas('digiexpressCity')
            ->first();
    }

    public function isAvailable(ShippingMethod $method, ?int $cityId, ?int $provinceId): bool
    {
        if (! $method->is_active) {
            return false;
        }

        $city = $cityId ? City::with('province')->find($cityId) : null;
        $province = $city?->province ?? ($provinceId ? Province::find($provinceId) : null);
        $resolvedCityId = $city?->id ?? $cityId;
        $resolvedProvinceId = $province?->id ?? $provinceId;

        if ($method->code === 'in_store_pickup') {
            return true;
        }

        if ($method->code === 'post_precious') {
            return false;
        }

        if ($method->code === 'tipax') {
            return ! $this->isExcludedFromDestination($method, $resolvedCityId, $resolvedProvinceId)
                && ! $this->isDigiExpressAvailableForDestination($resolvedCityId, $resolvedProvinceId);
        }

        $isTehranProvince = $province?->slug === 'tehran';

        if ($method->code === 'peyk') {
            return $isTehranProvince && ($city?->slug === 'tehran' || $city?->name === 'تهران');
        }

        if ($method->code === 'digiexpress_address') {
            return $this->isDigiExpressAvailableForDestination($resolvedCityId, $resolvedProvinceId);
        }

        return true;
    }

    private function isDigiExpressAvailableForDestination(?int $cityId, ?int $provinceId): bool
    {
        if ($cityId === null) {
            return false;
        }

        $method = ShippingMethod::query()->where('code', 'digiexpress_address')->first();

        if (! $method?->is_active || $this->isExcludedFromDestination($method, $cityId, $provinceId)) {
            return false;
        }

        return $this->verifiedMapping($cityId, requireCheckoutEnabled: true) !== null;
    }

    private function isExcludedFromDestination(ShippingMethod $method, ?int $cityId, ?int $provinceId): bool
    {
        return ($cityId !== null && in_array($cityId, array_map('intval', $method->exclude_cities ?? []), true))
            || ($provinceId !== null && in_array($provinceId, array_map('intval', $method->exclude_provinces ?? []), true));
    }
}

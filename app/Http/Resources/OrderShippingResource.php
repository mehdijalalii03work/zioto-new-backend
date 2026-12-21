<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderShippingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $shippingMethod = $this->shippingMethod;
        $shippingMethodName = $shippingMethod?->display_name;

        if (blank($shippingMethodName) && in_array($shippingMethod?->code, ['tipax', 'digiexpress_address'], true)) {
            $shippingMethodName = 'ارسال به آدرس';
        }

        return [
            'id' => $this->id,
            'shipping_method_name' => $shippingMethodName ?: $this->shipping_method_name,
            'shipping_cost' => $this->shipping_cost,
            'tracking_number' => $this->tracking_number,
            'tracking_url' => $this->tracking_url,
            'estimated_delivery_min' => $this->estimated_delivery_min,
            'estimated_delivery_max' => $this->estimated_delivery_max,
            'delivered_at' => $this->delivered_at,
            'is_pickup' => $this->shippingMethod?->is_pickup ?? false,
        ];
    }
}

<?php


use Illuminate\Support\Str;

if (!function_exists('getOrderSummary')) {
    function getOrderSummary(object $order): array
    {
        $sub_total = 0;
        $total_tax = $order['total_tax_amount'];
        $total_discount_on_product = 0;
        foreach ($order->details as $detail) {
            $sub_total += $detail->price * $detail->qty;
            $total_discount_on_product += $detail->discount;
        }
        $total_shipping_cost = $order['shipping_cost'];
        return [
            'subtotal' => $sub_total,
            'total_tax' => $total_tax,
            'total_discount_on_product' => $total_discount_on_product,
            'total_shipping_cost' => $total_shipping_cost,
        ];
    }
}

if (!function_exists('getUniqueId')) {
    function getUniqueId(): string
    {
        return rand(1000, 9999) . '-' . Str::random(5) . '-' . time();
    }
}


if (!function_exists('getOrderStatusList')) {
    function getOrderStatusList(): array
    {
        return [
            'pending',
            'confirmed',
            'processing',
            'out_for_delivery',
            'delivered',
            'returned',
            'failed',
            'canceled',
        ];
    }
}

if (!function_exists('isDeliveryLocationInEgypt')) {
    /**
     * The store only delivers inside Egypt, so an empty, 0,0 or foreign point is not a real delivery location.
     */
    function isDeliveryLocationInEgypt(mixed $latitude, mixed $longitude): bool
    {
        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            return false;
        }

        return (float) $latitude >= 21.7 && (float) $latitude <= 31.9
            && (float) $longitude >= 24.6 && (float) $longitude <= 37.1;
    }
}

if (!function_exists('getDeliveryMapDefaultLocation')) {
    /**
     * Where delivery maps start before the customer is located: the admin's default location when it
     * is inside Egypt, otherwise Cairo (the factory setting points to Sydney).
     *
     * @return array{lat: string, lng: string}
     */
    function getDeliveryMapDefaultLocation(): array
    {
        $defaultLocation = getWebConfig(name: 'default_location');
        if (is_array($defaultLocation) && isDeliveryLocationInEgypt($defaultLocation['lat'] ?? null, $defaultLocation['lng'] ?? null)) {
            return ['lat' => (string) $defaultLocation['lat'], 'lng' => (string) $defaultLocation['lng']];
        }

        return ['lat' => '30.0444', 'lng' => '31.2357'];
    }
}

if (!function_exists('getShippingAddressLine')) {
    /**
     * The address as one line with its floor and apartment ("…، الدور 3، شقة 12"), for screens and
     * apps that only show the address text. Works on a ShippingAddress or an order's shipping_address_data.
     */
    function getShippingAddressLine(object|array|null $address): string
    {
        if (empty($address)) {
            return '';
        }
        $addressText = trim((string) data_get($address, 'address'));
        $parts = [$addressText];
        // An address edited from a screen that showed this full line may already carry them.
        foreach (['floor' => 'الدور ', 'apartment' => 'شقة '] as $field => $word) {
            $value = trim((string) data_get($address, $field));
            if ($value !== '' && !str_contains($addressText, $word . $value)) {
                $parts[] = $word . $value;
            }
        }

        return implode('، ', array_filter($parts, fn ($part) => $part !== ''));
    }
}

if (!function_exists('getOrderCustomerPhone')) {
    /**
     * Phone to reach the customer of an order: the registered customer's phone,
     * or the shipping contact phone for guest orders (e.g. EasyOrders orders).
     */
    function getOrderCustomerPhone(object|array $order): ?string
    {
        if (!$order['is_guest'] && !empty($order['customer']['phone'])) {
            return $order['customer']['phone'];
        }

        $shippingAddress = $order['shipping_address_data'] ?? null;
        if (is_string($shippingAddress)) {
            $shippingAddress = json_decode($shippingAddress);
        }

        return $shippingAddress->phone ?? null;
    }
}

if (!function_exists('getWhatsAppChatUrl')) {
    /**
     * wa.me link for a phone number. Local numbers (leading 0, or a 10 digit Egyptian mobile) get the default country code.
     */
    function getWhatsAppChatUrl(?string $phone, string $defaultCountryCode = '20', ?string $message = null): ?string
    {
        $digits = preg_replace('/\D+/', '', (string)$phone);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = $defaultCountryCode . substr($digits, 1);
        } elseif ($defaultCountryCode === '20' && strlen($digits) === 10 && str_starts_with($digits, '1')) {
            $digits = $defaultCountryCode . $digits;
        }

        if (strlen($digits) < 8) {
            return null;
        }

        return 'https://wa.me/' . $digits . ($message ? '?text=' . rawurlencode($message) : '');
    }
}

if (!function_exists('getOrderWhatsAppMessage')) {
    /**
     * Order confirmation message pre-filled in WhatsApp, built from config('order_whatsapp').
     */
    function getOrderWhatsAppMessage(\App\Models\Order $order): string
    {
        $shippingAddress = $order['shipping_address_data'];
        if (is_string($shippingAddress)) {
            $shippingAddress = json_decode($shippingAddress);
        }

        $customerName = $shippingAddress->contact_person_name
            ?? trim(($order->customer['f_name'] ?? '') . ' ' . ($order->customer['l_name'] ?? ''));

        $items = $order->details->map(function ($detail) {
            $name = $detail->getInvoiceProductName() ?? translate('item');
            if (!empty($detail['variant'])) {
                $name .= ' - ' . $detail['variant'];
            }

            return strtr(config('order_whatsapp.item_line'), ['{name}' => $name, '{qty}' => $detail['qty']]);
        })->implode("\n");

        $totalAmount = \App\Utils\OrderManager::getOrderTotalPriceSummary(order: $order)['totalAmount'];
        $deliveryTo = $shippingAddress->address ?? $shippingAddress->city ?? '';
        $appOfferSaving = app(\App\Services\AppFreeDeliveryOfferService::class)->getSavingToPromote(order: $order);

        return strtr(config('order_whatsapp.confirmation_message'), [
            '{customer_name}' => $customerName,
            '{items}' => rtrim($items),
            '{total}' => number_format(usdToDefaultCurrency(amount: $totalAmount), 2) . ' ' . config('order_whatsapp.currency_label'),
            '{delivery_to}' => $deliveryTo,
            '{app_offer}' => $appOfferSaving > 0 ? strtr(config('order_whatsapp.app_offer'), ['{saving}' => number_format($appOfferSaving)]) : '',
        ]);
    }
}

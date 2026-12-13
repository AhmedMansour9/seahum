<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Models\Order;
use App\Models\User;
use App\User as ApiUser;

/**
 * Connects EasyOrders orders and website guest orders to the customer account that owns the same
 * phone number, so the customer sees and tracks them in the app.
 */
class EasyOrdersCustomerLinkService
{
    private const SUBSCRIBER_NUMBER_LENGTH = 10;

    /**
     * @return list<string>
     */
    public function getPhoneVariants(?string $phone): array
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if (strlen($digits) < self::SUBSCRIBER_NUMBER_LENGTH) {
            return [];
        }

        $subscriberNumber = substr($digits, -self::SUBSCRIBER_NUMBER_LENGTH);

        return [
            $subscriberNumber,
            '0'.$subscriberNumber,
            '20'.$subscriberNumber,
            '+20'.$subscriberNumber,
            '0020'.$subscriberNumber,
        ];
    }

    public function findCustomerIdByPhone(?string $phone): ?int
    {
        $phoneVariants = $this->getPhoneVariants(phone: $phone);
        if (empty($phoneVariants)) {
            return null;
        }

        return User::whereIn('phone', $phoneVariants)->orderBy('id')->value('id');
    }

    /**
     * The app's api guard resolves customers as App\User, the web side as App\Models\User.
     * Leaves updated_at alone: the delivery app dates orders by it, so linking an old delivered
     * order must not make it look delivered today.
     */
    public function linkOrdersToCustomer(User|ApiUser $customer): int
    {
        $phoneVariants = $this->getPhoneVariants(phone: $customer['phone']);
        if (empty($phoneVariants)) {
            return 0;
        }

        return Order::where(function ($query) {
            $query->where(fn ($easyOrdersQuery) => $easyOrdersQuery->where('order_source', OrderSource::EasyOrders->value)->whereNull('customer_id'))
                ->orWhere(fn ($websiteGuestQuery) => $websiteGuestQuery->where('order_source', OrderSource::Website->value)->where('is_guest', 1));
        })
            ->whereIn('shipping_address_data->phone', $phoneVariants)
            ->toBase()
            ->update(['customer_id' => $customer['id'], 'is_guest' => 0]);
    }
}

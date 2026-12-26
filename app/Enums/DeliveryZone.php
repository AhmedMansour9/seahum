<?php

namespace App\Enums;

/**
 * Part of Egypt a shipping method delivers to, saved in shipping_methods.delivery_zone.
 */
enum DeliveryZone: string
{
    /** Cairo, Giza and the towns next to them. */
    case GreaterCairo = 'greater_cairo';
    /** Every other governorate. */
    case Governorates = 'governorates';
}

<?php

namespace App\Enums;

/**
 * Goods and Meta ads are left out on purpose: the profit already counts both from their own records.
 */
enum ExpenseCategory: string
{
    case Salaries = 'salaries';
    case DeliveryMen = 'delivery_men';
    case Rent = 'rent';
    case Packaging = 'packaging';
    case Transport = 'transport';
    case Utilities = 'utilities';
    case Marketing = 'marketing';
    case Maintenance = 'maintenance';
    case Other = 'other';
}

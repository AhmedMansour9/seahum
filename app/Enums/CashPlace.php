<?php

namespace App\Enums;

/**
 * Where the shop keeps its money.
 */
enum CashPlace: string
{
    case Cash = 'cash';
    case Bank = 'bank';
    case InstaPay = 'instapay';
}

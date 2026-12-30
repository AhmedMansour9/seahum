<?php

namespace App\Enums;

/**
 * Where the shop keeps its money; custody is what an admin holds to spend from.
 */
enum CashPlace: string
{
    case Cash = 'cash';
    case Bank = 'bank';
    case InstaPay = 'instapay';
    case Custody = 'custody';

    /**
     * The places that belong to nobody in particular.
     *
     * @return array<int, self>
     */
    public static function shared(): array
    {
        return [self::Cash, self::Bank, self::InstaPay];
    }
}

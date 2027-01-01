<?php

namespace App\Enums;

enum PrintJobStatus: string
{
    case Pending = 'pending';
    case Printing = 'printing';
    case Printed = 'printed';
    case Failed = 'failed';

    /**
     * @return array<int, self>
     */
    public static function open(): array
    {
        return [self::Pending, self::Printing];
    }
}

<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Some counted products had a stock movement after the count sheet was opened, so what was counted may no longer be right.
 */
class WarehouseCountOutdatedException extends RuntimeException
{
    /**
     * @param array<int, int> $productIds
     */
    public function __construct(
        public readonly array $productIds,
        public readonly int   $lastMovementId,
    )
    {
        parent::__construct('Counted products moved after the count sheet was opened.');
    }
}

<?php

namespace App\Enums\Warehouse;

/**
 * Where an order's goods stand after they left the warehouse.
 */
enum WarehouseDispatchStatus: string
{
    case Dispatched = 'dispatched';
    case ReturnPending = 'return_pending';
    case Returned = 'returned';
    case NotReturned = 'not_returned';
}

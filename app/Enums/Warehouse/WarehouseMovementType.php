<?php

namespace App\Enums\Warehouse;

enum WarehouseMovementType: string
{
    case StockIn = 'stock_in';
    case OrderOut = 'order_out';
    case OrderReturn = 'order_return';
    case Waste = 'waste';
    case StockCount = 'stock_count';
    case TransferOut = 'transfer_out';
    case TransferIn = 'transfer_in';

    public function label(): string
    {
        return translate('warehouse_movement_' . $this->value);
    }

    public function badgeTone(): string
    {
        return match ($this) {
            self::StockIn, self::OrderReturn => 'success',
            self::OrderOut => 'info',
            self::Waste => 'danger',
            self::StockCount => 'warning',
            self::TransferOut, self::TransferIn => 'secondary',
        };
    }
}

<?php

namespace App\Enums\Warehouse;

use App\Models\Product;

/**
 * What one ordered piece of a product counts as in the warehouse: a kilogram of fresh goods or one packed piece (a tin, a pack).
 */
enum WarehouseUnit: string
{
    case Kilogram = 'kg';
    case Piece = 'piece';

    public static function ofProduct(?Product $product): self
    {
        return $product?->warehouseUnit?->unit ?? self::Kilogram;
    }

    public function label(): string
    {
        return translate('warehouse_unit_' . $this->value);
    }
}

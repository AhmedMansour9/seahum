<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Waste takes the given quantity out; a stock count sets the quantity to what was counted.
 *
 * @property int $warehouse_id
 * @property int $product_id
 * @property string $adjustment_type
 * @property string $quantity
 * @property string|null $note
 */
class WarehouseStockAdjustRequest extends FormRequest
{
    public const ADJUSTMENT_WASTE = 'waste';
    public const ADJUSTMENT_STOCK_COUNT = 'stock_count';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'product_id' => 'required|integer|exists:products,id',
            'adjustment_type' => ['required', Rule::in([self::ADJUSTMENT_WASTE, self::ADJUSTMENT_STOCK_COUNT])],
            'quantity' => [
                'required', 'numeric', 'max:99999',
                Rule::when($this->input('adjustment_type') === self::ADJUSTMENT_WASTE, ['min:0.001'], ['min:0']),
            ],
            'note' => 'nullable|string|max:255',
        ];
    }
}

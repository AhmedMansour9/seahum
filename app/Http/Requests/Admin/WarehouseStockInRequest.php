<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @property int $warehouse_id
 * @property int $product_id
 * @property string $quantity
 * @property string|null $unit_cost
 * @property string $movement_date
 * @property string|null $note
 */
class WarehouseStockInRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'product_id' => 'required|integer|exists:products,id',
            'quantity' => 'required|numeric|min:0.001|max:99999',
            'unit_cost' => 'nullable|numeric|min:0|max:9999999',
            'movement_date' => 'required|date|before_or_equal:today',
            'note' => 'nullable|string|max:255',
        ];
    }
}

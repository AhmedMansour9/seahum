<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A full count of one warehouse: only the products a quantity was written for are counted.
 *
 * @property int $warehouse_id
 * @property array<int|string, string|null> $counts
 * @property int|null $sheet_movement_id
 * @property string|null $note
 */
class WarehouseFullCountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'counts' => 'required|array',
            'counts.*' => 'nullable|numeric|min:0|max:99999',
            'sheet_movement_id' => 'nullable|integer|min:0',
            'note' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'counts.required' => translate('write_the_counted_quantity_of_at_least_one_product'),
            'counts.*.numeric' => translate('counted_quantity_must_be_a_number'),
            'counts.*.min' => translate('counted_quantity_cannot_be_below_zero'),
        ];
    }

    /**
     * @return array<int, float> Product id => counted quantity, for the filled quantities only.
     */
    public function getCountedQuantities(): array
    {
        return collect($this->validated('counts'))
            ->filter(fn ($countedQuantity) => $countedQuantity !== null && $countedQuantity !== '')
            ->mapWithKeys(fn ($countedQuantity, $productId) => [(int)$productId => (float)$countedQuantity])
            ->all();
    }
}

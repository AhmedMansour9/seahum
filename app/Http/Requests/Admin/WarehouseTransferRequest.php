<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Goods moved from one branch (warehouse_id) to another (to_warehouse_id).
 *
 * @property int $warehouse_id
 * @property int $to_warehouse_id
 * @property int $product_id
 * @property string $quantity
 * @property string|null $note
 */
class WarehouseTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'to_warehouse_id' => 'required|integer|exists:warehouses,id|different:warehouse_id',
            'product_id' => 'required|integer|exists:products,id',
            'quantity' => 'required|numeric|min:0.001|max:99999',
            'note' => 'nullable|string|max:200',
        ];
    }

    public function messages(): array
    {
        return [
            'to_warehouse_id.different' => translate('choose_another_branch_to_transfer_to'),
        ];
    }
}

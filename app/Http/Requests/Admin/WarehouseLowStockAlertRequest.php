<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @property int $warehouse_id
 * @property int $product_id
 * @property string $low_stock_alert
 */
class WarehouseLowStockAlertRequest extends FormRequest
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
            'low_stock_alert' => 'required|numeric|min:0|max:99999',
        ];
    }
}

<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @property string $item_name
 * @property string|null $item_variant
 * @property int|null $product_id
 * @property string|null $quantity
 */
class WarehouseEasyOrdersLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'item_name' => 'required|string|max:255',
            'item_variant' => 'nullable|string|max:255',
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')],
            'quantity' => 'required|numeric|min:0.001|max:9999',
        ];
    }

    public function attributes(): array
    {
        return [
            'product_id' => translate('product'),
            'quantity' => translate('quantity'),
        ];
    }
}

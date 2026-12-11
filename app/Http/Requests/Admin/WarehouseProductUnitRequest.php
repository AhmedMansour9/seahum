<?php

namespace App\Http\Requests\Admin;

use App\Enums\Warehouse\WarehouseUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @property int $product_id
 * @property string $unit
 */
class WarehouseProductUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_id' => 'required|integer|exists:products,id',
            'unit' => ['required', Rule::enum(WarehouseUnit::class)],
        ];
    }
}

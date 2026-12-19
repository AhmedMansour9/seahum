<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @property string|null $unit_cost
 */
class WarehouseProductCostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'unit_cost' => 'nullable|numeric|min:0|max:9999999',
        ];
    }

    public function attributes(): array
    {
        return [
            'unit_cost' => translate('cost'),
        ];
    }
}

<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @property array<int, array{product_id: int, quantity: string}>|null $components
 */
class WarehouseProductComponentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $offerProductId = (int)$this->route('productId');

        return [
            'components' => 'nullable|array|max:30',
            'components.*.product_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('products', 'id'),
                Rule::notIn([$offerProductId]),
                Rule::unique('warehouse_product_components', 'product_id'),
            ],
            'components.*.quantity' => 'required|numeric|min:0.001|max:9999',
        ];
    }

    public function attributes(): array
    {
        return [
            'components.*.product_id' => translate('component'),
            'components.*.quantity' => translate('quantity_kg'),
        ];
    }

    /**
     * @return array<int, float> Component product id => kilograms per ordered piece.
     */
    public function getComponents(): array
    {
        return collect($this->validated('components') ?? [])
            ->mapWithKeys(fn (array $component) => [(int)$component['product_id'] => (float)$component['quantity']])
            ->all();
    }
}

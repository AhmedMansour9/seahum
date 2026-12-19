<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Confirms what came back of an order; without quantities everything came back.
 *
 * @property array<int|string, string|null>|null $returned
 */
class WarehouseReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'returned' => 'nullable|array',
            'returned.*' => 'nullable|numeric|min:0|max:99999',
        ];
    }

    /**
     * @return array<int, float>|null Product id => quantity that came back, or null when everything came back.
     */
    public function getReturnedQuantities(): ?array
    {
        $returnedQuantities = $this->validated('returned');
        if ($returnedQuantities === null) {
            return null;
        }

        return collect($returnedQuantities)
            ->mapWithKeys(fn ($quantity, $productId) => [(int)$productId => (float)($quantity ?? 0)])
            ->all();
    }
}

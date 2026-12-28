<?php

namespace App\Http\Requests;

use App\Utils\Helpers;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class StaffOrderExchangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'order_id' => ['required', 'integer'],
            'returned' => ['required', 'array', 'min:1'],
            'returned.*.id' => ['required', 'integer', 'distinct'],
            'returned.*.quantity' => ['required', 'integer', 'min:1'],
            'products' => ['required', 'array', 'min:1'],
            'products.*.id' => ['required', 'integer'],
            'products.*.variant' => ['nullable', 'string', 'max:191'],
            'products.*.quantity' => ['required', 'integer', 'min:1', 'max:9999'],
            'products.*.price' => ['required', 'numeric', 'min:0'],
            'credit' => ['required', 'numeric', 'min:0'],
            'shipping_cost' => ['nullable', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array{returned: array<int, int>, products: array<int, array{id: int, variant: string|null, quantity: int, price: float}>, credit: float, shipping_cost: float, note: string|null}
     */
    public function getExchangeData(): array
    {
        $validated = $this->validated();

        return [
            'returned' => collect($validated['returned'])->mapWithKeys(fn (array $item) => [(int)$item['id'] => (int)$item['quantity']])->all(),
            'products' => collect($validated['products'])->map(fn (array $product) => [
                'id' => (int)$product['id'],
                'variant' => $product['variant'] ?? null,
                'quantity' => (int)$product['quantity'],
                'price' => (float)$product['price'],
            ])->values()->all(),
            'credit' => (float)$validated['credit'],
            'shipping_cost' => (float)($validated['shipping_cost'] ?? 0),
            'note' => $validated['note'] ?? null,
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403));
    }
}

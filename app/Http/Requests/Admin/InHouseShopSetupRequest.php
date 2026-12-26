<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class InHouseShopSetupRequest extends FormRequest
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
            'app_free_delivery_status' => ['nullable', 'boolean'],
            'app_free_delivery_start_date' => ['nullable', 'required_if:app_free_delivery_status,1', 'date_format:Y-m-d'],
            'app_free_delivery_end_date' => ['nullable', 'required_if:app_free_delivery_status,1', 'date_format:Y-m-d', 'after_or_equal:app_free_delivery_start_date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'app_free_delivery_start_date.required_if' => translate('choose_the_start_and_end_dates_of_the_app_free_delivery'),
            'app_free_delivery_end_date.required_if' => translate('choose_the_start_and_end_dates_of_the_app_free_delivery'),
            'app_free_delivery_end_date.after_or_equal' => translate('the_app_free_delivery_must_end_on_or_after_its_start_date'),
        ];
    }
}

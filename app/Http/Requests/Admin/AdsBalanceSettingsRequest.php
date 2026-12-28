<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @property string $warning_threshold
 * @property string $urgent_threshold
 * @property int|null $uses_meta_balance
 */
class AdsBalanceSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'warning_threshold' => 'required|numeric|min:1|max:99999999',
            'urgent_threshold' => 'required|numeric|min:0|lt:warning_threshold',
            'uses_meta_balance' => 'nullable|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'urgent_threshold.lt' => translate('the_urgent_alert_must_be_lower_than_the_first_alert'),
        ];
    }
}

<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @property array<int, string> $alert_thresholds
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
            'alert_thresholds' => 'required|array|list|size:4',
            'alert_thresholds.*' => 'required|numeric|min:0|max:99999999|distinct',
            'uses_meta_balance' => 'nullable|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'alert_thresholds.*.distinct' => translate('each_alert_must_have_a_different_balance'),
        ];
    }
}

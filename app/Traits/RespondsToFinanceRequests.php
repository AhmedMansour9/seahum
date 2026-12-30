<?php

namespace App\Traits;

use App\Enums\CashPlace;
use App\Services\ExpenseService;
use App\Utils\Helpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Validation and answers shared by the finance endpoints of the delivery app.
 */
trait RespondsToFinanceRequests
{
    private const AMOUNT_RULE = 'required|numeric|min:0.01|max:99999999';

    private const NOTE_RULE = 'nullable|string|max:255';

    /**
     * @return array<int, mixed>
     */
    private function getPlaceRule(): array
    {
        return ['required', Rule::enum(CashPlace::class)->only(CashPlace::shared())];
    }

    private function getDayRule(): string
    {
        return 'required|date_format:Y-m-d|after:2020-01-01|before_or_equal:' . app(ExpenseService::class)->getToday()->toDateString();
    }

    /**
     * @param array<string, mixed> $rules
     */
    private function getInvalidResponse(Request $request, array $rules): ?JsonResponse
    {
        $validator = Validator::make($request->all(), $rules);

        return $validator->fails() ? response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403) : null;
    }

    private function respondSaved(): JsonResponse
    {
        return response()->json(['message' => translate('saved_successfully')]);
    }
}

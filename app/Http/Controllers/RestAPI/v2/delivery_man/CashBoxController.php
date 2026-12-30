<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Enums\CashMovementKind;
use App\Enums\CashPlace;
use App\Http\Controllers\Controller;
use App\Services\CashBoxService;
use App\Services\ExpenseService;
use App\Utils\Helpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin screen of the delivery man app: the shop's money and the daily cash of the delivery men.
 */
class CashBoxController extends Controller
{
    private const AMOUNT_RULE = 'required|numeric|min:0.01|max:99999999';

    private const NOTE_RULE = 'nullable|string|max:255';

    public function __construct(
        private readonly CashBoxService $cashBoxService,
        private readonly ExpenseService $expenseService,
    )
    {
    }

    public function getCashBox(Request $request): JsonResponse
    {
        $rules = ['date_from' => 'required|date_format:Y-m-d', 'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from'];
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: $rules)) {
            return $invalidResponse;
        }
        $balances = $this->cashBoxService->getBalances();

        return response()->json([
            'total' => round(array_sum($balances), 2),
            'balances' => collect($balances)->map(fn (float $amount, string $place): array => ['place' => $place, 'amount' => $amount])->values(),
            'movements' => $this->cashBoxService->getStatement(dateFrom: Carbon::parse($request['date_from']), dateTo: Carbon::parse($request['date_to'])),
            'currency' => config('order_whatsapp.currency_label'),
        ]);
    }

    public function addMovement(Request $request): JsonResponse
    {
        $rules = [
            'kind' => ['required', Rule::in([CashMovementKind::Deposit->value, CashMovementKind::Withdrawal->value])],
            'place' => $this->getPlaceRule(),
            'amount' => self::AMOUNT_RULE,
            'moved_on' => $this->getDayRule(),
            'note' => self::NOTE_RULE,
        ];
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: $rules)) {
            return $invalidResponse;
        }
        $this->cashBoxService->record(
            kind: CashMovementKind::from($request['kind']),
            place: CashPlace::from($request['place']),
            amount: (float)$request['amount'],
            movedOn: $request['moved_on'],
            note: $request['note'],
            createdBy: $request['delivery_man']->id,
        );

        return $this->respondSaved();
    }

    public function addTransfer(Request $request): JsonResponse
    {
        $rules = [
            'from' => $this->getPlaceRule(),
            'to' => [...$this->getPlaceRule(), 'different:from'],
            'amount' => self::AMOUNT_RULE,
            'moved_on' => $this->getDayRule(),
            'note' => self::NOTE_RULE,
        ];
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: $rules)) {
            return $invalidResponse;
        }
        $this->cashBoxService->transfer(
            from: CashPlace::from($request['from']),
            to: CashPlace::from($request['to']),
            amount: (float)$request['amount'],
            movedOn: $request['moved_on'],
            note: $request['note'],
            createdBy: $request['delivery_man']->id,
        );

        return $this->respondSaved();
    }

    public function addCount(Request $request): JsonResponse
    {
        $rules = ['place' => $this->getPlaceRule(), 'counted_amount' => 'required|numeric|min:0|max:99999999', 'note' => self::NOTE_RULE];
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: $rules)) {
            return $invalidResponse;
        }

        return response()->json(['difference' => $this->cashBoxService->count(
            place: CashPlace::from($request['place']),
            countedAmount: (float)$request['counted_amount'],
            countedOn: $this->expenseService->getToday()->toDateString(),
            note: $request['note'],
            createdBy: $request['delivery_man']->id,
        )]);
    }

    public function deleteMovement(int $id): JsonResponse
    {
        $this->cashBoxService->delete(movementId: $id);

        return $this->respondSaved();
    }

    public function getHandovers(Request $request): JsonResponse
    {
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: ['day' => $this->getDayRule()])) {
            return $invalidResponse;
        }

        return response()->json([
            ...$this->cashBoxService->getHandovers(day: Carbon::parse($request['day'])),
            'currency' => config('order_whatsapp.currency_label'),
        ]);
    }

    public function receiveHandover(Request $request): JsonResponse
    {
        $rules = [
            'delivery_man_id' => 'required|integer|exists:delivery_men,id',
            'day' => $this->getDayRule(),
            'amount' => self::AMOUNT_RULE,
            'place' => $this->getPlaceRule(),
            'note' => self::NOTE_RULE,
        ];
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: $rules)) {
            return $invalidResponse;
        }
        $isReceived = $this->cashBoxService->receiveHandover(
            deliveryManId: (int)$request['delivery_man_id'],
            day: Carbon::parse($request['day']),
            amount: (float)$request['amount'],
            place: CashPlace::from($request['place']),
            receivedOn: $this->expenseService->getToday()->toDateString(),
            note: $request['note'],
            createdBy: $request['delivery_man']->id,
        );

        return $isReceived
            ? $this->respondSaved()
            : response()->json(['errors' => [['code' => 'amount', 'message' => translate('the_amount_is_more_than_what_is_left_with_the_delivery_man')]]], 403);
    }

    /**
     * What the hourly reminder of the evening asks about, one delivery man after the other.
     */
    public function getReminder(): JsonResponse
    {
        $day = $this->cashBoxService->getReminderDay();

        return response()->json([
            'day' => $day->toDateString(),
            'delivery_men' => $this->cashBoxService->getUnsettledHandovers(day: $day),
            'currency' => config('order_whatsapp.currency_label'),
        ]);
    }

    public function stopReminder(Request $request): JsonResponse
    {
        $rules = ['delivery_man_id' => 'required|integer|exists:delivery_men,id', 'day' => $this->getDayRule()];
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: $rules)) {
            return $invalidResponse;
        }
        $this->cashBoxService->stopReminders(deliveryManId: (int)$request['delivery_man_id'], day: Carbon::parse($request['day']));

        return $this->respondSaved();
    }

    /**
     * @return array<int, mixed>
     */
    private function getPlaceRule(): array
    {
        return ['required', Rule::enum(CashPlace::class)];
    }

    private function getDayRule(): string
    {
        return 'required|date_format:Y-m-d|after:2020-01-01|before_or_equal:' . $this->expenseService->getToday()->toDateString();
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

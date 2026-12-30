<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Enums\CashMovementKind;
use App\Enums\CashPlace;
use App\Enums\DeliveryManAppRole;
use App\Http\Controllers\Controller;
use App\Services\CashBoxService;
use App\Services\ExpenseService;
use App\Traits\RespondsToFinanceRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Admin screen of the delivery man app: the shop's money and the daily cash of the delivery men.
 */
class CashBoxController extends Controller
{
    use RespondsToFinanceRequests;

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
        $this->cashBoxService->syncOnlinePayments();
        $balances = $this->cashBoxService->getBalances();
        $custodies = $this->cashBoxService->getCustodies();

        return response()->json([
            'total' => round(array_sum($balances) + $custodies->sum('amount'), 2),
            'balances' => collect($balances)->map(fn (float $amount, string $place): array => ['place' => $place, 'amount' => $amount])->values(),
            'custodies' => $custodies,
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

    /**
     * Money given to an admin to spend from, or what is left of it coming back.
     */
    public function moveCustody(Request $request): JsonResponse
    {
        $rules = [
            'account_id' => ['required', 'integer', Rule::exists('delivery_men', 'id')->where('app_role', DeliveryManAppRole::Admin->value)],
            'direction' => 'required|in:give,return',
            'place' => $this->getPlaceRule(),
            'amount' => self::AMOUNT_RULE,
            'note' => self::NOTE_RULE,
        ];
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: $rules)) {
            return $invalidResponse;
        }
        $movement = [
            'accountId' => (int)$request['account_id'],
            'amount' => (float)$request['amount'],
            'movedOn' => $this->expenseService->getToday()->toDateString(),
            'note' => $request['note'],
            'createdBy' => $request['delivery_man']->id,
        ];
        if ($request['direction'] === 'give') {
            $this->cashBoxService->giveCustody(...$movement, from: CashPlace::from($request['place']));
            return $this->respondSaved();
        }

        return $this->cashBoxService->returnCustody(...$movement, to: CashPlace::from($request['place']))
            ? $this->respondSaved()
            : response()->json(['errors' => [['code' => 'amount', 'message' => translate('the_amount_is_more_than_what_is_left_of_the_custody')]]], 403);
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
            'place' => ['required', Rule::enum(CashPlace::class)],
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
}

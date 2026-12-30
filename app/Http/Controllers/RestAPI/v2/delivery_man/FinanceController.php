<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Enums\CashPlace;
use App\Enums\ExpenseCategory;
use App\Enums\Warehouse\WarehouseUnit;
use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Product;
use App\Models\RecurringExpense;
use App\Services\ExpenseService;
use App\Services\NetProfitService;
use App\Services\WarehouseProductCostService;
use App\Utils\Helpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin screens of the delivery man app: the net profit, the expenses and the product costs.
 */
class FinanceController extends Controller
{
    private const PERIOD_RULES = [
        'date_from' => 'required|date_format:Y-m-d',
        'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from',
    ];

    private const PRODUCTS_PER_PAGE = 30;

    private const EXPENSE_FIELDS = ['category', 'amount', 'spent_on', 'note', 'staff_id', 'paid_from'];

    public function __construct(
        private readonly NetProfitService            $netProfitService,
        private readonly ExpenseService              $expenseService,
        private readonly WarehouseProductCostService $warehouseProductCostService,
    )
    {
    }

    public function getProfit(Request $request): JsonResponse
    {
        return $this->getInvalidResponse(request: $request, rules: self::PERIOD_RULES) ?? response()->json($this->netProfitService->getNetProfit(
            dateFrom: Carbon::parse($request['date_from']),
            dateTo: Carbon::parse($request['date_to']),
        ));
    }

    public function getExpenses(Request $request): JsonResponse
    {
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: self::PERIOD_RULES)) {
            return $invalidResponse;
        }
        [$dateFrom, $dateTo] = [Carbon::parse($request['date_from']), Carbon::parse($request['date_to'])];

        return response()->json([
            ...$this->expenseService->getTotals(dateFrom: $dateFrom, dateTo: $dateTo),
            'currency' => config('order_whatsapp.currency_label'),
            'expenses' => Expense::with('receipt')
                ->spentBetween(dateFrom: $dateFrom, dateTo: $dateTo)
                ->orderByDesc('spent_on')
                ->orderByDesc('id')
                ->get()
                ->map(fn (Expense $expense): array => [
                    ...$expense->only(['id', 'category', 'amount', 'note', 'recurring_expense_id', 'staff_id', 'paid_from']),
                    'spent_on' => $expense->spent_on->toDateString(),
                    'receipt_url' => $expense->receipt?->getUrl(),
                ]),
            'recurring_expenses' => RecurringExpense::orderBy('next_due_on')->get(['id', 'category', 'amount', 'note', 'next_due_on', 'staff_id', 'paid_from']),
            'people' => $this->expenseService->getPeople(),
        ]);
    }

    public function addExpense(Request $request): JsonResponse
    {
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: [
            ...$this->getExpenseRules(),
            'repeats_monthly' => ['boolean', Rule::prohibitedIf($request->boolean('repeats_monthly') && $request['paid_from'] === CashPlace::Custody->value)],
            'receipt_id' => ['nullable', 'integer', Rule::exists('expense_receipts', 'id')->whereNull('expense_id')->where('created_by', $request['delivery_man']->id)],
        ])) {
            return $invalidResponse;
        }
        $this->expenseService->add(
            data: $request->only([...self::EXPENSE_FIELDS, 'receipt_id']),
            repeatsMonthly: $request->boolean('repeats_monthly'),
            createdBy: $request['delivery_man']->id,
        );

        return $this->respondSaved();
    }

    public function updateExpense(Request $request, int $id): JsonResponse
    {
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: $this->getExpenseRules())) {
            return $invalidResponse;
        }
        Expense::findOrFail($id)->update($request->only(self::EXPENSE_FIELDS));

        return $this->respondSaved();
    }

    public function deleteExpense(int $id): JsonResponse
    {
        $this->expenseService->delete(expenseId: $id);

        return $this->respondSaved();
    }

    public function stopRecurringExpense(int $id): JsonResponse
    {
        RecurringExpense::whereKey($id)->delete();

        return $this->respondSaved();
    }

    public function getProductCosts(Request $request): JsonResponse
    {
        $products = $this->warehouseProductCostService->getCostList(
            searchValue: $request['search'],
            onlyMissingCost: $request->boolean('missing'),
            dataLimit: self::PRODUCTS_PER_PAGE,
        );

        return response()->json([
            ...$this->warehouseProductCostService->getSummary(),
            'currency' => config('order_whatsapp.currency_label'),
            'products_to_estimate' => $this->warehouseProductCostService->countProductsToEstimate(),
            'products_estimated' => $this->warehouseProductCostService->countEstimatedCosts(),
            'total' => $products->total(),
            'has_more' => $products->hasMorePages(),
            'products' => $products->getCollection()->map(fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->localized_name,
                'unit' => WarehouseUnit::ofProduct($product)->value,
                'quantity' => (float)$product->warehouse_quantity,
                'unit_cost' => $product->warehouse_unit_cost === null ? null : (float)$product->warehouse_unit_cost,
                'is_estimated' => (bool)$product->is_cost_estimated,
            ]),
        ]);
    }

    public function setProductCost(Request $request, int $productId): JsonResponse
    {
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: ['unit_cost' => 'present|nullable|numeric|min:0|max:9999999'])) {
            return $invalidResponse;
        }
        Product::withoutGlobalScopes()->findOrFail($productId);
        $this->warehouseProductCostService->setCost(
            productId: $productId,
            unitCost: $request->filled('unit_cost') ? (float)$request['unit_cost'] : null,
            adminId: null,
        );

        return $this->respondSaved();
    }

    public function estimateMissingCosts(): JsonResponse
    {
        return response()->json(['estimated' => $this->warehouseProductCostService->estimateMissingCosts()]);
    }

    public function clearEstimatedCosts(): JsonResponse
    {
        return response()->json(['cleared' => $this->warehouseProductCostService->clearEstimatedCosts()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getExpenseRules(): array
    {
        return [
            'category' => ['required', Rule::enum(ExpenseCategory::class)],
            'amount' => 'required|numeric|min:0.01|max:99999999',
            'spent_on' => 'required|date_format:Y-m-d|after:2020-01-01|before_or_equal:' . $this->expenseService->getToday()->toDateString(),
            'note' => 'nullable|string|max:255',
            'staff_id' => 'nullable|integer|exists:delivery_men,id',
            'paid_from' => ['nullable', Rule::enum(CashPlace::class)],
        ];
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

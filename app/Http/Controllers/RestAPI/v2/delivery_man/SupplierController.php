<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Enums\CashPlace;
use App\Http\Controllers\Controller;
use App\Services\SupplierService;
use App\Traits\RespondsToFinanceRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin screens of the delivery man app: the suppliers, their invoices and what is paid to them.
 * A payment is deleted like any other movement of the cash box.
 */
class SupplierController extends Controller
{
    use RespondsToFinanceRequests;

    public function __construct(
        private readonly SupplierService $supplierService,
    )
    {
    }

    public function getSuppliers(): JsonResponse
    {
        $suppliers = $this->supplierService->getSuppliers();

        return response()->json([
            'total_owed' => round($suppliers->sum(fn (array $supplier): float => max(0, $supplier['balance'])), 2),
            'suppliers' => $suppliers,
            'currency' => config('order_whatsapp.currency_label'),
        ]);
    }

    public function getSupplier(int $id): JsonResponse
    {
        return response()->json([...$this->supplierService->getSupplier(supplierId: $id), 'currency' => config('order_whatsapp.currency_label')]);
    }

    public function saveSupplier(Request $request, ?int $id = null): JsonResponse
    {
        $rules = ['name' => 'required|string|max:100', 'phone' => 'nullable|string|max:30', 'note' => self::NOTE_RULE];
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: $rules)) {
            return $invalidResponse;
        }

        return response()->json(['id' => $this->supplierService->save(data: $request->only(array_keys($rules)), supplierId: $id, createdBy: $request['delivery_man']->id)]);
    }

    public function deleteSupplier(int $id): JsonResponse
    {
        return $this->supplierService->delete(supplierId: $id)
            ? $this->respondSaved()
            : response()->json(['errors' => [['code' => 'supplier', 'message' => translate('settle_the_account_of_the_supplier_before_deleting_him')]]], 403);
    }

    public function addInvoice(Request $request, int $id): JsonResponse
    {
        $rules = [
            'total' => self::AMOUNT_RULE,
            'invoiced_on' => $this->getDayRule(),
            'due_on' => 'nullable|date_format:Y-m-d|after_or_equal:invoiced_on',
            'note' => self::NOTE_RULE,
            'paid_amount' => 'nullable|numeric|min:0|lte:total',
            'place' => ['nullable', 'required_with:paid_amount', ...array_slice($this->getPlaceRule(), 1)],
        ];
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: $rules)) {
            return $invalidResponse;
        }
        $this->supplierService->addInvoice(supplierId: $id, data: $request->only(array_keys($rules)), createdBy: $request['delivery_man']->id);

        return $this->respondSaved();
    }

    public function deleteInvoice(int $id): JsonResponse
    {
        $this->supplierService->deleteInvoice(invoiceId: $id);

        return $this->respondSaved();
    }

    public function addPayment(Request $request, int $id): JsonResponse
    {
        $rules = ['amount' => self::AMOUNT_RULE, 'place' => $this->getPlaceRule(), 'paid_on' => $this->getDayRule(), 'note' => self::NOTE_RULE];
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: $rules)) {
            return $invalidResponse;
        }
        $this->supplierService->pay(
            supplierId: $id,
            amount: (float)$request['amount'],
            place: CashPlace::from($request['place']),
            paidOn: $request['paid_on'],
            note: $request['note'],
            createdBy: $request['delivery_man']->id,
        );

        return $this->respondSaved();
    }
}

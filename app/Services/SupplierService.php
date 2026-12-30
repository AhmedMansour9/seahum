<?php

namespace App\Services;

use App\Enums\CashMovementKind;
use App\Enums\CashPlace;
use App\Models\CashMovement;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the shop bought from its suppliers, what it paid them, and what it still owes.
 */
class SupplierService
{
    public function __construct(
        private readonly CashBoxService $cashBoxService,
        private readonly ExpenseService $expenseService,
    )
    {
    }

    /**
     * Those with the nearest payment day first, then the biggest debts.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getSuppliers(): Collection
    {
        return Supplier::with(['invoices', 'payments'])->get()
            ->toBase()
            ->map(fn (Supplier $supplier): array => $this->getSummary(supplier: $supplier))
            ->sort(fn (array $first, array $second): int => [$first['next_due_on'] ?? '9999', -$first['balance'], $first['name']] <=> [$second['next_due_on'] ?? '9999', -$second['balance'], $second['name']])
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    public function getSupplier(int $supplierId): array
    {
        $supplier = Supplier::with(['invoices', 'payments'])->findOrFail($supplierId);
        $remaining = $this->getRemainingPerInvoice(supplier: $supplier);
        $names = $this->cashBoxService->getNames(ids: [...$supplier->invoices->pluck('created_by'), ...$supplier->payments->pluck('created_by')]);

        return [
            ...$this->getSummary(supplier: $supplier),
            'invoices' => $supplier->invoices->toBase()
                ->sortBy([['invoiced_on', 'desc'], ['id', 'desc']])
                ->map(fn (SupplierInvoice $invoice): array => [
                    'id' => $invoice->id,
                    'total' => $invoice->total,
                    'remaining' => $remaining[$invoice->id],
                    'invoiced_on' => $invoice->invoiced_on->toDateString(),
                    'due_on' => $invoice->due_on?->toDateString(),
                    'note' => $invoice->note,
                    'recorded_by' => $names[$invoice->created_by] ?? null,
                ])->values(),
            'payments' => $supplier->payments->toBase()
                ->sortBy([['moved_on', 'desc'], ['id', 'desc']])
                ->map(fn (CashMovement $payment): array => [
                    'id' => $payment->id,
                    'amount' => -$payment->amount,
                    'place' => $payment->place->value,
                    'paid_on' => $payment->moved_on->toDateString(),
                    'note' => $payment->note,
                    'recorded_by' => $names[$payment->created_by] ?? null,
                ])->values(),
        ];
    }

    /**
     * @param array{name: string, phone?: string|null, note?: string|null} $data
     */
    public function save(array $data, ?int $supplierId, ?int $createdBy): int
    {
        $details = ['name' => $data['name'], 'phone' => $data['phone'] ?? null, 'note' => $data['note'] ?? null];
        if ($supplierId) {
            Supplier::findOrFail($supplierId)->update($details);
            return $supplierId;
        }

        return Supplier::create([...$details, 'created_by' => $createdBy])->id;
    }

    /**
     * @return bool False while there is money between the shop and the supplier, which would disappear with him.
     */
    public function delete(int $supplierId): bool
    {
        $supplier = Supplier::with(['invoices', 'payments'])->findOrFail($supplierId);
        if ($this->getBalance(supplier: $supplier) !== 0.0) {
            return false;
        }

        return (bool)$supplier->delete();
    }

    /**
     * @param array{total: float|string, invoiced_on: string, due_on?: string|null, note?: string|null, paid_amount?: float|string|null, place?: string|null} $data What was paid on the spot is recorded as a payment of the same day.
     */
    public function addInvoice(int $supplierId, array $data, ?int $createdBy): void
    {
        DB::transaction(function () use ($supplierId, $data, $createdBy): void {
            SupplierInvoice::create([
                'supplier_id' => Supplier::findOrFail($supplierId)->id,
                'total' => $data['total'],
                'invoiced_on' => $data['invoiced_on'],
                'due_on' => $data['due_on'] ?? null,
                'note' => $data['note'] ?? null,
                'created_by' => $createdBy,
            ]);
            if ((float)($data['paid_amount'] ?? 0) > 0) {
                $this->pay(supplierId: $supplierId, amount: (float)$data['paid_amount'], place: CashPlace::from($data['place']), paidOn: $data['invoiced_on'], note: null, createdBy: $createdBy);
            }
        });
    }

    public function deleteInvoice(int $invoiceId): void
    {
        SupplierInvoice::find($invoiceId)?->delete();
    }

    public function pay(int $supplierId, float $amount, CashPlace $place, string $paidOn, ?string $note, ?int $createdBy): void
    {
        CashMovement::create([
            'kind' => CashMovementKind::SupplierPayment,
            'place' => $place,
            'amount' => -$amount,
            'moved_on' => $paidOn,
            'note' => $note,
            'supplier_id' => Supplier::findOrFail($supplierId)->id,
            'created_by' => $createdBy,
        ]);
    }

    /**
     * What must be paid by [$day], the payments late from before it included.
     *
     * @return Collection<int, array{name: string, amount: float, due_on: string}> The latest first.
     */
    public function getPaymentsDueBy(Carbon $day): Collection
    {
        return Supplier::with(['invoices', 'payments'])->get()->toBase()
            ->map(function (Supplier $supplier) use ($day): array {
                $remaining = $this->getRemainingPerInvoice(supplier: $supplier);
                $dueInvoices = $supplier->invoices->filter(fn (SupplierInvoice $invoice): bool => $invoice->due_on && $invoice->due_on->toDateString() <= $day->toDateString() && $remaining[$invoice->id] > 0);

                return [
                    'name' => $supplier->name,
                    'amount' => round($dueInvoices->sum(fn (SupplierInvoice $invoice): float => $remaining[$invoice->id]), 2),
                    'due_on' => (string)$dueInvoices->min('due_on')?->toDateString(),
                ];
            })
            ->filter(fn (array $payment): bool => $payment['amount'] > 0)
            ->sortBy('due_on')
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function getSummary(Supplier $supplier): array
    {
        $remaining = $this->getRemainingPerInvoice(supplier: $supplier);
        $nextDueOn = $supplier->invoices->filter(fn (SupplierInvoice $invoice): bool => $invoice->due_on && $remaining[$invoice->id] > 0)->min('due_on')?->toDateString();

        return [
            'id' => $supplier->id,
            'name' => $supplier->name,
            'phone' => $supplier->phone,
            'note' => $supplier->note,
            'invoiced' => round($supplier->invoices->sum('total'), 2),
            'paid' => round(-$supplier->payments->sum('amount'), 2),
            'balance' => $this->getBalance(supplier: $supplier),
            'next_due_on' => $nextDueOn,
            'is_overdue' => $nextDueOn !== null && $nextDueOn < $this->expenseService->getToday()->toDateString(),
        ];
    }

    /**
     * Negative when the shop paid more than it bought.
     */
    private function getBalance(Supplier $supplier): float
    {
        return round($supplier->invoices->sum('total') + $supplier->payments->sum('amount'), 2);
    }

    /**
     * @return array<int, float> Keyed by invoice.
     */
    private function getRemainingPerInvoice(Supplier $supplier): array
    {
        $unspent = round(-$supplier->payments->sum('amount'), 2);
        $remaining = [];
        $invoices = $supplier->invoices->toBase()->sortBy(fn (SupplierInvoice $invoice): array => [($invoice->due_on ?? $invoice->invoiced_on)->toDateString(), $invoice->id]);
        foreach ($invoices as $invoice) {
            $settled = min($unspent, $invoice->total);
            $remaining[$invoice->id] = round($invoice->total - $settled, 2);
            $unspent = round($unspent - $settled, 2);
        }

        return $remaining;
    }
}

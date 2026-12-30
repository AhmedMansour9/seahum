<?php

namespace App\Services;

use App\Enums\DeliveryManAppRole;
use App\Models\DeliveryMan;
use App\Models\Expense;
use App\Models\ExpenseReceipt;
use App\Utils\ImageManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

/**
 * What helps an admin write down an expense the moment it is paid, and not forget the rest by the evening.
 */
class QuickExpenseService
{
    private const SHORTCUTS_FROM_LAST_DAYS = 60;

    private const MAX_SHORTCUTS = 8;

    private const ASKED_WHEN_SPENT_IN_LAST_DAYS = 14;

    public function __construct(
        private readonly CashBoxService $cashBoxService,
        private readonly ExpenseService $expenseService,
    )
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function getOverview(int $accountId): array
    {
        return [
            'shortcuts' => $this->getShortcuts(),
            'custody' => $this->cashBoxService->getCustodyBalances()[$accountId] ?? 0,
            'today' => $this->getToday(accountId: $accountId),
            'receipts' => ExpenseReceipt::waitingFor($accountId)->oldest('id')->get()->map(fn (ExpenseReceipt $receipt): array => [
                'id' => $receipt->id,
                'url' => $receipt->getUrl(),
                'taken_at' => $receipt->created_at->toDateTimeString(),
            ]),
        ];
    }

    public function addReceipt(UploadedFile $image, int $accountId): void
    {
        ExpenseReceipt::create([
            'image' => ImageManager::upload(ExpenseReceipt::IMAGE_DIRECTORY . '/', 'webp', $image),
            'storage' => config('filesystems.disks.default') ?? 'public',
            'created_by' => $accountId,
        ]);
    }

    /**
     * Only a photo still waiting for its expense, by whoever took it.
     */
    public function deleteReceipt(int $receiptId, int $accountId): void
    {
        $receipt = ExpenseReceipt::waitingFor($accountId)->findOrFail($receiptId);
        ImageManager::delete(ExpenseReceipt::IMAGE_DIRECTORY . '/' . $receipt->image);
        $receipt->delete();
    }

    /**
     * The admins who spend for the shop, with what each recorded today; the others are not bothered.
     *
     * @return Collection<int, array{account: DeliveryMan, count: int, total: float, custody: float, receipts: int}>
     */
    public function getSpendersToAsk(): Collection
    {
        $custodies = $this->cashBoxService->getCustodyBalances();
        $recentSpenderIds = Expense::whereNull('recurring_expense_id')->where('created_at', '>=', now()->subDays(self::ASKED_WHEN_SPENT_IN_LAST_DAYS))->distinct()->pluck('created_by')->all();

        return DeliveryMan::where(['seller_id' => 0, 'is_active' => 1, 'app_role' => DeliveryManAppRole::Admin->value])->get()->toBase()
            ->map(fn (DeliveryMan $account): array => [
                'account' => $account,
                ...$this->getToday(accountId: $account->id),
                'custody' => $custodies[$account->id] ?? 0.0,
                'receipts' => ExpenseReceipt::waitingFor($account->id)->count(),
            ])
            ->filter(fn (array $spender): bool => $spender['custody'] != 0 || $spender['receipts'] > 0 || in_array($spender['account']->id, $recentSpenderIds, true))
            ->values();
    }

    /**
     * The expenses written most often, so one tap fills them again.
     *
     * @return Collection<int, array{category: string, note: string, amount: float}>
     */
    private function getShortcuts(): Collection
    {
        return Expense::whereNull('recurring_expense_id')
            ->whereNotNull('note')
            ->whereDate('spent_on', '>=', $this->expenseService->getToday()->subDays(self::SHORTCUTS_FROM_LAST_DAYS)->toDateString())
            ->latest('id')
            ->get()
            ->toBase()
            ->groupBy(fn (Expense $expense): string => $expense->category->value . '|' . mb_strtolower(trim($expense->note)))
            ->sortByDesc(fn (Collection $expenses): int => $expenses->count())
            ->take(self::MAX_SHORTCUTS)
            ->map(fn (Collection $expenses): array => [
                'category' => $expenses->first()->category->value,
                'note' => trim($expenses->first()->note),
                'amount' => $expenses->first()->amount,
            ])
            ->values();
    }

    /**
     * @return array{count: int, total: float}
     */
    private function getToday(int $accountId): array
    {
        $today = $this->expenseService->getToday();
        $expenses = Expense::spentBetween(dateFrom: $today, dateTo: $today)->whereNull('recurring_expense_id')->where('created_by', $accountId);

        return ['count' => $expenses->count(), 'total' => round((float)$expenses->sum('amount'), 2)];
    }
}

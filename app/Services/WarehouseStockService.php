<?php

namespace App\Services;

use App\Enums\Warehouse\WarehouseMovementType;
use App\Enums\Warehouse\WarehouseUnit;
use App\Exceptions\WarehouseCountOutdatedException;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseProductComponent;
use App\Models\WarehouseProductUnit;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockMovement;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Warehouse quantities, kept apart from the products' own current_stock: every change goes through a movement.
 * Quantities are in the product's warehouse unit (kilograms unless set to pieces); one ordered piece counts as one unit.
 */
class WarehouseStockService
{
    public const STOCK_FILTER_LOW = 'low';
    public const STOCK_FILTER_NEGATIVE = 'negative';
    public const STOCK_FILTER_AVAILABLE = 'available';

    public function getMainWarehouse(): ?Warehouse
    {
        return Warehouse::main()->orderBy('id')->first();
    }

    /**
     * Every physical product of the store with its quantity in the warehouse (zero when it never had a movement).
     */
    public function getStockList(Warehouse $warehouse, ?string $searchValue = null, ?string $stockFilter = null, int|string $dataLimit = DEFAULT_DATA_LIMIT): LengthAwarePaginator
    {
        return $this->getStockListQuery(warehouse: $warehouse, searchValue: $searchValue, stockFilter: $stockFilter)
            ->paginate($dataLimit)
            ->appends(['searchValue' => $searchValue, 'stock_filter' => $stockFilter, 'warehouse_id' => $warehouse->id]);
    }

    /**
     * Every product of the stock list on one sheet, to count the whole warehouse at once.
     *
     * @return Collection<int, Product>
     */
    public function getCountSheet(Warehouse $warehouse): Collection
    {
        return $this->getStockListQuery(warehouse: $warehouse)->get();
    }

    /**
     * @return Collection<int, Product>
     */
    public function getAvailableProducts(Warehouse $warehouse): Collection
    {
        return $this->getStockListQuery(warehouse: $warehouse, stockFilter: self::STOCK_FILTER_AVAILABLE)->get();
    }

    public function getLastMovementId(): int
    {
        return (int)WarehouseStockMovement::max('id');
    }

    /**
     * Sets every counted product to what was counted, in one go; products left out or already right are not touched.
     *
     * @param array<int, float> $countedQuantities Product id => counted quantity.
     * @param int|null $sheetMovementId The last movement when the count sheet was opened; null skips the check.
     * @return int How many products changed.
     * @throws WarehouseCountOutdatedException When a counted product moved after the sheet was opened; nothing is saved.
     */
    public function recordFullCount(Warehouse $warehouse, array $countedQuantities, ?string $note, ?int $adminId, ?int $sheetMovementId = null): int
    {
        return DB::transaction(function () use ($warehouse, $countedQuantities, $note, $adminId, $sheetMovementId) {
            if ($sheetMovementId !== null) {
                $this->ensureCountIsCurrent(warehouse: $warehouse, productIds: array_keys($countedQuantities), sheetMovementId: $sheetMovementId);
            }
            $changedProducts = 0;
            foreach ($countedQuantities as $productId => $countedQuantity) {
                $stock = $this->getLockedStock(warehouseId: $warehouse->id, productId: (int)$productId);
                if (round($countedQuantity - $stock->quantity, 3) == 0) {
                    continue;
                }
                $this->recordStockCount(warehouse: $warehouse, productId: (int)$productId, countedQuantity: $countedQuantity, note: $note, adminId: $adminId);
                $changedProducts++;
            }
            return $changedProducts;
        }, attempts: 3);
    }

    /**
     * The stock rows are locked first, so no order can take from them between this check and the save.
     *
     * @param array<int, int> $productIds
     */
    private function ensureCountIsCurrent(Warehouse $warehouse, array $productIds, int $sheetMovementId): void
    {
        WarehouseStock::where('warehouse_id', $warehouse->id)->whereIn('product_id', $productIds)->orderBy('product_id')->lockForUpdate()->get(['id']);
        $lastMovementId = $this->getLastMovementId();
        $movedProductIds = WarehouseStockMovement::where('warehouse_id', $warehouse->id)
            ->whereIn('product_id', $productIds)
            ->where('id', '>', $sheetMovementId)
            ->distinct()
            ->pluck('product_id')
            ->all();
        if ($movedProductIds) {
            throw new WarehouseCountOutdatedException(productIds: $movedProductIds, lastMovementId: $lastMovementId);
        }
    }

    /**
     * @return Builder<Product>
     */
    private function getStockListQuery(Warehouse $warehouse, ?string $searchValue = null, ?string $stockFilter = null): Builder
    {
        $quantity = DB::raw('COALESCE(warehouse_stocks.quantity, 0)');
        $lowStockAlert = DB::raw('COALESCE(warehouse_stocks.low_stock_alert, 0)');

        return Product::withoutGlobalScopes()
            ->leftJoin('warehouse_stocks', function ($join) use ($warehouse) {
                $join->on('warehouse_stocks.product_id', '=', 'products.id')
                    ->where('warehouse_stocks.warehouse_id', $warehouse->id);
            })
            ->leftJoin('warehouse_product_units', 'warehouse_product_units.product_id', '=', 'products.id')
            ->where('products.product_type', 'physical')
            ->whereNotIn('products.id', WarehouseProductComponent::select('product_id'))
            ->shownInWarehouse()
            ->when($searchValue, fn ($query) => $query->whereNameLike(searchValue: $searchValue))
            ->when($stockFilter === self::STOCK_FILTER_LOW, function ($query) use ($quantity, $lowStockAlert) {
                return $query->where(function ($query) use ($quantity, $lowStockAlert) {
                    $query->where($quantity, '<', 0)
                        ->orWhere(fn ($query) => $query->where($lowStockAlert, '>', 0)->whereColumn($quantity, '<=', $lowStockAlert));
                });
            })
            ->when($stockFilter === self::STOCK_FILTER_NEGATIVE, fn ($query) => $query->where($quantity, '<', 0))
            ->when($stockFilter === self::STOCK_FILTER_AVAILABLE, fn ($query) => $query->where($quantity, '>', 0))
            ->select([
                'products.id',
                'products.name',
                'products.thumbnail',
                'products.thumbnail_storage_type',
                'products.status',
                DB::raw('COALESCE(warehouse_stocks.quantity, 0) as warehouse_quantity'),
                DB::raw('COALESCE(warehouse_stocks.low_stock_alert, 0) as warehouse_low_stock_alert'),
                DB::raw("COALESCE(warehouse_product_units.unit, '" . WarehouseUnit::Kilogram->value . "') as warehouse_unit"),
            ])
            ->withLocalizedName()
            ->orderByRaw('COALESCE(localized_name, products.name)');
    }

    /**
     * @return array{available_products: int, low_stock_products: int, negative_products: int, total_kilograms: float}
     */
    public function getSummary(Warehouse $warehouse): array
    {
        $stocks = WarehouseStock::where('warehouse_id', $warehouse->id);

        return [
            'available_products' => (clone $stocks)->where('quantity', '>', 0)->count(),
            'low_stock_products' => $this->countLowStock(warehouse: $warehouse),
            'negative_products' => (clone $stocks)->where('quantity', '<', 0)->count(),
            'total_kilograms' => (float)(clone $stocks)->where('quantity', '>', 0)
                ->whereNotIn('product_id', WarehouseProductUnit::where('unit', WarehouseUnit::Piece)->select('product_id'))
                ->sum('quantity'),
        ];
    }

    public function setUnit(int $productId, WarehouseUnit $unit): void
    {
        WarehouseProductUnit::updateOrCreate(['product_id' => $productId], ['unit' => $unit]);
    }

    /**
     * Products below their alert level or below zero.
     */
    public function countLowStock(Warehouse $warehouse): int
    {
        return WarehouseStock::where('warehouse_id', $warehouse->id)
            ->where(function ($query) {
                $query->where('quantity', '<', 0)
                    ->orWhere(fn ($query) => $query->where('low_stock_alert', '>', 0)->whereColumn('quantity', '<=', 'low_stock_alert'));
            })
            ->count();
    }

    public function getQuantity(Warehouse|int $warehouse, int $productId): float
    {
        $warehouseId = $warehouse instanceof Warehouse ? $warehouse->id : $warehouse;
        return (float)WarehouseStock::where(['warehouse_id' => $warehouseId, 'product_id' => $productId])->value('quantity');
    }

    public function addStock(Warehouse $warehouse, int $productId, float $quantity, ?float $unitCost, string $movementDate, ?string $note, ?int $adminId): WarehouseStockMovement
    {
        return $this->applyMovement(
            warehouseId: $warehouse->id,
            productId: $productId,
            type: WarehouseMovementType::StockIn,
            quantityChange: $quantity,
            adminId: $adminId,
            unitCost: $unitCost,
            note: $note,
            movementDate: $movementDate,
        );
    }

    public function recordWaste(Warehouse $warehouse, int $productId, float $quantity, ?string $note, ?int $adminId): WarehouseStockMovement
    {
        return $this->applyMovement(
            warehouseId: $warehouse->id,
            productId: $productId,
            type: WarehouseMovementType::Waste,
            quantityChange: -$quantity,
            adminId: $adminId,
            note: $note,
        );
    }

    /**
     * Sets the quantity to what was physically counted; the movement keeps the difference.
     */
    public function recordStockCount(Warehouse $warehouse, int $productId, float $countedQuantity, ?string $note, ?int $adminId): WarehouseStockMovement
    {
        return DB::transaction(function () use ($warehouse, $productId, $countedQuantity, $note, $adminId) {
            $stock = $this->getLockedStock(warehouseId: $warehouse->id, productId: $productId);
            return $this->applyMovement(
                warehouseId: $warehouse->id,
                productId: $productId,
                type: WarehouseMovementType::StockCount,
                quantityChange: round($countedQuantity - $stock->quantity, 3),
                adminId: $adminId,
                note: $note,
            );
        });
    }

    /**
     * Moves goods from one branch to another: one movement out of the first and one into the second, both naming the other branch.
     */
    public function transfer(Warehouse $fromWarehouse, Warehouse $toWarehouse, int $productId, float $quantity, ?string $note, ?int $adminId): void
    {
        DB::transaction(function () use ($fromWarehouse, $toWarehouse, $productId, $quantity, $note, $adminId) {
            $this->applyMovement(
                warehouseId: $fromWarehouse->id,
                productId: $productId,
                type: WarehouseMovementType::TransferOut,
                quantityChange: -$quantity,
                adminId: $adminId,
                note: $this->getTransferNote(otherWarehouse: $toWarehouse, note: $note),
            );
            $this->applyMovement(
                warehouseId: $toWarehouse->id,
                productId: $productId,
                type: WarehouseMovementType::TransferIn,
                quantityChange: $quantity,
                adminId: $adminId,
                note: $this->getTransferNote(otherWarehouse: $fromWarehouse, note: $note),
            );
        });
    }

    public function updateLowStockAlert(Warehouse $warehouse, int $productId, float $lowStockAlert): void
    {
        WarehouseStock::updateOrCreate(
            ['warehouse_id' => $warehouse->id, 'product_id' => $productId],
            ['low_stock_alert' => $lowStockAlert],
        );
    }

    public function applyMovement(
        int                   $warehouseId,
        int                   $productId,
        WarehouseMovementType $type,
        float                 $quantityChange,
        ?int                  $orderId = null,
        ?int                  $adminId = null,
        ?float                $unitCost = null,
        ?string               $note = null,
        ?string               $movementDate = null,
    ): WarehouseStockMovement
    {
        return DB::transaction(function () use ($warehouseId, $productId, $type, $quantityChange, $orderId, $adminId, $unitCost, $note, $movementDate) {
            $stock = $this->getLockedStock(warehouseId: $warehouseId, productId: $productId);
            $stock->quantity = round($stock->quantity + $quantityChange, 3);
            $stock->save();

            return WarehouseStockMovement::create([
                'warehouse_id' => $warehouseId,
                'product_id' => $productId,
                'type' => $type,
                'quantity' => $quantityChange,
                'balance_after' => $stock->quantity,
                'unit_cost' => $unitCost,
                'order_id' => $orderId,
                'admin_id' => $adminId,
                'note' => $note,
                'movement_date' => $movementDate ?? now()->toDateString(),
            ]);
        });
    }

    private function getTransferNote(Warehouse $otherWarehouse, ?string $note): string
    {
        return Str::limit($otherWarehouse->name . ($note ? ' — ' . $note : ''), 250);
    }

    private function getLockedStock(int $warehouseId, int $productId): WarehouseStock
    {
        WarehouseStock::insertOrIgnore([
            'warehouse_id' => $warehouseId,
            'product_id' => $productId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return WarehouseStock::where(['warehouse_id' => $warehouseId, 'product_id' => $productId])->lockForUpdate()->first();
    }
}

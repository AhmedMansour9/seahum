<?php

namespace App\Repositories;

use App\Contracts\Repositories\WarehouseStockMovementRepositoryInterface;
use App\Models\WarehouseStockMovement;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

class WarehouseStockMovementRepository implements WarehouseStockMovementRepositoryInterface
{
    public function __construct(
        private readonly WarehouseStockMovement $warehouseStockMovement,
    )
    {
    }

    public function add(array $data): string|object
    {
        return $this->warehouseStockMovement->create($data);
    }

    public function getFirstWhere(array $params, array $relations = []): ?Model
    {
        return $this->warehouseStockMovement->where($params)->with($relations)->first();
    }

    public function getList(array $orderBy = [], array $relations = [], int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $offset = null): Collection|LengthAwarePaginator
    {
        return $this->getListWhere(orderBy: $orderBy, relations: $relations, dataLimit: $dataLimit, offset: $offset);
    }

    /**
     * @param array{warehouse_id?: int|string|null, product_id?: int|string|null, type?: string|null, order_id?: int|string|null} $filters
     */
    public function getListWhere(array $orderBy = [], ?string $searchValue = null, array $filters = [], array $relations = [], int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $offset = null): Collection|LengthAwarePaginator
    {
        $query = $this->warehouseStockMovement->with($relations)
            ->when(!empty($filters['warehouse_id']), fn ($query) => $query->where('warehouse_id', $filters['warehouse_id']))
            ->when(!empty($filters['product_id']), fn ($query) => $query->where('product_id', $filters['product_id']))
            ->when(!empty($filters['type']), fn ($query) => $query->where('type', $filters['type']))
            ->when(!empty($filters['order_id']), fn ($query) => $query->where('order_id', $filters['order_id']))
            ->when(!empty($orderBy), function ($query) use ($orderBy) {
                foreach ($orderBy as $column => $direction) {
                    $query->orderBy($column, $direction);
                }
                return $query;
            });

        return $dataLimit == 'all' ? $query->get() : $query->paginate($dataLimit, ['*'], 'page', $offset)->appends($filters);
    }

    public function update(string $id, array $data): bool
    {
        return (bool)$this->warehouseStockMovement->where('id', $id)->update($data);
    }

    public function delete(array $params): bool
    {
        $this->warehouseStockMovement->where($params)->delete();
        return true;
    }
}

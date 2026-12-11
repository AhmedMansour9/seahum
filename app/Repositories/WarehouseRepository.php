<?php

namespace App\Repositories;

use App\Contracts\Repositories\WarehouseRepositoryInterface;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

class WarehouseRepository implements WarehouseRepositoryInterface
{
    public function __construct(
        private readonly Warehouse $warehouse,
    )
    {
    }

    public function add(array $data): string|object
    {
        return $this->warehouse->create($data);
    }

    public function getFirstWhere(array $params, array $relations = []): ?Model
    {
        return $this->warehouse->where($params)->with($relations)->first();
    }

    public function getList(array $orderBy = [], array $relations = [], int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $offset = null): Collection|LengthAwarePaginator
    {
        return $this->getListWhere(orderBy: $orderBy, relations: $relations, dataLimit: $dataLimit, offset: $offset);
    }

    public function getListWhere(array $orderBy = [], ?string $searchValue = null, array $filters = [], array $relations = [], int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $offset = null): Collection|LengthAwarePaginator
    {
        $query = $this->warehouse->with($relations)
            ->when($searchValue, function ($query) use ($searchValue) {
                return $query->where('name', 'like', "%$searchValue%");
            })
            ->when(!empty($orderBy), function ($query) use ($orderBy) {
                foreach ($orderBy as $column => $direction) {
                    $query->orderBy($column, $direction);
                }
                return $query;
            });

        $filters += ['searchValue' => $searchValue];
        return $dataLimit == 'all' ? $query->get() : $query->paginate($dataLimit, ['*'], 'page', $offset)->appends($filters);
    }

    public function update(string $id, array $data): bool
    {
        return (bool)$this->warehouse->where('id', $id)->update($data);
    }

    public function delete(array $params): bool
    {
        $this->warehouse->where($params)->delete();
        return true;
    }
}

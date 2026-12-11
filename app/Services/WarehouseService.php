<?php

namespace App\Services;

use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class WarehouseService
{
    /**
     * @return Collection<int, Warehouse> The main warehouse first, then the branches.
     */
    public function getWarehouses(): Collection
    {
        return Warehouse::orderByDesc('is_main')->orderBy('id')->get();
    }

    /**
     * The warehouse asked for by id, else the main one, else the first one.
     */
    public function resolveWarehouse(int|string|null $warehouseId): ?Warehouse
    {
        return ($warehouseId ? Warehouse::find($warehouseId) : null)
            ?? Warehouse::main()->orderBy('id')->first()
            ?? Warehouse::orderBy('id')->first();
    }

    public function save(?Warehouse $warehouse, string $name, bool $isMain): Warehouse
    {
        return DB::transaction(function () use ($warehouse, $name, $isMain) {
            $warehouse ??= new Warehouse();
            $warehouse->fill(['name' => $name, 'is_main' => $isMain || !Warehouse::main()->whereKeyNot($warehouse->id)->exists()]);
            $warehouse->save();

            if ($warehouse->is_main) {
                Warehouse::whereKeyNot($warehouse->id)->update(['is_main' => false]);
            }
            return $warehouse;
        });
    }
}

<?php

namespace App\Models;

use App\Traits\StorageTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Photo of a receipt; it waits for its expense when whoever paid had no time to write it.
 *
 * @property int $id
 * @property string $image
 * @property string $storage
 * @property int|null $expense_id Null while it waits.
 * @property int $created_by Delivery app account that took the photo.
 */
class ExpenseReceipt extends Model
{
    use StorageTrait;

    public const IMAGE_DIRECTORY = 'expense-receipt';

    protected $fillable = [
        'image',
        'storage',
        'expense_id',
        'created_by',
    ];

    protected $casts = [
        'expense_id' => 'integer',
        'created_by' => 'integer',
    ];

    public function scopeWaitingFor(Builder $query, int $accountId): Builder
    {
        return $query->whereNull('expense_id')->where('created_by', $accountId);
    }

    public function getUrl(): ?string
    {
        return $this->storageLink(self::IMAGE_DIRECTORY, $this->image, $this->storage)['path'] ?? null;
    }
}

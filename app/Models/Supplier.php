<?php

namespace App\Models;

use App\Enums\CashMovementKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $name
 * @property string|null $phone
 * @property string|null $note
 * @property int|null $created_by Delivery app account that recorded it.
 */
class Supplier extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'phone',
        'note',
        'created_by',
    ];

    protected $casts = [
        'created_by' => 'integer',
    ];

    public function invoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }

    /**
     * Money that left the cash box for the supplier, so the amounts are negative.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(CashMovement::class)->where('kind', CashMovementKind::SupplierPayment);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Goods bought from a supplier. Payments are not tied to one invoice: they settle those due first.
 *
 * @property int $id
 * @property int $supplier_id
 * @property float $total
 * @property Carbon $invoiced_on
 * @property Carbon|null $due_on Null when no payment day was agreed, so nothing reminds of it.
 * @property string|null $note
 * @property int|null $created_by Delivery app account that recorded it.
 */
class SupplierInvoice extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'supplier_id',
        'total',
        'invoiced_on',
        'due_on',
        'note',
        'created_by',
    ];

    protected $casts = [
        'supplier_id' => 'integer',
        'total' => 'float',
        'invoiced_on' => 'date:Y-m-d',
        'due_on' => 'date:Y-m-d',
        'created_by' => 'integer',
    ];
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OfflinePaymentMethod extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'method_fields' => 'array',
        'method_informations' => 'array',
    ];

    /** InstaPay transfers are confirmed from the customer's screenshot, so checkout needs one. */
    public function requiresPaymentScreenshot(): bool
    {
        return (bool)preg_match('/insta\s*-?\s*pay|انستا\s*باي|إنستا\s*باي|انستاباي/iu', (string)$this->method_name);
    }
}

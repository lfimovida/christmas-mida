<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankRate extends Model
{
    protected $guarded = [];

    public function bank()
    {
        return $this->belongsTo(BankContact::class, 'bank_contact_id');
    }
}

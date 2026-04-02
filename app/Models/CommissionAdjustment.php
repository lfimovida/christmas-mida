<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommissionAdjustment extends Model
{
    protected $guarded = [];

    public function commission()
    {
        return $this->belongsTo(Commission::class);
    }

    public function createdByUser()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedByUser()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

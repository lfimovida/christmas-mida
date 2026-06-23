<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommissionTeamOverride extends Model
{
    protected $guarded = [];

    protected $casts = [
        'base_amount'     => 'float',
        'override_rate'   => 'float',
        'override_amount' => 'float',
    ];

    public function commission()
    {
        return $this->belongsTo(Commission::class);
    }

    public function member()
    {
        return $this->belongsTo(User::class, 'member_user_id');
    }
}

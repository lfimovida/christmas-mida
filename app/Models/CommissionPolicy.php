<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CommissionPolicy extends Model
{
    use HasFactory;
    protected $guarded = [];

    protected $casts = [
        'total_api' => 'float',
        'total_commission' => 'float',
        'charged_base_ammount' => 'float',
        'base_api' => 'float',
        'base_rate' => 'float',
        'base_commission' => 'float',
        'charged_complementary_ammount' => 'float',
        'complementary_api' => 'float',
        'complementary_rate' => 'float',
        'complementary_commission' => 'float',
        'months_paid' => 'integer',
        'user_id' => 'integer',
    ];

    public function commission()
    {
        return $this->belongsTo(Commission::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function status()
    {
        return $this->status === 'A' ? 'Active' : 'Cancelled';
    }


    public function policyType()
    {
        $types = ['T' => 'Team', 'P' => 'Personal', 'WP' => 'Personal Wallet', 'WT' => 'Team Wallet'];
        return $types[$this->type] ?? 'Unknown';
    }

}

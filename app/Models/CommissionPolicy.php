<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CommissionPolicy extends Model
{
    use HasFactory;
    protected $guarded = [];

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

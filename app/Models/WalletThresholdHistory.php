<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WalletThresholdHistory extends Model
{
    public $timestamps = false;

    protected $table = 'wallet_threshold_history';

    protected $fillable = [
        'user_id',
        'old_value',
        'new_value',
        'changed_by_user_id',
        'notes',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }
}

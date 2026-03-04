<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CancellationDebtBalance extends Model
{
    protected $guarded = [];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function commission()
    {
        return $this->belongsTo(Commission::class);
    }

    public function performedBy()
    {
        return $this->belongsTo(User::class, 'performed_by');
    }

    public static function latestBalanceFor(int $userId): float
    {
        $latest = static::where('user_id', $userId)
            ->orderByDesc('id')
            ->first();

        return $latest ? (float) $latest->balance_after : 0.0;
    }

    public static function totalDebtFor(int $userId): float
    {
        return static::latestBalanceFor($userId);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CancellationDebtBalance extends Model
{
    protected $fillable = [
        'user_id',
        'entry_type',
        'amount',
        'balance_after',
        'description',
        'commission_id',
        'performed_by',
    ];

    protected $casts = [
        'amount' => 'float',
        'balance_after' => 'float',
    ];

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

        return $latest ? max(0.0, (float) $latest->balance_after) : 0.0;
    }

    public static function totalDebtFor(int $userId): float
    {
        return static::latestBalanceFor($userId);
    }

    /**
     * Recompute balance_after for every ledger entry of a user in chronological order.
     * Must be called (inside a transaction) after deleting entries so the running chain
     * stays consistent.
     */
    public static function recalculateBalancesFor(int $userId): void
    {
        $entries = static::where('user_id', $userId)
            ->orderBy('id')
            ->get();

        $running = 0.0;
        $dirty = [];
        foreach ($entries as $entry) {
            $running = max(0.0, $running + (float) $entry->amount);
            if (abs((float) $entry->balance_after - $running) > 0.001) {
                $dirty[] = ['id' => $entry->id, 'balance_after' => $running];
            }
        }

        foreach ($dirty as $item) {
            DB::table('cancellation_debt_balances')
                ->where('id', $item['id'])
                ->update(['balance_after' => $item['balance_after']]);
        }
    }
}

<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class PolicyPriceHistory extends Model
{
    protected $table = 'policy_price_history';

    protected $guarded = [];

    protected $casts = [
        'effective_date' => 'date',
        'base_api' => 'decimal:4',
        'complementary_api' => 'decimal:4',
    ];

    public function policy()
    {
        return $this->belongsTo(Policy::class);
    }

    /**
     * Get the API values that were effective for a policy at a given date.
     * Returns the most recent price entry on or before that date.
     */
    public static function priceAt(int $policyId, Carbon $date): ?self
    {
        return self::where('policy_id', $policyId)
            ->where('effective_date', '<=', $date)
            ->orderBy('effective_date', 'desc')
            ->first();
    }

    /**
     * Record a price change for a policy, only if the values actually changed.
     */
    public static function recordIfChanged(Policy $policy, float $baseApi, float $complementaryApi, string $source, ?Carbon $effectiveDate = null): ?self
    {
        $effectiveDate = $effectiveDate ?? Carbon::now();

        // Check if values actually differ from the current policy values
        if ((float) $policy->base_api === $baseApi && (float) $policy->complementary_api === $complementaryApi) {
            return null;
        }

        return self::create([
            'policy_id' => $policy->id,
            'base_api' => $baseApi,
            'complementary_api' => $complementaryApi,
            'effective_date' => $effectiveDate->format('Y-m-d'),
            'source' => $source,
        ]);
    }
}

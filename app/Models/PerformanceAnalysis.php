<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PerformanceAnalysis extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'year',
        'month',
        'api',
        'rgpds',
        'challenges',
        'improvements',
        'personal',
        'team'
    ];

    protected $casts = [
        'api' => 'decimal:4',
        'rgpds' => 'integer',
        'year' => 'integer',
        'month' => 'integer',
        'personal' => 'boolean',
        'team' => 'boolean'
    ];

    /**
     * Get the user that owns the performance analysis.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope to get analysis for specific month/year
     */
    public function scopeForMonth($query, $year, $month)
    {
        return $query->where('year', $year)->where('month', $month);
    }

    /**
     * Scope to get analysis for current month
     */
    public function scopeForCurrentMonth($query)
    {
        return $query->forMonth(now()->year, now()->month);
    }

    /**
     * Scope to get personal analysis only
     */
    public function scopePersonal($query)
    {
        return $query->where('personal', true);
    }
}

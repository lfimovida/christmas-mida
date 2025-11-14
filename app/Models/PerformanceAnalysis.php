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
        'credits',
        'rgpds',
        'recruitment',
        'challenges',
        'improvements',
        'personal',
        'team',
        'submitted_at'
    ];

    protected $casts = [
        'api' => 'decimal:4',
        'credits' => 'decimal:2',
        'rgpds' => 'integer',
        'recruitment' => 'integer',
        'year' => 'integer',
        'month' => 'integer',
        'personal' => 'boolean',
        'team' => 'boolean',
        'submitted_at' => 'datetime'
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

    /**
     * Get team performance data for multiple users
     */
    public static function getTeamPerformance($userIds, $year = null, $month = null)
    {
        $year = $year ?? now()->year;
        $month = $month ?? now()->month;

        return self::whereIn('user_id', $userIds)
            ->forMonth($year, $month)
            ->with('user')
            ->get();
    }

    /**
     * Get top performers from a team
     */
    public static function getTopPerformers($userIds, $year = null, $month = null, $limit = 3)
    {
        $year = $year ?? now()->year;
        $month = $month ?? now()->month;

        return self::whereIn('user_id', $userIds)
            ->forMonth($year, $month)
            ->with('user')
            ->orderBy('api', 'desc')
            ->limit($limit)
            ->get();
    }

    /**
     * Get team objectives (totals)
     */
    public static function getTeamObjectives($userIds, $year = null, $month = null)
    {
        $year = $year ?? now()->year;
        $month = $month ?? now()->month;

        $teamData = self::whereIn('user_id', $userIds)
            ->forMonth($year, $month)
            ->get();

        // Calculate recruitment: count users hired in the specific month/year
        $recruitmentCount = User::whereIn('id', $userIds)
            ->whereYear('register_date', $year)
            ->whereMonth('register_date', $month)
            ->count();

        return [
            'credits' => $teamData->sum('credits'),
            'api' => $teamData->sum('api'),
            'recruitment' => $recruitmentCount
        ];
    }

    /**
     * Get previous month comparison data
     */
    public static function getPreviousMonthComparison($userIds, $currentYear, $currentMonth)
    {
        $previousMonth = $currentMonth - 1;
        $previousYear = $currentYear;

        if ($previousMonth < 1) {
            $previousMonth = 12;
            $previousYear = $currentYear - 1;
        }

        $currentData = self::getTeamObjectives($userIds, $currentYear, $currentMonth);
        $previousData = self::getTeamObjectives($userIds, $previousYear, $previousMonth);

        return [
            'current' => $currentData,
            'previous' => $previousData,
            'credits_variance' => $previousData['credits'] > 0 ?
                (($currentData['credits'] - $previousData['credits']) / $previousData['credits']) * 100 : 0,
            'api_variance' => $previousData['api'] > 0 ?
                (($currentData['api'] - $previousData['api']) / $previousData['api']) * 100 : 0
        ];
    }
}

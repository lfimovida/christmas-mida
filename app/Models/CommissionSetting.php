<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class CommissionSetting extends Model
{
    /**
     * When true, getRate() ignores the audit trail and always returns
     * the current setting_value. Toggled from the commission generation page.
     */
    public static bool $useCurrentRates = false;

    protected $fillable = [
        'category',
        'role',
        'user_id',
        'insurance_type_slug',
        'setting_key',
        'setting_value',
        'value_type',
        'updated_by',
    ];

    public function updatedByUser()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Only set on per-user exception rows. NULL = general setting for the role.
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function audits()
    {
        return $this->hasMany(CommissionSettingAudit::class);
    }

    // -------------------------------------------------------
    // Core query — returns raw setting_value or null
    // When $date is provided, reconstructs historical value from audit trail
    // $userId targets a per-user exception row; null (the default) means the
    // general setting for the role, so every existing caller is unaffected.
    // -------------------------------------------------------
    public static function getRate(?string $category, ?string $role, ?string $slug, string $key, ?Carbon $date = null, ?int $userId = null): ?string
    {
        $query = self::where('setting_key', $key);

        if ($category !== null) {
            $query->where('category', $category);
        }
        if ($role !== null) {
            $query->where('role', $role);
        } else {
            $query->whereNull('role');
        }
        if ($userId !== null) {
            $query->where('user_id', $userId);
        } else {
            $query->whereNull('user_id');
        }
        if ($slug !== null) {
            $query->where('insurance_type_slug', $slug);
        } else {
            $query->whereNull('insurance_type_slug');
        }

        $setting = $query->first();
        if (!$setting) {
            return null;
        }

        if ($date === null || static::$useCurrentRates) {
            return $setting->setting_value;
        }

        // Reconstruct historical value: find earliest audit entry after the target date
        $audit = CommissionSettingAudit::where('commission_setting_id', $setting->id)
            ->where('created_at', '>', $date->copy()->endOfDay())
            ->orderBy('created_at', 'asc')
            ->first();

        return ($audit && $audit->old_value !== null) ? $audit->old_value : $setting->setting_value;
    }

    // -------------------------------------------------------
    // Insurance commission rates (first_year, wallet, global)
    // -------------------------------------------------------
    public static function getInsuranceRates(string $category, string $role, string $insuranceTypeSlug, ?Carbon $date = null): array
    {
        $base = self::getRate($category, $role, $insuranceTypeSlug, 'base_commission', $date);
        $comp = self::getRate($category, $role, $insuranceTypeSlug, 'complementary_commission', $date);

        if ($base !== null && $comp !== null) {
            return [
                'base_commission' => (float) $base,
                'complementary_commission' => (float) $comp,
            ];
        }

        // Fallback to config
        $configMap = [
            'first_year' => 'insurances.first_year_commissions',
            'wallet' => 'insurances.unlocked_wallet_commissions',
            'global' => 'insurances.global_commissions',
        ];

        $configPath = $configMap[$category] ?? null;
        if (!$configPath) {
            return ['base_commission' => 0, 'complementary_commission' => 0];
        }

        $configRates = config("commissions.{$configPath}.{$role}", []);
        $match = collect($configRates)
            ->first(fn($r) => in_array($insuranceTypeSlug, $r['insurance_types_slugs'] ?? []));

        return [
            'base_commission' => $match['base_commission'] ?? 0,
            'complementary_commission' => $match['complementary_commission'] ?? 0,
        ];
    }

    // -------------------------------------------------------
    // Wallet extra rates (TeamDirector only)
    // -------------------------------------------------------
    public static function getWalletExtraRates(string $role, string $insuranceTypeSlug, ?Carbon $date = null): array
    {
        $extraBase = self::getRate('wallet_extra', $role, $insuranceTypeSlug, 'extra_base_commission', $date);
        $extraComp = self::getRate('wallet_extra', $role, $insuranceTypeSlug, 'extra_complementary_commission', $date);

        if ($extraBase !== null && $extraComp !== null) {
            return [
                'extra_base_commission' => (float) $extraBase,
                'extra_complementary_commission' => (float) $extraComp,
            ];
        }

        // Fallback
        $configRates = config("commissions.insurances.unlocked_wallet_commissions.{$role}", []);
        $match = collect($configRates)
            ->first(fn($r) => in_array($insuranceTypeSlug, $r['insurance_types_slugs'] ?? []));

        return [
            'extra_base_commission' => $match['extra_base_commission'] ?? 0,
            'extra_complementary_commission' => $match['extra_complementary_commission'] ?? 0,
        ];
    }

    // -------------------------------------------------------
    // Rappel tiers: {threshold => bonus, ...}
    // -------------------------------------------------------
    public static function getRappelTiers(string $role, ?Carbon $date = null): array
    {
        $value = self::getRate('rappel', $role, null, 'tiers', $date);
        if ($value !== null) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                // Ensure keys are integers
                $result = [];
                foreach ($decoded as $k => $v) {
                    $result[(int) $k] = (float) $v;
                }
                return $result;
            }
        }

        return config("commissions.insurances.rappel.{$role}.values", []);
    }

    // -------------------------------------------------------
    // Rappel insurance type slugs
    // -------------------------------------------------------
    public static function getRappelInsuranceSlugs(string $role, ?Carbon $date = null): array
    {
        $value = self::getRate('rappel', $role, null, 'insurance_types_slugs', $date);
        if ($value !== null) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return config("commissions.insurances.rappel.{$role}.insurance_types_slugs", []);
    }

    // -------------------------------------------------------
    // Royal (funding) config
    // -------------------------------------------------------
    public static function getRoyalConfig(string $role, ?Carbon $date = null): array
    {
        $threshold = self::getRate('royal', $role, null, 'threshold', $date);

        if ($threshold !== null) {
            $tiers = json_decode(self::getRate('royal', $role, null, 'tiers', $date) ?? '{}', true);
            // Ensure keys are integers
            $tiersFormatted = [];
            foreach ($tiers as $k => $v) {
                $tiersFormatted[(int) $k] = (float) $v;
            }

            return [
                'threshold' => (int) $threshold,
                'percentage_below' => (float) self::getRate('royal', $role, null, 'percentage_below', $date),
                'percentage_qualified' => (float) self::getRate('royal', $role, null, 'percentage_qualified', $date),
                'values' => $tiersFormatted,
            ];
        }

        return config("commissions.fundings.royal.{$role}", [
            'threshold' => 0,
            'percentage_below' => 0,
            'percentage_qualified' => 0,
            'values' => [],
        ]);
    }

    // -------------------------------------------------------
    // Wallet unlock API threshold
    // -------------------------------------------------------
    public static function getWalletUnlockThreshold(string $role, ?Carbon $date = null, ?\App\Models\User $user = null): int
    {
        if ($user && $user->wallet_personal_unlock_threshold !== null) {
            return (int) $user->wallet_personal_unlock_threshold;
        }

        // A row holding "0" means the threshold has not been decided for this role
        // yet: zero API would unlock a wallet with no production, so it is never a
        // real target. Until someone types a value on the settings screen, the
        // previous behaviour (config, then 20000) stands.
        $value = self::getRate('wallet_unlock', $role, null, 'api_threshold', $date);
        if ($value !== null && (int) $value > 0) {
            return (int) $value;
        }

        return (int) config("commissions.insurances.api_for_wallet_unlock.{$role}", 20000);
    }

    // -------------------------------------------------------
    // Annual funding target (deed_amount) for the personal dashboard bar
    // -------------------------------------------------------
    public static function getFundingAnnualTarget(string $role, ?Carbon $date = null): float
    {
        $value = self::getRate('funding_target', $role, null, 'annual_amount', $date);
        if ($value !== null) {
            return (float) $value;
        }

        return (float) config(
            "commissions.fundings.annual_target.{$role}",
            config('commissions.fundings.annual_target.default', 375000)
        );
    }

    // -------------------------------------------------------
    // Retention fund percentage
    // -------------------------------------------------------
    public static function getRetentionPercentage(?Carbon $date = null): float
    {
        $value = self::getRate('retention', null, null, 'percentage', $date);
        if ($value !== null) {
            return (float) $value;
        }

        return (float) config('commissions.retention_fund_percentage', 0.05);
    }

    // -------------------------------------------------------
    // Retention fund accumulated cap (stop withholding once reached)
    // -------------------------------------------------------
    public static function getRetentionFundCap(?Carbon $date = null): float
    {
        $value = self::getRate('retention', null, null, 'accumulated_cap', $date);
        if ($value !== null) {
            return (float) $value;
        }

        return (float) config('commissions.retention_fund_cap', 1000.0);
    }

    // -------------------------------------------------------
    // Funding global commission rate
    // -------------------------------------------------------
    public static function getFundingGlobalRate(string $role, ?Carbon $date = null): float
    {
        $value = self::getRate('funding_global', $role, null, 'commission_rate', $date);
        if ($value !== null) {
            return (float) $value;
        }

        return (float) config("commissions.fundings.global_commissions.{$role}", 0);
    }

    // -------------------------------------------------------
    // Credit-team override percentage (Gestor(a) de Crédito)
    // Flat fee on the total escriturado (funding deed_amount) of her whole
    // structure for the month. Defaults to 0.00225 (0,225%).
    // -------------------------------------------------------
    public static function getCreditTeamOverrideRate(string $role = 'CreditTeamManager', ?Carbon $date = null): float
    {
        $value = self::getRate('credit_team_override', $role, null, 'percentage', $date);
        if ($value !== null) {
            return (float) $value;
        }

        return (float) config("commissions.fundings.credit_team_override.{$role}", 0.00225);
    }

    // -------------------------------------------------------
    // Gestor(a) de Crédito per-process fee (LF-148)
    // Flat fee on the deed amount of every credit process assigned to the GC
    // (proposals.credit_manager_id) escriturado in the month. Defaults to
    // 0.0025 (0,25%). Replaces the structure-based credit_team_override.
    //
    // The rate is global for the role, but a specific GC may have an exception
    // row (same category, user_id = her). An exception with an empty value means
    // "exception removed" — the row is kept so the audit trail (and therefore
    // the historical reconstruction of past months) survives.
    // -------------------------------------------------------
    public static function getCreditGcProcessFeeRate(string $role = 'CreditTeamManager', ?Carbon $date = null, ?User $user = null): float
    {
        if ($user) {
            $override = self::getRate('credit_gc_process_fee', $role, null, 'percentage', $date, $user->id);
            if ($override !== null && trim($override) !== '') {
                return (float) $override;
            }
        }

        $value = self::getRate('credit_gc_process_fee', $role, null, 'percentage', $date);
        if ($value !== null && trim($value) !== '') {
            return (float) $value;
        }

        return (float) config("commissions.fundings.credit_gc_process_fee.{$role}", 0.0025);
    }

    /**
     * Current per-GC exception rate as a decimal fraction, or null when she has
     * none. Used by the edit screens — the calculator goes through
     * getCreditGcProcessFeeRate() so it also gets the fallback chain.
     */
    public static function getCreditGcProcessFeeException(User $user, string $role = 'CreditTeamManager'): ?float
    {
        $value = self::getRate('credit_gc_process_fee', $role, null, 'percentage', null, $user->id);

        return ($value !== null && trim($value) !== '') ? (float) $value : null;
    }

    /**
     * Create/update/clear a GC's per-process fee exception, always through the
     * audit trail. $rate is a decimal fraction ("0.004"); null or "" clears the
     * exception without destroying the row — a hard delete would cascade the
     * audits away and silently drop the rate from past-month regenerations.
     *
     * Returns true when something actually changed.
     */
    public static function setCreditGcProcessFeeException(
        User $user,
        ?string $rate,
        int $changedBy,
        ?string $reason = null,
        string $role = 'CreditTeamManager'
    ): bool {
        $newValue = ($rate === null || trim($rate) === '') ? '' : trim($rate);

        $setting = self::firstOrNew([
            'category' => 'credit_gc_process_fee',
            'role' => $role,
            'user_id' => $user->id,
            'insurance_type_slug' => null,
            'setting_key' => 'percentage',
        ]);

        // Nothing to do when clearing an exception that never existed.
        if (!$setting->exists && $newValue === '') {
            return false;
        }

        // "" and not null as the old value of a brand-new row: getRate() ignores
        // a null old_value and falls back to the current value, which would leak
        // the exception into regenerations of months before it existed.
        $oldValue = $setting->exists ? $setting->setting_value : '';
        if ($oldValue === $newValue) {
            return false;
        }

        $setting->fill([
            'setting_value' => $newValue,
            'value_type' => 'decimal',
            'updated_by' => $changedBy,
        ])->save();

        CommissionSettingAudit::create([
            'commission_setting_id' => $setting->id,
            'old_value' => $oldValue,
            'new_value' => $newValue,
            'changed_by' => $changedBy,
            'change_reason' => $reason,
            'created_at' => now(),
        ]);

        return true;
    }
}

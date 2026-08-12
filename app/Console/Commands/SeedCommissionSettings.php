<?php

namespace App\Console\Commands;

use App\Models\CommissionSetting;
use Illuminate\Console\Command;

class SeedCommissionSettings extends Command
{
    protected $signature = 'seed:commission-settings {--force : Overwrite existing records}';

    protected $description = 'Seed commission_settings table from config/commissions.php';

    public function handle()
    {
        if ($this->option('force')) {
            // Wipes everything, per-user exception rows included.
            CommissionSetting::truncate();
            $this->info('Cleared existing commission settings.');
        }

        $created = 0;
        $skipped = 0;

        // 1. Insurance first-year commissions
        foreach (config('commissions.insurances.first_year_commissions', []) as $role => $rateGroups) {
            foreach ($rateGroups as $rateGroup) {
                foreach ($rateGroup['insurance_types_slugs'] as $slug) {
                    $created += $this->createSetting('first_year', $role, $slug, 'base_commission', $rateGroup['base_commission'], 'decimal', $skipped);
                    $created += $this->createSetting('first_year', $role, $slug, 'complementary_commission', $rateGroup['complementary_commission'], 'decimal', $skipped);
                }
            }
        }

        // 2. Insurance wallet commissions
        foreach (config('commissions.insurances.unlocked_wallet_commissions', []) as $role => $rateGroups) {
            foreach ($rateGroups as $rateGroup) {
                foreach ($rateGroup['insurance_types_slugs'] as $slug) {
                    $created += $this->createSetting('wallet', $role, $slug, 'base_commission', $rateGroup['base_commission'], 'decimal', $skipped);
                    $created += $this->createSetting('wallet', $role, $slug, 'complementary_commission', $rateGroup['complementary_commission'], 'decimal', $skipped);

                    // Extra rates (TeamDirector)
                    if (isset($rateGroup['extra_base_commission'])) {
                        $created += $this->createSetting('wallet_extra', $role, $slug, 'extra_base_commission', $rateGroup['extra_base_commission'], 'decimal', $skipped);
                        $created += $this->createSetting('wallet_extra', $role, $slug, 'extra_complementary_commission', $rateGroup['extra_complementary_commission'], 'decimal', $skipped);
                    }
                }
            }
        }

        // 3. Insurance global commissions
        foreach (config('commissions.insurances.global_commissions', []) as $role => $rateGroups) {
            foreach ($rateGroups as $rateGroup) {
                foreach ($rateGroup['insurance_types_slugs'] as $slug) {
                    $created += $this->createSetting('global', $role, $slug, 'base_commission', $rateGroup['base_commission'], 'decimal', $skipped);
                    $created += $this->createSetting('global', $role, $slug, 'complementary_commission', $rateGroup['complementary_commission'], 'decimal', $skipped);
                }
            }
        }

        // 4. Rappel tiers
        foreach (config('commissions.insurances.rappel', []) as $role => $rappelConfig) {
            $created += $this->createSetting('rappel', $role, null, 'tiers', json_encode($rappelConfig['values']), 'json', $skipped);
            $created += $this->createSetting('rappel', $role, null, 'insurance_types_slugs', json_encode($rappelConfig['insurance_types_slugs']), 'json', $skipped);
        }

        // 5. Royal (funding) config
        foreach (config('commissions.fundings.royal', []) as $role => $royalConfig) {
            $created += $this->createSetting('royal', $role, null, 'threshold', $royalConfig['threshold'], 'integer', $skipped);
            $created += $this->createSetting('royal', $role, null, 'percentage_below', $royalConfig['percentage_below'], 'decimal', $skipped);
            $created += $this->createSetting('royal', $role, null, 'percentage_qualified', $royalConfig['percentage_qualified'], 'decimal', $skipped);
            $created += $this->createSetting('royal', $role, null, 'tiers', json_encode($royalConfig['values']), 'json', $skipped);
        }

        // 6. Wallet unlock thresholds
        foreach (config('commissions.insurances.api_for_wallet_unlock', []) as $role => $threshold) {
            $created += $this->createSetting('wallet_unlock', $role, null, 'api_threshold', $threshold, 'integer', $skipped);
        }

        // 7. Funding global commissions
        foreach (config('commissions.fundings.global_commissions', []) as $role => $rate) {
            $created += $this->createSetting('funding_global', $role, null, 'commission_rate', $rate, 'decimal', $skipped);
        }

        // 7b. Credit-team override (Gestor(a) de Crédito) — DEPRECATED (LF-148),
        // kept only for historical regenerations of pre-LF-148 months.
        foreach (config('commissions.fundings.credit_team_override', []) as $role => $rate) {
            $created += $this->createSetting('credit_team_override', $role, null, 'percentage', $rate, 'decimal', $skipped);
        }

        // 7c. Gestor(a) de Crédito per-process fee (LF-148) — flat % of the
        // deed amount of every credit process assigned to the GC.
        foreach (config('commissions.fundings.credit_gc_process_fee', []) as $role => $rate) {
            $created += $this->createSetting('credit_gc_process_fee', $role, null, 'percentage', $rate, 'decimal', $skipped);
        }

        // 8. Retention fund percentage + accumulated cap
        $created += $this->createSetting('retention', null, null, 'percentage', config('commissions.retention_fund_percentage'), 'decimal', $skipped);
        $created += $this->createSetting('retention', null, null, 'accumulated_cap', config('commissions.retention_fund_cap'), 'decimal', $skipped);

        $this->info("Commission settings seeded: {$created} created, {$skipped} skipped (already existed).");

        return 0;
    }

    private function createSetting(?string $category, ?string $role, ?string $slug, string $key, $value, string $type, int &$skipped): int
    {
        // whereNull('user_id') so a per-user exception row never makes the
        // general setting look like it already exists.
        $exists = CommissionSetting::where('category', $category ?? '')
            ->where('setting_key', $key)
            ->whereNull('user_id')
            ->when($role, fn($q) => $q->where('role', $role), fn($q) => $q->whereNull('role'))
            ->when($slug, fn($q) => $q->where('insurance_type_slug', $slug), fn($q) => $q->whereNull('insurance_type_slug'))
            ->exists();

        if ($exists) {
            $skipped++;
            return 0;
        }

        CommissionSetting::create([
            'category' => $category,
            'role' => $role,
            'insurance_type_slug' => $slug,
            'setting_key' => $key,
            'setting_value' => (string) $value,
            'value_type' => $type,
        ]);

        return 1;
    }
}

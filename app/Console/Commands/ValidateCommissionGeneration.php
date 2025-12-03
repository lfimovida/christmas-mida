<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\Policy;
use App\Services\Commissions\ConsultantCommission;
use Illuminate\Console\Command;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class ValidateCommissionGeneration extends Command
{
    protected $signature = 'commission:validate {email} {policy_number} {month} {year}';
    protected $description = 'Validate commission generation for a specific user and policy';

    public function handle()
    {
        $email = $this->argument('email');
        $policyNumber = $this->argument('policy_number');
        $month = (int) $this->argument('month');
        $year = (int) $this->argument('year');

        $this->info("Validating commission generation for:");
        $this->info("  User: {$email}");
        $this->info("  Policy: {$policyNumber}");
        $this->info("  Month: {$month}/{$year}");
        $this->line("");

        // Find user
        $user = User::where('email', $email)->first();
        if (!$user) {
            $this->error("User not found: {$email}");
            return 1;
        }

        $this->info("✓ User found: {$user->name} (ID: {$user->id})");
        $this->info("  Role: " . $user->getRoleNames()->first());
        $this->info("  Unlock start date: " . ($user->unlock_start_date ?? 'NULL'));
        $this->line("");

        // Find policy
        $policy = Policy::where('number', $policyNumber)->first();
        if (!$policy) {
            $this->error("Policy not found: {$policyNumber}");
            $this->info("Searching for similar policies...");
            $similar = Policy::where('number', 'like', '%' . substr($policyNumber, -6) . '%')->get();
            if ($similar->count() > 0) {
                foreach ($similar as $p) {
                    $this->info("  Found: {$p->number} - User: " . ($p->user_id ?? 'NULL') . " - Start: {$p->start_date}");
                }
            }
            return 1;
        }

        $this->info("✓ Policy found: {$policy->number}");
        $this->info("  Start date: {$policy->start_date}");
        $this->info("  Cancel date: " . ($policy->cancel_date ?? 'NULL'));
        $this->info("  User ID: " . ($policy->user_id ?? 'NULL'));
        $this->info("  Insurance Type: " . ($policy->insuranceType->name ?? 'NULL'));
        $this->info("  Base API: {$policy->base_api}");
        $this->info("  Complementary API: {$policy->complementary_api}");
        $this->line("");

        // Check if policy belongs to user
        if ($policy->user_id != $user->id) {
            $this->warn("⚠ Policy belongs to different user (User ID: {$policy->user_id})");
            $policyUser = User::find($policy->user_id);
            if ($policyUser) {
                $this->warn("  Policy owner: {$policyUser->name} ({$policyUser->email})");
            }
            $this->line("");
        }

        // Check date filtering
        $targetDate = Carbon::createFromDate($year, $month, 1)->endOfMonth();
        $this->info("Target date (end of month): {$targetDate->format('Y-m-d')}");
        $this->line("");

        // Check visiblePolicies filter
        $this->info("Checking visiblePolicies filter:");
        $this->info("  Unlock start date: " . ($user->unlock_start_date ?? 'NULL'));
        $this->info("  Policy start date: {$policy->start_date}");
        
        if ($user->unlock_start_date) {
            $unlockDate = Carbon::parse($user->unlock_start_date);
            $policyStartDate = Carbon::parse($policy->start_date);
            if ($policyStartDate->lt($unlockDate)) {
                $this->error("  ✗ Policy start date is BEFORE unlock start date - will be filtered out!");
            } else {
                $this->info("  ✓ Policy start date is AFTER unlock start date");
            }
        }
        
        if ($policyStartDate->gt($targetDate)) {
            $this->error("  ✗ Policy start date is AFTER target date - will be filtered out!");
        } else {
            $this->info("  ✓ Policy start date is BEFORE target date");
        }
        $this->line("");

        // Check month/year match
        $this->info("Checking month/year match:");
        $this->info("  Policy year: " . Carbon::parse($policy->start_date)->year);
        $this->info("  Policy month: " . Carbon::parse($policy->start_date)->month);
        $this->info("  Target year: {$year}");
        $this->info("  Target month: {$month}");
        
        if (Carbon::parse($policy->start_date)->year != $year) {
            $this->error("  ✗ Year doesn't match!");
        } else {
            $this->info("  ✓ Year matches");
        }
        
        if (Carbon::parse($policy->start_date)->month != $month) {
            $this->error("  ✗ Month doesn't match!");
        } else {
            $this->info("  ✓ Month matches");
        }
        $this->line("");

        // Check cancellation status
        $this->info("Checking cancellation status:");
        if ($policy->cancel_date) {
            $cancelDate = Carbon::parse($policy->cancel_date);
            if ($cancelDate->lte($targetDate)) {
                $this->error("  ✗ Policy is cancelled and cancel_date is BEFORE or EQUAL to target date - will be filtered out!");
            } else {
                $this->info("  ✓ Policy is cancelled but cancel_date is AFTER target date - will be included");
            }
        } else {
            $this->info("  ✓ Policy is not cancelled");
        }
        $this->line("");

        // Test the actual query
        $this->info("Testing actual query used in commission calculation:");
        $visiblePoliciesQuery = $user->visiblePolicies($targetDate)
            ->whereYear('start_date', $targetDate->year)
            ->whereMonth('start_date', $targetDate->month)
            ->where(function ($query) use ($targetDate) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $targetDate);
            })
            ->with(['insuranceType', 'paymentSplitting']);

        $this->info("SQL Query: " . $visiblePoliciesQuery->toSql());
        $this->info("Bindings: " . json_encode($visiblePoliciesQuery->getBindings()));
        $this->line("");

        $policies = $visiblePoliciesQuery->get();
        $this->info("Found " . $policies->count() . " policies matching criteria:");
        
        if ($policies->isEmpty()) {
            $this->error("  ✗ No policies found - commissions will be zero!");
            
            // Debug: check individual filters
            $this->line("");
            $this->info("Debugging individual filters:");
            
            $allPolicies = $user->policies()->get();
            $this->info("  Total policies for user: " . $allPolicies->count());
            
            $visiblePolicies = $user->visiblePolicies($targetDate)->get();
            $this->info("  Visible policies (after unlock/date filter): " . $visiblePolicies->count());
            
            $monthPolicies = $user->policies()->whereYear('start_date', $year)->whereMonth('start_date', $month)->get();
            $this->info("  Policies matching month/year: " . $monthPolicies->count());
        } else {
            foreach ($policies as $p) {
                $this->info("  ✓ {$p->number} - Start: {$p->start_date} - API: €" . ($p->base_api + $p->complementary_api));
            }
        }
        $this->line("");

        // Try to calculate commission
        $this->info("Attempting commission calculation...");
        try {
            $commissionCalculator = new ConsultantCommission($user, $month, $year);
            $result = $commissionCalculator->calculateTotalToReceiveInMonth();
            
            $this->info("Commission calculation result:");
            $this->info("  Total API: €{$result[0]}");
            $this->info("  Total Commission: €{$result[1]}");
            $this->info("  Total Charged: €{$result[2]}");
        } catch (\Exception $e) {
            $this->error("Error calculating commission: " . $e->getMessage());
            $this->error($e->getTraceAsString());
        }

        return 0;
    }
}

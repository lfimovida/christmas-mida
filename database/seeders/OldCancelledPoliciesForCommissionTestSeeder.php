<?php

namespace Database\Seeders;

use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class OldCancelledPoliciesForCommissionTestSeeder extends Seeder
{
    /**
     * Run the database seeds.
     * 
     * This seeder creates old policies that were active for several months,
     * then cancels them to test cancelled commissions and cancelled rapel refunds.
     */
    public function run(): void
    {
        // Get users with Consultant or TeamDirector roles
        $users = User::whereHas('roles', function ($query) {
            $query->whereIn('name', ['Consultant', 'TeamDirector']);
        })->limit(10)->get();

        if ($users->isEmpty()) {
            $this->command->warn('No users found. Please create users first.');
            return;
        }

        // Get insurance types eligible for rapel (home-life and full-life)
        $rappelInsuranceTypes = InsuranceType::whereIn('slug', ['home-life', 'full-life'])->get();
        
        if ($rappelInsuranceTypes->isEmpty()) {
            $this->command->warn('No rapel-eligible insurance types found. Please seed insurance types first.');
            return;
        }

        // Get other insurance types for variety
        $otherInsuranceTypes = InsuranceType::whereNotIn('slug', ['home-life', 'full-life'])->get();

        // Get payment splittings
        $paymentSplittings = PaymentSplitting::all();
        if ($paymentSplittings->isEmpty()) {
            $this->command->warn('No payment splittings found. Please seed payment splittings first.');
            return;
        }

        // Get policy status
        $policyStatus = PolicyStatus::first();
        if (!$policyStatus) {
            $this->command->warn('No policy status found. Please seed policy statuses first.');
            return;
        }

        $this->command->info('Creating old policies that will be cancelled for commission testing...');

        // Target cancellation month - use last month so we can test commission calculation
        $cancelDate = Carbon::now()->subMonth()->endOfMonth();
        $cancelYear = $cancelDate->year;
        $cancelMonth = $cancelDate->month;

        $policyCount = 0;
        $paymentCount = 0;

        // Create policies with different scenarios:
        // 1. Policies eligible for rapel (home-life, full-life) with high API to trigger rapel
        // 2. Policies eligible for rapel with medium API
        // 3. Policies not eligible for rapel (for comparison)

        // Scenario 1: High API rapel-eligible policies (will trigger rapel bonuses)
        $this->command->info('Creating high API rapel-eligible policies...');
        for ($i = 0; $i < 5; $i++) {
            $user = $users->random();
            $insuranceType = $rappelInsuranceTypes->random();
            $paymentSplitting = $paymentSplittings->random();
            
            // Start date: 8-12 months before cancellation
            $startDate = $cancelDate->copy()->subMonths(rand(8, 12))->startOfMonth();
            
            // High API values to trigger rapel (€5,000 - €15,000 annual)
            $baseApi = rand(5000, 15000) * 10; // €50,000 - €150,000
            $complementaryApi = rand(0, 5000) * 10; // €0 - €50,000
            
            $policy = $this->createPolicyWithPayments(
                $user,
                $insuranceType,
                $paymentSplitting,
                $policyStatus,
                $startDate,
                $cancelDate,
                $baseApi,
                $complementaryApi,
                'RAPEL-HIGH'
            );
            
            $policyCount++;
            $paymentCount += $policy['payment_count'];
        }

        // Scenario 2: Medium API rapel-eligible policies
        $this->command->info('Creating medium API rapel-eligible policies...');
        for ($i = 0; $i < 4; $i++) {
            $user = $users->random();
            $insuranceType = $rappelInsuranceTypes->random();
            $paymentSplitting = $paymentSplittings->random();
            
            $startDate = $cancelDate->copy()->subMonths(rand(6, 10))->startOfMonth();
            
            // Medium API values (€2,000 - €5,000 annual)
            $baseApi = rand(2000, 5000) * 10; // €20,000 - €50,000
            $complementaryApi = rand(0, 2000) * 10; // €0 - €20,000
            
            $policy = $this->createPolicyWithPayments(
                $user,
                $insuranceType,
                $paymentSplitting,
                $policyStatus,
                $startDate,
                $cancelDate,
                $baseApi,
                $complementaryApi,
                'RAPEL-MED'
            );
            
            $policyCount++;
            $paymentCount += $policy['payment_count'];
        }

        // Scenario 3: Non-rapel policies (for comparison)
        if ($otherInsuranceTypes->isNotEmpty()) {
            $this->command->info('Creating non-rapel policies...');
            for ($i = 0; $i < 3; $i++) {
                $user = $users->random();
                $insuranceType = $otherInsuranceTypes->random();
                $paymentSplitting = $paymentSplittings->random();
                
                $startDate = $cancelDate->copy()->subMonths(rand(6, 9))->startOfMonth();
                
                $baseApi = rand(1000, 4000) * 10; // €10,000 - €40,000
                $complementaryApi = rand(0, 1000) * 10; // €0 - €10,000
                
                $policy = $this->createPolicyWithPayments(
                    $user,
                    $insuranceType,
                    $paymentSplitting,
                    $policyStatus,
                    $startDate,
                    $cancelDate,
                    $baseApi,
                    $complementaryApi,
                    'NON-RAPEL'
                );
                
                $policyCount++;
                $paymentCount += $policy['payment_count'];
            }
        }

        $this->command->info("Created {$policyCount} old policies cancelled in {$cancelMonth}/{$cancelYear} with {$paymentCount} payment records.");
        $this->command->info('These policies will generate cancelled commission refunds and cancelled rapel refunds when commissions are calculated.');
        $this->command->info("Run commission calculation for month {$cancelMonth}/{$cancelYear} to see the cancelled and cancelled rapel values.");
    }

    /**
     * Create a policy with historical payments and cancelled payments
     */
    private function createPolicyWithPayments(
        User $user,
        InsuranceType $insuranceType,
        PaymentSplitting $paymentSplitting,
        PolicyStatus $policyStatus,
        Carbon $startDate,
        Carbon $cancelDate,
        float $baseApi,
        float $complementaryApi,
        string $prefix
    ): array {
        // Get splitting factor for commission calculation
        $splittingFactor = $this->getSplittingFactor($paymentSplitting->name);
        
        // Calculate monthly premium and commission
        $monthlyPremium = ($baseApi + $complementaryApi) / $splittingFactor;
        
        // Commission rates (example: 12% base, 12% complementary for first year)
        $baseCommissionRate = 0.12;
        $complementaryCommissionRate = 0.12;
        $monthlyCommission = ($baseApi * $baseCommissionRate + $complementaryApi * $complementaryCommissionRate) / $splittingFactor;

        // Create policy
        $policy = Policy::create([
            'number' => $prefix . '-' . strtoupper(uniqid()),
            'user_id' => $user->id,
            'insurance_type_id' => $insuranceType->id,
            'policy_status_id' => $policyStatus->id,
            'payment_splitting_id' => $paymentSplitting->id,
            'start_date' => $startDate,
            'cancel_date' => $cancelDate,
            'taxpayer_number' => '999999' . rand(100, 999),
            'base_api' => $baseApi,
            'complementary_api' => $complementaryApi,
            'current_payment_status' => 'cancelled',
            'last_payment_update' => $cancelDate,
        ]);

        $paymentCount = 0;

        // Calculate how many months the policy was active before cancellation
        $monthsActive = $startDate->diffInMonths($cancelDate);
        
        // Create paid payments for most of the active period (leave 1-2 months for cancelled payments)
        $monthsPaid = max(3, $monthsActive - rand(1, 2)); // At least 3 months paid
        
        // Create paid payments (before cancellation)
        for ($month = 0; $month < $monthsPaid; $month++) {
            $paymentDate = $startDate->copy()->addMonths($month);
            
            // Only create if payment date is before cancellation
            if ($paymentDate->lte($cancelDate)) {
                PolicyPayment::create([
                    'policy_id' => $policy->id,
                    'receipt_number' => 'PAID-' . $policy->number . '-' . str_pad($month + 1, 3, '0', STR_PAD_LEFT),
                    'premium_total' => $monthlyPremium,
                    'premium_commercial' => $monthlyPremium,
                    'commission_amount' => $monthlyCommission,
                    'emission_date' => $paymentDate,
                    'period_from' => $paymentDate->copy()->startOfMonth(),
                    'period_to' => $paymentDate->copy()->endOfMonth(),
                    'due_date' => $paymentDate->copy()->addDays(15), // Due 15 days after period start
                    'payment_date' => $paymentDate->copy()->addDays(rand(10, 20)), // Paid within 10-20 days
                    'payment_status' => 'paid',
                    'policy_type' => $month === 0 ? 'NOVO/ 1º ANO' : 'CONTINUADO',
                ]);
                
                $paymentCount++;
            }
        }

        // Create cancelled payments in the cancellation month
        // The cancelled payment should have due_date in the cancellation month
        // This represents a payment that was issued but then cancelled
        $cancelledPaymentPeriod = $cancelDate->copy()->startOfMonth();
        
        // Check if we haven't already created a payment for this month
        $existingPayment = PolicyPayment::where('policy_id', $policy->id)
            ->whereYear('due_date', $cancelDate->year)
            ->whereMonth('due_date', $cancelDate->month)
            ->first();
        
        // Only create cancelled payment if:
        // 1. No payment already exists for this month
        // 2. The payment period is after the start date
        // 3. The payment period is on or before the cancellation date
        if (!$existingPayment && 
            $cancelledPaymentPeriod->gte($startDate) && 
            $cancelledPaymentPeriod->lte($cancelDate)) {
            
            // Due date should be in the cancellation month (typically 15 days after period start)
            $cancelledDueDate = $cancelledPaymentPeriod->copy()->addDays(15);
            // Ensure due date doesn't exceed cancellation date
            if ($cancelledDueDate->gt($cancelDate)) {
                $cancelledDueDate = $cancelDate->copy();
            }
            
            PolicyPayment::create([
                'policy_id' => $policy->id,
                'receipt_number' => 'CANC-' . $policy->number . '-' . str_pad($monthsPaid + 1, 3, '0', STR_PAD_LEFT),
                'premium_total' => $monthlyPremium,
                'premium_commercial' => $monthlyPremium,
                'commission_amount' => $monthlyCommission, // This will be used to calculate refund
                'emission_date' => $cancelledPaymentPeriod,
                'period_from' => $cancelledPaymentPeriod->copy()->startOfMonth(),
                'period_to' => $cancelledPaymentPeriod->copy()->endOfMonth(),
                'due_date' => $cancelledDueDate, // Due date in the cancellation month
                'payment_date' => null, // Not paid
                'payment_status' => 'cancelled',
                'policy_type' => 'CONTINUADO',
            ]);
            
            $paymentCount++;
        }

        $this->command->info("  Created policy {$policy->number} (started: {$startDate->format('Y-m')}, cancelled: {$cancelDate->format('Y-m')}, {$monthsPaid} paid payments, API: €" . number_format($baseApi + $complementaryApi, 2) . ")");

        return [
            'policy' => $policy,
            'payment_count' => $paymentCount
        ];
    }

    /**
     * Get splitting factor based on payment splitting name
     */
    private function getSplittingFactor(string $name): int
    {
        $factors = [
            'Mensal' => 12,
            'Trimestral' => 4,
            'Semestral' => 2,
            'Anual' => 1,
        ];

        return $factors[$name] ?? 12; // Default to monthly
    }
}


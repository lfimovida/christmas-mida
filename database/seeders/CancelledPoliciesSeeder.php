<?php

namespace Database\Seeders;

use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CancelledPoliciesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     * 
     * This seeder creates old cancelled policies with payment history
     * to generate commission refund values for testing.
     */
    public function run(): void
    {
        // Get some users to assign policies to
        $users = User::whereHas('roles', function ($query) {
            $query->whereIn('name', ['Consultant', 'TeamDirector']);
        })->limit(5)->get();

        if ($users->isEmpty()) {
            $this->command->warn('No users found. Please create users first.');
            return;
        }

        // Get insurance types
        $insuranceTypes = InsuranceType::all();
        if ($insuranceTypes->isEmpty()) {
            $this->command->warn('No insurance types found. Please seed insurance types first.');
            return;
        }

        // Get payment splittings
        $paymentSplittings = PaymentSplitting::all();
        if ($paymentSplittings->isEmpty()) {
            $this->command->warn('No payment splittings found. Please seed payment splittings first.');
            return;
        }

        $this->command->info('Creating cancelled policies with historical data...');

        // Create policies cancelled in different past months
        $cancellationMonths = [
            Carbon::now()->subMonths(2), // Cancelled 2 months ago
            Carbon::now()->subMonths(3), // Cancelled 3 months ago
            Carbon::now()->subMonths(4), // Cancelled 4 months ago
        ];

        $policyCount = 0;
        $paymentCount = 0;

        foreach ($cancellationMonths as $cancelDate) {
            // Create 2-3 policies per cancellation month
            $policiesPerMonth = rand(2, 3);
            
            for ($i = 0; $i < $policiesPerMonth; $i++) {
                $user = $users->random();
                $insuranceType = $insuranceTypes->random();
                $paymentSplitting = $paymentSplittings->random();
                
                // Start date: 6-12 months before cancellation
                $startDate = $cancelDate->copy()->subMonths(rand(6, 12))->startOfMonth();
                
                // Calculate months paid (some payments before cancellation)
                $monthsPaid = rand(3, 8); // Paid 3-8 months before cancellation
                
                // Base API values (annual)
                $baseApi = rand(500, 3000) * 10; // €5,000 - €30,000
                $complementaryApi = rand(0, 1000) * 10; // €0 - €10,000
                
                // Get a policy status (use first available)
                $policyStatus = \App\Models\PolicyStatus::first();
                if (!$policyStatus) {
                    $this->command->warn('No policy status found. Please seed policy statuses first.');
                    continue;
                }

                // Create policy
                $policy = Policy::create([
                    'number' => 'CANC-' . strtoupper(uniqid()),
                    'user_id' => $user->id,
                    'insurance_type_id' => $insuranceType->id,
                    'policy_status_id' => $policyStatus->id,
                    'payment_splitting_id' => $paymentSplitting->id,
                    'start_date' => $startDate,
                    'cancel_date' => $cancelDate->copy()->endOfMonth(),
                    'taxpayer_number' => '999999' . rand(100, 999),
                    'base_api' => $baseApi,
                    'complementary_api' => $complementaryApi,
                    'current_payment_status' => 'cancelled',
                    'last_payment_update' => $cancelDate,
                ]);

                $policyCount++;

                // Get splitting factor for commission calculation
                $splittingFactor = $this->getSplittingFactor($paymentSplitting->name);
                
                // Calculate monthly premium and commission
                $monthlyPremium = ($baseApi + $complementaryApi) / $splittingFactor;
                
                // Commission rates (example: 10% base, 5% complementary)
                $baseCommissionRate = 0.10;
                $complementaryCommissionRate = 0.05;
                $monthlyCommission = ($baseApi * $baseCommissionRate + $complementaryApi * $complementaryCommissionRate) / $splittingFactor;

                // Create paid payments (before cancellation)
                for ($month = 0; $month < $monthsPaid; $month++) {
                    $paymentDate = $startDate->copy()->addMonths($month);
                    
                    PolicyPayment::create([
                        'policy_id' => $policy->id,
                        'receipt_number' => 'REC-' . $policy->number . '-' . str_pad($month + 1, 3, '0', STR_PAD_LEFT),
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

                // Create cancelled payments (in the cancellation month and future months that were already issued)
                // Create 1-2 cancelled payments
                $cancelledPaymentsCount = rand(1, 2);
                
                for ($month = 0; $month < $cancelledPaymentsCount; $month++) {
                    $paymentDate = $startDate->copy()->addMonths($monthsPaid + $month);
                    
                    // Only create if payment date is before or equal to cancel date
                    if ($paymentDate->lte($cancelDate)) {
                        PolicyPayment::create([
                            'policy_id' => $policy->id,
                            'receipt_number' => 'CANC-' . $policy->number . '-' . str_pad($monthsPaid + $month + 1, 3, '0', STR_PAD_LEFT),
                            'premium_total' => $monthlyPremium,
                            'premium_commercial' => $monthlyPremium,
                            'commission_amount' => $monthlyCommission, // This will be used to calculate refund
                            'emission_date' => $paymentDate,
                            'period_from' => $paymentDate->copy()->startOfMonth(),
                            'period_to' => $paymentDate->copy()->endOfMonth(),
                            'due_date' => $paymentDate->copy()->addDays(15),
                            'payment_date' => null, // Not paid
                            'payment_status' => 'cancelled',
                            'policy_type' => 'CONTINUADO',
                        ]);
                        
                        $paymentCount++;
                    }
                }

                $this->command->info("Created policy {$policy->number} cancelled on {$cancelDate->format('Y-m')} with {$monthsPaid} paid months");
            }
        }

        $this->command->info("Created {$policyCount} cancelled policies with {$paymentCount} payment records.");
        $this->command->info('These policies will generate commission refund values when commissions are calculated.');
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


<?php

namespace Database\Seeders;

use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\Concerns\GuardsUserSeeding;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class TestDataSeeder2025 extends Seeder
{
    use GuardsUserSeeding;

    /**
     * Run the database seeds.
     * Adds test data around 28/11/2025 for testing dashboards
     */
    public function run(): void
    {
        // LF-100657 (auditoria #9): recusa produção; as contas de teste usam
        // SEED_USER_PASSWORD ou uma password aleatória, nunca uma do repositório,
        // e não trazem nomes nem emails de pessoas.
        $this->assertSafeToSeedUsers();
        $password = $this->seedUserPassword();

        // Get required models
        $insuranceType = InsuranceType::first();
        $activeStatus = PolicyStatus::where('slug', 'active')->first();
        $cancelledStatus = PolicyStatus::where('slug', 'cancelled')->first();
        $insuranceSector = BusinessSector::where('slug', 'insurances')->first();
        $fundingSector = BusinessSector::where('slug', 'fundings')->first();
        
        // Get proposal statuses
        $approvedStatus = ProposalStatus::where('slug', 'insurance-approved')->first();
        $pendingStatus = ProposalStatus::where('business_sector_id', $insuranceSector->id)
            ->where('slug', 'like', 'insurance-pending%')
            ->first();
        $refusedStatus = ProposalStatus::where('slug', 'insurance-refused')->first();
        $fundingDeededStatus = ProposalStatus::where('slug', 'funding-deeded')->first();
        $fundingPendingStatus = ProposalStatus::where('business_sector_id', $fundingSector->id)
            ->where('slug', 'like', 'funding-pending%')
            ->first();

        // Get or create test users
        $user1 = User::firstOrCreate(
            ['email' => 'seed+teste2025-1@invalid.example'],
            [
                'name' => 'Seed Teste 2025 1',
                'password' => $password, // hashed cast handles hashing
                'register_date' => Carbon::parse('2024-01-01'),
            ]
        );

        // Create additional test users for rankings
        $user2 = User::firstOrCreate(
            ['email' => 'seed+teste2025-2@invalid.example'],
            [
                'name' => 'Seed Teste 2025 2',
                'password' => $password, // hashed cast handles hashing
                'register_date' => Carbon::parse('2024-01-01'),
            ]
        );

        $user3 = User::firstOrCreate(
            ['email' => 'seed+teste2025-3@invalid.example'],
            [
                'name' => 'Seed Teste 2025 3',
                'password' => $password, // hashed cast handles hashing
                'register_date' => Carbon::parse('2024-01-01'),
            ]
        );

        $user4 = User::firstOrCreate(
            ['email' => 'seed+teste2025-4@invalid.example'],
            [
                'name' => 'Seed Teste 2025 4',
                'password' => $password, // hashed cast handles hashing
                'register_date' => Carbon::parse('2024-01-01'),
            ]
        );

        // Current date: 28/11/2025
        $baseDate = Carbon::parse('2025-11-28');
        
        // Policies for the first test user (User 1) - October, November, December 2025
        $policiesUser1 = [
            // October 2025
            ['number' => 'T2025-1001', 'start_date' => $baseDate->copy()->subMonth()->startOfMonth()->addDays(5), 'base_api' => 1500, 'complementary_api' => 500, 'policy_status_id' => $activeStatus->id],
            ['number' => 'T2025-1002', 'start_date' => $baseDate->copy()->subMonth()->startOfMonth()->addDays(15), 'base_api' => 2000, 'complementary_api' => 1000, 'policy_status_id' => $activeStatus->id],
            ['number' => 'T2025-1003', 'start_date' => $baseDate->copy()->subMonth()->startOfMonth()->addDays(25), 'base_api' => 1200, 'complementary_api' => 300, 'policy_status_id' => $activeStatus->id],
            
            // November 2025
            ['number' => 'T2025-1101', 'start_date' => $baseDate->copy()->startOfMonth()->addDays(3), 'base_api' => 1800, 'complementary_api' => 700, 'policy_status_id' => $activeStatus->id],
            ['number' => 'T2025-1102', 'start_date' => $baseDate->copy()->startOfMonth()->addDays(10), 'base_api' => 2500, 'complementary_api' => 1500, 'policy_status_id' => $activeStatus->id],
            ['number' => 'T2025-1103', 'start_date' => $baseDate->copy()->startOfMonth()->addDays(20), 'base_api' => 3000, 'complementary_api' => 0, 'policy_status_id' => $activeStatus->id],
            ['number' => 'T2025-1104', 'start_date' => $baseDate->copy()->subDays(2), 'base_api' => 2200, 'complementary_api' => 800, 'policy_status_id' => $activeStatus->id],
            
            // Some cancelled policies
            ['number' => 'T2025-1004', 'start_date' => $baseDate->copy()->subMonth()->startOfMonth()->addDays(10), 'base_api' => 1000, 'complementary_api' => 500, 'policy_status_id' => $cancelledStatus->id, 'cancel_date' => $baseDate->copy()->subDays(10)],
            ['number' => 'T2025-1105', 'start_date' => $baseDate->copy()->startOfMonth()->addDays(5), 'base_api' => 1500, 'complementary_api' => 0, 'policy_status_id' => $cancelledStatus->id, 'cancel_date' => $baseDate->copy()->subDays(5)],
        ];

        // Policies for User 2 (João Silva) - Higher API values for top ranking
        $policiesUser2 = [
            ['number' => 'T2025-2001', 'start_date' => $baseDate->copy()->subMonth()->startOfMonth()->addDays(8), 'base_api' => 5000, 'complementary_api' => 2000, 'policy_status_id' => $activeStatus->id],
            ['number' => 'T2025-2002', 'start_date' => $baseDate->copy()->startOfMonth()->addDays(5), 'base_api' => 4500, 'complementary_api' => 1500, 'policy_status_id' => $activeStatus->id],
            ['number' => 'T2025-2003', 'start_date' => $baseDate->copy()->startOfMonth()->addDays(15), 'base_api' => 6000, 'complementary_api' => 3000, 'policy_status_id' => $activeStatus->id],
        ];

        // Policies for User 3 (Maria Santos) - Medium API values
        $policiesUser3 = [
            ['number' => 'T2025-3001', 'start_date' => $baseDate->copy()->subMonth()->startOfMonth()->addDays(12), 'base_api' => 3500, 'complementary_api' => 1000, 'policy_status_id' => $activeStatus->id],
            ['number' => 'T2025-3002', 'start_date' => $baseDate->copy()->startOfMonth()->addDays(7), 'base_api' => 4000, 'complementary_api' => 2000, 'policy_status_id' => $activeStatus->id],
            ['number' => 'T2025-3003', 'start_date' => $baseDate->copy()->startOfMonth()->addDays(18), 'base_api' => 3200, 'complementary_api' => 800, 'policy_status_id' => $activeStatus->id],
        ];

        // Policies for User 4 (Pedro Costa) - Lower API values
        $policiesUser4 = [
            ['number' => 'T2025-4001', 'start_date' => $baseDate->copy()->subMonth()->startOfMonth()->addDays(20), 'base_api' => 2000, 'complementary_api' => 500, 'policy_status_id' => $activeStatus->id],
            ['number' => 'T2025-4002', 'start_date' => $baseDate->copy()->startOfMonth()->addDays(12), 'base_api' => 1800, 'complementary_api' => 400, 'policy_status_id' => $activeStatus->id],
        ];

        // Create policies
        foreach ($policiesUser1 as $policy) {
            Policy::firstOrCreate(
                [
                    'number' => ($insuranceType ? $insuranceType->rv_code . "/" : "") . $policy['number'],
                ],
                array_merge($policy, [
                    'taxpayer_number' => rand(100000000, 999999999),
                    'payment_splitting_id' => 1,
                    'user_id' => $user1->id,
                    'insurance_type_id' => $insuranceType->id ?? 2,
                    'cancel_date' => $policy['cancel_date'] ?? null,
                ])
            );
        }

        foreach ($policiesUser2 as $policy) {
            Policy::firstOrCreate(
                [
                    'number' => ($insuranceType ? $insuranceType->rv_code . "/" : "") . $policy['number'],
                ],
                array_merge($policy, [
                    'taxpayer_number' => rand(100000000, 999999999),
                    'payment_splitting_id' => 1,
                    'user_id' => $user2->id,
                    'insurance_type_id' => $insuranceType->id ?? 2,
                ])
            );
        }

        foreach ($policiesUser3 as $policy) {
            Policy::firstOrCreate(
                [
                    'number' => ($insuranceType ? $insuranceType->rv_code . "/" : "") . $policy['number'],
                ],
                array_merge($policy, [
                    'taxpayer_number' => rand(100000000, 999999999),
                    'payment_splitting_id' => 1,
                    'user_id' => $user3->id,
                    'insurance_type_id' => $insuranceType->id ?? 2,
                ])
            );
        }

        foreach ($policiesUser4 as $policy) {
            Policy::firstOrCreate(
                [
                    'number' => ($insuranceType ? $insuranceType->rv_code . "/" : "") . $policy['number'],
                ],
                array_merge($policy, [
                    'taxpayer_number' => rand(100000000, 999999999),
                    'payment_splitting_id' => 1,
                    'user_id' => $user4->id,
                    'insurance_type_id' => $insuranceType->id ?? 2,
                ])
            );
        }

        // Fundings for the first test user
        $fundingsUser1 = [
            ['number' => 'LFS.2025.10.001', 'deed_date' => $baseDate->copy()->subMonth()->startOfMonth()->addDays(10), 'deed_amount' => 50000],
            ['number' => 'LFS.2025.11.001', 'deed_date' => $baseDate->copy()->startOfMonth()->addDays(5), 'deed_amount' => 75000],
            ['number' => 'LFS.2025.11.002', 'deed_date' => $baseDate->copy()->startOfMonth()->addDays(15), 'deed_amount' => 100000],
        ];

        // Fundings for User 2 (highest)
        $fundingsUser2 = [
            ['number' => 'LFS.2025.10.002', 'deed_date' => $baseDate->copy()->subMonth()->startOfMonth()->addDays(15), 'deed_amount' => 200000],
            ['number' => 'LFS.2025.11.003', 'deed_date' => $baseDate->copy()->startOfMonth()->addDays(8), 'deed_amount' => 250000],
        ];

        // Fundings for User 3 (medium)
        $fundingsUser3 = [
            ['number' => 'LFS.2025.11.004', 'deed_date' => $baseDate->copy()->startOfMonth()->addDays(12), 'deed_amount' => 150000],
        ];

        // Create fundings
        foreach ($fundingsUser1 as $funding) {
            Funding::firstOrCreate(
                ['number' => $funding['number']],
                array_merge($funding, [
                    'user_id' => $user1->id,
                    'created_at' => $funding['deed_date'],
                ])
            );
        }

        foreach ($fundingsUser2 as $funding) {
            Funding::firstOrCreate(
                ['number' => $funding['number']],
                array_merge($funding, [
                    'user_id' => $user2->id,
                    'created_at' => $funding['deed_date'],
                ])
            );
        }

        foreach ($fundingsUser3 as $funding) {
            Funding::firstOrCreate(
                ['number' => $funding['number']],
                array_merge($funding, [
                    'user_id' => $user3->id,
                    'created_at' => $funding['deed_date'],
                ])
            );
        }

        // Proposals for the first test user
        if ($insuranceSector && $approvedStatus && $pendingStatus && $refusedStatus) {
            $proposalsUser1 = [
                // Insurance proposals
                ['created_at' => $baseDate->copy()->subMonth()->startOfMonth()->addDays(5), 'proposal_status_id' => $approvedStatus->id, 'business_sector_id' => $insuranceSector->id],
                ['created_at' => $baseDate->copy()->subMonth()->startOfMonth()->addDays(18), 'proposal_status_id' => $pendingStatus->id, 'business_sector_id' => $insuranceSector->id],
                ['created_at' => $baseDate->copy()->startOfMonth()->addDays(3), 'proposal_status_id' => $approvedStatus->id, 'business_sector_id' => $insuranceSector->id],
                ['created_at' => $baseDate->copy()->startOfMonth()->addDays(10), 'proposal_status_id' => $refusedStatus->id, 'business_sector_id' => $insuranceSector->id],
                ['created_at' => $baseDate->copy()->startOfMonth()->addDays(20), 'proposal_status_id' => $pendingStatus->id, 'business_sector_id' => $insuranceSector->id],
                ['created_at' => $baseDate->copy()->subDays(1), 'proposal_status_id' => $pendingStatus->id, 'business_sector_id' => $insuranceSector->id],
            ];

            foreach ($proposalsUser1 as $proposal) {
                Proposal::firstOrCreate(
                    [
                        'creator_id' => $user1->id,
                        'created_at' => $proposal['created_at'],
                    ],
                    array_merge($proposal, [
                        'business_sector_id' => $proposal['business_sector_id'],
                        'proposal_status_id' => $proposal['proposal_status_id'],
                        'creator_id' => $user1->id,
                    ])
                );
            }
        }

        // Funding proposals
        if ($fundingSector && $fundingDeededStatus && $fundingPendingStatus) {
            $fundingProposalsUser1 = [
                ['created_at' => $baseDate->copy()->subMonth()->startOfMonth()->addDays(12), 'proposal_status_id' => $fundingDeededStatus->id, 'business_sector_id' => $fundingSector->id],
                ['created_at' => $baseDate->copy()->startOfMonth()->addDays(7), 'proposal_status_id' => $fundingPendingStatus->id, 'business_sector_id' => $fundingSector->id],
                ['created_at' => $baseDate->copy()->startOfMonth()->addDays(18), 'proposal_status_id' => $fundingDeededStatus->id, 'business_sector_id' => $fundingSector->id],
                ['created_at' => $baseDate->copy()->subDays(3), 'proposal_status_id' => $fundingPendingStatus->id, 'business_sector_id' => $fundingSector->id],
            ];

            foreach ($fundingProposalsUser1 as $proposal) {
                Proposal::firstOrCreate(
                    [
                        'creator_id' => $user1->id,
                        'created_at' => $proposal['created_at'],
                    ],
                    array_merge($proposal, [
                        'business_sector_id' => $proposal['business_sector_id'],
                        'proposal_status_id' => $proposal['proposal_status_id'],
                        'creator_id' => $user1->id,
                    ])
                );
            }
        }

        $this->command->info('Test data for 2025 created successfully!');
        $this->command->info('Users: the four seed+teste2025-N@invalid.example accounts');
    }
}


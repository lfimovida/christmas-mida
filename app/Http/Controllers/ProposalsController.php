<?php

namespace App\Http\Controllers;

use App\Models\Bank;
use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\Role;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;


class ProposalsController extends Controller
{
    public function reviewProposals(Request $request): Response
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        
        $businessSector = null;
        $statuses = [];
        $proposals = collect();
        $policies = collect();
        $users = collect();
        
        // Determine business sector and access level
        // Note: Fundings are now handled in Process Management / Gestao de Credito
        // This page only handles insurances
        if (in_array($user_role, ['CEO', 'Coordinator'])) {
            // CEO and Coordinator can see everyone - get all users who have created insurance proposals
            $businessSector = BusinessSector::where('slug', 'insurances')->first();
            $statuses = ProposalStatus::insuranceStatuses();
            // Get all distinct users who have created insurance proposals
            $creatorIds = Proposal::where('business_sector_id', $businessSector->id)
                ->whereNotNull('creator_id')
                ->distinct()
                ->pluck('creator_id')
                ->toArray();
            $users = \App\Models\User::whereIn('id', $creatorIds)->get(['id', 'name'])->sortBy('name')->values();
            
        } else if ($user_role == 'AdministrativeCoordinator') {
            $businessSector = BusinessSector::where('slug', 'insurances')->first();
            $statuses = ProposalStatus::insuranceStatuses();
            $users = \App\Models\User::role('Consultant')->get(['id', 'name']);
            
        } else if (in_array($user_role, ['TeamDirector', 'JuniorDistrictDirector'])) {
            // DE and DDJ see their own + team's proposals
            $businessSector = BusinessSector::where('slug', 'insurances')->first();
            $statuses = ProposalStatus::insuranceStatuses();
            // Get team members for dropdown - include themselves
            $teamMembers = $user->getTeamMembers();
            $teamMemberIds = $teamMembers->pluck('id')->toArray();
            $teamMemberIds[] = $user->id; // Include themselves
            $users = \App\Models\User::whereIn('id', $teamMemberIds)->get(['id', 'name']);
            
        } else if ($user_role == 'Consultant') {
            // Consultants only see their own proposals/policies
            $businessSector = BusinessSector::where('slug', 'insurances')->first();
            $statuses = ProposalStatus::insuranceStatuses();
            
        } else {
            abort(404);
        }
        
        // Build proposals query
        $proposalsQuery = Proposal::query()
            ->with(['status', 'creator', 'businessSector'])
            ->byBusinessSectorSlug($businessSector->slug);
        
        // Apply user filter
        if (in_array($user_role, ['CEO', 'Coordinator'])) {
            // CEO and Coordinator can filter by everyone
            if ($request->has('user_id') && $request->user_id) {
                $proposalsQuery->where('creator_id', $request->user_id);
            }
        } else if ($user_role == 'AdministrativeCoordinator') {
            if ($request->has('user_id') && $request->user_id) {
                $proposalsQuery->where('creator_id', $request->user_id);
            }
        } else if (in_array($user_role, ['TeamDirector', 'JuniorDistrictDirector'])) {
            // DE and DDJ see their own + team's proposals
            $teamMembers = $user->getTeamMembers();
            $teamMemberIds = $teamMembers->pluck('id')->toArray();
            $teamMemberIds[] = $user->id; // Include themselves
            
            if ($request->has('user_id') && $request->user_id) {
                // Verify the selected user is in their team
                if (in_array($request->user_id, $teamMemberIds)) {
                    $proposalsQuery->where('creator_id', $request->user_id);
                } else {
                    // If invalid user selected, show all team members' proposals
                    $proposalsQuery->whereIn('creator_id', $teamMemberIds);
                }
            } else {
                // Show all team members' proposals by default
                $proposalsQuery->whereIn('creator_id', $teamMemberIds);
            }
        } else if ($user_role == 'Consultant') {
            // Consultants only see their own proposals
            $proposalsQuery->where('creator_id', $user->id);
        }
        
        // Filter by status
        if ($request->has('status_id') && $request->status_id) {
            $proposalsQuery->where('proposal_status_id', $request->status_id);
        }
        
        // Filter by date range - default to last 30 days if not provided
        $startDate = $request->start_date ?? now()->subDays(30)->format('Y-m-d');
        $endDate = $request->end_date ?? now()->format('Y-m-d');
        
        $proposalsQuery->whereDate('created_at', '>=', $startDate);
        $proposalsQuery->whereDate('created_at', '<=', $endDate);
        
        $proposals = $proposalsQuery->orderBy('created_at', 'desc')->get();
        
        // Get proposal IDs to fetch related policies
        $proposalIds = $proposals->pluck('id')->toArray();
        
        // Build policies query (consolidated view)
        $policiesQuery = Policy::query()
            ->with(['policyStatus', 'user', 'proposal', 'insuranceType'])
            ->whereHas('insuranceType', function($q) use ($businessSector) {
                // Only insurance policies (not funding policies)
                $q->where('business_sector_id', $businessSector->id);
            });
        
        // Apply user filter for policies
        if (in_array($user_role, ['CEO', 'Coordinator'])) {
            // CEO and Coordinator can filter by everyone
            if ($request->has('user_id') && $request->user_id) {
                $policiesQuery->where('user_id', $request->user_id);
            }
        } else if ($user_role == 'AdministrativeCoordinator') {
            if ($request->has('user_id') && $request->user_id) {
                $policiesQuery->where('user_id', $request->user_id);
            }
        } else if (in_array($user_role, ['TeamDirector', 'JuniorDistrictDirector'])) {
            // DE and DDJ see their own + team's policies
            $teamMembers = $user->getTeamMembers();
            $teamMemberIds = $teamMembers->pluck('id')->toArray();
            $teamMemberIds[] = $user->id; // Include themselves
            
            if ($request->has('user_id') && $request->user_id) {
                // Verify the selected user is in their team
                if (in_array($request->user_id, $teamMemberIds)) {
                    $policiesQuery->where('user_id', $request->user_id);
                } else {
                    // If invalid user selected, show all team members' policies
                    $policiesQuery->whereIn('user_id', $teamMemberIds);
                }
            } else {
                // Show all team members' policies by default
                $policiesQuery->whereIn('user_id', $teamMemberIds);
            }
        } else if ($user_role == 'Consultant') {
            // Consultants only see their own policies
            $policiesQuery->where('user_id', $user->id);
        }
        
        // Use the same date range for policies
        $policiesQuery->whereDate('start_date', '>=', $startDate);
        $policiesQuery->whereDate('start_date', '<=', $endDate);
        
        // Filter policies by status (map proposal status to policy status if needed)
        if ($request->has('policy_status_id') && $request->policy_status_id) {
            $policiesQuery->where('policy_status_id', $request->policy_status_id);
        }
        
        $policies = $policiesQuery->orderBy('start_date', 'desc')->get();
        
        // Get proposal IDs that have policies - these proposals should not be shown
        $proposalIdsWithPolicies = $policies->pluck('proposal_id')->filter()->toArray();
        
        // Filter out proposals that already have a policy - only show the policy, not the proposal
        $proposals = $proposals->reject(function($proposal) use ($proposalIdsWithPolicies) {
            return in_array($proposal->id, $proposalIdsWithPolicies);
        })->values()->toArray();

        return Inertia::render('Proposal/ReviewProposals', [
            'proposals' => $proposals,
            'policies' => $policies,
            'businessSector' => $businessSector,
            'statuses' => $statuses,
            'users' => $users,
            'policyStatuses' => PolicyStatus::all(),
            'selectedStatusId' => $request->status_id,
            'selectedUserId' => $request->user_id,
            'selectedPolicyStatusId' => $request->policy_status_id,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'userRole' => $user_role,
        ]);
    }

    public function reviewInsuranceProposal($id): Response|RedirectResponse
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        
        // Allow CEO, Coordinator, AdministrativeCoordinator, Consultant (for their own proposals), and DE/DDJ (for their team's proposals)
        if (!in_array($user_role, ['CEO', 'Coordinator', 'AdministrativeCoordinator', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector'])) {
            abort(404);
        }

        $proposal = Proposal::with([
            'businessSector',
            'status',
            'creator',
        ])->findOrFail($id);

        // Validate that the proposal is actually an insurance proposal
        if ($proposal->business_sector_id != 1) {
            // If it's a funding proposal, redirect to the correct route
            if ($proposal->business_sector_id == 2) {
                return redirect()->route('proposal.review-funding-specific', ['id' => $id]);
            }
            abort(404);
        }

        // CEO and Coordinator can view all proposals (no restrictions)
        // Consultant can only view their own proposals
        if ($user_role == 'Consultant' && $proposal->creator_id != $user->id) {
            abort(403, 'You can only view your own proposals');
        }
        
        // DE and DDJ can view their own and team's proposals
        if (in_array($user_role, ['TeamDirector', 'JuniorDistrictDirector'])) {
            $teamMembers = $user->getTeamMembers();
            $teamMemberIds = $teamMembers->pluck('id')->toArray();
            $teamMemberIds[] = $user->id; // Include themselves
            
            if (!in_array($proposal->creator_id, $teamMemberIds)) {
                abort(403, 'You can only view proposals from your team');
            }
        }

        // Allow viewing proposals in any status - removed restriction to enable viewing all proposals
        // Security is maintained through role-based access control above

        $proposal->loadProposalDetails();
        
        // Ensure proposal details exist
        if (!$proposal->proposalDetails) {
            abort(404, 'Insurance proposal details not found');
        }

        // Load policy if it exists
        $policy = Policy::with(['policyStatus', 'insuranceType'])
            ->where('proposal_id', $proposal->id)
            ->first();

        $statuses =  ProposalStatus::insuranceStatuses();
        $proposal->proposalDetails->loadInsuranceDetails();


        $proposal['supervisor'] = $proposal->creator->supervisor;
        if ($proposal['supervisor']) {
            $proposal['supervisor']['role'] = Role::where("name", $proposal->creator->supervisor->getRoleNames()->first())->first()->display_name;
        }
        
        // Anonymize data for Coordinator - only policyholder (tomador)
        $isCoordinator = in_array($user_role, ['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator']);
        if ($isCoordinator) {
            // Anonymize policyholder name only
            if ($proposal->proposalDetails && $proposal->proposalDetails->policyHolder) {
                $firstName = explode(' ', $proposal->proposalDetails->policyHolder->name)[0];
                $proposal->proposalDetails->policyHolder->anonymized_name = $firstName . ' (Anónimo)';
            }
        }

        $proposalStatusHistories = $proposal->proposalStatusHistory()
            ->with([
                'status',
                'user.roles',
            ])
            ->orderBy('created_at', 'desc')
            ->get();

        // Load CC documents
        $ccDocuments = [];
        $insuranceProposal = $proposal->proposalDetails;
        
        // Ensure policyholder relationship is loaded
        if ($insuranceProposal) {
            $insuranceProposal->load('policyHolder');
        }
        
        // Policyholder CC documents
        if ($insuranceProposal && $insuranceProposal->policyHolder) {
            $policyholderId = $insuranceProposal->policyHolder->id;
            $policyholderCCs = \App\Models\Document::where('proposal_id', $proposal->id)
                ->where('policyholder_id', $policyholderId)
                ->where('document_type', 'cc')
                ->where('is_sensitive', true)
                ->get()
                ->map(function ($doc) {
                    return [
                        'id' => $doc->id,
                        'name' => $doc->name,
                        'size' => $doc->size,
                        'cc_side' => $doc->cc_side,
                        'view_url' => route('documents.cc.view', $doc->id),
                        'download_url' => route('documents.cc.download', $doc->id),
                    ];
                });
            
            if ($policyholderCCs->isNotEmpty()) {
                $ccDocuments[] = [
                    'titular_name' => $insuranceProposal->policyHolder->name,
                    'titular_type' => 'policyholder',
                    'documents' => $policyholderCCs,
                ];
            }
        }
        
        // Insured people CC documents
        if ($insuranceProposal) {
            $insuranceProposal->load('insuredPeople');
            if ($insuranceProposal->insuredPeople) {
                foreach ($insuranceProposal->insuredPeople as $insuredPerson) {
                    $insuredCCs = \App\Models\Document::where('proposal_id', $proposal->id)
                        ->where('insured_person_id', $insuredPerson->id)
                        ->where('document_type', 'cc')
                        ->where('is_sensitive', true)
                        ->get()
                        ->map(function ($doc) {
                            return [
                                'id' => $doc->id,
                                'name' => $doc->name,
                                'size' => $doc->size,
                                'cc_side' => $doc->cc_side,
                                'view_url' => route('documents.cc.view', $doc->id),
                                'download_url' => route('documents.cc.download', $doc->id),
                            ];
                        });
                    
                    if ($insuredCCs->isNotEmpty()) {
                        $ccDocuments[] = [
                            'titular_id' => $insuredPerson->id,
                            'titular_name' => $insuredPerson->name,
                            'titular_type' => 'insured_person',
                            'documents' => $insuredCCs,
                        ];
                    }
                }
            }
        }

        // Prepare titulars data for CC upload (if user can edit)
        $canEditCC = ($user_role == 'AdministrativeCoordinator' || $proposal->creator_id == $user->id) && !$policy;
        $titularsForCC = [];
        
        if ($canEditCC && $insuranceProposal) {
            // Check if policyholder is also the first insured person
            // We do this by checking if the policyholder's taxpayer_number matches the first insured person's taxpayer_number
            $policyholderTaxpayerNumber = null;
            $firstInsuredPersonTaxpayerNumber = null;
            
            if ($insuranceProposal->policyHolder) {
                $policyholderTaxpayerNumber = $insuranceProposal->policyHolder->taxpayer_number;
            }
            
            if ($insuranceProposal->insuredPeople && $insuranceProposal->insuredPeople->count() > 0) {
                $firstInsuredPersonTaxpayerNumber = $insuranceProposal->insuredPeople->first()->taxpayer_number;
            }
            
            $isPolicyholderFirstInsured = ($policyholderTaxpayerNumber && $firstInsuredPersonTaxpayerNumber && 
                                          $policyholderTaxpayerNumber === $firstInsuredPersonTaxpayerNumber);
            
            // Policyholder
            if ($insuranceProposal->policyHolder) {
                $policyholderCCs = \App\Models\Document::where('proposal_id', $proposal->id)
                    ->where('policyholder_id', $insuranceProposal->policyHolder->id)
                    ->where('document_type', 'cc')
                    ->where('is_sensitive', true)
                    ->get();
                
                $frontDoc = $policyholderCCs->where('cc_side', 'front')->first();
                $backDoc = $policyholderCCs->where('cc_side', 'back')->first();
                
                $titularsForCC[] = [
                    'id' => $insuranceProposal->policyHolder->id,
                    'name' => $insuranceProposal->policyHolder->name,
                    'type' => 'policyholder',
                    'front' => $frontDoc ? [
                        'id' => $frontDoc->id,
                        'name' => $frontDoc->name,
                        'size' => $frontDoc->size,
                        'view_url' => route('documents.cc.view', $frontDoc->id),
                        'download_url' => route('documents.cc.download', $frontDoc->id),
                    ] : null,
                    'back' => $backDoc ? [
                        'id' => $backDoc->id,
                        'name' => $backDoc->name,
                        'size' => $backDoc->size,
                        'view_url' => route('documents.cc.view', $backDoc->id),
                        'download_url' => route('documents.cc.download', $backDoc->id),
                    ] : null,
                ];
            }
            
            // Insured people - skip first one if policyholder is also first insured
            if ($insuranceProposal->insuredPeople) {
                $insuredPeople = $insuranceProposal->insuredPeople;
                
                // If policyholder is first insured, skip the first insured person
                $startIndex = $isPolicyholderFirstInsured ? 1 : 0;
                
                foreach ($insuredPeople->slice($startIndex) as $insuredPerson) {
                    $insuredCCs = \App\Models\Document::where('proposal_id', $proposal->id)
                        ->where('insured_person_id', $insuredPerson->id)
                        ->where('document_type', 'cc')
                        ->where('is_sensitive', true)
                        ->get();
                    
                    $frontDoc = $insuredCCs->where('cc_side', 'front')->first();
                    $backDoc = $insuredCCs->where('cc_side', 'back')->first();
                    
                    $titularsForCC[] = [
                        'id' => $insuredPerson->id,
                        'name' => $insuredPerson->name,
                        'type' => 'insured_person',
                        'front' => $frontDoc ? [
                            'id' => $frontDoc->id,
                            'name' => $frontDoc->name,
                            'size' => $frontDoc->size,
                            'view_url' => route('documents.cc.view', $frontDoc->id),
                            'download_url' => route('documents.cc.download', $frontDoc->id),
                        ] : null,
                        'back' => $backDoc ? [
                            'id' => $backDoc->id,
                            'name' => $backDoc->name,
                            'size' => $backDoc->size,
                            'view_url' => route('documents.cc.view', $backDoc->id),
                            'download_url' => route('documents.cc.download', $backDoc->id),
                        ] : null,
                    ];
                }
            }
        }

        return Inertia::render("Proposal/ReviewInsuranceProposal", [
            'proposal' => $proposal,
            'statuses' => $statuses,
            'statusHistory' => $proposalStatusHistories,
            'policy' => $policy,
            'userRole' => $user_role,
            'canEdit' => $user_role == 'AdministrativeCoordinator' && !$policy,
            'canEditCC' => $canEditCC,
            'ccDocuments' => $isCoordinator ? [] : $ccDocuments, // Hide CC documents for Coordinator
            'titularsForCC' => $isCoordinator ? [] : $titularsForCC, // Hide CC upload for Coordinator
            'isCoordinator' => $isCoordinator, // Pass flag to frontend
        ]);
    }

    private function validateApprovedStatus($statusId, $type = null)
    {
        return function ($attribute, $value, $fail) use ($statusId, $type) {
            $status = ProposalStatus::find($statusId);

            $isApproved = $status && (
                str_contains($status->slug, 'approved') ||
                str_contains($status->slug, 'deeded')
            );

            // For complementary_api, allow zero or empty string
            if ($attribute === 'complementary_api' && ($value === '0' || $value === 0 || $value === '')) {
                return; // Allow zero for complementary_api
            }

            if ($isApproved && empty($value)) {
                return $fail("The $attribute field is required when the status is approved.");
            }

            if (!$isApproved && is_null($value)) {
                return;
            }

            if ($type === 'string' && !is_string($value)) {
                return $fail("The $attribute must be a string.");
            }

            if ($type === 'numeric' && !is_numeric($value)) {
                return $fail("The $attribute must be a number.");
            }

            if ($type === 'date') {
                try {
                    Carbon::parse($value);
                } catch (\Exception $e) {
                    return $fail("The $attribute must be a valid date.");
                }
            }
        };
    }

    public function reviewInsuranceProposalPost(Request $request, $id)
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        
        // Only allow AdministrativeCoordinator to edit proposals
        if ($user_role != 'AdministrativeCoordinator') {
            abort(403, 'Only administrative coordinators can edit proposals');
        }
        
        $proposal = Proposal::with('status')->where('id', $id)->firstOrFail();
        
        // Check if proposal already has a policy - if so, prevent any edits
        $policy = Policy::where('proposal_id', $proposal->id)->first();
        if ($policy) {
            abort(403, 'Cannot edit proposal that already has a policy');
        }
        
        // Validate that the proposal is actually an insurance proposal
        if ($proposal->business_sector_id != 1) {
            abort(404);
        }

        // Allow status changes from any status - removed restriction to enable workflow flexibility
        // Security is maintained through role-based access control above

        $validatedData = $request->validate([
            'new_status' => 'required|exists:proposal_statuses,id',
            'base_api' => [$this->validateApprovedStatus($request->input('new_status'), 'numeric')],
            'complementary_api' => [$this->validateApprovedStatus($request->input('new_status'), 'numeric')],
            'number' => [$this->validateApprovedStatus($request->input('new_status'), 'string')],
            'notes' => 'nullable|string'
        ]);

        $newStatus = ProposalStatus::where('id', $validatedData['new_status'])->first();

        $oldStatus = $proposal->status;
        $policy = null;
        if ($newStatus->slug == 'insurance-approved') {
            $policyNumber = $proposal->proposalDetails->insuranceType->rv_code . '/' . $validatedData['number'];

            $policy = Policy::create([
                'number' => $policyNumber,
                'start_date' => Carbon::now(),
                'base_api' => $validatedData['base_api'],
                'complementary_api' => $validatedData['complementary_api'],
                'insurance_type_id' => $proposal->proposalDetails->insurance_type_id,
                'policy_status_id' => PolicyStatus::where('slug', 'active')->first()->id,
                'payment_splitting_id' => $proposal->proposalDetails->payment_splitting_id,
                'user_id' => $proposal->creator_id,
                'proposal_id'  => $proposal->id,
                'taxpayer_number' => $proposal->proposalDetails->policyholder->taxpayer_number
            ]);

            // Send policy created notification
            try {
                \App\Services\EmailNotificationService::send('policy_created', [
                    'policy_number' => $policyNumber,
                    'base_api' => $validatedData['base_api'],
                    'complementary_api' => $validatedData['complementary_api'],
                    'proposal_id' => $proposal->id,
                ], $policy);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send policy created notification: ' . $e->getMessage());
            }
        }
        $proposal->proposal_status_id = $newStatus->id;
        $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
            'proposal_status_id' => $newStatus->id,
            'user_id' => auth()->user()->id,
            'description' => $validatedData['notes']
        ]));

        $proposal->save();

        // Send email notification
        try {
            \App\Services\EmailNotificationService::send('proposal_status_changed', [
                'old_status' => $oldStatus ? $oldStatus->name : null,
                'new_status' => $newStatus->name,
                'proposal_id' => $proposal->id,
                'proposal_number' => $proposal->number,
                'notes' => $validatedData['notes'] ?? null,
            ], $proposal);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send proposal status changed notification: ' . $e->getMessage());
        }

        return redirect()->intended(route('proposal.review'));
    }


    public function reviewFundingProposal($id): Response|RedirectResponse
    {
        $user_role = Auth::user()->getRoleNames()->first();
        if (!in_array($user_role, ['CreditManager', 'AdministrativeCoordinator'])) {
            abort(404);
        }

        $proposal = Proposal::with([
            'businessSector',
            'status',
            'creator',
        ])->findOrFail($id);

        // Validate that the proposal is actually a funding proposal
        if ($proposal->business_sector_id != 2) {
            // If it's an insurance proposal, redirect to the correct route
            if ($proposal->business_sector_id == 1) {
                return redirect()->route('proposal.review-insurance-specific', ['id' => $id]);
            }
            abort(404);
        }

        // Allow viewing proposals in any status - removed restriction to enable viewing all proposals
        // Security is maintained through role-based access control above

        $proposal->loadProposalDetails();
        
        // Ensure proposal details exist
        if (!$proposal->proposalDetails) {
            abort(404, 'Funding proposal details not found');
        }
        
        $statuses =  ProposalStatus::fundingStatuses();

        $proposal['supervisor'] = $proposal->creator->supervisor;
        if ($proposal['supervisor']) {
            $proposal['supervisor']['role'] = Role::where("name", $proposal->creator->supervisor->getRoleNames()->first())->first()->display_name;
        }

        $proposalStatusHistories = $proposal->proposalStatusHistory()
            ->with([
                'status',
                'user.roles',
            ])
            ->orderBy('created_at', 'desc')
            ->get();

        // Check if proposal already has a funding (equivalent to policy)
        $funding = Funding::where('proposal_id', $proposal->id)->first();
        
        // Both CreditManager and AdministrativeCoordinator can edit funding proposals (if no funding exists)
        $canEdit = in_array($user_role, ['CreditManager', 'AdministrativeCoordinator']) && !$funding;
        
        // Load CC documents for funding proposal
        $ccDocuments = [];
        if ($proposal->proposalDetails && $proposal->proposalDetails->accountHolders) {
            foreach ($proposal->proposalDetails->accountHolders as $holder) {
                $holderCCs = \App\Models\Document::where('proposal_id', $proposal->id)
                    ->where('account_holder_id', $holder->id)
                    ->where('document_type', 'cc')
                    ->where('is_sensitive', true)
                    ->get()
                    ->map(function ($doc) {
                        return [
                            'id' => $doc->id,
                            'name' => $doc->name,
                            'size' => $doc->size,
                            'cc_side' => $doc->cc_side,
                        ];
                    });
                
                if ($holderCCs->isNotEmpty()) {
                    $ccDocuments[] = [
                        'titular_name' => $holder->name,
                        'titular_type' => 'account_holder',
                        'documents' => $holderCCs,
                    ];
                }
            }
        }

        return Inertia::render("Proposal/ReviewFundingProposal", [
            'proposal' => $proposal,
            'statuses' => $statuses,
            'statusHistory' => $proposalStatusHistories,
            'banks' => Bank::all(),
            'userRole' => $user_role,
            'canEdit' => $canEdit,
            'ccDocuments' => $ccDocuments,
        ]);
    }


    public function reviewFundingProposalPost(Request $request, $id)
    {
        $user_role = Auth::user()->getRoleNames()->first();
        if (!in_array($user_role, ['CreditManager', 'AdministrativeCoordinator'])) {
            abort(404);
        }

        $proposal = Proposal::with('status')->where('id', $id)->firstOrFail();
        
        // Check if proposal already has a funding - if so, prevent any edits
        $funding = Funding::where('proposal_id', $proposal->id)->first();
        if ($funding) {
            abort(403, 'Cannot edit proposal that already has a funding');
        }
        
        // Validate that the proposal is actually a funding proposal
        if ($proposal->business_sector_id != 2) {
            abort(404);
        }

        // Allow status changes from any status - removed restriction to enable workflow flexibility
        // Security is maintained through role-based access control above

        $validatedData = $request->validate([
            'new_status' => 'required|exists:proposal_statuses,id',
            'notes' => 'nullable|string',
            'number' => [$this->validateApprovedStatus($request->input('new_status'), 'string')],
            'deed_amount' => [$this->validateApprovedStatus($request->input('new_status'), 'numeric')],
            'deed_date' => [$this->validateApprovedStatus($request->input('new_status'), 'date')],
            'bank' => [$this->validateApprovedStatus($request->input('new_status'), 'string')],
        ]);

        $oldStatus = $proposal->status;
        $newStatus = ProposalStatus::where('id', $validatedData['new_status'])->first();
        if (!empty($validatedData['number'])) {
            $proposal->number = $validatedData['number'];
        }
        $proposal->proposal_status_id = $newStatus->id;
        $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
            'proposal_status_id' => $newStatus->id,
            'user_id' => auth()->user()->id,
            'description' => $validatedData['notes']
        ]));
        $proposal->save();

        $funding = null;
        if ($newStatus->slug == 'funding-deeded') {
            $funding = Funding::create([
                'number' => $validatedData['number'],
                'user_id' => $proposal->creator_id,
                'deed_date' => Carbon::parse($validatedData['deed_date']),
                'deed_amount' => $validatedData['deed_amount'],
                'proposal_id'  => $proposal->id,
            ]);

            // Send funding created notification
            try {
                \App\Services\EmailNotificationService::send('funding_created', [
                    'funding_number' => $validatedData['number'],
                    'deed_date' => $validatedData['deed_date'],
                    'deed_amount' => $validatedData['deed_amount'],
                    'proposal_id' => $proposal->id,
                ], $funding);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send funding created notification: ' . $e->getMessage());
            }
        }

        // Send proposal status changed notification
        try {
            \App\Services\EmailNotificationService::send('proposal_status_changed', [
                'old_status' => $oldStatus ? $oldStatus->name : null,
                'new_status' => $newStatus->name,
                'proposal_id' => $proposal->id,
                'proposal_number' => $proposal->number,
                'notes' => $validatedData['notes'] ?? null,
            ], $proposal);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send proposal status changed notification: ' . $e->getMessage());
        }

        return redirect()->intended(route('proposal.review'));
    }


    public function generateProposalNumber(Request $request)
    {
        $month = Carbon::now()->format('m');
        $prefix = "LFS." . $month . ".";
        $lastProposal = Proposal::where('number', 'like', $prefix . '%')
            ->orderByRaw("CAST(SUBSTRING_INDEX(number, '.', -1) AS UNSIGNED) DESC")
            ->first();

        $nextNumber = 1;

        if ($lastProposal) {
            $lastNumber = (int) Str::afterLast($lastProposal->number, '.');
            $nextNumber = $lastNumber + 1;
        }

        $nextNumberFormat = str_pad($nextNumber, 3, '0', STR_PAD_LEFT);
        $number = $prefix . $nextNumberFormat;

        return response()->json([
            'number' => $number
        ]);
    }
}



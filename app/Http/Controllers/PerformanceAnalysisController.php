<?php

namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\PerformanceAnalysis;
use App\Models\User;
use Inertia\Inertia;
use Illuminate\Support\Facades\Log;
use App\Services\MockModeService;
class PerformanceAnalysisController extends Controller
{
    public function index()
    {
        $user_role = Auth::user()->roles->first()?->name;

        // Redirect to appropriate tab based on user role
        // Only CEO goes to /team, all others go to /personal
        if ($user_role === 'CEO') {
            return redirect()->route('performance.analysis.team');
        } else {
            return redirect()->route('performance.analysis.personal');
        }
    }

    public function team(Request $request)
    {
        $user_role = Auth::user()->roles->first()?->name;
        /** @var User $user */
        $user = Auth::user();

        // Get year and month from request, default to current month/year
        $year = $request->get('year', now()->year);
        $month = $request->get('month', now()->month);

        // Check if viewing a specific member's personal analysis
        $memberId = $request->get('member');
        if ($memberId) {
            // Get member info
            $member = User::find($memberId);
            if (!$member) {
                abort(404, 'Member not found');
            }

            // Check if current user can view this member's analysis
            if (!$user->canViewUserPerformance($memberId)) {
                abort(403, 'You do not have permission to view this analysis');
            }

            // Render team member individual view within team context
            return $this->renderTeamMemberView($user_role, $year, $month, $memberId);
        }

        // Render team tab with team data
        return $this->renderTeamPage($user_role, $year, $month);
    }

    public function personal(Request $request)
    {
        $user_role = Auth::user()->roles->first()?->name;
        /** @var User $user */
        $user = Auth::user();

        // Get year and month from request, default to current month/year
        $year = $request->get('year', now()->year);
        $month = $request->get('month', now()->month);

        // Render personal tab with personal data only
        return $this->renderPersonalPage($user_role, $year, $month);
    }

    public function personalPerformanceAnalysisPost(Request $request)
    {
        $validatedData = $request->validate([
            "api" => 'required|numeric',
            "credits" => 'required|numeric|min:0',
            "rgpds" => 'required|numeric',
            "recruitment" => 'required|numeric|min:0',
            "challenges" => 'nullable|string',
            "improvements" => 'nullable|string',
            "personal" => 'required|boolean'
        ]);

        $user = Auth::user();
        $currentYear = now()->year;
        $currentMonth = now()->month;

        // Check if mock mode is enabled (for Trainee users)
        if (MockModeService::isMockModeEnabled()) {
            // Store in session instead of database
            $data = [
                'user_id' => $user->id,
                'year' => $currentYear,
                'month' => $currentMonth,
                'api' => $validatedData['api'],
                'credits' => $validatedData['credits'],
                'rgpds' => $validatedData['rgpds'],
                'recruitment' => $validatedData['recruitment'],
                'challenges' => $validatedData['challenges'] ?? null,
                'improvements' => $validatedData['improvements'] ?? null,
                'personal' => $validatedData['personal'],
                'team' => false,
                'submitted_at' => now()->toDateTimeString(),
            ];

            // Check if mock analysis already exists for this month
            $existingMock = MockModeService::getMockPerformanceAnalysis($currentYear, $currentMonth);
            if ($existingMock) {
                // Update existing mock analysis
                $data['updated_at'] = now()->toDateTimeString();
                // Keep original submitted_at if it exists
                if (isset($existingMock['submitted_at'])) {
                    $data['submitted_at'] = $existingMock['submitted_at'];
                }
            }

            MockModeService::storeMockPerformanceAnalysis($data);

            return redirect()->route('performance.analysis.personal')
                ->with('success', 'Análise de desempenho (Modo de Treino) guardada com sucesso!');
        }

        // Fail-safe: Ensure we're NOT in mock mode before database operations
        MockModeService::ensureNotMockMode();

        // Check if user already has a submission for current month
        $existingAnalysis = PerformanceAnalysis::where('user_id', $user->id)
            ->forMonth($currentYear, $currentMonth)
            ->first();

        $data = [
            'user_id' => $user->id,
            'year' => $currentYear,
            'month' => $currentMonth,
            'api' => $validatedData['api'],
            'credits' => $validatedData['credits'],
            'rgpds' => $validatedData['rgpds'],
            'recruitment' => $validatedData['recruitment'],
            'challenges' => $validatedData['challenges'] ?? null,
            'improvements' => $validatedData['improvements'] ?? null,
            'personal' => $validatedData['personal'],
            'team' => false,
        ];

        if ($existingAnalysis) {
            // Update existing analysis
            // Only set submitted_at if it's the first submission (doesn't exist yet)
            // This ensures the 24-hour editing period is based on the FIRST submission, not updates
            if (!$existingAnalysis->submitted_at) {
                $data['submitted_at'] = now();
            }
            // Don't update submitted_at if it already exists - keep the original submission time
            $existingAnalysis->update($data);
        } else {
            // Create new analysis - set submitted_at for first submission
            $data['submitted_at'] = now();
            PerformanceAnalysis::create($data);
        }

        return redirect()->route('performance.analysis.personal');
    }

    /**
     * Render personal tab with personal data only
     */
    private function renderPersonalPage($user_role, $year, $month)
    {
        /** @var User $user */
        $user = Auth::user();

        // Get current month's personal analysis if it exists
        $currentAnalysis = null;
        
        // For Trainee users in mock mode, get from session
        if (MockModeService::isMockModeEnabled() && $user_role == 'Trainee') {
            $currentYear = now()->year;
            $currentMonth = now()->month;
            $mockAnalysis = MockModeService::getMockPerformanceAnalysis($currentYear, $currentMonth);
            if ($mockAnalysis) {
                // Convert mock analysis to format expected by frontend
                $currentAnalysis = (object)[
                    'id' => $mockAnalysis['id'],
                    'user_id' => $mockAnalysis['user_id'],
                    'year' => $mockAnalysis['year'],
                    'month' => $mockAnalysis['month'],
                    'api' => $mockAnalysis['api'],
                    'credits' => $mockAnalysis['credits'],
                    'rgpds' => $mockAnalysis['rgpds'],
                    'recruitment' => $mockAnalysis['recruitment'],
                    'challenges' => $mockAnalysis['challenges'] ?? null,
                    'improvements' => $mockAnalysis['improvements'] ?? null,
                    'personal' => $mockAnalysis['personal'],
                    'team' => $mockAnalysis['team'] ?? false,
                    'submitted_at' => $mockAnalysis['submitted_at'] ?? null,
                    'created_at' => $mockAnalysis['created_at'] ?? now()->toDateTimeString(),
                    'updated_at' => $mockAnalysis['updated_at'] ?? now()->toDateTimeString(),
                    'is_mock' => true,
                ];
            }
        } else {
            // For real users, get from database
            MockModeService::ensureNotMockMode();
            $currentAnalysis = PerformanceAnalysis::where('user_id', $user->id)
                ->forCurrentMonth()
                ->first();
        }

        $props = [
            'auth' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'roles' => $user->roles->map(function($role) {
                        return [
                            'id' => $role->id,
                            'name' => $role->name,
                            'display_name' => $role->display_name
                        ];
                    })
                ]
            ],
            'reference' => 'personal',
            'currentAnalysis' => $currentAnalysis,
            'currentMonth' => $month,
            'currentYear' => $year,
            'readonly' => false,
            'isHistorical' => false,
            'userRole' => $user_role,
            // Empty team data for personal tab - no need to load team data
            'teamMembers' => [],
            'selectedMember' => null,
            'selectedMemberPerformance' => null,
            'globalTopPerformers' => null,
            'isViewingAsSupervisor' => false,
            'districtDirectors' => [],
            'directors' => [],
            'consultants' => [],
            'coordinators' => [],
            'operationsDirector' => []
        ];

        return Inertia::render('PerformanceAnalysis/PerformanceAnalysisPage', $props);
    }

    /**
     * Render team tab with team data and navigation
     */
    private function renderTeamPage($user_role, $year, $month)
    {
        /** @var User $user */
        $user = Auth::user();

        // Get current month's personal analysis if it exists
        $currentAnalysis = PerformanceAnalysis::where('user_id', $user->id)
            ->forCurrentMonth()
            ->first();

        // Load team data based on user role
        $teamData = $this->loadTeamDataByRole($user, $user_role, $year, $month, null);

        $props = [
            'auth' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'roles' => $user->roles->map(function($role) {
                        return [
                            'id' => $role->id,
                            'name' => $role->name,
                            'display_name' => $role->display_name
                        ];
                    })
                ]
            ],
            'reference' => 'team',
            'currentAnalysis' => $currentAnalysis,
            'currentMonth' => $month,
            'currentYear' => $year,
            'readonly' => false,
            'isHistorical' => false,
            'userRole' => $user_role,
            // Team data for team tab
            'districtDirectors' => $teamData['districtDirectors'],
            'directors' => $teamData['directors'],
            'consultants' => $teamData['consultants'],
            'coordinators' => $teamData['coordinators'],
            'operationsDirector' => $teamData['operationsDirector'],
            'teamMembers' => $teamData['teamMembers'],
            'globalTopPerformers' => $teamData['globalTopPerformers'],
            // No selected member for team overview
            'selectedMember' => null,
            'selectedMemberPerformance' => null,
            'isViewingAsSupervisor' => false,
        ];

        return Inertia::render('PerformanceAnalysis/PerformanceAnalysisPage', $props);
    }

    /**
     * Render team member individual view within team context
     */
    private function renderTeamMemberView($user_role, $year, $month, $memberId)
    {
        /** @var User $user */
        $user = Auth::user();

        // Get current month's personal analysis if it exists
        $currentAnalysis = PerformanceAnalysis::where('user_id', $user->id)
            ->forCurrentMonth()
            ->first();

        // Load team data for navigation context
        $teamData = $this->loadTeamDataByRole($user, $user_role, $year, $month, null);

        // Find the selected member
        $selectedMember = collect()
            ->merge($teamData['districtDirectors'])
            ->merge($teamData['directors'])
            ->merge($teamData['consultants'])
            ->merge($teamData['coordinators'])
            ->merge($teamData['operationsDirector'])
            ->firstWhere('id', $memberId);

        if (!$selectedMember) {
            abort(404, 'Member not found in team data');
        }

        // Reload team data with selected member for correct top performers
        $teamData = $this->loadTeamDataByRole($user, $user_role, $year, $month, $selectedMember);

        $props = [
            'auth' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'roles' => $user->roles->map(function($role) {
                        return [
                            'id' => $role->id,
                            'name' => $role->name,
                            'display_name' => $role->display_name
                        ];
                    })
                ]
            ],
            'reference' => 'team', // Keep team context for navigation
            'currentAnalysis' => $currentAnalysis,
            'currentMonth' => $month,
            'currentYear' => $year,
            'readonly' => false,
            'isHistorical' => false,
            'userRole' => $user_role,
            // Team data for navigation
            'districtDirectors' => $teamData['districtDirectors'],
            'directors' => $teamData['directors'],
            'consultants' => $teamData['consultants'],
            'coordinators' => $teamData['coordinators'],
            'operationsDirector' => $teamData['operationsDirector'],
            'teamMembers' => $teamData['teamMembers'],
            'globalTopPerformers' => $teamData['globalTopPerformers'],
            // Selected member data
            'selectedMember' => $selectedMember,
            'selectedMemberPerformance' => $selectedMember['current_performance'],
            'isViewingAsSupervisor' => $user->canViewUserPerformance($memberId),
        ];

        return Inertia::render('PerformanceAnalysis/PerformanceAnalysisPage', $props);
    }

    /**
     * Load team data based on user role - optimized for team tab
     */
    private function loadTeamDataByRole(User $user, $user_role, $year, $month, $selectedMember = null)
    {
        // Initialize all collections
        $coordinators = collect();
        $operationsDirector = collect();
        $districtDirectors = collect();
        $directors = collect();
        $consultants = collect();

        // Get all users by role for the management page - differentiated by user role
        if ($user_role === 'Coordinator') {
            // Coordinator only sees DDJs that report to them
            $districtDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'JuniorDistrictDirector');
            })->where('supervisor_id', $user->id)->with(['roles', 'subordinates'])->get();

            // Coordinator only sees team directors that report to their DDJs
            $districtDirectorIds = $districtDirectors->pluck('id')->toArray();
            $directors = User::whereHas('roles', function($query) {
                $query->where('name', 'TeamDirector');
            })->whereIn('supervisor_id', $districtDirectorIds)->with(['roles', 'subordinates'])->get();

            // Coordinator sees all consultants (no filtering needed)
            $consultants = User::whereHas('roles', function($query) {
                $query->where('name', 'Consultant');
            })->with(['roles'])->get();

        } elseif ($user_role === 'OperationsDirector') {
            // OperationsDirector sees all Coordinators that report to them
            $coordinators = User::whereHas('roles', function($query) {
                $query->where('name', 'Coordinator');
            })->where('supervisor_id', $user->id)->with(['roles', 'subordinates'])->get();

            // OperationsDirector sees DDJs that report to their Coordinators
            $coordinatorIds = $coordinators->pluck('id')->toArray();
            $districtDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'JuniorDistrictDirector');
            })->whereIn('supervisor_id', $coordinatorIds)->with(['roles', 'subordinates'])->get();

            // OperationsDirector sees team directors that report to their DDJs
            $districtDirectorIds = $districtDirectors->pluck('id')->toArray();
            $directors = User::whereHas('roles', function($query) {
                $query->where('name', 'TeamDirector');
            })->whereIn('supervisor_id', $districtDirectorIds)->with(['roles', 'subordinates'])->get();

            // OperationsDirector sees all consultants (no filtering needed)
            $consultants = User::whereHas('roles', function($query) {
                $query->where('name', 'Consultant');
            })->with(['roles'])->get();

        } elseif ($user_role === 'CEO') {
            // CEO sees OperationsDirector that reports to them
            $operationsDirector = User::whereHas('roles', function($query) {
                $query->where('name', 'OperationsDirector');
            })->where('supervisor_id', $user->id)->with(['roles', 'subordinates'])->get();

            // CEO sees Coordinators that report to their OperationsDirectors
            $operationsDirectorIds = $operationsDirector->pluck('id')->toArray();
            $coordinators = User::whereHas('roles', function($query) {
                $query->where('name', 'Coordinator');
            })->whereIn('supervisor_id', $operationsDirectorIds)->with(['roles', 'subordinates'])->get();

            // CEO sees JuniorDistrictDirectors that report to their Coordinators
            $coordinatorIds = $coordinators->pluck('id')->toArray();
            $districtDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'JuniorDistrictDirector');
            })->whereIn('supervisor_id', $coordinatorIds)->with(['roles', 'subordinates'])->get();

            // CEO sees TeamDirectors that report to their JuniorDistrictDirectors
            $districtDirectorIds = $districtDirectors->pluck('id')->toArray();
            $directors = User::whereHas('roles', function($query) {
                $query->where('name', 'TeamDirector');
            })->whereIn('supervisor_id', $districtDirectorIds)->with(['roles', 'subordinates'])->get();

            // CEO sees Consultants that report to their TeamDirectors
            $directorIds = $directors->pluck('id')->toArray();
            $consultants = User::whereHas('roles', function($query) {
                $query->where('name', 'Consultant');
            })->whereIn('supervisor_id', $directorIds)->with(['roles'])->get();

        } elseif ($user_role === 'JuniorDistrictDirector') {
            // JuniorDistrictDirector sees team directors that report to them
            $directors = User::whereHas('roles', function($query) {
                $query->where('name', 'TeamDirector');
            })->where('supervisor_id', $user->id)->with(['roles', 'subordinates'])->get();

            // JuniorDistrictDirector sees consultants that report to their team directors
            $directorIds = $directors->pluck('id')->toArray();
            $consultants = User::whereHas('roles', function($query) {
                $query->where('name', 'Consultant');
            })->whereIn('supervisor_id', $directorIds)->with(['roles'])->get();

        } elseif ($user_role === 'TeamDirector') {
            // TeamDirector sees consultants that report to them
            $consultants = User::whereHas('roles', function($query) {
                $query->where('name', 'Consultant');
            })->where('supervisor_id', $user->id)->with(['roles'])->get();

        } elseif ($user_role === 'Consultant') {
            // Consultant sees only themselves (no subordinates)
            // This will be handled in the frontend to show personal tab only
        }

        // Process all team members with performance data
        $processedData = $this->processTeamMembersWithPerformance(
            $coordinators, $operationsDirector, $districtDirectors,
            $directors, $consultants, $year, $month
        );

        // Get global top performers based on selected member or user role
        $globalTopPerformers = $this->getGlobalTopPerformers($user_role, $year, $month, $selectedMember);

            return [
            'coordinators' => $processedData['coordinators'],
            'operationsDirector' => $processedData['operationsDirector'],
            'districtDirectors' => $processedData['districtDirectors'],
            'directors' => $processedData['directors'],
            'consultants' => $processedData['consultants'],
            'teamMembers' => $processedData['teamMembers'],
            'globalTopPerformers' => $globalTopPerformers
        ];
    }

    /**
     * Process team members with performance data
     */
    private function processTeamMembersWithPerformance($coordinators, $operationsDirector, $districtDirectors, $directors, $consultants, $year, $month)
    {
        // Process each role group with performance data
        $districtDirectorsWithPerformance = $this->processDistrictDirectors($districtDirectors, $year, $month);
        $directorsWithPerformance = $this->processDirectors($directors, $year, $month);
        $consultantsWithPerformance = $this->processConsultants($consultants, $year, $month);
        $coordinatorsWithPerformance = $this->processCoordinators($coordinators, $year, $month);
        $operationsDirectorWithPerformance = $this->processOperationsDirector($operationsDirector, $year, $month);

        // Create unified team members collection
        $teamMembers = collect()
            ->merge($coordinatorsWithPerformance)
            ->merge($operationsDirectorWithPerformance)
            ->merge($districtDirectorsWithPerformance)
            ->merge($directorsWithPerformance)
            ->merge($consultantsWithPerformance)
            ->unique('id')
            ->values()
            ->toArray();

                return [
            'coordinators' => $coordinatorsWithPerformance,
            'operationsDirector' => $operationsDirectorWithPerformance,
            'districtDirectors' => $districtDirectorsWithPerformance,
            'directors' => $directorsWithPerformance,
            'consultants' => $consultantsWithPerformance,
            'teamMembers' => $teamMembers
        ];
    }

    /**
     * Get global top performers based on selected member or user role
     */
    private function getGlobalTopPerformers($user_role, $year, $month, $selectedMember = null)
    {
        // Determine which role to show top performers for
        $roleToShow = $user_role; // Default to user's role

        if ($selectedMember) {
            // If viewing a specific member, show top performers for that member's role
            $roleToShow = $selectedMember['role_name'];
        }

        switch ($roleToShow) {
                case 'OperationsDirector':
                return $this->getTopOperationsDirectors($year, $month);
                case 'Coordinator':
                return $this->getTopCoordinators($year, $month);
                case 'JuniorDistrictDirector':
                return $this->getTopDistrictDirectors($year, $month);
                case 'TeamDirector':
                return $this->getTopTeamDirectors($year, $month);
            case 'Consultant':
                // Always show global top consultants when viewing a consultant
                return $this->getTopConsultants($year, $month);
                default:
                return $this->getTopConsultants($year, $month);
        }
    }

    /**
     * Process district directors with performance data
     */
    private function processDistrictDirectors($districtDirectors, $year, $month)
    {
        return $this->calculateRoleGroupPerformance($districtDirectors, $year, $month);
    }

    /**
     * Process directors with performance data
     */
    private function processDirectors($directors, $year, $month)
    {
        return $this->calculateRoleGroupPerformance($directors, $year, $month);
    }

    /**
     * Process consultants with performance data
     */
    private function processConsultants($consultants, $year = null, $month = null)
    {
        $year = $year ?? now()->year;
        $month = $month ?? now()->month;
        return $this->calculateRoleGroupPerformance($consultants, $year, $month);
    }

    /**
     * Process coordinators with performance data
     */
    private function processCoordinators($coordinators, $year, $month)
    {
        return $this->calculateRoleGroupPerformance($coordinators, $year, $month);
    }

    /**
     * Process operations director with performance data
     */
    private function processOperationsDirector($operationsDirector, $year, $month)
    {
        return $this->calculateRoleGroupPerformance($operationsDirector, $year, $month);
    }

    /**
     * Get top operations directors
     */
    private function getTopOperationsDirectors($year, $month)
    {
        return $this->getTopPerformersForRole('OperationsDirector', $year, $month);
    }

    /**
     * Get top coordinators
     */
    private function getTopCoordinators($year, $month)
    {
        return $this->getTopPerformersForRole('Coordinator', $year, $month);
    }

    /**
     * Get top district directors
     */
    private function getTopDistrictDirectors($year, $month)
    {
        return $this->getTopPerformersForRole('JuniorDistrictDirector', $year, $month);
    }

    /**
     * Get top team directors
     */
    private function getTopTeamDirectors($year, $month)
    {
        return $this->getTopPerformersForRole('TeamDirector', $year, $month);
    }

    /**
     * Get top consultants
     */
    private function getTopConsultants($year, $month)
    {
        return $this->getTopPerformersForRole('Consultant', $year, $month);
    }

    /**
     * Calculate team performance for a user and all their subordinates
     */
    private function calculateTeamPerformance(User $user, $year, $month)
    {
        // Get user's own performance
        $userPerformance = PerformanceAnalysis::where('user_id', $user->id)
                        ->forMonth($year, $month)
                        ->first();

        $individualApi = $userPerformance ? (float)$userPerformance->api : 0;
        $individualCredits = $userPerformance ? (float)$userPerformance->credits : 0;
        $individualRgpds = $userPerformance ? (int)$userPerformance->rgpds : 0;
        $individualRecruitment = $userPerformance ? (int)$userPerformance->recruitment : 0;

        // Get all subordinates recursively
        $subordinates = $user->subordinates()->with(['roles', 'subordinates'])->get();

        // Team production = subordinates' personal production + their team production (recursive)
        $totalApi = 0;
        $totalCredits = 0;
        $totalRgpds = 0;
        $totalRecruitment = 0;

        foreach ($subordinates as $subordinate) {
            $subordinatePerformance = $this->calculateTeamPerformance($subordinate, $year, $month);
            // Add subordinate's personal production + their team production
            $totalApi += $subordinatePerformance['individualApi'] + $subordinatePerformance['totalApi'];
            $totalCredits += $subordinatePerformance['individualCredits'] + $subordinatePerformance['totalCredits'];
            $totalRgpds += $subordinatePerformance['individualRgpds'] + $subordinatePerformance['totalRgpds'];
            $totalRecruitment += $subordinatePerformance['individualRecruitment'] + $subordinatePerformance['totalRecruitment'];
        }

        return [
            'individualApi' => $individualApi,
            'individualCredits' => $individualCredits,
            'individualRgpds' => $individualRgpds,
            'individualRecruitment' => $individualRecruitment,
            'totalApi' => $totalApi,
            'totalCredits' => $totalCredits,
            'totalRgpds' => $totalRgpds,
            'totalRecruitment' => $totalRecruitment,
            'hasSubmitted' => $userPerformance !== null,
            'performance' => $userPerformance
        ];
    }

    /**
     * Calculate performance for a specific role group (total objectives circular)
     */
    private function calculateRoleGroupPerformance($users, $year, $month)
    {
        return $users->map(function ($user) use ($year, $month) {
            $performance = $this->calculateTeamPerformance($user, $year, $month);

            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone_number' => $user->phone_number,
                'register_date' => $user->register_date,
                'role' => $user->roles->first()?->display_name ?? 'N/A',
                'role_name' => $user->roles->first()?->name ?? null,
                'role_display_name' => $user->roles->first()?->display_name ?? null,
                'supervisor_id' => $user->supervisor_id,
                'photo' => null,
                'current_performance' => $performance['performance'],
                'api_goal' => $performance['totalApi'],
                'individual_api' => $performance['individualApi'],
                'credits_goal' => $performance['totalCredits'],
                'individual_credits' => $performance['individualCredits'],
                'rgpds_goal' => $performance['totalRgpds'],
                'individual_rgpds' => $performance['individualRgpds'],
                'recruitment_goal' => $performance['totalRecruitment'],
                'individual_recruitment' => $performance['individualRecruitment'],
                'has_submitted' => $performance['hasSubmitted']
            ];
        });
    }

    /**
     * Get top performers for a specific role globally
     */
    private function getTopPerformersForRole($roleName, $year, $month, $limit = 3)
    {
        $allUsers = User::whereHas('roles', function($query) use ($roleName) {
            $query->where('name', $roleName);
                })->with(['roles', 'subordinates'])->get();

        $performers = collect();

        foreach ($allUsers as $user) {
            $performance = $this->calculateTeamPerformance($user, $year, $month);

            // For consultants, use individual API since they don't have subordinates
            // For other roles, use total API (individual + team production)
            $apiValue = $roleName === 'Consultant' ? $performance['individualApi'] : ($performance['individualApi'] + $performance['totalApi']);

            // Apply same logic for credits
            $creditsValue = $roleName === 'Consultant' ? $performance['individualCredits'] : ($performance['individualCredits'] + $performance['totalCredits']);

            $performers->push([
                'id' => $user->id,
                'api' => $apiValue,
                'individualCreditsValue' => $creditsValue,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name
                ]
            ]);
                }

        return $performers
                    ->sortByDesc('api')
            ->take($limit)
                    ->values();
    }

    public function historicalAnalysis($year, $month)
    {
        $user_role = Auth::user()->roles->first()?->name;
        $user = Auth::user();

        // Validate year and month
        if ($month < 1 || $month > 12) {
            abort(404, 'Mês inválido');
        }

        $currentYear = now()->year;
        if ($year > $currentYear || ($year === $currentYear && $month > now()->month)) {
            abort(404, 'Não é possível visualizar análises futuras');
        }

        // Get historical analysis for the specified month/year
        $historicalAnalysis = PerformanceAnalysis::where('user_id', $user->id)
            ->forMonth($year, $month)
            ->first();

        $props = [
            'auth' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'roles' => $user->roles->map(function($role) {
                        return [
                            'id' => $role->id,
                            'name' => $role->name,
                            'display_name' => $role->display_name
                        ];
                    })
                ]
            ],
            'reference' => 'personal',
            'currentAnalysis' => $historicalAnalysis,
            'currentMonth' => $month,
            'currentYear' => $year,
            'readonly' => true,
            'isHistorical' => true,
            'userRole' => $user_role,
            // Empty team data for historical view
            'teamMembers' => [],
            'selectedMember' => null,
            'selectedMemberPerformance' => null,
            'globalTopPerformers' => null,
            'isViewingAsSupervisor' => false,
            'districtDirectors' => [],
            'directors' => [],
            'consultants' => [],
            'coordinators' => [],
            'operationsDirector' => []
        ];

        return Inertia::render('PerformanceAnalysis/PerformanceAnalysisPage', $props);
    }
}

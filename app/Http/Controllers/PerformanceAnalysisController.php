<?php

namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\PerformanceAnalysis;
use App\Models\User;
use Inertia\Inertia;

class PerformanceAnalysisController extends Controller
{
    public function index()
    {
        $user_role = Auth::user()->roles->first()?->name;

        // Redirect to appropriate tab based on user role
        if ($user_role === 'Consultant') {
            return redirect()->route('performance.analysis.pessoal');
        } else {
            return redirect()->route('performance.analysis.equipa');
        }
    }

    public function equipa(Request $request)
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

            // Render team member individual view within equipa context
            return $this->renderTeamMemberView($request, $user_role, $year, $month, $memberId);
        }

        // Render equipa tab with team data
        return $this->renderEquipaPage($request, $user_role, $year, $month);
    }

    public function pessoal(Request $request)
    {
        $user_role = Auth::user()->roles->first()?->name;
        /** @var User $user */
        $user = Auth::user();

        // Get year and month from request, default to current month/year
        $year = $request->get('year', now()->year);
        $month = $request->get('month', now()->month);

        // Render pessoal tab with personal data only
        return $this->renderPessoalPage($request, $user_role, $year, $month);
    }

    public function personalPerformanceAnalysisPost(Request $request)
    {
        $validatedData = $request->validate([
            "api" => 'required|numeric',
            "rgpds" => 'required|numeric',
            "challenges" => 'required|string',
            "improvements" => 'required|string',
            "personal" => 'required|boolean'
        ]);

        $user = Auth::user();
        $currentYear = now()->year;
        $currentMonth = now()->month;

        // Check if user already has a submission for current month
        $existingAnalysis = PerformanceAnalysis::where('user_id', $user->id)
            ->forMonth($currentYear, $currentMonth)
            ->first();

        $data = [
            'user_id' => $user->id,
            'year' => $currentYear,
            'month' => $currentMonth,
            'api' => $validatedData['api'],
            'rgpds' => $validatedData['rgpds'],
            'challenges' => $validatedData['challenges'],
            'improvements' => $validatedData['improvements'],
            'personal' => $validatedData['personal'],
            'team' => false
        ];

        if ($existingAnalysis) {
            // Update existing analysis
            $existingAnalysis->update($data);
        } else {
            // Create new analysis
            PerformanceAnalysis::create($data);
        }

        return redirect()->route('performance.analysis.pessoal');
    }

    /**
     * Render pessoal tab with personal data only
     */
    private function renderPessoalPage(Request $request, $user_role, $year, $month)
    {
        /** @var User $user */
        $user = Auth::user();

        // Get current month's personal analysis if it exists
        $currentAnalysis = PerformanceAnalysis::where('user_id', $user->id)
            ->forCurrentMonth()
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
            'reference' => 'pessoal',
            'currentAnalysis' => $currentAnalysis,
            'currentMonth' => $month,
            'currentYear' => $year,
            'readonly' => false,
            'isHistorical' => false,
            'userRole' => $user_role,
            // Empty team data for pessoal tab - no need to load team data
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
     * Render equipa tab with team data and navigation
     */
    private function renderEquipaPage(Request $request, $user_role, $year, $month)
    {
        /** @var User $user */
        $user = Auth::user();

        // Get current month's personal analysis if it exists
        $currentAnalysis = PerformanceAnalysis::where('user_id', $user->id)
            ->forCurrentMonth()
            ->first();

        // Load team data based on user role
        $teamData = $this->loadTeamDataByRole($user, $user_role, $year, $month);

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
            'reference' => 'equipa',
            'currentAnalysis' => $currentAnalysis,
            'currentMonth' => $month,
            'currentYear' => $year,
            'readonly' => false,
            'isHistorical' => false,
            'userRole' => $user_role,
            // Team data for equipa tab
            'districtDirectors' => $teamData['districtDirectors'],
            'directors' => $teamData['directors'],
            'consultants' => $teamData['consultants'],
            'coordinators' => $teamData['coordinators'],
            'operationsDirector' => $teamData['operationsDirector'],
            'teamMembers' => $teamData['teamMembers'],
            'globalTopPerformers' => $teamData['globalTopPerformers'],
            // No selected member for equipa overview
            'selectedMember' => null,
            'selectedMemberPerformance' => null,
            'isViewingAsSupervisor' => false,
        ];

        return Inertia::render('PerformanceAnalysis/PerformanceAnalysisPage', $props);
    }

    /**
     * Render team member individual view within equipa context
     */
    private function renderTeamMemberView(Request $request, $user_role, $year, $month, $memberId)
    {
        /** @var User $user */
        $user = Auth::user();

        // Get current month's personal analysis if it exists
        $currentAnalysis = PerformanceAnalysis::where('user_id', $user->id)
            ->forCurrentMonth()
            ->first();

        // Load team data for navigation context
        $teamData = $this->loadTeamDataByRole($user, $user_role, $year, $month);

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
            'reference' => 'equipa', // Keep equipa context for navigation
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
     * Load team data based on user role - optimized for equipa tab
     */
    private function loadTeamDataByRole(User $user, $user_role, $year, $month)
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

            // CEO sees all Coordinators (no filtering by supervisor)
            $coordinators = User::whereHas('roles', function($query) {
                $query->where('name', 'Coordinator');
            })->with(['roles', 'subordinates'])->get();

            // CEO sees all DDJs (no filtering by supervisor)
            $districtDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'JuniorDistrictDirector');
            })->with(['roles', 'subordinates'])->get();

            // CEO sees all team directors (no filtering by supervisor)
            $directors = User::whereHas('roles', function($query) {
                $query->where('name', 'TeamDirector');
            })->with(['roles', 'subordinates'])->get();

            // CEO sees all consultants (no filtering needed)
            $consultants = User::whereHas('roles', function($query) {
                $query->where('name', 'Consultant');
            })->with(['roles'])->get();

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

        // Get global top performers
        $globalTopPerformers = $this->getGlobalTopPerformers($user_role, $year, $month);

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
        // Get all unique user IDs for performance data
        $allUserIds = collect()
            ->merge($districtDirectors->pluck('id'))
            ->merge($directors->pluck('id'))
            ->merge($consultants->pluck('id'))
            ->merge($coordinators->pluck('id'))
            ->merge($operationsDirector->pluck('id'))
            ->unique()
            ->toArray();

        $allPerformance = PerformanceAnalysis::getTeamPerformance($allUserIds, $year, $month);

        // Process each role group with performance data
        $districtDirectorsWithPerformance = $this->processDistrictDirectors($districtDirectors, $allPerformance, $year, $month);
        $directorsWithPerformance = $this->processDirectors($directors, $allPerformance, $year, $month);
        $consultantsWithPerformance = $this->processConsultants($consultants, $allPerformance, $year, $month);
        $coordinatorsWithPerformance = $this->processCoordinators($coordinators, $allPerformance, $year, $month);
        $operationsDirectorWithPerformance = $this->processOperationsDirector($operationsDirector, $allPerformance, $year, $month);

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
     * Get global top performers based on user role
     */
    private function getGlobalTopPerformers($user_role, $year, $month)
    {
        // Determine which role to show top performers for
        switch ($user_role) {
                case 'CEO':
                return $this->getTopOperationsDirectors($year, $month);
                case 'OperationsDirector':
                return $this->getTopCoordinators($year, $month);
                case 'Coordinator':
                return $this->getTopDistrictDirectors($year, $month);
                case 'JuniorDistrictDirector':
                return $this->getTopTeamDirectors($year, $month);
                case 'TeamDirector':
                return $this->getTopConsultants($year, $month);
                default:
                return $this->getTopConsultants($year, $month);
        }
    }

    /**
     * Process district directors with performance data
     */
    private function processDistrictDirectors($districtDirectors, $allPerformance, $year, $month)
    {
        return $this->calculateRoleGroupPerformance($districtDirectors, $year, $month);
    }

    /**
     * Process directors with performance data
     */
    private function processDirectors($directors, $allPerformance, $year, $month)
    {
        return $this->calculateRoleGroupPerformance($directors, $year, $month);
    }

    /**
     * Process consultants with performance data
     */
    private function processConsultants($consultants, $allPerformance, $year = null, $month = null)
    {
        $year = $year ?? now()->year;
        $month = $month ?? now()->month;
        return $this->calculateRoleGroupPerformance($consultants, $year, $month);
    }

    /**
     * Process coordinators with performance data
     */
    private function processCoordinators($coordinators, $allPerformance, $year, $month)
    {
        return $this->calculateRoleGroupPerformance($coordinators, $year, $month);
    }

    /**
     * Process operations director with performance data
     */
    private function processOperationsDirector($operationsDirector, $allPerformance, $year, $month)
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
        $individualRgpds = $userPerformance ? (int)$userPerformance->rgpds : 0;

        // Get all subordinates recursively
        $subordinates = $user->subordinates()->with(['roles', 'subordinates'])->get();

        $totalApi = $individualApi;
        $totalRgpds = $individualRgpds;

        foreach ($subordinates as $subordinate) {
            $subordinatePerformance = $this->calculateTeamPerformance($subordinate, $year, $month);
            $totalApi += $subordinatePerformance['totalApi'];
            $totalRgpds += $subordinatePerformance['totalRgpds'];
        }

        return [
            'individualApi' => $individualApi,
            'individualRgpds' => $individualRgpds,
            'totalApi' => $totalApi,
            'totalRgpds' => $totalRgpds,
            'hasSubmitted' => $userPerformance !== null,
            'performance' => $userPerformance
        ];
    }

    /**
     * Calculate performance for a specific role group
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
                'rgpds_goal' => $performance['totalRgpds'],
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

            $performers->push([
                'id' => $user->id,
                'api' => $performance['totalApi'],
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
            'reference' => 'pessoal',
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

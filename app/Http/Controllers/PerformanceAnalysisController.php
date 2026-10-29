<?php

namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\PerformanceAnalysis;
use App\Models\User;
use App\Support\ProductionStructure;
use Inertia\Inertia;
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
                abort(403, 'Não tem permissão para ver esta análise.');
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
        // LF-100342 — teamMembers já junta todos os grupos, incluindo os
        // papéis sem grupo próprio.
        $selectedMember = collect($teamData['teamMembers'])->firstWhere('id', $memberId);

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
     * Uses actual supervisor relationships instead of assuming fixed role hierarchies
     */
    private function loadTeamDataByRole(User $user, $user_role, $year, $month, $selectedMember = null)
    {
        // Initialize all collections
        $coordinators = collect();
        $operationsDirector = collect();
        $districtDirectors = collect();
        $directors = collect();
        $consultants = collect();
        // LF-100342 — papéis sem grupo próprio (Coordenadora Administrativa,
        // Gestor(a) de Crédito, Formando, …) também são da estrutura: entram
        // em teamMembers em vez de desaparecerem.
        $others = collect();

        // Get all subordinates recursively based on actual supervisor relationships
        // This supports flexible hierarchies (e.g., Coordinator → Consultant directly)
        if ($user_role === 'Consultant') {
            // Consultant sees only themselves (no subordinates)
            // This will be handled in the frontend to show personal tab only
        } else {
            // Get all subordinates recursively using actual supervisor relationships
            // Note: roles are already loaded via getDirectSubordinates()->with('roles')
            // LF-100342 — a mesma estrutura dos dashboards (pai efetivo,
            // Supervision ativa senão supervisor_id; à prova de ciclos).
            $allSubordinates = User::whereIn('id', $this->structure()->descendantIds($user->id))
                ->with('roles')
                ->get();
            
            // Group subordinates by their actual role
            foreach ($allSubordinates as $subordinate) {
                $roleName = $subordinate->roles->first()?->name;
                
                switch ($roleName) {
                    case 'OperationsDirector':
                        $operationsDirector->push($subordinate);
                        break;
                    case 'Coordinator':
                    case 'NationalCoordinator':
                        $coordinators->push($subordinate);
                        break;
                    case 'JuniorDistrictDirector':
                        $districtDirectors->push($subordinate);
                        break;
                    case 'TeamDirector':
                        $directors->push($subordinate);
                        break;
                    case 'Consultant':
                        $consultants->push($subordinate);
                        break;
                    default:
                        $others->push($subordinate);
                        break;
                }
            }
        }

        // Process all team members with performance data
        $processedData = $this->processTeamMembersWithPerformance(
            $coordinators, $operationsDirector, $districtDirectors,
            $directors, $consultants, $year, $month, $others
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
    private function processTeamMembersWithPerformance($coordinators, $operationsDirector, $districtDirectors, $directors, $consultants, $year, $month, $others = null)
    {
        $othersWithPerformance = $this->calculateRoleGroupPerformance($others ?? collect(), $year, $month);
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
            ->merge($othersWithPerformance)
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

    /** A estrutura de produção de hoje, lida uma vez por pedido. */
    private function structure(): ProductionStructure
    {
        return ProductionStructure::forRequest();
    }

    /**
     * [user_id => PerformanceAnalysis] de um mês — uma consulta por mês e por
     * pedido (nos atributos do request, não na instância do controller, que o
     * Laravel reutiliza entre pedidos no mesmo processo).
     */
    private function monthRows($year, $month): array
    {
        $key = self::class . ".rows.{$year}-{$month}";
        $attributes = request()->attributes;

        if (!$attributes->has($key)) {
            $attributes->set($key, PerformanceAnalysis::query()
                ->forMonth($year, $month)
                ->get()
                ->keyBy('user_id')
                ->all());
        }

        return $attributes->get($key);
    }

    /**
     * Produção pessoal e produção de equipa de uma pessoa num mês.
     *
     * LF-100342 (reunião de 25/09) — a «Produção de Equipa» soma TODA a
     * estrutura abaixo da pessoa, seja qual for o papel
     * (ProductionStructure::descendantIds). A produção da própria pessoa fica
     * na «Produção Pessoal», como no separador Pessoal do dashboard (#367).
     *
     * Antes era uma recursão por `users.supervisor_id` que deixava de fora o
     * próprio e quem só está ligado pela tabela `supervisions`, e que não tinha
     * guarda contra ciclos. Agora cada pessoa tem um só pai efetivo, por isso
     * ninguém entra duas vezes (LF-100118).
     */
    private function calculateTeamPerformance(User $user, $year, $month)
    {
        $rows = $this->monthRows($year, $month);
        $userPerformance = $rows[$user->id] ?? null;

        $sum = ['api' => 0.0, 'credits' => 0.0, 'rgpds' => 0, 'recruitment' => 0];
        foreach ($this->structure()->descendantIds($user->id) as $id) {
            if (!isset($rows[$id])) {
                continue;
            }
            $sum['api'] += (float) $rows[$id]->api;
            $sum['credits'] += (float) $rows[$id]->credits;
            $sum['rgpds'] += (int) $rows[$id]->rgpds;
            $sum['recruitment'] += (int) $rows[$id]->recruitment;
        }

        return [
            'individualApi' => $userPerformance ? (float) $userPerformance->api : 0,
            'individualCredits' => $userPerformance ? (float) $userPerformance->credits : 0,
            'individualRgpds' => $userPerformance ? (int) $userPerformance->rgpds : 0,
            'individualRecruitment' => $userPerformance ? (int) $userPerformance->recruitment : 0,
            'totalApi' => $sum['api'],
            'totalCredits' => $sum['credits'],
            'totalRgpds' => $sum['rgpds'],
            'totalRecruitment' => $sum['recruitment'],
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
                // LF-100342 — o pai EFETIVO (Supervision ativa, senão
                // supervisor_id): é por este campo que o TeamAnalysis.jsx
                // navega a árvore, por isso quem só está ligado pela tabela de
                // supervisões fica debaixo de quem de facto o supervisiona.
                'supervisor_id' => $this->structure()->parentOf($user->id),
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
                })->with(['roles'])->get();

        $performers = collect();

        foreach ($allUsers as $user) {
            $performance = $this->calculateTeamPerformance($user, $year, $month);

            // Consultores: a produção pessoal. Restantes papéis: a pessoal MAIS
            // a de equipa (que não inclui a pessoal — LF-100342).
            $apiValue = $roleName === 'Consultant' ? $performance['individualApi'] : ($performance['individualApi'] + $performance['totalApi']);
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
                    ->sortBy([
                        ['api', 'desc'],
                        ['id', 'asc'], // Tie-breaker: ascending user ID
                    ])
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

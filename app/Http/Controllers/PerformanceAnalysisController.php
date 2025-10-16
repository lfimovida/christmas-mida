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
        /** @var User $user */
        $user = Auth::user();

        // Get current month's personal analysis if it exists
        $currentAnalysis = PerformanceAnalysis::where('user_id', $user->id)
            ->forCurrentMonth()
            ->first();

        $props = [
            'reference' => 'personal',
            'currentAnalysis' => $currentAnalysis,
            'currentMonth' => now()->month,
            'currentYear' => now()->year,
            'userRole' => $user_role
        ];

        // Define which roles have specific pages
        $availablePages = ['Consultant', 'TeamDirector', 'JuniorDistrictDirector'];
        $managementRoles = ['Coordinator', 'OperationsDirector', 'CEO'];
        
        // Check if management user is accessing personal page specifically
        if (in_array($user_role, $managementRoles)) {
            // If they're accessing the personal route directly AND it's not CEO, show personal page
            if (request()->route()->getName() === 'performance.analysis-personal' && $user_role !== 'CEO') {
                return Inertia::render('PerformanceAnalysis/ManagementPage', array_merge($props, [
                    'reference' => 'personal'
                ]));
            }
            // Redirect based on user role
            if ($user_role === 'CEO') {
                return redirect()->route('performance.analysis-operations-director', [
                    'month' => now()->month,
                    'year' => now()->year
                ]);
            } else {
                return redirect()->route('performance.analysis-district-directors');
            }
        }
        
        $page = in_array($user_role, $availablePages) ? $user_role : 'Default';

        return Inertia::render('PerformanceAnalysis/' . $page, $props);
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

        return redirect()->route('performance.analysis-personal');
    }

    public function teamPerformanceAnalysis(Request $request)
    {
        $user_role = Auth::user()->roles->first()?->name;
        /** @var User $user */
        $user = Auth::user();

        // Get year and month from request, default to current month/year
        $year = $request->get('year', now()->year);
        $month = $request->get('month', now()->month);
        
        // If month and year are not provided in the URL, redirect to include them
        if (!$request->has('month') || !$request->has('year')) {
            $currentYear = now()->year;
            $currentMonth = now()->month;
            
            // Preserve existing query parameters (like member)
            $queryParams = $request->query();
            $queryParams['month'] = $currentMonth;
            $queryParams['year'] = $currentYear;
            
            return redirect()->route($request->route()->getName(), $queryParams);
        }
        
        // Validate year and month
        if ($month < 1 || $month > 12) {
            abort(404, 'Mês inválido');
        }

        $currentYear = now()->year;
        if ($year > $currentYear || ($year === $currentYear && $month > now()->month)) {
            abort(404, 'Não é possível visualizar análises futuras');
        }

        // Get current month's personal analysis if it exists
        $currentAnalysis = PerformanceAnalysis::where('user_id', $user->id)
            ->forCurrentMonth()
            ->first();

        // Get team data for the EQUIPA tab
        $teamMembers = $user->getTeamMembers();
        $teamMemberIds = $teamMembers->pluck('id')->toArray();

        // Optionally include the Team Director themself in stats (toggle in UI)
        $includeDirector = $request->boolean('includeDirector');
        if ($user_role === 'TeamDirector' && $includeDirector) {
            $teamMemberIds[] = $user->id;
            $teamMemberIds = array_values(array_unique($teamMemberIds));
        }
        
        $teamPerformance = PerformanceAnalysis::getTeamPerformance($teamMemberIds, $year, $month);
        $topPerformers = PerformanceAnalysis::getTopPerformers($teamMemberIds, $year, $month, 3);
        $teamObjectives = PerformanceAnalysis::getTeamObjectives($teamMemberIds, $year, $month);
        $monthlyComparison = PerformanceAnalysis::getPreviousMonthComparison($teamMemberIds, $year, $month);

        // For JuniorDistrictDirector and TeamDirector, get global top performers based on page
        $globalTopPerformers = null;
        if (in_array($user_role, ['JuniorDistrictDirector', 'TeamDirector'])) {
            $path = request()->path();
            if (str_contains($path, 'consultores')) {
                // Get all consultants from the platform for global top performers
                $allConsultants = User::whereHas('roles', function($query) {
                    $query->where('name', 'Consultant');
                })->get();
                
                $allConsultantIds = $allConsultants->pluck('id')->toArray();
                $globalTopPerformers = PerformanceAnalysis::getTopPerformers($allConsultantIds, $year, $month, 3);
            } elseif (str_contains($path, 'diretores') && $user_role === 'JuniorDistrictDirector') {
                // Get all team directors from the platform for global top performers
                $allTeamDirectors = User::whereHas('roles', function($query) {
                    $query->where('name', 'TeamDirector');
                })->with('subordinates')->get();
                
                $globalTopPerformers = collect();
                foreach ($allTeamDirectors as $teamDirector) {
                    // Get team director's own performance
                    $teamDirectorPerformance = PerformanceAnalysis::where('user_id', $teamDirector->id)
                        ->forMonth($year, $month)
                        ->first();
                    
                    $teamDirectorApi = $teamDirectorPerformance ? (float)$teamDirectorPerformance->api : 0;
                    
                    // Get consultants under this team director
                    $consultants = $teamDirector->subordinates()->whereHas('roles', function($query) {
                        $query->where('name', 'Consultant');
                    })->get();
                    
                    $consultantIds = $consultants->pluck('id')->toArray();
                    $consultantPerformances = PerformanceAnalysis::whereIn('user_id', $consultantIds)
                        ->forMonth($year, $month)
                        ->get();
                    
                    $consultantsApi = $consultantPerformances->sum('api');
                    
                    // Total API (team director + consultants)
                    $totalApi = $teamDirectorApi + $consultantsApi;
                    
                    $globalTopPerformers->push([
                        'id' => $teamDirector->id,
                        'api' => $totalApi,
                        'user' => [
                            'id' => $teamDirector->id,
                            'name' => $teamDirector->name
                        ]
                    ]);
                }
                
                // Sort by total API and take top 3
                $globalTopPerformers = $globalTopPerformers
                    ->sortByDesc('api')
                    ->take(3)
                    ->values();
            }
        }

        // Combine team members with their performance data
        $teamMembersWithPerformance = $teamMembers->map(function ($member) use ($teamPerformance) {
            $memberPerformance = $teamPerformance->where('user_id', $member->id)->first();
            
            return [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'phone_number' => $member->phone_number,
                'register_date' => $member->register_date,
                'role' => $member->roles->first()?->display_name ?? 'N/A',
                'role_name' => $member->roles->first()?->name ?? null,
                'role_display_name' => $member->roles->first()?->display_name ?? null,
                'supervisor_id' => $member->supervisor_id,
                'photo' => null, // TODO: Add photo handling
                'current_performance' => $memberPerformance,
                'api_goal' => $memberPerformance?->api ?? 0,
                'rgpds_goal' => $memberPerformance?->rgpds ?? 0,
                'has_submitted' => $memberPerformance !== null
            ];
        });

        // Check if a specific member is selected
        $selectedMemberId = $request->get('member');
        $selectedMember = null;
        $selectedMemberPerformance = null;
        $isViewingAsSupervisor = false;
        
        if ($selectedMemberId) {
            $selectedMember = $teamMembersWithPerformance->firstWhere('id', $selectedMemberId);
            if ($selectedMember) {
                $selectedMemberPerformance = $selectedMember['current_performance'];
                // Check if current user is supervisor of selected member (direct or indirect)
                $isViewingAsSupervisor = $user->canViewUserPerformance($selectedMemberId);
            }
        }

        $props = [
            'reference' => 'team',
            'currentAnalysis' => $currentAnalysis,
            'currentMonth' => $month,
            'currentYear' => $year,
            'userRole' => $user_role,
            // Team data for EQUIPA tab
            'teamMembers' => $teamMembersWithPerformance,
            'topPerformers' => $topPerformers,
            'teamObjectives' => $teamObjectives,
            'monthlyComparison' => $monthlyComparison,
            // Selected member data
            'selectedMember' => $selectedMember,
            'selectedMemberPerformance' => $selectedMemberPerformance,
            'isViewingAsSupervisor' => $isViewingAsSupervisor,
            // UI flags
            'includeDirector' => $includeDirector,
            // Global top performers for consultants page
            'globalTopPerformers' => $globalTopPerformers,
        ];

        // For JDD custom tabs, set reference accordingly based on path
        if ($user_role === 'JuniorDistrictDirector') {
            $path = request()->path();
            if (str_contains($path, 'consultores')) {
                $props['reference'] = 'consultants';
            } elseif (str_contains($path, 'diretores')) {
                $props['reference'] = 'directors';
            }
        }

        // Check if this is a management role accessing team pages
        if (in_array($user_role, ['Coordinator', 'OperationsDirector', 'CEO'])) {
            // Use management page logic for these roles
            return $this->renderManagementPage($request, $props, $user_role, $year, $month);
        }

        // Define which roles have specific pages
        $availablePages = ['Consultant', 'TeamDirector', 'JuniorDistrictDirector'];
        
        // Use specific page if available, otherwise use default
        $page = in_array($user_role, $availablePages) ? $user_role : 'Default';

        return Inertia::render('PerformanceAnalysis/' . $page, $props);
    }

    private function renderManagementPage(Request $request, $existingProps, $user_role, $year, $month)
    {
        /** @var User $user */
        $user = Auth::user();

        // Get current month's personal analysis if it exists
        $currentAnalysis = PerformanceAnalysis::where('user_id', $user->id)
            ->forCurrentMonth()
            ->first();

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
        }

        // Get all unique supervisor IDs from district directors
        $supervisorIds = $districtDirectors->pluck('supervisor_id')->filter()->unique()->toArray();
        
        // Get supervisor users (including coordinators and operations director)
        $supervisors = collect();
        if (!empty($supervisorIds)) {
            $supervisors = User::whereIn('id', $supervisorIds)->with(['roles'])->get();
        }
        
        // Add coordinators and operations director to supervisors collection
        if (isset($coordinators)) {
            $supervisors = $supervisors->merge($coordinators);
        }
        if (isset($operationsDirector)) {
            $supervisors = $supervisors->merge($operationsDirector);
        }
        
        // Always include the current logged-in user as a potential supervisor
        $supervisors = $supervisors->push($user);

        // Get performance data for all users
        $allUserIds = collect()
            ->merge($districtDirectors->pluck('id'))
            ->merge($directors->pluck('id'))
            ->merge($consultants->pluck('id'))
            ->merge($supervisors->pluck('id'))
            ->unique()
            ->toArray();

        $allPerformance = PerformanceAnalysis::getTeamPerformance($allUserIds, $year, $month);

        // Process district directors with performance data
        $districtDirectorsWithPerformance = $districtDirectors->map(function ($member) use ($allPerformance, $year, $month) {
            $memberPerformance = $allPerformance->where('user_id', $member->id)->first();
            
            // Calculate individual API (district director's own API)
            $individualApi = $memberPerformance ? (float)$memberPerformance->api : 0;
            
            // Calculate total API (district director + all team directors + all consultants under those team directors)
            $teamDirectors = $member->subordinates()->whereHas('roles', function($query) {
                $query->where('name', 'TeamDirector');
            })->get();
            
            $teamDirectorsApi = 0;
            $consultantsApi = 0;
            
            // Calculate API for each team director and their consultants
            foreach ($teamDirectors as $teamDirector) {
                // Get team director's own performance
                $teamDirectorPerformance = PerformanceAnalysis::where('user_id', $teamDirector->id)
                    ->forMonth($year, $month)
                    ->first();
                
                $teamDirectorsApi += $teamDirectorPerformance ? (float)$teamDirectorPerformance->api : 0;
                
                // Get consultants under this team director
                $consultants = $teamDirector->subordinates()->whereHas('roles', function($query) {
                    $query->where('name', 'Consultant');
                })->get();
                
                $consultantIds = $consultants->pluck('id')->toArray();
                $consultantPerformances = PerformanceAnalysis::whereIn('user_id', $consultantIds)
                    ->forMonth($year, $month)
                    ->get();
                
                $consultantsApi += $consultantPerformances->sum('api');
            }
            
            $totalApi = $individualApi + $teamDirectorsApi + $consultantsApi;
            
            return [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'phone_number' => $member->phone_number,
                'register_date' => $member->register_date,
                'role' => $member->roles->first()?->display_name ?? 'N/A',
                'role_name' => $member->roles->first()?->name ?? null,
                'role_display_name' => $member->roles->first()?->display_name ?? null,
                'supervisor_id' => $member->supervisor_id,
                'photo' => null,
                'current_performance' => $memberPerformance,
                'api_goal' => $totalApi, // Total API (individual + team directors + consultants)
                'individual_api' => $individualApi, // Individual API only
                'rgpds_goal' => $memberPerformance?->rgpds ?? 0,
                'has_submitted' => $memberPerformance !== null
            ];
        });

        // Process coordinators with performance data (if they exist)
        $coordinatorsWithPerformance = collect();
        if (isset($coordinators)) {
            $coordinatorsWithPerformance = $coordinators->map(function ($member) use ($allPerformance, $year, $month) {
                $memberPerformance = $allPerformance->where('user_id', $member->id)->first();
                
                // Calculate individual API (coordinator's own API)
                $individualApi = $memberPerformance ? (float)$memberPerformance->api : 0;
                
                // Calculate total API (coordinator + all DDJs + all team directors + all consultants under those team directors)
                $districtDirectors = $member->subordinates()->whereHas('roles', function($query) {
                    $query->where('name', 'JuniorDistrictDirector');
                })->get();
                
                $districtDirectorsApi = 0;
                $teamDirectorsApi = 0;
                $consultantsApi = 0;
                $districtDirectorsRgpds = 0;
                $teamDirectorsRgpds = 0;
                $consultantsRgpds = 0;
                
                // Calculate API and RGPDs for each district director and their subordinates
                foreach ($districtDirectors as $districtDirector) {
                    // Get district director's own performance
                    $districtDirectorPerformance = PerformanceAnalysis::where('user_id', $districtDirector->id)
                        ->forMonth($year, $month)
                        ->first();
                    
                    $districtDirectorsApi += $districtDirectorPerformance ? (float)$districtDirectorPerformance->api : 0;
                    $districtDirectorsRgpds += $districtDirectorPerformance ? (int)$districtDirectorPerformance->rgpds : 0;
                    
                    // Get team directors under this district director
                    $teamDirectors = $districtDirector->subordinates()->whereHas('roles', function($query) {
                        $query->where('name', 'TeamDirector');
                    })->get();
                    
                    // Calculate API and RGPDs for each team director and their consultants
                    foreach ($teamDirectors as $teamDirector) {
                        // Get team director's own performance
                        $teamDirectorPerformance = PerformanceAnalysis::where('user_id', $teamDirector->id)
                            ->forMonth($year, $month)
                            ->first();
                        
                        $teamDirectorsApi += $teamDirectorPerformance ? (float)$teamDirectorPerformance->api : 0;
                        $teamDirectorsRgpds += $teamDirectorPerformance ? (int)$teamDirectorPerformance->rgpds : 0;
                        
                        // Get consultants under this team director
                        $consultants = $teamDirector->subordinates()->whereHas('roles', function($query) {
                            $query->where('name', 'Consultant');
                        })->get();
                        
                        $consultantIds = $consultants->pluck('id')->toArray();
                        $consultantPerformances = PerformanceAnalysis::whereIn('user_id', $consultantIds)
                            ->forMonth($year, $month)
                            ->get();
                        
                        $consultantsApi += $consultantPerformances->sum('api');
                        $consultantsRgpds += $consultantPerformances->sum('rgpds');
                    }
                }
                
                $totalApi = $individualApi + $districtDirectorsApi + $teamDirectorsApi + $consultantsApi;
                $totalRgpds = ($memberPerformance ? (int)$memberPerformance->rgpds : 0) + $districtDirectorsRgpds + $teamDirectorsRgpds + $consultantsRgpds;
                
                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'phone_number' => $member->phone_number,
                    'register_date' => $member->register_date,
                    'role' => $member->roles->first()?->display_name ?? 'N/A',
                    'role_name' => $member->roles->first()?->name ?? null,
                    'role_display_name' => $member->roles->first()?->display_name ?? null,
                    'supervisor_id' => $member->supervisor_id,
                    'photo' => null,
                    'current_performance' => $memberPerformance,
                    'api_goal' => $totalApi, // Total API (individual + district directors + team directors + consultants)
                    'individual_api' => $individualApi, // Individual API only
                    'rgpds_goal' => $totalRgpds, // Total RGPDs (individual + district directors + team directors + consultants)
                    'has_submitted' => $memberPerformance !== null
                ];
            });
        }

        // Process operations director with performance data (if they exist)
        $operationsDirectorWithPerformance = collect();
        if (isset($operationsDirector)) {
            $operationsDirectorWithPerformance = $operationsDirector->map(function ($member) use ($allPerformance, $year, $month) {
                $memberPerformance = $allPerformance->where('user_id', $member->id)->first();
                
                // Calculate individual API (operations director's own API)
                $individualApi = $memberPerformance ? (float)$memberPerformance->api : 0;
                
                // Calculate total API (operations director + all coordinators + all DDJs + all team directors + all consultants)
                $coordinators = $member->subordinates()->whereHas('roles', function($query) {
                    $query->where('name', 'Coordinator');
                })->get();
                
                $coordinatorsApi = 0;
                $districtDirectorsApi = 0;
                $teamDirectorsApi = 0;
                $consultantsApi = 0;
                
                // Calculate API for each coordinator and their subordinates
                foreach ($coordinators as $coordinator) {
                    // Get coordinator's own performance
                    $coordinatorPerformance = PerformanceAnalysis::where('user_id', $coordinator->id)
                        ->forMonth($year, $month)
                        ->first();
                    
                    $coordinatorsApi += $coordinatorPerformance ? (float)$coordinatorPerformance->api : 0;
                    
                    // Get district directors under this coordinator
                    $districtDirectors = $coordinator->subordinates()->whereHas('roles', function($query) {
                        $query->where('name', 'JuniorDistrictDirector');
                    })->get();
                    
                    // Calculate API for each district director and their subordinates
                    foreach ($districtDirectors as $districtDirector) {
                        // Get district director's own performance
                        $districtDirectorPerformance = PerformanceAnalysis::where('user_id', $districtDirector->id)
                            ->forMonth($year, $month)
                            ->first();
                        
                        $districtDirectorsApi += $districtDirectorPerformance ? (float)$districtDirectorPerformance->api : 0;
                        
                        // Get team directors under this district director
                        $teamDirectors = $districtDirector->subordinates()->whereHas('roles', function($query) {
                            $query->where('name', 'TeamDirector');
                        })->get();
                        
                        // Calculate API for each team director and their consultants
                        foreach ($teamDirectors as $teamDirector) {
                            // Get team director's own performance
                            $teamDirectorPerformance = PerformanceAnalysis::where('user_id', $teamDirector->id)
                                ->forMonth($year, $month)
                                ->first();
                            
                            $teamDirectorsApi += $teamDirectorPerformance ? (float)$teamDirectorPerformance->api : 0;
                            
                            // Get consultants under this team director
                            $consultants = $teamDirector->subordinates()->whereHas('roles', function($query) {
                                $query->where('name', 'Consultant');
                            })->get();
                            
                            $consultantIds = $consultants->pluck('id')->toArray();
                            $consultantPerformances = PerformanceAnalysis::whereIn('user_id', $consultantIds)
                                ->forMonth($year, $month)
                                ->get();
                            
                            $consultantsApi += $consultantPerformances->sum('api');
                        }
                    }
                }
                
                $totalApi = $individualApi + $coordinatorsApi + $districtDirectorsApi + $teamDirectorsApi + $consultantsApi;
                
                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'phone_number' => $member->phone_number,
                    'register_date' => $member->register_date,
                    'role' => $member->roles->first()?->display_name ?? 'N/A',
                    'role_name' => $member->roles->first()?->name ?? null,
                    'role_display_name' => $member->roles->first()?->display_name ?? null,
                    'supervisor_id' => $member->supervisor_id,
                    'photo' => null,
                    'current_performance' => $memberPerformance,
                    'api_goal' => $totalApi, // Total API (individual + coordinators + district directors + team directors + consultants)
                    'individual_api' => $individualApi, // Individual API only
                    'rgpds_goal' => $memberPerformance?->rgpds ?? 0,
                    'has_submitted' => $memberPerformance !== null
                ];
            });
        }

        // Process directors with performance data
        $directorsWithPerformance = $directors->map(function ($member) use ($allPerformance, $year, $month) {
            $memberPerformance = $allPerformance->where('user_id', $member->id)->first();
            
            // Calculate individual API (director's own API)
            $individualApi = $memberPerformance ? (float)$memberPerformance->api : 0;
            
            // Calculate total API (director + all consultants under this director)
            $consultants = $member->subordinates()->whereHas('roles', function($query) {
                $query->where('name', 'Consultant');
            })->get();
            
            $consultantIds = $consultants->pluck('id')->toArray();
            $consultantPerformances = PerformanceAnalysis::whereIn('user_id', $consultantIds)
                ->forMonth($year, $month)
                ->get();
            
            $consultantsApi = $consultantPerformances->sum('api');
            $totalApi = $individualApi + $consultantsApi;
            
            return [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'phone_number' => $member->phone_number,
                'register_date' => $member->register_date,
                'role' => $member->roles->first()?->display_name ?? 'N/A',
                'role_name' => $member->roles->first()?->name ?? null,
                'role_display_name' => $member->roles->first()?->display_name ?? null,
                'supervisor_id' => $member->supervisor_id,
                'photo' => null,
                'current_performance' => $memberPerformance,
                'api_goal' => $totalApi, // Total API (individual + team)
                'individual_api' => $individualApi, // Individual API only
                'rgpds_goal' => $memberPerformance?->rgpds ?? 0,
                'has_submitted' => $memberPerformance !== null
            ];
        });

        // Process consultants with performance data
        $consultantsWithPerformance = $consultants->map(function ($member) use ($allPerformance) {
            $memberPerformance = $allPerformance->where('user_id', $member->id)->first();
            
            return [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'phone_number' => $member->phone_number,
                'register_date' => $member->register_date,
                'role' => $member->roles->first()?->display_name ?? 'N/A',
                'role_name' => $member->roles->first()?->name ?? null,
                'role_display_name' => $member->roles->first()?->display_name ?? null,
                'supervisor_id' => $member->supervisor_id,
                'photo' => null,
                'current_performance' => $memberPerformance,
                'api_goal' => $memberPerformance?->api ?? 0,
                'rgpds_goal' => $memberPerformance?->rgpds ?? 0,
                'has_submitted' => $memberPerformance !== null
            ];
        });

        // Process supervisors with performance data
        $supervisorsWithPerformance = $supervisors->map(function ($member) use ($allPerformance) {
            $memberPerformance = $allPerformance->where('user_id', $member->id)->first();
            
            return [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'phone_number' => $member->phone_number,
                'register_date' => $member->register_date,
                'role' => $member->roles->first()?->display_name ?? 'N/A',
                'role_name' => $member->roles->first()?->name ?? null,
                'role_display_name' => $member->roles->first()?->display_name ?? null,
                'supervisor_id' => $member->supervisor_id,
                'photo' => null,
                'current_performance' => $memberPerformance,
                'api_goal' => $memberPerformance?->api ?? 0,
                'rgpds_goal' => $memberPerformance?->rgpds ?? 0,
                'has_submitted' => $memberPerformance !== null
            ];
        });

        // Get global top performers for each category
        $districtDirectorIds = $districtDirectors->pluck('id')->toArray();
        $directorIds = $directors->pluck('id')->toArray();
        $consultantIds = $consultants->pluck('id')->toArray();

        $globalTopPerformers = null;
        $path = request()->path();
        
        if (str_contains($path, 'diretores-distrito')) {
            // Get top district directors with their team totals (GLOBAL - all district directors from platform)
            $allDistrictDirectorsForTop3 = User::whereHas('roles', function($query) {
                $query->where('name', 'JuniorDistrictDirector');
            })->with(['roles', 'subordinates'])->get();
            
            $globalTopPerformers = collect();
            foreach ($allDistrictDirectorsForTop3 as $director) {
                // Get director's own performance
                $directorPerformance = PerformanceAnalysis::where('user_id', $director->id)
                    ->forMonth($year, $month)
                    ->first();
                
                $directorApi = $directorPerformance ? (float)$directorPerformance->api : 0;
                
                // Get team directors under this district director
                $teamDirectors = $director->subordinates()->whereHas('roles', function($query) {
                    $query->where('name', 'TeamDirector');
                })->get();
                
                $teamDirectorsApi = 0;
                $consultantsApi = 0;
                
                // Calculate API for each team director and their consultants
                foreach ($teamDirectors as $teamDirector) {
                    // Get team director's own performance
                    $teamDirectorPerformance = PerformanceAnalysis::where('user_id', $teamDirector->id)
                        ->forMonth($year, $month)
                        ->first();
                    
                    $teamDirectorsApi += $teamDirectorPerformance ? (float)$teamDirectorPerformance->api : 0;
                    
                    // Get consultants under this team director
                    $consultants = $teamDirector->subordinates()->whereHas('roles', function($query) {
                        $query->where('name', 'Consultant');
                    })->get();
                    
                    $consultantIds = $consultants->pluck('id')->toArray();
                    $consultantPerformances = PerformanceAnalysis::whereIn('user_id', $consultantIds)
                        ->forMonth($year, $month)
                        ->get();
                    
                    $consultantsApi += $consultantPerformances->sum('api');
                }
                
                // Total API (district director + team directors + consultants)
                $totalApi = $directorApi + $teamDirectorsApi + $consultantsApi;
                
                $globalTopPerformers->push([
                    'id' => $director->id,
                    'api' => $totalApi,
                    'user' => [
                        'id' => $director->id,
                        'name' => $director->name
                    ]
                ]);
            }
            
            $globalTopPerformers = $globalTopPerformers
                ->sortByDesc('api')
                ->take(3)
                ->values();
                
        } elseif (str_contains($path, 'diretores')) {
            // Get top team directors with their team totals (GLOBAL - all directors from platform)
            $allDirectorsForTop3 = User::whereHas('roles', function($query) {
                $query->where('name', 'TeamDirector');
            })->with(['roles', 'subordinates'])->get();
            
            $globalTopPerformers = collect();
            foreach ($allDirectorsForTop3 as $director) {
                // Get director's own performance
                $directorPerformance = PerformanceAnalysis::where('user_id', $director->id)
                    ->forMonth($year, $month)
                    ->first();
                
                $directorApi = $directorPerformance ? (float)$directorPerformance->api : 0;
                
                // Get all consultants under this director
                $consultants = $director->subordinates()->whereHas('roles', function($query) {
                    $query->where('name', 'Consultant');
                })->get();
                
                $consultantIds = $consultants->pluck('id')->toArray();
                $consultantPerformances = PerformanceAnalysis::whereIn('user_id', $consultantIds)
                    ->forMonth($year, $month)
                    ->get();
                
                $consultantsApi = $consultantPerformances->sum('api');
                
                // Total API (director + consultants)
                $totalApi = $directorApi + $consultantsApi;
                
                $globalTopPerformers->push([
                    'id' => $director->id,
                    'api' => $totalApi,
                    'user' => [
                        'id' => $director->id,
                        'name' => $director->name
                    ]
                ]);
            }
            
            $globalTopPerformers = $globalTopPerformers
                ->sortByDesc('api')
                ->take(3)
                ->values();
                
        } elseif (str_contains($path, 'coordenadores')) {
            // Get top coordinators with their team totals (GLOBAL - all coordinators from platform)
            $allCoordinatorsForTop3 = User::whereHas('roles', function($query) {
                $query->where('name', 'Coordinator');
            })->with(['roles', 'subordinates'])->get();
            
            $globalTopPerformers = collect();
            foreach ($allCoordinatorsForTop3 as $coordinator) {
                // Get coordinator's own performance
                $coordinatorPerformance = PerformanceAnalysis::where('user_id', $coordinator->id)
                    ->forMonth($year, $month)
                    ->first();
                
                $coordinatorApi = $coordinatorPerformance ? (float)$coordinatorPerformance->api : 0;
                
                // Get district directors under this coordinator
                $districtDirectors = $coordinator->subordinates()->whereHas('roles', function($query) {
                    $query->where('name', 'JuniorDistrictDirector');
                })->get();
                
                $districtDirectorsApi = 0;
                $teamDirectorsApi = 0;
                $consultantsApi = 0;
                
                // Calculate API for each district director and their subordinates
                foreach ($districtDirectors as $districtDirector) {
                    // Get district director's own performance
                    $districtDirectorPerformance = PerformanceAnalysis::where('user_id', $districtDirector->id)
                        ->forMonth($year, $month)
                        ->first();
                    
                    $districtDirectorsApi += $districtDirectorPerformance ? (float)$districtDirectorPerformance->api : 0;
                    
                    // Get team directors under this district director
                    $teamDirectors = $districtDirector->subordinates()->whereHas('roles', function($query) {
                        $query->where('name', 'TeamDirector');
                    })->get();
                    
                    // Calculate API for each team director and their consultants
                    foreach ($teamDirectors as $teamDirector) {
                        // Get team director's own performance
                        $teamDirectorPerformance = PerformanceAnalysis::where('user_id', $teamDirector->id)
                            ->forMonth($year, $month)
                            ->first();
                        
                        $teamDirectorsApi += $teamDirectorPerformance ? (float)$teamDirectorPerformance->api : 0;
                        
                        // Get consultants under this team director
                        $consultants = $teamDirector->subordinates()->whereHas('roles', function($query) {
                            $query->where('name', 'Consultant');
                        })->get();
                        
                        $consultantIds = $consultants->pluck('id')->toArray();
                        $consultantPerformances = PerformanceAnalysis::whereIn('user_id', $consultantIds)
                            ->forMonth($year, $month)
                            ->get();
                        
                        $consultantsApi += $consultantPerformances->sum('api');
                    }
                }
                
                // Total API (coordinator + district directors + team directors + consultants)
                $totalApi = $coordinatorApi + $districtDirectorsApi + $teamDirectorsApi + $consultantsApi;
                
                $globalTopPerformers->push([
                    'id' => $coordinator->id,
                    'api' => $totalApi,
                    'user' => [
                        'id' => $coordinator->id,
                        'name' => $coordinator->name
                    ]
                ]);
            }
            
            $globalTopPerformers = $globalTopPerformers
                ->sortByDesc('api')
                ->take(3)
                ->values();
                
        } elseif (str_contains($path, 'diretor-operacoes')) {
            // Get top operations directors with their team totals (GLOBAL - all operations directors from platform)
            $allOperationsDirectorsForTop3 = User::whereHas('roles', function($query) {
                $query->where('name', 'OperationsDirector');
            })->with(['roles', 'subordinates'])->get();
            
            $globalTopPerformers = collect();
            foreach ($allOperationsDirectorsForTop3 as $operationsDirector) {
                // Get operations director's own performance
                $operationsDirectorPerformance = PerformanceAnalysis::where('user_id', $operationsDirector->id)
                    ->forMonth($year, $month)
                    ->first();
                
                $operationsDirectorApi = $operationsDirectorPerformance ? (float)$operationsDirectorPerformance->api : 0;
                
                // Get coordinators under this operations director
                $coordinators = $operationsDirector->subordinates()->whereHas('roles', function($query) {
                    $query->where('name', 'Coordinator');
                })->get();
                
                $coordinatorsApi = 0;
                $districtDirectorsApi = 0;
                $teamDirectorsApi = 0;
                $consultantsApi = 0;
                
                // Calculate API for each coordinator and their subordinates
                foreach ($coordinators as $coordinator) {
                    // Get coordinator's own performance
                    $coordinatorPerformance = PerformanceAnalysis::where('user_id', $coordinator->id)
                        ->forMonth($year, $month)
                        ->first();
                    
                    $coordinatorsApi += $coordinatorPerformance ? (float)$coordinatorPerformance->api : 0;
                    
                    // Get district directors under this coordinator
                    $districtDirectors = $coordinator->subordinates()->whereHas('roles', function($query) {
                        $query->where('name', 'JuniorDistrictDirector');
                    })->get();
                    
                    // Calculate API for each district director and their subordinates
                    foreach ($districtDirectors as $districtDirector) {
                        // Get district director's own performance
                        $districtDirectorPerformance = PerformanceAnalysis::where('user_id', $districtDirector->id)
                            ->forMonth($year, $month)
                            ->first();
                        
                        $districtDirectorsApi += $districtDirectorPerformance ? (float)$districtDirectorPerformance->api : 0;
                        
                        // Get team directors under this district director
                        $teamDirectors = $districtDirector->subordinates()->whereHas('roles', function($query) {
                            $query->where('name', 'TeamDirector');
                        })->get();
                        
                        // Calculate API for each team director and their consultants
                        foreach ($teamDirectors as $teamDirector) {
                            // Get team director's own performance
                            $teamDirectorPerformance = PerformanceAnalysis::where('user_id', $teamDirector->id)
                                ->forMonth($year, $month)
                                ->first();
                            
                            $teamDirectorsApi += $teamDirectorPerformance ? (float)$teamDirectorPerformance->api : 0;
                            
                            // Get consultants under this team director
                            $consultants = $teamDirector->subordinates()->whereHas('roles', function($query) {
                                $query->where('name', 'Consultant');
                            })->get();
                            
                            $consultantIds = $consultants->pluck('id')->toArray();
                            $consultantPerformances = PerformanceAnalysis::whereIn('user_id', $consultantIds)
                                ->forMonth($year, $month)
                                ->get();
                            
                            $consultantsApi += $consultantPerformances->sum('api');
                        }
                    }
                }
                
                // Total API (operations director + coordinators + district directors + team directors + consultants)
                $totalApi = $operationsDirectorApi + $coordinatorsApi + $districtDirectorsApi + $teamDirectorsApi + $consultantsApi;
                
                $globalTopPerformers->push([
                    'id' => $operationsDirector->id,
                    'api' => $totalApi,
                    'user' => [
                        'id' => $operationsDirector->id,
                        'name' => $operationsDirector->name
                    ]
                ]);
            }
            
            $globalTopPerformers = $globalTopPerformers
                ->sortByDesc('api')
                ->take(3)
                ->values();
                
        } elseif (str_contains($path, 'consultores')) {
            // Get top consultants (individual performance only)
            $globalTopPerformers = PerformanceAnalysis::getTopPerformers($consultantIds, $year, $month, 3);
        }

        // Check if a specific member is selected
        $selectedMemberId = $request->get('member');
        $selectedMember = null;
        $selectedMemberPerformance = null;
        $isViewingAsSupervisor = false;
        
        if ($selectedMemberId) {
            // Find the selected member across all categories
            $selectedMember = collect()
                ->merge($districtDirectorsWithPerformance)
                ->merge($directorsWithPerformance)
                ->merge($consultantsWithPerformance)
                ->merge($coordinatorsWithPerformance)
                ->merge($operationsDirectorWithPerformance)
                ->firstWhere('id', $selectedMemberId);
                
            if ($selectedMember) {
                $selectedMemberPerformance = $selectedMember['current_performance'];
                $isViewingAsSupervisor = $user->canViewUserPerformance($selectedMemberId);
            }
        }

        // Determine reference based on the current route
        $reference = 'district-directors'; // default
        if (str_contains($path, 'diretor-operacoes')) {
            $reference = 'operations-director';
        } elseif (str_contains($path, 'coordenadores')) {
            $reference = 'coordinators';
        } elseif (str_contains($path, 'diretores') && !str_contains($path, 'diretores-distrito')) {
            $reference = 'directors';
        } elseif (str_contains($path, 'consultores')) {
            $reference = 'consultants';
        } elseif (str_contains($path, 'pessoal')) {
            $reference = 'personal';
        }

        $props = [
            'reference' => $reference,
            'currentAnalysis' => $currentAnalysis,
            'currentMonth' => $month,
            'currentYear' => $year,
            'userRole' => $user_role,
            // Role-specific data
            'districtDirectors' => $districtDirectorsWithPerformance,
            'directors' => $directorsWithPerformance,
            'consultants' => $consultantsWithPerformance,
            'coordinators' => $coordinatorsWithPerformance,
            'operationsDirector' => $operationsDirectorWithPerformance,
            // Selected member data
            'selectedMember' => $selectedMember,
            'selectedMemberPerformance' => $selectedMemberPerformance,
            'isViewingAsSupervisor' => $isViewingAsSupervisor,
            // Global top performers
            'globalTopPerformers' => $globalTopPerformers,
            // Team data for individual views
            'teamMembers' => collect()
                ->merge($coordinatorsWithPerformance)
                ->merge($operationsDirectorWithPerformance)
                ->merge($districtDirectorsWithPerformance)
                ->merge($directorsWithPerformance)
                ->merge($consultantsWithPerformance)
                ->merge($supervisorsWithPerformance)
                ->unique('id') // Remove duplicates based on user ID
                ->values() // Reset array keys
                ->toArray(), // Convert to array for frontend
        ];

        return Inertia::render('PerformanceAnalysis/ManagementPage', $props);
    }

    public function managementPage(Request $request)
    {
        $user_role = Auth::user()->roles->first()?->name;
        /** @var User $user */
        $user = Auth::user();

        // Only allow Coordinator, OperationsDirector, and CEO roles
        if (!in_array($user_role, ['Coordinator', 'OperationsDirector', 'CEO'])) {
            abort(403, 'Acesso negado');
        }

        // Get year and month from request, default to current month/year
        $year = $request->get('year', now()->year);
        $month = $request->get('month', now()->month);
        
        // If month and year are not provided in the URL, redirect to include them
        if (!$request->has('month') || !$request->has('year')) {
            $currentYear = now()->year;
            $currentMonth = now()->month;
            
            // Preserve existing query parameters (like member)
            $queryParams = $request->query();
            $queryParams['month'] = $currentMonth;
            $queryParams['year'] = $currentYear;
            
            return redirect()->route($request->route()->getName(), $queryParams);
        }
        
        // Validate year and month
        if ($month < 1 || $month > 12) {
            abort(404, 'Mês inválido');
        }

        $currentYear = now()->year;
        if ($year > $currentYear || ($year === $currentYear && $month > now()->month)) {
            abort(404, 'Não é possível visualizar análises futuras');
        }

        // Use the helper method to render management page
        return $this->renderManagementPage($request, [], $user_role, $year, $month);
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
            'reference' => 'personal',
            'currentAnalysis' => $historicalAnalysis,
            'currentMonth' => $month,
            'currentYear' => $year,
            'readonly' => true,
            'isHistorical' => true,
            'userRole' => $user_role
        ];

        // Define which roles have specific pages
        $availablePages = ['Consultant', 'TeamDirector', 'JuniorDistrictDirector'];
        
        // Use specific page if available, otherwise use default
        $page = in_array($user_role, $availablePages) ? $user_role : 'Default';

        return Inertia::render('PerformanceAnalysis/' . $page, $props);
    }
}

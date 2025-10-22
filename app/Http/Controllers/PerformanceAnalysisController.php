<?php

namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\PerformanceAnalysis;
use App\Models\User;
use Inertia\Inertia;

class PerformanceAnalysisController extends Controller
{
    public function index(Request $request)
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
                abort(404, 'Membro não encontrado');
            }

            // Check if current user can view this member's analysis
            if (!$user->canViewUserPerformance($memberId)) {
                abort(403, 'Não tem permissão para visualizar esta análise');
            }

            // Use the unified PerformanceAnalysisPage for all cases
            return $this->renderPerformanceAnalysisPage($request, $user_role, $year, $month);
        }

        // Use the unified management page for ALL roles
        return $this->renderPerformanceAnalysisPage($request, $user_role, $year, $month);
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

        return redirect()->route('performance.analysis');
    }


    private function renderPerformanceAnalysisPage(Request $request, $user_role, $year, $month)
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

        // Determine which top performers to show based on user role and selected member
        $selectedMemberId = $request->get('member');
        $selectedMember = null;

        if ($selectedMemberId) {
            // Find the selected member to determine their role
            $selectedMember = collect()
                ->merge($districtDirectorsWithPerformance)
                ->merge($directorsWithPerformance)
                ->merge($consultantsWithPerformance)
                ->merge($coordinatorsWithPerformance)
                ->merge($operationsDirectorWithPerformance)
                ->firstWhere('id', $selectedMemberId);
        }

        // Determine the role to show top performers for
        $roleToShow = null;
        if ($selectedMember) {
            $roleToShow = $selectedMember['role_name'];
        } else {
            // If no member selected, show top performers for user's direct subordinates
            $userRole = $user->roles->first()?->name;
            switch ($userRole) {
                case 'CEO':
                    $roleToShow = 'OperationsDirector';
                    break;
                case 'OperationsDirector':
                    $roleToShow = 'Coordinator';
                    break;
                case 'Coordinator':
                    $roleToShow = 'JuniorDistrictDirector';
                    break;
                case 'JuniorDistrictDirector':
                    $roleToShow = 'TeamDirector';
                    break;
                case 'TeamDirector':
                    $roleToShow = 'Consultant';
                    break;
                default:
                    $roleToShow = 'Consultant';
                    break;
            }
        }

        // Get global top performers based on determined role
        switch ($roleToShow) {
            case 'JuniorDistrictDirector':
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
                break;

            case 'TeamDirector':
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
                break;

            case 'Coordinator':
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
                break;

            case 'OperationsDirector':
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
                break;

            case 'Consultant':
                // Get top consultants (individual performance only)
                $globalTopPerformers = PerformanceAnalysis::getTopPerformers($consultantIds, $year, $month, 3);
                break;

            default:
                // Default to consultants if role not recognized
                $globalTopPerformers = PerformanceAnalysis::getTopPerformers($consultantIds, $year, $month, 3);
                break;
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

        // Unified structure - always start with 'equipa' tab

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
            'reference' => 'equipa', // Always start with 'equipa' tab for unified structure
            'currentAnalysis' => $currentAnalysis,
            'currentMonth' => $month,
            'currentYear' => $year,
            'readonly' => false,
            'isHistorical' => false,
            'userRole' => $user_role,
            // Team data - all roles get access to all data for hierarchical navigation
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
            // Team data for hierarchical navigation - unified collection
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

        return Inertia::render('PerformanceAnalysis/PerformanceAnalysisPage', $props);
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

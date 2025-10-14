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
        
        // Use specific page if available, otherwise use default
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
                // Get all consultants from the platform
                $allConsultants = User::whereHas('roles', function($query) {
                    $query->where('name', 'Consultant');
                })->get();
                
                $allConsultantIds = $allConsultants->pluck('id')->toArray();
                $globalTopPerformers = PerformanceAnalysis::getTopPerformers($allConsultantIds, $year, $month, 3);
            } elseif (str_contains($path, 'diretores') && $user_role === 'JuniorDistrictDirector') {
                // Get all team directors from the platform with their team totals
                $allTeamDirectors = User::whereHas('roles', function($query) {
                    $query->where('name', 'TeamDirector');
                })->with('subordinates')->get();
                
                $globalTopPerformers = collect();
                foreach ($allTeamDirectors as $director) {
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

        // Define which roles have specific pages
        $availablePages = ['Consultant', 'TeamDirector', 'JuniorDistrictDirector'];
        
        // Use specific page if available, otherwise use default
        $page = in_array($user_role, $availablePages) ? $user_role : 'Default';

        return Inertia::render('PerformanceAnalysis/' . $page, $props);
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
            'isHistorical' => true
        ];

        // Define which roles have specific pages
        $availablePages = ['Consultant', 'TeamDirector', 'JuniorDistrictDirector'];
        
        // Use specific page if available, otherwise use default
        $page = in_array($user_role, $availablePages) ? $user_role : 'Default';

        return Inertia::render('PerformanceAnalysis/' . $page, $props);
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RealEstateLead;
use App\Models\User;
use App\Models\House;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;

class RealEstateAnalyticsController extends Controller
{
    /**
     * Display real estate analytics dashboard.
     */
    public function index(Request $request)
    {
        // Get date range from request, default to current calendar month
        $startDate = $request->input('start_date', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfMonth()->format('Y-m-d'));
        
        // Parse dates
        $startDateTime = \Carbon\Carbon::parse($startDate)->startOfDay();
        $endDateTime = \Carbon\Carbon::parse($endDate)->endOfDay();
        
        // Base query with date range filter
        $baseQuery = RealEstateLead::whereBetween('created_at', [$startDateTime, $endDateTime]);

        // Get leads per agent
        $leadsPerAgent = (clone $baseQuery)
            ->select('agent_id', DB::raw('count(*) as total_leads'))
            ->with('agent:id,name,email')
            ->groupBy('agent_id')
            ->orderBy('total_leads', 'desc')
            ->get()
            ->map(function ($item) {
                return [
                    'agent_id' => $item->agent_id,
                    'agent_name' => $item->agent ? $item->agent->name : 'N/A',
                    'agent_email' => $item->agent ? $item->agent->email : null,
                    'total_leads' => $item->total_leads,
                ];
            });

        // Get leads per property
        $leadsPerProperty = (clone $baseQuery)
            ->select('house_id', DB::raw('count(*) as total_leads'))
            ->with('house:id,title,location,property_type')
            ->groupBy('house_id')
            ->orderBy('total_leads', 'desc')
            ->limit(10)
            ->get()
            ->map(function ($item) {
                return [
                    'house_id' => $item->house_id,
                    'house_title' => $item->house ? ($item->house->title ?: $item->house->property_type . ' em ' . $item->house->location) : 'N/A',
                    'total_leads' => $item->total_leads,
                ];
            });

        // Get leads by source
        $leadsBySource = (clone $baseQuery)
            ->select('source', DB::raw('count(*) as total_leads'))
            ->groupBy('source')
            ->orderBy('total_leads', 'desc')
            ->get();

        // Get leads over time (within date range)
        $leadsOverTime = (clone $baseQuery)
            ->select(DB::raw('DATE(created_at) as date'), DB::raw('count(*) as total_leads'))
            ->groupBy('date')
            ->orderBy('date', 'asc')
            ->get();

        // Total leads (within date range)
        $totalLeads = (clone $baseQuery)->count();

        return Inertia::render('Admin/RealEstate/Analytics', [
            'leadsPerAgent' => $leadsPerAgent,
            'leadsPerProperty' => $leadsPerProperty,
            'leadsBySource' => $leadsBySource,
            'leadsOverTime' => $leadsOverTime,
            'totalLeads' => $totalLeads,
            'startDate' => $startDate,
            'endDate' => $endDate,
        ]);
    }
}

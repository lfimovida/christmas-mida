<?php

namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;


use Inertia\Inertia;

class PerformanceAnalysisController extends Controller
{
    public function index()
    {
        $user_role = Auth::user()->getRoleNames()->first();

        $props = [
            'reference' => 'personal'
        ];

        return Inertia::render('PerformanceAnalysis/' . $user_role, $props);
    }

    public function personalPerformanceAnalysisPost(Request $request)
    {
        return Inertia::render('AnalisePerformance/Consultor');
    }

    public function teamPerformanceAnalysis()
    {
        $user_role = Auth::user()->getRoleNames()->first();

        $props = [
            'reference' => 'team'
        ];
        return Inertia::render('PerformanceAnalysis/' . $user_role, $props);
    }
}

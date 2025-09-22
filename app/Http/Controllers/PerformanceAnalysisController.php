<?php

namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;


use Inertia\Inertia;

class PerformanceAnalysisController extends Controller
{
    public function index()
    {
        $user_role = Auth::user()->roles->first()?->name;

        $props = [
            'reference' => 'personal'
        ];

        // Define which roles have specific pages
        $availablePages = ['Consultant', 'TeamDirector'];
        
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
    }

    public function teamPerformanceAnalysis()
    {
        $user_role = Auth::user()->roles->first()?->name;

        $props = [
            'reference' => 'team'
        ];

        // Define which roles have specific pages
        $availablePages = ['Consultant', 'TeamDirector'];
        
        // Use specific page if available, otherwise use default
        $page = in_array($user_role, $availablePages) ? $user_role : 'Default';

        return Inertia::render('PerformanceAnalysis/' . $page, $props);
    }
}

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
        $user_role = Auth::user()->getRoleNames()->first();

        $props = [
            'reference' => 'team'
        ];
        return Inertia::render('PerformanceAnalysis/' . $user_role, $props);
    }
}

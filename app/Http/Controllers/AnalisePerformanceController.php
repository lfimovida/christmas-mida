<?php

namespace App\Http\Controllers;
use Illuminate\Http\Request;

use Inertia\Inertia;

class AnalisePerformanceController extends Controller
{
    public function index()
    {
        return Inertia::render('AnalisePerformance/Consultor');
    }

    public function personalPerformanceAnalysisPost(Request $request)
    {
        return Inertia::render('AnalisePerformance/Consultor');
    }
}

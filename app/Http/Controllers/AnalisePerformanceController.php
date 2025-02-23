<?php

namespace App\Http\Controllers;

use Inertia\Inertia;

class AnalisePerformanceController extends Controller
{
    public function __invoke()
    {
        return Inertia::render('AnalisePerformance/Consultor');
    }
}

<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class CalendarController extends Controller
{
    public function __invoke()
    {
        $user = Auth::user();
        
        // Get monthly objectives from user's dashboard data
        $monthlyObjective = [
            'funding' => 210000, // Default value, should be fetched from user's objectives
            'api' => 21000, // Default value, should be fetched from user's objectives
        ];
        
        return Inertia::render('Calendar/CalendarDisplay', [
            'monthlyObjective' => $monthlyObjective
        ]);
    }
}

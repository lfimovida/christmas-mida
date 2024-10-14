<?php

namespace App\Http\Controllers;

use Inertia\Inertia;

class CalendarController extends Controller
{
    public function __invoke()
    {
        return Inertia::render('Calendar/CalendarDisplay');
    }
}

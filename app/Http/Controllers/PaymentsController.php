<?php

namespace App\Http\Controllers;

use Inertia\Inertia;

class PaymentsController extends Controller
{

    public function internal()
    {
        return Inertia::render('Payments/internal');
    }

    public function consultant()
    {

        return Inertia::render('Payments/consultant');
    }
}

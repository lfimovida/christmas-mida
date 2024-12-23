<?php

namespace App\Http\Controllers;

use Inertia\Inertia;


class SimulateController extends Controller
{
    public function index()
    {
        return Inertia::render('Simulate/Index');
    }
    public function vp()
    {
        $props = [
            'title' => 'Simular VP',
            'type' => 'vp'
        ];

        return Inertia::render('Simulate/Index', $props);
    }
    public function vh()
    {
        $props = [
            'title' => 'Simular VH',
            'type' => 'vh'
        ];

        return Inertia::render('Simulate/Index', $props);
    }
    public function health()
    {
        $props = [
            'title' => 'Simular health',
            'type' => 'health'
        ];

        return Inertia::render('Simulate/Index', $props);
    }
}

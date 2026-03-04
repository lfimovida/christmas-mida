<?php

namespace App\Http\Controllers;

use App\Models\User;
use Inertia\Inertia;

class PdeadsEligibleController extends Controller
{
    public function index()
    {
        $consultants = User::role('Consultant')
            ->whereNotNull('pdeads_eligible_at')
            ->withCount(['policies as active_policies_count' => fn($q) => $q->whereNull('cancel_date')])
            ->orderBy('pdeads_eligible_at', 'desc')
            ->paginate(50);

        $consultants->through(fn(User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'pdeads_eligible_at' => $user->pdeads_eligible_at?->format('d/m/Y H:i'),
            'active_policies_count' => $user->active_policies_count,
        ]);

        return Inertia::render('Admin/PdeadsEligible', [
            'consultants' => $consultants,
        ]);
    }
}

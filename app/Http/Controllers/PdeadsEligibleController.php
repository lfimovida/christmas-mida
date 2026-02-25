<?php

namespace App\Http\Controllers;

use App\Models\Policy;
use App\Models\User;
use Inertia\Inertia;

class PdeadsEligibleController extends Controller
{
    public function index()
    {
        $consultants = User::role('Consultant')
            ->whereNotNull('pdeads_eligible_at')
            ->orderBy('pdeads_eligible_at', 'desc')
            ->get()
            ->map(function (User $user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'pdeads_eligible_at' => $user->pdeads_eligible_at?->format('d/m/Y H:i'),
                    'active_policies_count' => Policy::where('user_id', $user->id)
                        ->whereNull('cancel_date')
                        ->count(),
                ];
            });

        return Inertia::render('Admin/PdeadsEligible', [
            'consultants' => $consultants,
        ]);
    }
}

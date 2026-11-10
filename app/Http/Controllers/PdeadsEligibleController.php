<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\PdeadsRenewal;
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

        // LF-1654 — «Renovação PDEADS» na mesma página (mesma rota e mesmos
        // cargos): expirados, a expirar dentro da janela de aviso e «feito sem
        // data». Os campos do registo de avisos ficam de fora.
        $renewals = collect(PdeadsRenewal::buckets())
            ->map(fn (array $rows) => array_map(fn (array $row) => [
                'id' => $row['id'],
                'name' => $row['name'],
                'role' => $row['role'],
                'course_on' => $row['course_on'],
                'expires_on' => $row['expires_on'],
                'days_left' => $row['days_left'],
            ], $rows))
            ->all();

        return Inertia::render('Admin/PdeadsEligible', [
            'consultants' => $consultants,
            'renewals' => $renewals + [
                'validity_months' => PdeadsRenewal::validityMonths(),
                'warning_days' => PdeadsRenewal::warningDays(),
            ],
        ]);
    }
}

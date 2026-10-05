<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class PaymentsController extends Controller
{

    /**
     * Get users grouped by role for payments pages
     */
    private function getUsersByGroups()
    {
        // Get internos - users marked as interno
        $internos = User::where('is_interno', true)
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            })
            ->values(); // Ensure it's a proper array, not a collection

        $coordinators = User::whereHas('roles', function($query) {
                $query->where('name', 'Coordinator');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $teamDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'TeamDirector');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $juniorDistrictDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'JuniorDistrictDirector');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $nationalCoordinators = User::whereHas('roles', function($query) {
                $query->where('name', 'NationalCoordinator');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $operationsDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'OperationsDirector');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $administrativeCoordinators = User::whereHas('roles', function($query) {
                $query->where('name', 'AdministrativeCoordinator');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $financialDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'FinancialDirector');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $consultants = User::whereHas('roles', function($query) {
                $query->where('name', 'Consultant');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $ceos = User::whereHas('roles', function($query) {
                $query->where('name', 'CEO');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $marketingDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'MarketingDirector');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $academyDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'AcademyDirector');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $creditManagers = User::whereHas('roles', function($query) {
                $query->where('name', 'CreditManager');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $northCoordinators = User::whereHas('roles', function($query) {
                $query->where('name', 'NorthCoordinator');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $southCoordinators = User::whereHas('roles', function($query) {
                $query->where('name', 'SouthCoordinator');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        $inactive = User::whereHas('roles', function($query) {
                $query->where('name', 'Inactive');
            })
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            });

        return [
            'groups' => [
                'internos' => $internos,
                'c' => $coordinators,
                'consultant' => $consultants,
                'de' => $teamDirectors,
                'ddj' => $juniorDistrictDirectors,
                'cn' => $nationalCoordinators,
                'do' => $operationsDirectors,
                'da' => $administrativeCoordinators,
                'df' => $financialDirectors,
                'ceo' => $ceos,
                'md' => $marketingDirectors,
                'ad' => $academyDirectors,
                'cm' => $creditManagers,
                'nc' => $northCoordinators,
                'sc' => $southCoordinators,
                'inactive' => $inactive
            ]
        ];
    }

    public function internal()
    {
        // For internos, only get users marked as interno (no groups)
        // Use the exact same query logic as getUsersByGroups() to ensure consistency
        $internos = User::where('is_interno', true)
            ->with('roles')
            ->get()
            ->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                    'photo' => $user->photo ?? null
                ];
            })
            ->values() // Ensure it's a proper array, not a collection
            ->toArray(); // Convert to array for Inertia

        return Inertia::render('Payments/internal', [
            'internos' => $internos
        ]);
    }

    public function consultant()
    {
        // LF-100197 (decisão do André, 29/09) — a Direção Financeira volta a
        // ver o grupo «Internos», como quem mais abre esta página. Antes era a
        // única a quem ele era tirado.
        $resultados = $this->getUsersByGroups();

        return Inertia::render('Payments/consultant', [
            'resultados' => $resultados
        ]);
    }

    /**
     * LF-286 — página «Os meus recibos» do utilizador interno. Os dados vêm de
     * GET /api/my-salaries, que só devolve os pagamentos do próprio.
     */
    public function myReceipts()
    {
        return Inertia::render('Payments/MyReceipts');
    }
}

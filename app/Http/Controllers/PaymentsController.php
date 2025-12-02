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
        // Get users by role groups
        $internos = User::whereHas('roles', function($query) {
                $query->whereIn('name', [
                    'CEO',
                    'OperationsDirector',
                    'FinancialDirector',
                    'MarketingDirector',
                    'AcademyDirector',
                    'CreditManager',
                    'AdministrativeCoordinator'
                ]);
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

        return [
            'groups' => [
                'internos' => $internos,
                'c' => $coordinators,
                'de' => $teamDirectors,
                'ddj' => $juniorDistrictDirectors,
                'cn' => $nationalCoordinators,
                'do' => $operationsDirectors,
                'da' => $administrativeCoordinators,
                'df' => $financialDirectors
            ]
        ];
    }

    public function internal()
    {
        $resultados = $this->getUsersByGroups();

        return Inertia::render('Payments/internal', [
            'resultados' => $resultados
        ]);
    }

    public function consultant()
    {
        $resultados = $this->getUsersByGroups();

        return Inertia::render('Payments/consultant', [
            'resultados' => $resultados
        ]);
    }
}

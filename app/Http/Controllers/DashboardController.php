<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;


class DashboardController extends Controller
{
    public function index()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $content = 'people';

        return Inertia::render('Dashboard/' . $user_role, ['reference' => $content]);
    }

    public function analyse()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $content = 'analyse';
        $resultados = [
            'dash' => [
                'cancelados' => [20, 22, 21, 21, 22, 23, 24, 22, 10, 8, 8, 5],
                'recuperados' => [21, 23, 20, 19, 20, 21, 25, 22, 12, 10, 7, 8],
                'labels' => ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
            ],
            'weeks' => [
                'week' => ["1ª Semana", "2ª Semana", "3ª Semana", "4ª Semana"],
                'cancelados' => [6, 3, 9, 9],
                'recuperados' => [6, 3, 9, 9]
            ],
            'bignumbers' => [
                ['label' => 'Emissões Aceitas', 'value' => '105'],
                ['label' => 'Emissões Pendentes de Resposta', 'value' => '023'],
                ['label' => 'Emissões Não Aceites', 'value' => '087']
            ]
        ];

        return Inertia::render('Dashboard/' . $user_role, ['reference' => $content, 'resultados' => $resultados]);
    }
}

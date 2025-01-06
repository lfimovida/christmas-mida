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
        $roles_reference_map = config('lf.role_reference');

        $role_reference = $roles_reference_map[$user_role];
        if ($role_reference != 'people') {
            $target_route = "dashboard." . $role_reference;
            return redirect()->intended(route($target_route));
        }

        $props = [
            'role' => $user_role,
            'reference' => 'people'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    public function analyse()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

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

        $props = [
            'role' => $user_role,
            'reference' => 'analyse',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function leads()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $resultados = [
            'recrutamento' => [
                ['title' => 'Preenchimento de Formulário', 'value' => '105'],
                ['title' => 'Aprovados para Apresentação', 'value' => '46'],
                ['title' => 'Atenderam a 1º Contacto', 'value' => '46'],
                ['title' => 'Receberam 2º Contacto', 'value' => '43'],
                ['title' => 'Participaram na Apresentação', 'value' => '24'],
                ['title' => 'Inscreveram-se na L&F', 'value' => '21']
            ],
            'produto' => [
                ['title' => 'Preenchimento de Formulário', 'value' => '105'],
                ['title' => 'Aprovados para Apresentação', 'value' => '46'],
                ['title' => 'Atenderam a 1º Contacto', 'value' => '46'],
                ['title' => 'Receberam 2º Contacto', 'value' => '43'],
                ['title' => 'Participaram na Apresentação', 'value' => '24'],
                ['title' => 'Inscreveram-se na L&F', 'value' => '21']
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'leads',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    public function contracts()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $resultados = [
            'porcargo' => [
                ['label' => 'Contratos Finalizados', 'value' => '12'],
                ['label' => 'Contratos Pendentes', 'value' => '03'],
                ['label' => 'Contratos Rejeitados/ Cancelados', 'value' => '02']
            ],
            'mediadores' => [
                ['label' => 'Contratos Finalizados', 'value' => '12'],
                ['label' => 'Contratos Pendentes', 'value' => '03'],
                ['label' => 'Contratos Rejeitados/ Cancelados', 'value' => '02']
            ],
            'pdeads' => [
                ['label' => 'Contratos Finalizados', 'value' => '12'],
                ['label' => 'Contratos Pendentes', 'value' => '03'],
                ['label' => 'Contratos Rejeitados/ Cancelados', 'value' => '02']
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'contracts',
            'resultados' => $resultados
        ];


        return Inertia::render('Dashboard/Index', $props);
    }

    public function team()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'team'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    public function ddjs()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'ddjs'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function des()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'des'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function cs()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'cs'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    public function payments()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'payments'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function expenses()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);
        $resultados = [
            'dash' => [
                'cancelados' => [20, 22, 21, 21, 22, 23, 24, 22, 10, 8, 8, 5],
                'recuperados' => [21, 23, 20, 19, 20, 21, 25, 22, 12, 10, 7, 8],
                'labels' => ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'expenses',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function total()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'total'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function charges()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $resultados = [
            'apolices_recibo_cobranca' => [
                ['label' => 'Apólices', 'value' => '12'],
                ['label' => 'Recibos', 'value' => '03'],
                ['label' => 'Valores', 'value' => '1202€']
            ],
            'apolices_anulacao' => [
                ['label' => 'Apólices', 'value' => '12'],
                ['label' => 'Recibos', 'value' => '03'],
                ['label' => 'Valores', 'value' => '1202€']
            ],
            'recibos_cobrados' => [
                ['label' => 'Apólices', 'value' => '12'],
                ['label' => 'Recibos', 'value' => '03'],
                ['label' => 'Valores', 'value' => '1202€']
            ],
            'recibos_anulados' => [
                ['label' => 'Apólices', 'value' => '12'],
                ['label' => 'Recibos', 'value' => '03'],
                ['label' => 'Valores', 'value' => '1202€']
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'charges',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
}

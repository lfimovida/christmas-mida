<?php

namespace Database\Seeders;

use App\Models\PolicyStatus;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class PolicyStatusSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $list = collect(
            [
                'SuperAdmin' => 'Ativas',
                'Consultant' => 'Consultor(a)',
                'TeamDirector' => 'Diretor(a) de Equipa',
                'JuniorDistrictDirector' => 'Diretor(a) de Distrito Júnior',
                'Coordinator' => 'Coordenador(a)',
                'NationalCoordinator' => 'Coordenador(a) Nacional',
                'FinancialDirector' => 'Diretor(a) Financeiro',
                'OperationsDirector' => 'Diretor(a) de Operações',
                'AdministrativeCoordinator' => 'Coordenador(a) Administrativo(a)',
                'MarketingDirector' => 'Diretor(a) de Marketing',
                'CEO' => 'CEO',
                'AcademyDirector' => 'Director(a) da Academia',
                'CreditManager' => 'Gestor(a) de Crédito',
                'Inactive' => 'Inativo(a)',
            ]
        );
        $policy_statuses_list = collect(['Ativas', 'Canceladas']);

        foreach ($policy_statuses_list as $status) {
            PolicyStatus::firstOrCreate([
                'name' => $status,
            ]);
        }
    }
}

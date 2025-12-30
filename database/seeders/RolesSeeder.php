<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RolesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $list = collect(
            [
                'SuperAdmin' => 'Super Admin',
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
                'Trainer' => 'Formador(a)',
                'Trainee' => 'Formando(a)',
                'CreditManager' => 'Gestor(a) de Crédito',
                'Inactive' => 'Inativo(a)',
                'NorthCoordinator' => 'Coordenador(a) Norte',
                'SouthCoordinator' => 'Coordenador(a) Sul',
                'RealEstateManager' => 'Gestor(a) de Imobiliário',
                'RealEstateAgent' => 'Agente Imobiliário',
            ]
        );

        foreach ($list as $key => $value) {
            $role = Role::findOrCreate($key);
            $role->display_name = $value;
            $role->save();
        }
    }
}

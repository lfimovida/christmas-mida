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
                'Consultant' => 'Consultor',
                'TeamDirector' => 'Diretor de Equipa',
                'JuniorDistrictDirector' => 'Diretor de Distrito Júnior',
                'Coordinator' => 'Coordenador',
                'NationalCoordinator' => 'Coordenador Nacional',
                'FinancialDirector' => 'Diretor Financeiro',
                'OperationsDirector' => 'Diretor de Operações',
                'AdministrativeCoordinator' => 'Coordenador Administrativo',
                'MarketingDirector' => 'Diretor de Marketing',
                'CEO' => 'CEO'
            ]
        );

        foreach ($list as $key => $value) {
            $role = Role::findOrCreate($key);
            $role->display_name = $value;
            $role->save();
        }
    }
}

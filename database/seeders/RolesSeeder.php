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
                // Super Gestor(a) de Crédito: sees ALL credit production (the
                // original "Gestor(a) de Crédito" role, kept under the same
                // identifier so existing code/permissions stay untouched).
                'CreditManager' => 'Super Gestor(a) de Crédito',
                // Gestor(a) de Crédito: team-scoped credit manager. Sees only her
                // own + her team's production and earns the credit-team override
                // commission. Supervised by a Super Gestor(a) de Crédito.
                'CreditTeamManager' => 'Gestor(a) de Crédito',
                'Inactive' => 'Inativo(a)',
                'NorthCoordinator' => 'Coordenador(a) Norte',
                'SouthCoordinator' => 'Coordenador(a) Sul',
                'RealEstateManager' => 'Gestor(a) de Imobiliário',
                'RealEstateAgent' => 'Agente Imobiliário',
                // Parceiro(a) de Negócio: external partner/referrer tied to a
                // credit process. Sees only the processes he partners on and the
                // channel communication directed at him; not part of the internal
                // hierarchy.
                'BusinessPartner' => 'Parceiro(a) de Negócio',
            ]
        );

        foreach ($list as $key => $value) {
            $role = Role::findOrCreate($key);
            $role->display_name = $value;
            $role->save();
        }
    }
}

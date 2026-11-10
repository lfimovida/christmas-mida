<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\Concerns\GuardsUserSeeding;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class UsersSeeder extends Seeder
{
    use GuardsUserSeeding;

    /**
     * Uma conta de arranque por papel de direção, para uma base de dados nova
     * de desenvolvimento.
     *
     * LF-100657 (auditoria #9): sem dados pessoais de colaboradores (nomes,
     * NIF, telefone, IBAN, data de nascimento) e sem password no repositório;
     * recusa correr em produção ({@see GuardsUserSeeding}).
     */
    public function run(): void
    {
        $this->assertSafeToSeedUsers();

        $password = $this->seedUserPassword();

        $lfUsers = [
            ['role' => 'SuperAdmin', 'name' => 'Seed SuperAdmin', 'email' => 'seed+superadmin@invalid.example', 'register_date' => Carbon::parse('2024-08-01')],
            ['role' => 'CEO', 'name' => 'Seed CEO', 'email' => 'seed+ceo@invalid.example', 'register_date' => Carbon::parse('2019-03-01')],
            ['role' => 'OperationsDirector', 'name' => 'Seed Diretor de Operações', 'email' => 'seed+do@invalid.example', 'register_date' => Carbon::parse('2019-06-17')],
            ['role' => 'FinancialDirector', 'name' => 'Seed Diretor Financeiro', 'email' => 'seed+df@invalid.example', 'register_date' => Carbon::parse('2019-06-17')],
            ['role' => 'NationalCoordinator', 'name' => 'Seed Coordenador Nacional', 'email' => 'seed+cn@invalid.example', 'register_date' => Carbon::parse('2023-04-18')],
            ['role' => 'MarketingDirector', 'name' => 'Seed Diretor de Marketing', 'email' => 'seed+marketing@invalid.example', 'register_date' => Carbon::parse('2023-08-02')],
        ];

        foreach ($lfUsers as $user) {
            $role = $user['role'];
            unset($user['role']);

            // firstOrCreate, não updateOrCreate: correr de novo cria o que
            // falta e não toca em contas que já existem.
            $userNew = User::firstOrCreate(
                ['email' => $user['email']],
                $user + ['password' => $password, 'api_token' => Str::random(60)]
            );

            $role = Role::where('name', $role)->first();
            $userNew->assignRole($role);
        }
    }
}

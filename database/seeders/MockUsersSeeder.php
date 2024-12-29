<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class MockUsersSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $mockUsers = [
            ['name' => 'Tiago', 'email' => 'lf@admin.com', 'password' => 'lfseguros', 'role' => 'SuperAdmin'],
            ['name' => 'João', 'email' => 'lf@consultor.com', 'password' => 'lfseguros', 'role' => 'Consultant'],
            ['name' => 'Manual', 'email' => 'lf@de.com', 'password' => 'lfseguros', 'role' => 'TeamDirector'],
            ['name' => 'Tobias', 'email' => 'lf@ddj.com', 'password' => 'lfseguros', 'role' => 'JuniorDistrictDirector'],
            ['name' => 'Luís', 'email' => 'lf@coordenador.com', 'password' => 'lfseguros', 'role' => 'Coordinator'],
            ['name' => 'Sá Martinho', 'email' => 'lf@ncoordinator.com', 'password' => 'lfseguros', 'role' => 'NationalCoordinator'],
            ['name' => 'Liliana', 'email' => 'lf@financial.com', 'password' => 'lfseguros', 'role' => 'FinancialDirector'],
            ['name' => 'Tiago', 'email' => 'lf@do.com', 'password' => 'lfseguros', 'role' => 'OperationsDirector'],
            ['name' => 'Teresa', 'email' => 'lf@administrativa.com', 'password' => 'lfseguros', 'role' => 'AdministrativeCoordinator'],
            ['name' => 'Margarida', 'email' => 'lf@marketing.com', 'password' => 'lfseguros', 'role' => 'MarketingDirector'],
            ['name' => 'Francisco', 'email' => 'lf@ceo.com', 'password' => 'lfseguros', 'role' => 'CEO'],
            ['name' => 'Ana', 'email' => 'lf@academia.com', 'password' => 'lfseguros', 'role' => 'AcademyDirector'],
            ['name' => 'Sara', 'email' => 'lf@credito.com', 'password' => 'lfseguros', 'role' => 'CreditManager']

        ];

        foreach ($mockUsers as $user) {
            $userNew = User::firstOrCreate([
                'name' => $user['name'],
                'email' => $user['email'],
                'password' => Hash::make($user['password']),

            ]);
            $role = Role::where('name', $user['role'])->first();
            $userNew->assignRole($role);
        }
    }
}

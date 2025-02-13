<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Faker\Factory as Faker;

class MockUsersSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $mockUsers = [
            ['email' => 'lf@admin.com', 'password' => 'lfseguros', 'role' => 'SuperAdmin'],
            ['email' => 'lf@ddj.com', 'password' => 'lfseguros', 'role' => 'JuniorDistrictDirector'],
            ['email' => 'lf@coordenador.com', 'password' => 'lfseguros', 'role' => 'Coordinator'],
            ['email' => 'lf@ncoordinator.com', 'password' => 'lfseguros', 'role' => 'NationalCoordinator'],
            ['email' => 'lf@financial.com', 'password' => 'lfseguros', 'role' => 'FinancialDirector'],
            ['email' => 'lf@do.com', 'password' => 'lfseguros', 'role' => 'OperationsDirector'],
            ['email' => 'lf@administrativa.com', 'password' => 'lfseguros', 'role' => 'AdministrativeCoordinator'],
            ['email' => 'lf@marketing.com', 'password' => 'lfseguros', 'role' => 'MarketingDirector'],
            ['email' => 'lf@ceo.com', 'password' => 'lfseguros', 'role' => 'CEO'],
            ['email' => 'lf@academia.com', 'password' => 'lfseguros', 'role' => 'AcademyDirector'],
            ['email' => 'lf@credito.com', 'password' => 'lfseguros', 'role' => 'CreditManager'],
            ['email' => 'lf@consultor1.com', 'password' => 'lfseguros', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2023-01-01 00:00:00')],
            ['email' => 'lf@consultor2.com', 'password' => 'lfseguros', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2023-01-10 00:00:00')],
            ['email' => 'lf@consultor3.com', 'password' => 'lfseguros', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2023-01-10 00:00:00')],
            ['email' => 'lf@consultor4.com', 'password' => 'lfseguros', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2023-03-10 00:00:00')],
            ['email' => 'lf@consultor5.com', 'password' => 'lfseguros', 'role' => 'Consultant', 'unlock_start_date' =>  Carbon::parse('2024-04-10 00:00:00')],
            ['email' => 'lf@consultor6.com', 'password' => 'lfseguros', 'role' => 'Consultant','unlock_start_date' =>  Carbon::parse('2023-12-01 00:00:00')],
            ['email' => 'lf@de1.com', 'password' => 'lfseguros', 'role' => 'TeamDirector', 'unlock_start_date' =>  Carbon::parse('2023-01-01 00:00:00'), 'team_unlock_start_date' => Carbon::parse('2023-01-01 00:00:00')],
            ['email' => 'lf@de2.com', 'password' => 'lfseguros', 'role' => 'TeamDirector', 'unlock_start_date' => Carbon::parse('2023-01-01 00:00:00'), 'team_unlock_start_date' => Carbon::parse('2023-01-01 00:00:00')],
        ];

        $faker = Faker::create();

        foreach ($mockUsers as $user) {
            $userNew = User::firstOrCreate([
                'name' => $faker->firstName . " " . $faker->lastName,
                'email' => $user['email'],
                'password' => Hash::make($user['password']),
                'api_token' => Str::random(60),
                'unlock_start_date' => $user['unlock_start_date'] ?? null,
                'team_unlock_start_date' => $user['team_unlock_start_date'] ?? null

            ]);
            $role = Role::where('name', $user['role'])->first();
            $userNew->assignRole($role);
        }
    }
}

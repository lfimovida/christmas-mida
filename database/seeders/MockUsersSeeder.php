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
            ['email' => 'lf@admin.com', 'password' => 'lfseguros2025', 'role' => 'SuperAdmin'],

            ['email' => 'lf@coordenador.com', 'password' => 'lfseguros2025', 'role' => 'Coordinator'],
            ['email' => 'lf@ncoordinator.com', 'password' => 'lfseguros2025', 'role' => 'NationalCoordinator'],

            ['email' => 'lf@financial.com', 'password' => 'lfseguros2025', 'role' => 'FinancialDirector'],

            ['email' => 'lf@do.com', 'password' => 'lfseguros2025', 'role' => 'OperationsDirector'],

            ['email' => 'lf@administrativa.com', 'password' => 'lfseguros2025', 'role' => 'AdministrativeCoordinator'],

            ['email' => 'lf@marketing.com', 'password' => 'lfseguros2025', 'role' => 'MarketingDirector'],

            ['email' => 'lf@ceo.com', 'password' => 'lfseguros2025', 'role' => 'CEO'],

            ['email' => 'lf@academia.com', 'password' => 'lfseguros2025', 'role' => 'AcademyDirector'],

            ['email' => 'lf@credito.com', 'password' => 'lfseguros2025', 'role' => 'CreditManager'],

            #DDJs
            ['email' => 'lf@ddj.com', 'password' => 'lfseguros2025', 'role' => 'JuniorDistrictDirector'],
            ['email' => 'lf@ddj1.com', 'password' => 'lfseguros2025', 'role' => 'JuniorDistrictDirector', 'register_date' =>  Carbon::parse('2023-01-01')],

            #DEs
            ['email' => 'lf@de1.com', 'password' => 'lfseguros2025', 'role' => 'TeamDirector', 'unlock_start_date' =>  Carbon::parse('2023-01-01'), 'supervisor_email' => 'lf@ddj1.com'],
            ['email' => 'lf@de2.com', 'password' => 'lfseguros2025', 'role' => 'TeamDirector', 'unlock_start_date' => Carbon::parse('2023-01-01'), 'supervisor_email' => 'lf@ddj1.com'],


            #Consultores
            ['email' => 'lf@consultor.com', 'password' => 'lfseguros2025', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2022-01-01')],

            ['email' => 'lf@consultor1.com', 'password' => 'lfseguros2025', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2023-01-01'), 'supervisor_email' => 'lf@de1.com'],
            ['email' => 'lf@consultor2.com', 'password' => 'lfseguros2025', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2023-01-10'), 'supervisor_email' => 'lf@de1.com'],
            ['email' => 'lf@consultor3.com', 'password' => 'lfseguros2025', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2023-01-10'), 'supervisor_email' => 'lf@de1.com'],
            ['email' => 'lf@consultor4.com', 'password' => 'lfseguros2025', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2023-03-10'), 'supervisor_email' => 'lf@de1.com'],
            ['email' => 'lf@consultor5.com', 'password' => 'lfseguros2025', 'role' => 'Consultant', 'unlock_start_date' =>  Carbon::parse('2024-04-10'), 'supervisor_email' => 'lf@de1.com'],
            ['email' => 'lf@consultor6.com', 'password' => 'lfseguros2025', 'role' => 'Consultant', 'unlock_start_date' =>  Carbon::parse('2023-12-01'), 'supervisor_email' => 'lf@de1.com'],
        ];

        $faker = Faker::create();
        $registerDate = null;

        foreach ($mockUsers as $user) {
            $registerDate = null;

            if (isset($user['unlock_start_date'])) {
                $registerDate = $user['unlock_start_date'];
            } else if (isset($user['register_date'])) {
                $registerDate = $user['register_date'];
            } else {
                $registerDate = Carbon::now();
            }

            $userNew = User::updateOrCreate(
                ['email' => $user['email']],
                [
                    'name'                  => $faker->firstName . " " . $faker->lastName,
                    'password'              => Hash::make($user['password']),
                    'api_token'             => Str::random(60),
                    'unlock_start_date'     => $user['unlock_start_date'] ?? null,
                    'team_unlock_start_date' => $user['unlock_start_date'] ?? null,
                    'register_date'         => $registerDate,
                    'supervisor_id'         => isset($user['supervisor_email'])
                        ? optional(User::where('email', $user['supervisor_email'])->first())->id
                        : null,
                ]
            );

            $role = Role::where('name', $user['role'])->first();
            $userNew->assignRole($role);
        }
    }
}

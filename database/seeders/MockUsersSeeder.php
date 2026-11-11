<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Faker\Factory as Faker;
use Database\Seeders\Concerns\GuardsUserSeeding;

class MockUsersSeeder extends Seeder
{
    use GuardsUserSeeding;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // LF-100657 (auditoria #9): recusa produção; password de
        // SEED_USER_PASSWORD ou aleatória, nunca do repositório.
        $this->assertSafeToSeedUsers();
        $password = $this->seedUserPassword();

        $mockUsers = [
            ['email' => 'lf@admin.com', 'role' => 'SuperAdmin'],

            ['email' => 'lf@coordenador.com', 'role' => 'Coordinator'],
            ['email' => 'lf@ncoordinator.com', 'role' => 'NationalCoordinator'],

            ['email' => 'lf@financial.com', 'role' => 'FinancialDirector'],

            ['email' => 'lf@do.com', 'role' => 'OperationsDirector'],

            ['email' => 'lf@administrativa.com', 'role' => 'AdministrativeCoordinator'],

            ['email' => 'lf@marketing.com', 'role' => 'MarketingDirector'],

            ['email' => 'lf@ceo.com', 'role' => 'CEO'],

            ['email' => 'lf@academia.com', 'role' => 'AcademyDirector'],

            ['email' => 'lf@credito.com', 'role' => 'CreditManager'],

            #DDJs
            ['email' => 'lf@ddj.com', 'role' => 'JuniorDistrictDirector'],
            ['email' => 'lf@ddj1.com', 'role' => 'JuniorDistrictDirector', 'register_date' =>  Carbon::parse('2023-01-01')],

            #DEs
            ['email' => 'lf@de1.com', 'role' => 'TeamDirector', 'unlock_start_date' =>  Carbon::parse('2023-01-01'), 'supervisor_email' => 'lf@ddj1.com'],
            ['email' => 'lf@de2.com', 'role' => 'TeamDirector', 'unlock_start_date' => Carbon::parse('2023-01-01'), 'supervisor_email' => 'lf@ddj1.com'],


            #Consultores
            ['email' => 'lf@consultor.com', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2022-01-01')],

            ['email' => 'lf@consultor1.com', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2023-01-01'), 'supervisor_email' => 'lf@de1.com'],
            ['email' => 'lf@consultor2.com', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2023-01-10'), 'supervisor_email' => 'lf@de1.com'],
            ['email' => 'lf@consultor3.com', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2023-01-10'), 'supervisor_email' => 'lf@de1.com'],
            ['email' => 'lf@consultor4.com', 'role' => 'Consultant', 'unlock_start_date' => Carbon::parse('2023-03-10'), 'supervisor_email' => 'lf@de1.com'],
            ['email' => 'lf@consultor5.com', 'role' => 'Consultant', 'unlock_start_date' =>  Carbon::parse('2024-04-10'), 'supervisor_email' => 'lf@de1.com'],
            ['email' => 'lf@consultor6.com', 'role' => 'Consultant', 'unlock_start_date' =>  Carbon::parse('2023-12-01'), 'supervisor_email' => 'lf@de1.com'],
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
                    'password'              => $password, // hashed cast handles hashing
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

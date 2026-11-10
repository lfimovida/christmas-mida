<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\Concerns\GuardsUserSeeding;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class RealEstateUsersSeeder extends Seeder
{
    use GuardsUserSeeding;

    /**
     * Duas contas de gestor imobiliário para desenvolvimento.
     *
     * LF-100657 (auditoria #9): sem nomes nem emails de colaboradores e sem
     * password no repositório; recusa correr em produção.
     */
    public function run(): void
    {
        $this->assertSafeToSeedUsers();

        $password = $this->seedUserPassword();

        $users = [
            [
                'name' => 'Seed Gestor Imobiliário 1',
                'email' => 'seed+imobiliario1@invalid.example',
                'role' => 'RealEstateManager',
                'register_date' => Carbon::parse('2024-01-01'),
            ],
            [
                'name' => 'Seed Gestor Imobiliário 2',
                'email' => 'seed+imobiliario2@invalid.example',
                'role' => 'RealEstateManager',
                'register_date' => Carbon::parse('2024-01-01'),
            ],
        ];

        foreach ($users as $userData) {
            $user = User::firstOrCreate(
                ['email' => $userData['email']],
                [
                    'name' => $userData['name'],
                    'password' => $password, // hashed cast handles hashing
                    'api_token' => Str::random(60),
                    'register_date' => $userData['register_date'],
                ]
            );

            $role = Role::where('name', $userData['role'])->first();
            if ($role) {
                $user->assignRole($role);
            }
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RealEstateUsersSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $users = [
            [
                'name' => 'Maria Silva',
                'email' => 'maria.silva@lfimovida.pt',
                'password' => 'lfseguros2025',
                'role' => 'RealEstateManager',
                'register_date' => Carbon::parse('2024-01-01'),
            ],
            [
                'name' => 'João Santos',
                'email' => 'joao.santos@lfimovida.pt',
                'password' => 'lfseguros2025',
                'role' => 'RealEstateManager',
                'register_date' => Carbon::parse('2024-01-01'),
            ],
        ];

        foreach ($users as $userData) {
            $user = User::updateOrCreate(
                ['email' => $userData['email']],
                [
                    'name' => $userData['name'],
                    'password' => Hash::make($userData['password']),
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

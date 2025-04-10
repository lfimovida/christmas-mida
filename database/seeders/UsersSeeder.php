<?php

namespace Database\Seeders;

use App\Models\User;
use Carbon\Carbon;
use App\Models\Role;
use Illuminate\Support\Str;
use Illuminate\Database\Seeder;

class UsersSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $lfUsers = [
            ['name' => 'Tiago José Simões Dias', 'email' => 'informatica@lfimovida.pt', 'password' => 'lfseguros2025', 'role' => 'SuperAdmin', 'birth_date' => Carbon::parse('1989-11-01'), 'taxpayer_number' => '218021879', 'register_date' => Carbon::parse('2024-08-01'), 'api_token' => Str::random(60)],

            ['register_date' => Carbon::parse('2019-03-01'), 'name' => 'Francisco José Meireles Barbosa', 'role' => 'CEO', 'taxpayer_number' => '232316015', 'phone_number' => '913651115', 'email' => 'francisco.barbosa@lfimovida.pt', 'iban' => 'PT50003300004565428481105', 'password' => 'lfseguros2025', 'api_token' => Str::random(60)],

            ['register_date' => Carbon::parse('2019-06-17'), 'name' => 'Tiago João Ribeiro Teixeira', 'role' => 'OperationsDirector', 'taxpayer_number' => '229271731', 'phone_number' => '934536101', 'email' => 'tiago.teixeira@lfimovida.pt', 'iban' => 'PT50004587724032545961067', 'password' => 'lfseguros2025', 'api_token' => Str::random(60)],

            ['register_date' => Carbon::parse('2019-06-17'), 'name' => 'Liliana Maio Meireles', 'role' => 'FinancialDirector', 'phone_number' => '919879795', 'email' => 'liliana.meireles@lfimovida.pt', 'password' => 'lfseguros2025', 'api_token' => Str::random(60)],

            ['register_date' => Carbon::parse('2023-04-18'), 'name' => 'Luis Miguel Samartinho', 'role' => 'NationalCoordinator', 'email' => 'miguel.samartinho@lfimovida.pt', 'password' => 'lfseguros2025', 'api_token' => Str::random(60)],

            ['register_date' => Carbon::parse('2023-08-02'), 'name' => 'Ana Margarida Andrade Ramada', 'role' => 'MarketingDirector', 'taxpayer_number' => '243447817', 'phone_number' => '912009741', 'email' => 'marketing@lfimovida.pt', 'password' => 'lfseguros2025', 'api_token' => Str::random(60)],
        ];

        foreach ($lfUsers as $user) {

            $role = $user['role'];
            unset($user['role']);

            $userNew = User::updateOrCreate(
                ['email' => $user['email']],
                $user
            );

            $role = Role::where('name', $role)->first();
            $userNew->assignRole($role);
        }
    }
}

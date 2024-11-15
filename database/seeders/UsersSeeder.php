<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class UsersSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $list_of_user_emails = 

        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'passoword'
        ]);
    }
}

<?php

namespace Database\Seeders;

use App\Models\Funding;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class MockFundingsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $mockFundings = [
            ['number' => 'LFS.01.001', 'deed_date' => Carbon::parse("2024-01-01"), 'deed_amount' => 100000, 'user_id_email' => 'lf@consultor.com'],
            ['number' => 'LFS.04.001', 'deed_date' => Carbon::parse("2024-04-01"), 'deed_amount' => 100000, 'user_id_email' => 'lf@consultor1.com'],
            ['number' => 'LFS.04.002', 'deed_date' => Carbon::parse("2024-04-01"), 'deed_amount' => 200000, 'user_id_email' => 'lf@consultor2.com'],
            ['number' => 'LFS.04.003', 'deed_date' => Carbon::parse("2024-04-02"), 'deed_amount' => 200000, 'user_id_email' => 'lf@de1.com'],
        ];

        foreach ($mockFundings as $funding) {
            Funding::firstOrCreate([
                'number' => $funding['number'],
                'deed_date' => $funding['deed_date'],
                'deed_amount' => $funding['deed_amount'],
                'user_id' =>  isset($funding['user_id_email']) ? User::where('email', $funding['user_id_email'])->first()->id : null,
            ]);
        }
    }
}

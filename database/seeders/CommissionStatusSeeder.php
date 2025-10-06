<?php

namespace Database\Seeders;

use App\Models\CommissionStatus;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class CommissionStatusSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $policy_statuses_list = collect([

            ['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt'],
            ['name' => 'Pendente de Pagamento', 'slug' => 'pending-payment'],
            ['name' => 'Pago', 'slug' => 'paid'],
            ['name' => 'Cancelado', 'slug' => 'cancelled']
        ]);

        foreach ($policy_statuses_list as $status) {
            CommissionStatus::updateOrCreate(
                [
                    'name' => $status['name'],
                ],
                [
                    'slug' => $status['slug']
                ]
            );
        }
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('general_settings')->insert([
            [
                'key' => 'credit_intermediation_civil_liability_policy_number',
                'value' => '',
                'type' => 'string',
                'description' => 'Nº da apólice de Responsabilidade Civil profissional (Hiscox) apresentada na secção "Informação ao Consumidor" da página de Financiamento.',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'credit_intermediation_civil_liability_policy_valid_until',
                'value' => '',
                'type' => 'string',
                'description' => 'Data de validade da apólice de Responsabilidade Civil (ex: 31/12/2026). Apresentada na secção "Informação ao Consumidor" da página de Financiamento.',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'credit_intermediation_insurance_contracts_number',
                'value' => '',
                'type' => 'string',
                'description' => 'Número dos contratos de seguro (campo 12 da informação ao consumidor) na página de Financiamento.',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'credit_intermediation_insurance_contracts_validity_period',
                'value' => '',
                'type' => 'string',
                'description' => 'Período de validade dos contratos de seguro (campo 13 da informação ao consumidor), ex: "De 01/01/2026 até 31/12/2026".',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('general_settings')
            ->whereIn('key', [
                'credit_intermediation_civil_liability_policy_number',
                'credit_intermediation_civil_liability_policy_valid_until',
                'credit_intermediation_insurance_contracts_number',
                'credit_intermediation_insurance_contracts_validity_period',
            ])
            ->delete();
    }
};

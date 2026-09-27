<?php

namespace Tests\Unit\Commissions;

use Tests\TestCase;

/**
 * LF-100149.
 *
 * A tabela de fatores de fracionamento para comissões (prestações por ano) e a
 * tabela de meses por prestação são duas vistas do mesmo facto. Multiplicadas,
 * têm de dar sempre 12 meses.
 *
 * Foi exatamente esta invariante que falhou sem ninguém dar por isso: alguém
 * copiou 'splitting_factor_for_months_to_pay' para
 * 'splitting_factor_for_comission', deixando Trimestral a 3 (em vez de 4) e
 * Semestral a 6 (em vez de 2). Este teste existe para que não volte a acontecer.
 */
class SplittingFactorInvariantTest extends TestCase
{
    public function test_corrected_factors_times_months_per_instalment_equal_twelve(): void
    {
        $factors = config('commissions.insurances.splitting_factor_for_comission');
        $months = config('commissions.insurances.splitting_factor_for_months_to_pay');

        $this->assertNotEmpty($factors, 'splitting_factor_for_comission em falta');
        $this->assertSame(
            array_keys($months),
            array_keys($factors),
            'As duas tabelas de fracionamento têm de cobrir exatamente os mesmos fracionamentos.'
        );

        foreach ($factors as $name => $instalmentsPerYear) {
            $this->assertSame(
                12,
                $instalmentsPerYear * $months[$name],
                "Fracionamento '{$name}': prestações por ano ({$instalmentsPerYear}) x meses por "
                . "prestação ({$months[$name]}) tem de ser 12. Um dos valores está errado."
            );
        }
    }

    /**
     * A tabela legada está errada de propósito — é preservada para que os meses
     * já fechados voltem a gerar exatamente o que foi pago. Este teste fixa esse
     * conteúdo para que ninguém a "corrija" por engano e altere o passado.
     */
    public function test_legacy_table_is_preserved_verbatim(): void
    {
        $this->assertSame(
            ['Mensal' => 12, 'Semestral' => 6, 'Trimestral' => 3, 'Anual' => 1],
            config('commissions.insurances.splitting_factor_for_comission_legacy'),
            'A tabela legada NÃO pode ser alterada: mudá-la faz os meses fechados '
            . 'passar a gerar valores diferentes dos que foram pagos.'
        );
    }

    public function test_cutover_date_is_configured(): void
    {
        $this->assertNotNull(
            config('commissions.insurances.splitting_factor_corrected_from'),
            'Sem data de corte, todo o histórico passaria a ser recalculado com a tabela corrigida.'
        );
    }
}

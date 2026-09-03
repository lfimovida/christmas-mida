<?php

namespace Tests\Unit\Commissions;

use App\Models\PaymentSplitting;
use App\Models\Policy;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LF-100149 — o fator de fracionamento é consciente da data.
 *
 * A partir da data de corte usa-se a tabela corrigida; antes dela, a tabela
 * legada (errada), para que a regeração de um mês já fechado reproduza
 * exatamente o que foi pago. Por decisão do André o passado NÃO é recalculado.
 *
 * Exemplo trabalhado usado aqui: API anual de 600,00 EUR a 4% de comissão de
 * carteira. Anualizada, a comissão tem de ser 24,00 EUR seja qual for o
 * fracionamento — é sempre 4% de 600,00.
 */
class SplittingFactorCutoverTest extends TestCase
{
    private const API = 600.0;
    private const RATE = 0.04;

    /** Apólice em memória — sem BD: relações pré-carregadas. */
    private function policy(string $splittingName): Policy
    {
        $policy = new Policy();
        $policy->forceFill([
            'base_api' => self::API,
            'complementary_api' => 0.0,
        ]);

        $splitting = new PaymentSplitting();
        $splitting->forceFill(['name' => $splittingName]);

        $policy->setRelation('paymentSplitting', $splitting);
        // priceHistory carregada e vazia => apiAt() usa base_api/complementary_api.
        $policy->setRelation('priceHistory', collect());

        return $policy;
    }

    /** Prestações reais por ano = 12 / meses por prestação. */
    private function instalmentsPerYear(string $splittingName): int
    {
        return (int) (12 / config("commissions.insurances.splitting_factor_for_months_to_pay.{$splittingName}"));
    }

    /** Comissão de carteira anualizada: valor por prestação x prestações reais por ano. */
    private function annualWalletCommission(string $splittingName, Carbon $date): float
    {
        $policy = $this->policy($splittingName);

        $perInstalment = $policy->getWalletBaseCommissionAt($date, self::RATE)
            + $policy->getWalletComplementaryCommissionAt($date, 0.0);

        return round($perInstalment * $this->instalmentsPerYear($splittingName), 2);
    }

    private function afterCutover(): Carbon
    {
        return Carbon::parse(config('commissions.insurances.splitting_factor_corrected_from'))
            ->endOfMonth();
    }

    private function beforeCutover(): Carbon
    {
        return Carbon::parse(config('commissions.insurances.splitting_factor_corrected_from'))
            ->subDay();
    }

    public static function splittingProvider(): array
    {
        return [
            'Mensal' => ['Mensal'],
            'Trimestral' => ['Trimestral'],
            'Semestral' => ['Semestral'],
            'Anual' => ['Anual'],
        ];
    }

    /**
     * A partir da data de corte, todos os fracionamentos anualizam para os
     * mesmos 24,00 EUR (4% de 600,00). Era isto que estava errado.
     *
     */
    #[DataProvider('splittingProvider')]
    public function test_annualised_wallet_commission_is_correct_after_cutover(string $splitting): void
    {
        $this->assertSame(
            24.00,
            $this->annualWalletCommission($splitting, $this->afterCutover()),
            "{$splitting}: a comissão de carteira anualizada tem de ser 4% de 600,00 = 24,00 EUR."
        );
    }

    /**
     * Antes da data de corte os valores errados são reproduzidos tal e qual —
     * é isto que garante que regerar um mês fechado dá o que foi pago.
     */
    public function test_closed_months_still_reproduce_what_was_actually_paid(): void
    {
        $date = $this->beforeCutover();

        // Trimestral: 4 x (600 / 3) x 4% = 32,00 (sobrepagamento de +33%)
        $this->assertSame(32.00, $this->annualWalletCommission('Trimestral', $date));

        // Semestral: 2 x (600 / 6) x 4% = 8,00 (subpagamento de -67%)
        $this->assertSame(8.00, $this->annualWalletCommission('Semestral', $date));

        // Mensal e Anual sempre estiveram certos — não podem mexer-se.
        $this->assertSame(24.00, $this->annualWalletCommission('Mensal', $date));
        $this->assertSame(24.00, $this->annualWalletCommission('Anual', $date));
    }

    /** O fator escolhido em si, nos dois lados do corte. */
    public function test_factor_switches_at_the_cutover_date(): void
    {
        $cutover = Carbon::parse(config('commissions.insurances.splitting_factor_corrected_from'));

        $this->assertSame(3, $this->policy('Trimestral')->getSplittingFactorForCommission($cutover->copy()->subDay()));
        $this->assertSame(4, $this->policy('Trimestral')->getSplittingFactorForCommission($cutover->copy()));
        $this->assertSame(6, $this->policy('Semestral')->getSplittingFactorForCommission($cutover->copy()->subDay()));
        $this->assertSame(2, $this->policy('Semestral')->getSplittingFactorForCommission($cutover->copy()));
    }

    /** Sem data, devolve o valor corrigido (comportamento seguro por omissão). */
    public function test_null_date_returns_corrected_factor(): void
    {
        $this->assertSame(4, $this->policy('Trimestral')->getSplittingFactorForCommission());
        $this->assertSame(2, $this->policy('Semestral')->getSplittingFactorForCommission());
    }

    /**
     * As comissões de 1.º ano não dividem pelo fracionamento, por isso não podem
     * mudar de nenhum dos lados do corte.
     *
     */
    #[DataProvider('splittingProvider')]
    public function test_first_year_commission_is_unchanged_either_side_of_cutover(string $splitting): void
    {
        $expected = self::API * self::RATE; // 24,00

        $this->assertSame(
            $expected,
            $this->policy($splitting)->getTotalCommissionAt($this->beforeCutover(), self::RATE, 0.0),
            "{$splitting}: comissão de 1.º ano antes do corte não pode ser afetada."
        );

        $this->assertSame(
            $expected,
            $this->policy($splitting)->getTotalCommissionAt($this->afterCutover(), self::RATE, 0.0),
            "{$splitting}: comissão de 1.º ano depois do corte não pode ser afetada."
        );
    }
}

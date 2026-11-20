<?php

namespace Tests\Unit;

use App\Support\CreditPrecheck\CreditPrecheckCalculator as Calc;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** LF-1906 — income, debts and effort rate from the reader's values (D2 a, D3 b). */
class CreditPrecheckCalculatorTest extends TestCase
{
    private static function f(mixed $value): array
    {
        return ['value' => $value, 'page' => 1, 'excerpt' => '…'];
    }

    private static function payslip(string $month, float $net, ?float $gross = null, string $employer = 'Empresa Exemplo, Lda'): array
    {
        return ['type' => 'payslip', 'fields' => ['month' => self::f($month), 'net' => self::f($net),
            'gross' => $gross === null ? null : self::f($gross), 'employer' => self::f($employer)]];
    }

    private static function irs(int $year, float $global, string $household = 'single'): array
    {
        return ['type' => 'irs', 'fields' => ['year' => self::f($year), 'global_income' => self::f($global), 'household' => self::f($household)]];
    }

    private static function map(array $rows): array
    {
        return ['type' => 'bdp_map', 'fields' => ['rows' => $rows]];
    }

    private static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-20');
    }

    private static function codes(array $result): array
    {
        return array_column($result['issues'], 'code');
    }

    public function test_one_holder_complete(): void
    {
        $r = Calc::compute([[
            'id' => 1, 'label' => '1.º titular', 'readings' => [
                // Uploaded out of order: the oldest one must not be used.
                self::payslip('2026-02', 9999, 9999), self::payslip('2026-09', 1450, 1950),
                self::payslip('2026-10', 1500, 2000), self::payslip('2026-08', 1550, 2050),
                self::irs(2025, 28000),
                self::map([
                    ['entity' => 'BANCO A', 'product' => 'Crédito à habitação', 'owed' => 98450.12, 'instalment' => 412.90, 'overdue' => 0, 'guarantor' => false, 'page' => 1],
                    ['entity' => 'BANCO B', 'product' => 'Cartão de crédito', 'owed' => 1230, 'instalment' => null, 'overdue' => 0, 'guarantor' => false, 'page' => 2],
                    ['entity' => 'BANCO C', 'product' => 'Crédito pessoal', 'owed' => 7500, 'instalment' => 150, 'overdue' => 0, 'guarantor' => true, 'page' => 2],
                ]),
            ],
        ]], self::today());

        $h = $r['holders'][0];
        $this->assertSame(3, $h['payslips']);
        $this->assertSame(1500.0, $h['net_avg']);
        $this->assertSame(2000.0, $h['gross_avg']);
        $this->assertSame(2000.0, $h['irs']['monthly_gross'], '28 000 ÷ 14');
        $this->assertSame(412.9, $h['debt_monthly'], 'Only the written instalment counts (D3 b); the guarantor row does not.');
        $this->assertFalse($h['debts'][1]['counted']);
        $this->assertSame('sem prestação no mapa: não entra na soma', $h['debts'][1]['reason']);
        $this->assertFalse($h['debts'][2]['counted']);
        $this->assertSame(0.2753, $r['process']['effort_rate'], '412.90 / 1500');
        $this->assertSame([], $r['issues']);
        $this->assertArrayNotHasKey('max_loan', $r['process'], 'D2 a: no maximum loan until Liliana confirms the rules.');
    }

    public function test_two_holders_add_up(): void
    {
        $r = Calc::compute([
            ['id' => 1, 'label' => 'A', 'readings' => [self::payslip('2026-10', 1000), self::payslip('2026-09', 1000), self::payslip('2026-08', 1000), self::irs(2025, 14000),
                self::map([['entity' => 'X', 'product' => 'Habitação', 'owed' => 1, 'instalment' => 300, 'overdue' => 0, 'guarantor' => false]])]],
            ['id' => 2, 'label' => 'B', 'readings' => [self::payslip('2026-10', 2000), self::payslip('2026-09', 2000), self::payslip('2026-08', 2000), self::irs(2025, 28000),
                self::map([['entity' => 'Y', 'product' => 'Automóvel', 'owed' => 1, 'instalment' => 300, 'overdue' => 0, 'guarantor' => false]])]],
        ], self::today());

        $this->assertSame(3000.0, $r['process']['net_income']);
        $this->assertSame(600.0, $r['process']['debt_monthly']);
        $this->assertSame(0.2, $r['process']['effort_rate']);
    }

    public function test_what_is_missing_or_does_not_add_up(): void
    {
        $r = Calc::compute([[
            'id' => 7, 'label' => 'Ana', 'readings' => [
                self::payslip('2026-05', 1500, 3000, 'Empresa A'), self::payslip('2026-04', 1500, 3000, 'Empresa B'),
                self::irs(2023, 14000),
                self::map([['entity' => 'BANCO Z', 'product' => 'Pessoal', 'owed' => 500, 'instalment' => 50, 'overdue' => 120, 'guarantor' => false]]),
            ],
        ]], self::today());

        $codes = self::codes($r);
        foreach (['few_payslips', 'old_payslips', 'employer_mismatch', 'old_irs', 'irs_gap', 'overdue_debt'] as $code) {
            $this->assertContains($code, $codes, "Missing issue {$code}.");
        }
        $this->assertStringContainsString('Ana', $r['issues'][0]['text']);
    }

    public function test_no_documents_means_no_numbers_and_every_gap_listed(): void
    {
        $r = Calc::compute([['id' => 1, 'label' => 'A', 'readings' => []]], self::today());

        $this->assertNull($r['process']['net_income']);
        $this->assertNull($r['process']['effort_rate']);
        $this->assertSame(['few_payslips', 'no_irs', 'no_bdp_map'], self::codes($r));
    }

    public function test_the_irs_gap_is_flagged_only_above_15_percent(): void
    {
        $holder = fn (float $gross) => [['id' => 1, 'label' => 'A', 'readings' => [
            self::payslip('2026-10', 900, $gross), self::payslip('2026-09', 900, $gross), self::payslip('2026-08', 900, $gross),
            self::irs(2025, 14000), // 1 000 / month
            self::map([]),
        ]]];

        $over = Calc::compute($holder(1200), self::today());
        $this->assertSame(0.2, $over['holders'][0]['irs']['gap']);
        $this->assertContains('irs_gap', self::codes($over), '20 % apart: flagged.');

        $under = Calc::compute($holder(1100), self::today());
        $this->assertSame(0.1, $under['holders'][0]['irs']['gap']);
        $this->assertNotContains('irs_gap', self::codes($under), '10 % apart: within the limit.');
    }

    public function test_a_joint_irs_is_not_cross_checked_against_one_holder(): void
    {
        $r = Calc::compute([['id' => 1, 'label' => 'A', 'readings' => [
            self::payslip('2026-10', 1000, 1300), self::payslip('2026-09', 1000, 1300), self::payslip('2026-08', 1000, 1300),
            self::irs(2025, 60000, 'joint'),
        ]]], self::today());

        $this->assertNull($r['holders'][0]['irs']['monthly_gross']);
        $this->assertNotContains('irs_gap', self::codes($r));
    }
}

<?php

namespace Tests\Unit;

use App\Support\SimulationScenarioType;
use PHPUnit\Framework\TestCase;

/**
 * LF-343 — mapping what a FINE (or the model reading it) calls an offer onto
 * one of the five scenarios of the Mapa de Simulações.
 */
class SimulationScenarioTypeTest extends TestCase
{
    /** @dataProvider offers */
    public function test_it_classifies_the_offer(?string $text, ?string $indexante, ?string $expected): void
    {
        $this->assertSame($expected, SimulationScenarioType::fromText($text, $indexante));
    }

    public static function offers(): array
    {
        return [
            'canonical key round-trips' => ['variavel_12m', null, 'variavel_12m'],
            'taxa mista wins over the index' => ['taxa mista', 'Euribor a 12 meses', 'mista'],
            'taxa fixa' => ['Taxa fixa durante todo o prazo', null, 'fixa'],
            'variável with 6M index' => ['taxa variável', 'Euribor a 6 meses', 'variavel_6m'],
            'variável with 12M index' => ['taxa variável', 'Euribor a 12 meses', 'variavel_12m'],
            // Bankinter's real FINE indexes to Euribor 3M: not one of the five
            // named scenarios, so it lands in "outros" instead of being forced
            // into the 6M or 12M column.
            'variável with 3M index' => ['taxa variável', 'Euribor 3M', 'outros'],
            'index alone decides when nothing else does' => [null, 'Euribor a 6 meses', 'variavel_6m'],
            'nothing at all' => [null, null, null],
        ];
    }

    public function test_labels_cover_every_key(): void
    {
        foreach (SimulationScenarioType::keys() as $key) {
            $this->assertNotNull(SimulationScenarioType::label($key));
            $this->assertTrue(SimulationScenarioType::isValid($key));
        }
        $this->assertFalse(SimulationScenarioType::isValid('taxa_inventada'));
    }
}

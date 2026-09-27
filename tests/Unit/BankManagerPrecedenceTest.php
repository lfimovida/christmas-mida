<?php

namespace Tests\Unit;

use App\Support\BankManagerPrecedence;
use PHPUnit\Framework\TestCase;

/**
 * Precedência dos "Dados do Gestor Responsável" (revisão do #190, M-3).
 *
 * O #190 inverteu a ordem: passou a mandar o cadastro global do banco
 * (bank_contacts) e o override deste processo (proposal_bank_managers) ficou a
 * preencher só os buracos — ou seja, um gestor apontado à mão neste processo
 * era silenciosamente ignorado. Decisão do produto: o OVERRIDE MANDA.
 *
 * Estes testes fixam essa regra campo a campo em BankManagerPrecedence::merge(),
 * o único sítio onde a fusão acontece (showDetail liga-lhe a prop
 * `processBankManagers`).
 */
class BankManagerPrecedenceTest extends TestCase
{
    private function bankContact(array $attrs = []): object
    {
        return (object) array_merge([
            'id' => 7,
            'bank_name' => 'Caixa Geral de Depósitos',
            'gestor_nome' => 'Global Silva',
            'email' => 'global@cgd.pt',
            'gestor_contacto' => '210000000',
        ], $attrs);
    }

    private function override(array $attrs = []): object
    {
        return (object) array_merge([
            'gestor_nome' => null,
            'email' => null,
            'gestor_contacto' => null,
        ], $attrs);
    }

    public function test_the_per_process_override_wins_over_the_global_record(): void
    {
        $row = BankManagerPrecedence::merge(
            $this->bankContact(),
            $this->override([
                'gestor_nome' => 'Agência Silva',
                'email' => 'agencia@cgd.pt',
                'gestor_contacto' => '939999999',
            ])
        );

        $this->assertSame('Agência Silva', $row['gestor_nome']);
        $this->assertSame('agencia@cgd.pt', $row['email']);
        $this->assertSame('939999999', $row['gestor_contacto']);
        $this->assertSame(
            ['gestor_nome' => true, 'email' => true, 'gestor_contacto' => true],
            $row['overrides'],
            'cada célula sobreposta tem de ser marcada como "definido neste processo"'
        );
    }

    public function test_without_an_override_the_global_record_is_used(): void
    {
        $row = BankManagerPrecedence::merge($this->bankContact(), null);

        $this->assertSame('Global Silva', $row['gestor_nome']);
        $this->assertSame('global@cgd.pt', $row['email']);
        $this->assertSame('210000000', $row['gestor_contacto']);
        $this->assertSame(
            ['gestor_nome' => false, 'email' => false, 'gestor_contacto' => false],
            $row['overrides']
        );
    }

    /** A precedência é por campo: um override só do nome não apaga o email global. */
    public function test_precedence_is_per_field(): void
    {
        $row = BankManagerPrecedence::merge(
            $this->bankContact(),
            $this->override(['gestor_nome' => 'Agência Silva'])
        );

        $this->assertSame('Agência Silva', $row['gestor_nome']);
        $this->assertSame('global@cgd.pt', $row['email']);
        $this->assertSame('210000000', $row['gestor_contacto']);
        $this->assertSame(
            ['gestor_nome' => true, 'email' => false, 'gestor_contacto' => false],
            $row['overrides']
        );
    }

    /**
     * Limpar uma célula grava null (é assim que a matriz repõe o valor global):
     * a linha volta ao cadastro global e deixa de estar marcada.
     */
    public function test_a_cleared_override_falls_back_to_the_global_record(): void
    {
        $row = BankManagerPrecedence::merge(
            $this->bankContact(),
            $this->override(['gestor_nome' => '', 'email' => null])
        );

        $this->assertSame('Global Silva', $row['gestor_nome']);
        $this->assertSame('global@cgd.pt', $row['email']);
        $this->assertFalse($row['overrides']['gestor_nome']);
        $this->assertFalse($row['overrides']['email']);
    }

    /** Sem override e sem cadastro global, a célula é string vazia (nunca null). */
    public function test_missing_values_render_as_empty_strings(): void
    {
        $row = BankManagerPrecedence::merge(
            $this->bankContact(['gestor_nome' => null, 'email' => null, 'gestor_contacto' => null]),
            null
        );

        foreach (BankManagerPrecedence::FIELDS as $field) {
            $this->assertSame('', $row[$field], "campo {$field}");
        }
        $this->assertSame(7, $row['id']);
        $this->assertSame('Caixa Geral de Depósitos', $row['bank_name']);
    }

    /**
     * Guarda contra uma re-inversão: se alguém voltar a montar a prop
     * `processBankManagers` à mão no controlador, esta fusão deixa de ser o
     * único sítio com a regra e o teste acima passa a mentir.
     */
    public function test_show_detail_builds_the_prop_through_the_precedence_helper(): void
    {
        $src = file_get_contents(__DIR__ . '/../../app/Http/Controllers/ProcessManagementController.php');
        $start = strpos($src, "'processBankManagers' =>");
        $this->assertNotFalse($start, 'prop processBankManagers não encontrada');
        $block = substr($src, $start, 700);

        $this->assertStringContainsString('BankManagerPrecedence::merge(', $block,
            'a prop processBankManagers tem de passar por BankManagerPrecedence::merge() — é lá que vive a precedência (M-3 da revisão do #190).');
    }
}

<?php

namespace Tests\Unit;

use App\Support\BankManagerPrecedence;
use PHPUnit\Framework\TestCase;

/**
 * Precedência dos "Dados do Gestor Responsável" de um banco num processo.
 *
 * LF-1102 (desenho do LF-100449, André 01/10): três camadas — processo >
 * padrão da gestora atribuída > predefinições da empresa — e ganha o contacto
 * INTEIRO da primeira camada com algum campo preenchido, nunca campo a campo
 * (para não sair o nome do gestor de uma agência com o email do de outra).
 *
 * Os valores das três camadas são todos diferentes, para que uma camada lida no
 * sítio errado se veja em qualquer campo.
 */
class BankManagerPrecedenceTest extends TestCase
{
    private function company(array $attrs = []): object
    {
        return (object) array_merge([
            'id' => 7,
            'bank_name' => 'Caixa Geral de Depósitos',
            'gestor_nome' => 'Empresa Silva',
            'email' => 'empresa@cgd.pt',
            'gestor_contacto' => '210000000',
            'horario' => ['diaDe' => 'segunda-feira'],
        ], $attrs);
    }

    private function layer(array $attrs = []): object
    {
        return (object) array_merge([
            'gestor_nome' => null,
            'email' => null,
            'gestor_contacto' => null,
        ], $attrs);
    }

    private function gc(array $attrs = []): object
    {
        return $this->layer(array_merge([
            'gestor_nome' => 'Gestora Costa',
            'email' => 'gestora@cgd.pt',
            'gestor_contacto' => '220000000',
        ], $attrs));
    }

    private function process(array $attrs = []): object
    {
        return $this->layer(array_merge([
            'gestor_nome' => 'Processo Sousa',
            'email' => 'processo@cgd.pt',
            'gestor_contacto' => '939999999',
        ], $attrs));
    }

    private function contact(array $row): array
    {
        return array_intersect_key($row, array_flip(BankManagerPrecedence::FIELDS));
    }

    public function test_the_process_layer_wins_over_the_gc_and_the_company(): void
    {
        $row = BankManagerPrecedence::resolve($this->company(), $this->gc(), $this->process());

        $this->assertSame(['gestor_nome' => 'Processo Sousa', 'email' => 'processo@cgd.pt', 'gestor_contacto' => '939999999'], $this->contact($row));
        $this->assertSame('process', $row['source']);
        $this->assertSame('gc', $row['base_source']);
        $this->assertSame(
            ['gestor_nome' => true, 'email' => true, 'gestor_contacto' => true],
            $row['overrides'],
            'cada célula do processo diferente da camada de baixo é marcada "definido neste processo"'
        );
    }

    public function test_without_a_process_contact_the_gc_default_wins_over_the_company(): void
    {
        $row = BankManagerPrecedence::resolve($this->company(), $this->gc(), null);

        $this->assertSame(['gestor_nome' => 'Gestora Costa', 'email' => 'gestora@cgd.pt', 'gestor_contacto' => '220000000'], $this->contact($row));
        $this->assertSame('gc', $row['source']);
        $this->assertSame(['gestor_nome' => false, 'email' => false, 'gestor_contacto' => false], $row['overrides']);
    }

    /** Migração: sem nenhum override, tudo como hoje (a empresa). */
    public function test_without_overrides_the_company_default_is_used(): void
    {
        $row = BankManagerPrecedence::resolve($this->company(), null, null);

        $this->assertSame(['gestor_nome' => 'Empresa Silva', 'email' => 'empresa@cgd.pt', 'gestor_contacto' => '210000000'], $this->contact($row));
        $this->assertSame('company', $row['source']);
        $this->assertSame(7, $row['id']);
        $this->assertSame('Caixa Geral de Depósitos', $row['bank_name']);
    }

    /**
     * O cenário nome-da-Ana/email-do-Bruno: uma camada só com o nome não vai
     * buscar o email à camada de baixo. A camada inteira ganha.
     */
    public function test_a_partial_layer_wins_whole_and_never_mixes_with_the_layer_below(): void
    {
        $row = BankManagerPrecedence::resolve($this->company(), $this->gc(), $this->layer(['gestor_nome' => 'Ana Agência']));
        $this->assertSame(['gestor_nome' => 'Ana Agência', 'email' => '', 'gestor_contacto' => ''], $this->contact($row));

        $row = BankManagerPrecedence::resolve($this->company(), $this->layer(['email' => 'bruno@cgd.pt']), null);
        $this->assertSame(['gestor_nome' => '', 'email' => 'bruno@cgd.pt', 'gestor_contacto' => ''], $this->contact($row));
        $this->assertSame('gc', $row['source']);
    }

    /** Uma camada com os campos todos vazios não existe: cai na de baixo. */
    public function test_an_empty_layer_falls_through(): void
    {
        $row = BankManagerPrecedence::resolve($this->company(), $this->layer(['email' => '']), $this->layer(['gestor_nome' => '']));

        $this->assertSame('company', $row['source']);
        $this->assertSame('empresa@cgd.pt', $row['email']);
    }

    /** Só o que o processo MUDOU em relação à camada de baixo fica marcado. */
    public function test_only_the_cells_the_process_changed_are_marked(): void
    {
        $row = BankManagerPrecedence::resolve($this->company(), null, $this->process([
            'gestor_nome' => 'Empresa Silva', 'gestor_contacto' => '210000000',
        ]));

        $this->assertSame(['gestor_nome' => false, 'email' => true, 'gestor_contacto' => false], $row['overrides']);
    }

    public function test_the_gc_schedule_wins_over_the_company_schedule_and_falls_back_to_it(): void
    {
        $own = BankManagerPrecedence::resolve($this->company(), $this->gc(['horario' => ['diaDe' => 'terça-feira']]), $this->process());
        $this->assertSame(['diaDe' => 'terça-feira'], $own['horario']);

        $none = BankManagerPrecedence::resolve($this->company(), $this->gc(), $this->process());
        $this->assertSame(['diaDe' => 'segunda-feira'], $none['horario']);
    }

    public function test_missing_values_render_as_empty_strings(): void
    {
        $row = BankManagerPrecedence::resolve(
            $this->company(['gestor_nome' => null, 'email' => null, 'gestor_contacto' => null]),
            null,
            null
        );

        foreach (BankManagerPrecedence::FIELDS as $field) {
            $this->assertSame('', $row[$field], "campo {$field}");
        }
    }

    /**
     * Guarda contra uma re-inversão: se alguém voltar a montar a prop
     * `processBankManagers` à mão no controlador, a regra deixa de estar num
     * sítio só e os testes acima passam a mentir.
     */
    public function test_show_detail_builds_the_prop_through_the_layers(): void
    {
        $src = file_get_contents(__DIR__ . '/../../app/Http/Controllers/ProcessManagementController.php');
        $start = strpos($src, "'processBankManagers' =>");
        $this->assertNotFalse($start, 'prop processBankManagers não encontrada');
        // LF-100832: o bloco é a closure inteira da prop (até `})(),`), não os primeiros 500
        // caracteres. O comentário que o LF-1755 juntou (d773803c4) empurrou `$layers->resolve(`
        // para lá dos 500 e o teste ficou vermelho em main sem nada estar errado.
        $end = strpos($src, '})(),', $start);
        $this->assertNotFalse($end, 'fim da closure da prop processBankManagers não encontrado');
        $block = substr($src, $start, $end - $start);
        $this->assertLessThan(3000, strlen($block), 'o bloco da prop cresceu demais: a âncora `})(),` apanhou outra coisa?');

        $this->assertStringContainsString('BankContactLayers::forProposal(', $block);
        $this->assertStringContainsString('$layers->resolve(', $block,
            'a prop processBankManagers tem de passar por BankContactLayers/BankManagerPrecedence — é lá que vive a precedência.');
    }
}

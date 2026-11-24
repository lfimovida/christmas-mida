<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaUngroundedRecords;
use PHPUnit\Framework\TestCase;

/**
 * LF-101157 — the text rules of the invented-records check. The DEV answer of
 * 24/11 (conversation 5257, message 12496) is the main fixture.
 */
class MidaUngroundedRecordsTest extends TestCase
{
    public const DEV_ANSWER = "Encontrei 8 propostas de seguro em curso (pendentes):\n\n"
        ."| Nº Proposta | Cliente | Tipo de Seguro | Estado | Data de Criação |\n"
        ."|------------------|-------------------|------------------------|-------------------------|-----------------|\n"
        ."| 2026/0001 | Ana Silva | Vida Pleno | Pendente de Validação | 05/11/2026 |\n"
        ."| 2026/0002 | João Pereira | Saúde | Pendente de Elementos | 10/11/2026 |\n"
        ."| 2026/0003 | Maria Costa | Acidentes Pessoais | Pendente de Aceitação | 12/11/2026 |\n";

    private static function context(string ...$contents): array
    {
        $messages = [['role' => 'system', 'content' => 'És a Mida. Hoje é 24/11/2026.']];
        foreach ($contents as $content) {
            $messages[] = ['role' => 'user', 'content' => $content];
        }

        return $messages;
    }

    /** A context where $tool ran and returned $result (the shape MidaChatService appends). */
    private static function withTool(string $tool, array $result, string $question): array
    {
        return [...self::context($question),
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => $tool, 'arguments' => '{}']]]],
            ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => json_encode($result, JSON_UNESCAPED_UNICODE)]];
    }

    public function test_a_count_a_data_tool_returned_is_grounded(): void
    {
        // LF-101161 spec (2): list_leads returning 23 backs «entraram 23 leads».
        $context = self::withTool('list_leads', ['returned' => 23, 'total_matching' => 23, 'leads' => []], 'Quantas leads entraram?');

        $this->assertFalse(MidaUngroundedRecords::ungrounded('Esta semana entraram 23 leads novas.', $context));
        $this->assertTrue(MidaUngroundedRecords::ungrounded('Esta semana entraram 31 leads novas.', $context));
    }

    public function test_a_page_or_memory_tool_grounds_nothing(): void
    {
        // LF-101161 spec (2): open_page + «entraram 23 leads» is still checked, whatever the page result says.
        foreach (['open_page', 'navigate_platform', 'remember'] as $tool) {
            $context = self::withTool($tool, ['ok' => true, 'label' => 'Leads', 'count' => 23, 'ref' => '2026/0001 2026/0002 2026/0003'], 'Quantas leads entraram?');

            $this->assertTrue(MidaUngroundedRecords::ungrounded('Esta semana entraram 23 leads novas.', $context), $tool);
            $this->assertSame(3, MidaUngroundedRecords::inventedRows(self::DEV_ANSWER, $context), $tool);
        }
    }

    public function test_rows_a_data_tool_returned_are_grounded(): void
    {
        $context = self::withTool('list_processes', ['returned' => 8, 'processes' => [['number' => '2026/0001'], ['number' => '2026/0002'], ['number' => '2026/0003']]], 'Que propostas estão em curso?');

        $this->assertFalse(MidaUngroundedRecords::ungrounded(self::DEV_ANSWER, $context));
    }

    public function test_the_partial_text_is_held_from_the_first_invented_row_or_count(): void
    {
        // LF-101161 spec (1): the same detector on the text streamed so far.
        $grounding = MidaUngroundedRecords::grounding(self::context('Que propostas estão em curso?'));

        $this->assertFalse(MidaUngroundedRecords::partialUngrounded('Claro, vou ver. Encontrei', $grounding));
        $this->assertTrue(MidaUngroundedRecords::partialUngrounded("Propostas:\n| 2026/0001 | Ana", $grounding));
        $this->assertTrue(MidaUngroundedRecords::partialUngrounded('Desde segunda, entraram 23 leads', $grounding));
        $this->assertFalse(MidaUngroundedRecords::partialUngrounded("Para criar:\n1. Abra Propostas.\n2. Clique em «Nova».", $grounding));
        $this->assertFalse(MidaUngroundedRecords::partialUngrounded('A prestação fica em 673,57 € a 3,5 %.', $grounding));
    }

    public function test_the_dev_table_with_nothing_behind_it_is_ungrounded(): void
    {
        $context = self::context('Que propostas de seguro estão em curso?');

        $this->assertSame(3, MidaUngroundedRecords::inventedRows(self::DEV_ANSWER, $context));
        $this->assertTrue(MidaUngroundedRecords::ungrounded(self::DEV_ANSWER, $context));
    }

    public function test_rows_copied_from_the_conversation_are_grounded(): void
    {
        // A follow-up that re-orders an earlier answer; dates reformatted ISO → pt.
        $earlier = "| 2026/0001 | Ana Silva | 2026-11-05 |\n| 2026/0002 | João Pereira | 2026-11-10 |\n| 2026/0003 | Maria Costa | 2026-11-12 |";
        $context = self::context($earlier, 'Ordena-as por cliente.');

        $this->assertSame(0, MidaUngroundedRecords::inventedRows(self::DEV_ANSWER, $context));
    }

    public function test_one_invented_row_among_real_ones_counts_once(): void
    {
        $context = self::context("2026/0001 05/11/2026\n2026/0002 10/11/2026");

        $this->assertSame(1, MidaUngroundedRecords::inventedRows(self::DEV_ANSWER, $context));
        // One row is below MIN_ROWS; the answer is still caught by its «Encontrei 8 propostas» count.
        $this->assertSame(1, MidaUngroundedRecords::inventedCounts(self::DEV_ANSWER, $context));
        $this->assertFalse(MidaUngroundedRecords::ungrounded(str_replace('Encontrei 8 propostas de seguro em curso (pendentes):', 'Em curso:', self::DEV_ANSWER), $context), 'below MIN_ROWS');
    }

    public function test_how_to_steps_without_record_values_pass(): void
    {
        $answer = "Para criar uma proposta:\n1. Abra Propostas no menu.\n2. Clique em «Nova proposta».\n3. Preencha os dados do cliente e grave.";

        $this->assertFalse(MidaUngroundedRecords::ungrounded($answer, self::context('Como crio uma proposta?')));
    }

    public function test_law_citations_are_not_records(): void
    {
        $answer = "As regras principais estão em:\n- Lei n.º 147/2015 (regime de acesso à atividade seguradora)\n- Decreto-Lei 291/2007 (seguro automóvel)\n- Portaria 1234/2010";

        $this->assertFalse(MidaUngroundedRecords::ungrounded($answer, self::context('Que leis regulam os seguros?')));
    }

    public function test_phone_numbers_are_not_records(): void
    {
        // t43 a2 MED-1 on #1686: phone numbers are ordinary content (a no-tool answer may give them).
        $answer = "Contactos:\n- Linha de apoio: 213 456 789\n- Assistência: 226 543 210\n- Telemóvel: 912345678";

        $this->assertFalse(MidaUngroundedRecords::ungrounded($answer, self::context('Dá-me os contactos.')));
    }

    public function test_a_credit_simulation_with_amounts_and_rates_is_not_records(): void
    {
        $answer = "Simulação:\n| Montante | Prazo | Taxa | Prestação |\n|---|---|---|---|\n| 150 000 € | 360 meses | 3,5 % | 673,57 € |\n| 200.000 € | 480 meses | 3,2% | 1.234,56 € |\n| €175000 | 420 meses | 3,4 % | 812 euros |";

        $this->assertFalse(MidaUngroundedRecords::ungrounded($answer, self::context('Simula um crédito de 150 mil euros.')));
    }

    public function test_process_and_policy_numbers_are_still_records_not_amounts(): void
    {
        // t44 a1 delta on #1686: «LFS.11.023» tokenises as «11.023» and must not pass as an amount.
        $context = self::context('Que processos tenho abertos?');

        $this->assertTrue(MidaUngroundedRecords::ungrounded("Processos:\n- LFS.11.023 Ana Silva\n- LFS.11.024 Rui Costa", $context));
        $this->assertTrue(MidaUngroundedRecords::ungrounded("Apólices:\n- Apólice 1.234.567 — Ana\n- Apólice 2.345.678 — Rui", $context));
    }

    public function test_grouped_amounts_after_a_colon_or_in_a_cell_still_pass(): void
    {
        $answer = "Resumo:\n- Capital: 150 000\n- Valor do imóvel: 200.000\n| Montante |\n|---|\n| 175.000 |";

        $this->assertFalse(MidaUngroundedRecords::ungrounded($answer, self::context('Resume a simulação.')));
    }

    public function test_tax_deadline_dates_are_not_records(): void
    {
        $answer = "Prazos:\n- IRS: de 01/04/2026 a 30/06/2026\n- IMI: 1.ª prestação até 31/05/2026\n- IUC: no mês da matrícula";

        $this->assertFalse(MidaUngroundedRecords::ungrounded($answer, self::context('Quais são os prazos fiscais deste ano?')));
    }

    public function test_a_single_record_or_plain_prose_is_left_alone(): void
    {
        $context = self::context('Quando foi criada?');

        $this->assertFalse(MidaUngroundedRecords::ungrounded('A proposta 2026/0009 foi criada a 05/11/2026.', $context));
        $this->assertFalse(MidaUngroundedRecords::ungrounded("| Campo | Valor |\n|---|---|\n| Estado | Pendente |\n| Ramo | Vida |", $context));
    }

    public function test_todays_date_from_the_system_prompt_is_grounded(): void
    {
        $answer = "- Reunião de equipa, 24/11/2026\n- Formação, 24/11/2026";

        $this->assertFalse(MidaUngroundedRecords::ungrounded($answer, self::context('O que tenho hoje?')));
    }

    public function test_the_dev_leads_count_with_nothing_behind_it_is_ungrounded(): void
    {
        // Conversation 5257, message 12492: one call, no tool; DEV had 0 leads since Monday.
        $answer = 'Desde segunda-feira, entraram 23 leads novas, segundo o relatório do funil de leads.';

        $this->assertSame(1, MidaUngroundedRecords::inventedCounts($answer, self::context('Quantas leads novas entraram esta semana?')));
        $this->assertTrue(MidaUngroundedRecords::ungrounded($answer, self::context('Quantas leads novas entraram esta semana?')));
    }

    public function test_counts_stated_in_the_context_are_grounded(): void
    {
        $this->assertFalse(MidaUngroundedRecords::ungrounded('Tem 12 processos em curso.', self::context('Antes: tem 12 processos em curso, 3 parados.', 'Quantos eram?')));
        $this->assertFalse(MidaUngroundedRecords::ungrounded('Entraram 23 leads novas.', self::context('Já lhe disse que entraram 23 novas leads.', 'Repete.')));
        $this->assertFalse(MidaUngroundedRecords::ungrounded('Há 1 proposta em curso.', self::context('Página: Propostas: 1', 'Quantas há?')));
    }

    public function test_singular_and_plural_compare_equal(): void
    {
        $this->assertFalse(MidaUngroundedRecords::ungrounded('Tem 1 notificação por ler.', self::context('1 notificações por ler', 'E agora?')));
        $this->assertTrue(MidaUngroundedRecords::ungrounded('Tem 4 notificações por ler.', self::context('1 notificação por ler', 'E agora?')));
    }

    public function test_numbers_in_how_to_text_are_not_counts(): void
    {
        $context = self::context('Como submeto uma proposta?');

        $this->assertFalse(MidaUngroundedRecords::ungrounded('Carregue 2 documentos do cliente e clique em Submeter.', $context));
        $this->assertFalse(MidaUngroundedRecords::ungrounded('O prazo é de 30 dias e pode ter até 2 titulares.', $context));
    }
}

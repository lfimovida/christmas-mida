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

    public function test_an_invented_contact_list_is_ungrounded(): void
    {
        $answer = "Contactos:\n- Seguradora A: 213 456 789\n- Seguradora B: 226 543 210";

        $this->assertTrue(MidaUngroundedRecords::ungrounded($answer, self::context('Dá-me os contactos das seguradoras.')));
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

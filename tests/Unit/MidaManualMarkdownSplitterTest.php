<?php

namespace Tests\Unit;

use App\Services\Mida\MidaManualMarkdownSplitter;
use App\Services\Tickets\MidaTicketSuggestionService;
use PHPUnit\Framework\TestCase;

/**
 * LF-100457: manual articles are split on their own markdown headings, and
 * every passage stays a verbatim slice of the body (the ticket flow drops a
 * long article's passage that locatePassage() cannot find).
 */
class MidaManualMarkdownSplitterTest extends TestCase
{
    private const ARTICLE = <<<'MD'
Introdução ao painel de processos, com texto suficiente para contar como passagem.

## Fluxo resumido

```
 Criação do processo
 |
 v (envio do RGPD)
## isto não é um título, está dentro do bloco
 RGPD enviado
```

## Navegar no painel

Os títulos das listas aparecem em maiúsculas — **POR PRIORIDADE**, **POR ETAPA**.

### Por Prioridade

Alta, Média e Baixa. Os processos fechados não entram nestas listas.

## Passo a passo

### 1. Criar o processo

No formulário de criação indica o agente, os dados do cliente e a prioridade.
MD;

    public function test_each_heading_section_is_a_passage_with_its_heading_path(): void
    {
        $passages = (new MidaManualMarkdownSplitter)->split(self::ARTICLE);

        $this->assertSame([
            null,
            'Fluxo resumido',
            'Navegar no painel',
            'Navegar no painel › Por Prioridade',
            'Passo a passo › 1. Criar o processo',
        ], array_column($passages, 'heading'));

        // The answer to «Como funciona a lista Por Prioridade?» stands alone, not
        // glued to the ASCII diagram as in the PDF chunker's windows.
        $this->assertSame('Alta, Média e Baixa. Os processos fechados não entram nestas listas.', $passages[3]['content']);
        // A «##» inside a fenced block is text.
        $this->assertStringContainsString('## isto não é um título', $passages[1]['content']);
        $this->assertStringContainsString('RGPD enviado', $passages[1]['content']);
    }

    public function test_every_passage_is_a_verbatim_slice_the_ticket_flow_can_locate(): void
    {
        foreach (["\n", "\r\n"] as $eol) {
            $body = str_replace("\n", $eol, self::ARTICLE."\n\n## Longo\n\n".$this->longSection());
            $passages = (new MidaManualMarkdownSplitter)->split($body);
            $this->assertGreaterThan(6, count($passages));

            foreach ($passages as $p) {
                $this->assertNotFalse(strpos($body, $p['content']), 'passage is not a slice of the body ('.json_encode($eol).')');
                $this->assertNotNull(MidaTicketSuggestionService::locatePassage($body, $p['content']));
                $this->assertSame(trim($p['content']), $p['content']);
            }
        }
    }

    public function test_a_long_section_is_packed_by_whole_paragraphs_under_the_ceiling(): void
    {
        $section = $this->longSection();
        $passages = (new MidaManualMarkdownSplitter)->split("## Longo\n\n".$section);

        $this->assertGreaterThan(1, count($passages));
        foreach ($passages as $p) {
            $this->assertLessThanOrEqual(MidaManualMarkdownSplitter::MAX_CHARS, mb_strlen($p['content']));
            $this->assertSame('Longo', $p['heading']);
            // Whole paragraphs: each passage starts with «Parágrafo» and ends with a full stop.
            $this->assertStringStartsWith('Parágrafo', $p['content']);
            $this->assertStringEndsWith('.', $p['content']);
        }
        // Nothing lost: every paragraph is in some passage.
        foreach (explode("\n\n", $section) as $paragraph) {
            $this->assertTrue(collect($passages)->contains(fn ($p) => str_contains($p['content'], $paragraph)), $paragraph);
        }
    }

    public function test_an_unbroken_run_over_the_ceiling_is_cut_on_character_boundaries(): void
    {
        $run = str_repeat('ação', 900); // 3600 characters, no space or line break
        $passages = (new MidaManualMarkdownSplitter)->split("## URL\n\n".$run);

        $this->assertSame($run, implode('', array_column($passages, 'content')));
        foreach ($passages as $p) {
            $this->assertLessThanOrEqual(MidaManualMarkdownSplitter::MAX_CHARS, mb_strlen($p['content']));
            $this->assertTrue(mb_check_encoding($p['content'], 'UTF-8'));
        }
    }

    public function test_heading_path_fits_the_column_and_tiny_sections_are_dropped(): void
    {
        $title = str_repeat('Secção muito comprida ', 10);
        $passages = (new MidaManualMarkdownSplitter)->split("# {$title}\n## {$title}\n\nTexto com mais de quarenta caracteres para ficar como passagem.\n\n## Curta\n\nok");

        $this->assertCount(1, $passages);
        $this->assertLessThanOrEqual(MidaManualMarkdownSplitter::MAX_HEADING_CHARS, mb_strlen($passages[0]['heading']));
        $this->assertSame([], (new MidaManualMarkdownSplitter)->split(''));
    }

    private function longSection(): string
    {
        $paragraphs = [];
        for ($i = 1; $i <= 12; $i++) {
            $paragraphs[] = "Parágrafo {$i}: ".str_repeat('a equipa valida os documentos e envia aos bancos ', 6).'fim.';
        }

        return implode("\n\n", $paragraphs);
    }
}

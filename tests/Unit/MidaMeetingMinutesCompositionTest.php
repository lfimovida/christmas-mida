<?php

namespace Tests\Unit;

use App\Http\Controllers\MidaMeetCallbackController;
use PHPUnit\Framework\TestCase;

class MidaMeetingMinutesCompositionTest extends TestCase
{
    public function test_tasks_do_not_invent_owners_or_deadlines_and_summary_mentions_do_not_hide_decisions(): void
    {
        $result = MidaMeetCallbackController::composeMinutes("# Ata\n\n## Resumo\nAção aprovada; rever documentação.", ['Ação aprovada'], [['text' => 'Rever documentação', 'owner' => null, 'due' => null]]);
        self::assertStringContainsString("## Decisões\n- Ação aprovada", $result);
        self::assertStringContainsString('- Rever documentação — Responsável: Por definir — Prazo: Por definir', $result);
    }

    public function test_already_listed_decisions_and_tasks_are_not_duplicated_and_unicode_remains_intact(): void
    {
        $original = "# Ata — São João\n\n## Decisões\n- Ação aprovada\n\n## Tarefas\n- Rever documentação — Responsável: Ana São João — Prazo: Por definir\n\n## Questões em aberto\n- (nenhuma)";
        self::assertSame($original, MidaMeetCallbackController::composeMinutes($original, ['Ação aprovada', 'Ação aprovada'], [['text' => 'Rever documentação', 'owner' => 'Ana São João']]));
    }
}

<?php

namespace Tests\Feature\Mida;

use App\Models\RealEstateProcess;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1839 (LF-1825, imobiliário) — update_real_estate_priority e
 * update_real_estate_pending_side: os seletores «Prioridade» e «Pendência» do
 * detalhe, com o âmbito da página (visibleTo) e a regra das ações (canEdit)
 * antes da pré-visualização; a escrita é a ação real.
 */
class MidaRealEstatePriorityPendingToolTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        // «Novo»: a pendência automática é do consultor (C).
        $this->process = $this->makeProcess($this->consultant);
    }

    /** @return array{0: bool, 1: array} */
    private function tool(string $name, User $user, array $args): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute($name, $args, $user);

        return [$result['ok'], json_decode($result['content'], true) ?? []];
    }

    private function offered(User $user): array
    {
        $names = array_map(fn ($d) => $d['function']['name'] ?? $d['name'] ?? null, app(MidaToolRegistry::class)->definitionsForUser($user));

        return array_values(array_intersect(['update_real_estate_priority', 'update_real_estate_pending_side'], $names));
    }

    private function ref(?RealEstateProcess $process = null): string
    {
        $process ??= $this->process;

        return (string) ($process->number ?? $process->id);
    }

    public function test_offered_only_to_whoever_opens_the_real_estate_processes_and_both_are_writes(): void
    {
        $both = ['update_real_estate_priority', 'update_real_estate_pending_side'];
        $this->assertSame($both, $this->offered($this->consultant));
        $this->assertSame($both, $this->offered($this->userWithRole('RealEstateManager')));
        $this->assertSame([], $this->offered($this->userWithRole('CreditManager')));
        foreach ($both as $name) {
            $this->assertTrue(app(MidaToolRegistry::class)->isWriteTool($name));
        }
    }

    public function test_priority_preview_changes_nothing_then_the_write_saves_it(): void
    {
        [$ok, $data] = $this->tool('update_real_estate_priority', $this->consultant, ['process' => $this->ref(), 'priority' => 'muito_alta', 'dry_run' => true]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame(['processo' => $this->ref(), 'prioridade atual' => 'Média', 'nova prioridade' => 'Muito Alta'], array_map('strval', $data['preview']));
        $this->assertSame('media', $this->process->fresh()->priority);

        [$ok, $data] = $this->tool('update_real_estate_priority', $this->consultant, ['process' => (string) $this->process->id, 'priority' => 'muito_alta', 'dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('muito_alta', $this->process->fresh()->priority);
    }

    public function test_priority_invalid_or_unchanged_is_refused(): void
    {
        [$ok, $data] = $this->tool('update_real_estate_priority', $this->consultant, ['process' => $this->ref(), 'priority' => 'urgente', 'dry_run' => true]);
        $this->assertFalse($ok);
        $this->assertStringStartsWith('Prioridade inválida.', $data['error'] ?? '');

        [$ok, $data] = $this->tool('update_real_estate_priority', $this->consultant, ['process' => $this->ref(), 'priority' => 'media', 'dry_run' => true]);
        $this->assertFalse($ok);
        $this->assertSame('O processo já tem a prioridade «Média».', $data['error'] ?? null);
    }

    public function test_pending_side_fixed_by_hand_then_back_to_automatic(): void
    {
        $this->assertSame('C', $this->process->fresh()->pending_side);

        [$ok, $data] = $this->tool('update_real_estate_pending_side', $this->consultant, ['process' => $this->ref(), 'pending_side' => 'Proprietário', 'dry_run' => true]);
        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('Consultor (automática, pela etapa)', $data['preview']['pendência atual']);
        $this->assertSame('Proprietário (fixada à mão: deixa de mudar com a etapa)', $data['preview']['nova pendência']);
        $this->assertSame('C', $this->process->fresh()->pending_side);

        [$ok, $data] = $this->tool('update_real_estate_pending_side', $this->consultant, ['process' => $this->ref(), 'pending_side' => 'Proprietário', 'dry_run' => false]);
        $this->assertTrue($ok, json_encode($data));
        $fresh = $this->process->fresh();
        $this->assertSame('Proprietário', $fresh->pending_side);
        $this->assertTrue((bool) $fresh->pending_side_manual);

        [$ok, $data] = $this->tool('update_real_estate_pending_side', $this->consultant, ['process' => $this->ref(), 'pending_side' => 'Proprietário', 'dry_run' => true]);
        $this->assertFalse($ok);
        $this->assertSame('A pendência deste processo já está fixada em «Proprietário».', $data['error'] ?? null);

        [$ok, $data] = $this->tool('update_real_estate_pending_side', $this->consultant, ['process' => $this->ref(), 'pending_side' => 'Auto', 'dry_run' => true]);
        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('automática, pela etapa → Consultor', $data['preview']['nova pendência']);

        [$ok, $data] = $this->tool('update_real_estate_pending_side', $this->consultant, ['process' => $this->ref(), 'pending_side' => 'Auto', 'dry_run' => false]);
        $this->assertTrue($ok, json_encode($data));
        $fresh = $this->process->fresh();
        $this->assertSame('C', $fresh->pending_side);
        $this->assertFalse((bool) $fresh->pending_side_manual);

        [$ok, $data] = $this->tool('update_real_estate_pending_side', $this->consultant, ['process' => $this->ref(), 'pending_side' => 'Auto', 'dry_run' => true]);
        $this->assertFalse($ok);
        $this->assertSame('A pendência deste processo já segue a etapa (automática).', $data['error'] ?? null);
    }

    public function test_pending_side_invalid_is_refused(): void
    {
        [$ok, $data] = $this->tool('update_real_estate_pending_side', $this->consultant, ['process' => $this->ref(), 'pending_side' => 'Banco', 'dry_run' => true]);

        $this->assertFalse($ok);
        $this->assertSame('Pendência inválida. Use uma de: LF, C, Proprietário, Auto.', $data['error'] ?? null);
    }

    public function test_a_process_the_person_does_not_see_is_not_found_and_not_named(): void
    {
        $other = $this->userWithRole('Consultant');
        $calls = [
            ['update_real_estate_priority', ['priority' => 'alta']],
            ['update_real_estate_pending_side', ['pending_side' => 'LF']],
        ];
        foreach ($calls as [$name, $extra]) {
            foreach ([$this->ref(), (string) $this->process->id] as $ref) {
                foreach ([true, false] as $dry) {
                    [$ok, $data] = $this->tool($name, $other, ['process' => $ref, 'dry_run' => $dry] + $extra);
                    $this->assertFalse($ok);
                    $this->assertSame('Processo de Imobiliário não encontrado ou sem acesso.', $data['error'] ?? null);
                }
            }
        }
        $fresh = $this->process->fresh();
        $this->assertSame('media', $fresh->priority);
        $this->assertSame('C', $fresh->pending_side);
    }

    public function test_a_role_that_sees_but_may_not_change_is_refused_like_the_screen(): void
    {
        // The Financial Director sees every process (SEE_ALL_ROLES) but canEdit refuses her.
        $director = $this->userWithRole('FinancialDirector');
        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool('update_real_estate_priority', $director, ['process' => $this->ref(), 'priority' => 'alta', 'dry_run' => $dry]);
            $this->assertFalse($ok);
            $this->assertSame('Não tens permissão para alterar a prioridade deste processo.', $data['error'] ?? null);

            [$ok, $data] = $this->tool('update_real_estate_pending_side', $director, ['process' => $this->ref(), 'pending_side' => 'LF', 'dry_run' => $dry]);
            $this->assertFalse($ok);
            $this->assertSame('Não tens permissão para alterar a pendência deste processo.', $data['error'] ?? null);
        }
        $this->actingAs($director)->patch(route('real-estate.process.update-priority', ['id' => $this->process->id]), ['priority' => 'alta'])->assertForbidden();
        $fresh = $this->process->fresh();
        $this->assertSame('media', $fresh->priority);
        $this->assertSame('C', $fresh->pending_side);
    }

    public function test_a_closed_process_is_refused_to_the_consultant_but_not_to_whoever_may_close(): void
    {
        $this->process->forceFill(['stage' => 'Recusado'])->save();

        [$ok, $data] = $this->tool('update_real_estate_priority', $this->consultant, ['process' => $this->ref(), 'priority' => 'baixa', 'dry_run' => true]);
        $this->assertFalse($ok);
        $this->assertSame('Não tens permissão para alterar a prioridade deste processo.', $data['error'] ?? null);

        [$ok, $data] = $this->tool('update_real_estate_priority', $this->userWithRole('RealEstateManager'), ['process' => $this->ref(), 'priority' => 'baixa', 'dry_run' => false]);
        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('baixa', $this->process->fresh()->priority);
    }
}

<?php

namespace Tests\Feature\Mida;

use App\Models\RealEstateProcess;
use App\Models\RealEstateProcessNote;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1828 (LF-1825 #26) — add_real_estate_note: «Adicionar nota» do processo
 * de Imobiliário, com o âmbito da página (visibleTo) e a regra da própria ação
 * (RealEstateProcessController::addNote → canEdit 'add_note').
 */
class MidaRealEstateNoteToolTest extends TestCase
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
        $this->process = $this->makeProcess($this->consultant);
    }

    /** @return array{0: bool, 1: array} */
    private function tool(User $user, array $args): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute('add_real_estate_note', $args, $user);

        return [$result['ok'], json_decode($result['content'], true) ?? []];
    }

    private function offered(User $user): bool
    {
        $names = array_map(fn ($d) => $d['function']['name'] ?? $d['name'] ?? null, app(MidaToolRegistry::class)->definitionsForUser($user));

        return in_array('add_real_estate_note', $names, true);
    }

    public function test_offered_only_to_whoever_opens_the_real_estate_processes(): void
    {
        $this->assertTrue($this->offered($this->consultant));
        $this->assertTrue($this->offered($this->userWithRole('RealEstateManager')));
        $this->assertFalse($this->offered($this->userWithRole('CreditManager')), 'CreditManager does not open /imobiliario/processos');
        $this->assertTrue(app(MidaToolRegistry::class)->isWriteTool('add_real_estate_note'));
    }

    public function test_dry_run_previews_and_writes_nothing(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['process' => $this->process->number, 'note' => 'Proprietário liga amanhã', 'dry_run' => true]);

        $this->assertTrue($ok);
        $this->assertTrue($data['dry_run']);
        $this->assertSame(0, RealEstateProcessNote::count());
    }

    public function test_confirmed_write_adds_the_note_as_the_person_by_number_or_id(): void
    {
        [$ok] = $this->tool($this->consultant, ['process' => $this->process->number, 'note' => 'NOTA_POR_NUMERO', 'dry_run' => false]);
        $this->assertTrue($ok);
        [$ok] = $this->tool($this->consultant, ['process' => (string) $this->process->id, 'note' => 'NOTA_POR_ID', 'dry_run' => false]);
        $this->assertTrue($ok);

        $this->assertSame(['NOTA_POR_NUMERO', 'NOTA_POR_ID'], RealEstateProcessNote::where('real_estate_process_id', $this->process->id)
            ->orderBy('id')->pluck('note')->all());
        $this->assertSame([$this->consultant->id], RealEstateProcessNote::pluck('user_id')->unique()->values()->all());
    }

    public function test_a_process_the_person_does_not_see_is_not_found_and_not_named(): void
    {
        $other = $this->userWithRole('Consultant');

        foreach ([$this->process->number, (string) $this->process->id] as $ref) {
            foreach ([true, false] as $dry) {
                [$ok, $data] = $this->tool($other, ['process' => $ref, 'note' => 'ALHEIA', 'dry_run' => $dry]);
                $this->assertFalse($ok);
                $this->assertSame('Processo de Imobiliário não encontrado ou sem acesso.', $data['error'] ?? null);
            }
        }
        $this->assertSame(0, RealEstateProcessNote::count());
    }

    public function test_a_role_that_sees_but_may_not_note_is_refused_like_the_screen(): void
    {
        // The Financial Director sees every process (SEE_ALL_ROLES) but canEdit refuses her.
        $director = $this->userWithRole('FinancialDirector');
        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($director, ['process' => $this->process->number, 'note' => 'RECUSADA', 'dry_run' => $dry]);
            $this->assertFalse($ok);
            $this->assertSame('Não tem permissão para adicionar notas a este processo de Imobiliário.', $data['error'] ?? null);
        }
        // The same rule as the screen: the HTTP action refuses her too.
        $this->actingAs($director)->post(route('real-estate.process.add-note', ['id' => $this->process->id]), ['note' => 'X'])->assertForbidden();
        $this->assertSame(0, RealEstateProcessNote::count());
    }

    public function test_empty_and_too_long_notes_are_refused_before_any_write(): void
    {
        [$ok] = $this->tool($this->consultant, ['process' => $this->process->number, 'note' => '   ', 'dry_run' => false]);
        $this->assertFalse($ok);
        [$ok, $data] = $this->tool($this->consultant, ['process' => $this->process->number, 'note' => str_repeat('a', 5001), 'dry_run' => false]);
        $this->assertFalse($ok);
        $this->assertStringContainsString('5000', $data['error'] ?? '');
        $this->assertSame(0, RealEstateProcessNote::count());
    }
}

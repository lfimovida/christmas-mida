<?php

namespace Tests\Feature\Mida;

use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100994 (quality round 26, DEV): «quem é o gestor de crédito desse?» on a
 * process with no credit manager was answered with its creator/responsible
 * (get_process returned creator and assigned_to only). get_process now carries
 * the «Gestor(a) de Crédito» card every viewer of the process sees.
 */
class MidaProcessCreditManagerTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
    }

    public function test_get_process_names_the_credit_manager_apart_from_the_responsible(): void
    {
        $ceo = $this->staff('CEO', 'gc-ceo@synthetic.test');
        $gc = $this->staff('CreditManager', 'gc-gestora@synthetic.test');
        $responsible = $this->staff('Consultant', 'gc-responsavel@synthetic.test');
        [$process] = $this->creditProcess($gc, 'LFS.11.994');
        $process->forceFill(['creator_id' => $responsible->id, 'assigned_id' => $responsible->id])->save();

        $data = $this->getProcess($process->id, $ceo);

        $this->assertSame($gc->name, $data['credit_manager']);
        $this->assertSame($responsible->name, $data['assigned_to']);
    }

    /**
     * Merge-up with LF-1862: the list names the GC only for the grouping roles, but the
     * detail screen shows the «Gestor(a) de Crédito» card to every viewer, so
     * get_process names it to the consultant responsible too (one source:
     * processScreenFields, detail: true).
     */
    public function test_the_responsible_consultant_also_gets_the_credit_manager(): void
    {
        $gc = $this->staff('CreditManager', 'gc-gestora4@synthetic.test');
        $responsible = $this->staff('Consultant', 'gc-responsavel4@synthetic.test');
        [$process] = $this->creditProcess($gc, 'LFS.11.996');
        $process->forceFill(['creator_id' => $responsible->id, 'assigned_id' => $responsible->id])->save();

        $data = $this->getProcess($process->id, $responsible);

        $this->assertSame($gc->name, $data['credit_manager']);
        $this->assertSame($responsible->name, $data['assigned_to']);
    }

    /** t43 LOW: the detail card has no role check, so a GC whose role changed is still named. */
    public function test_an_assigned_credit_manager_whose_role_changed_is_still_named(): void
    {
        $ceo = $this->staff('CEO', 'gc-ceo5@synthetic.test');
        $gc = $this->staff('CreditManager', 'gc-gestora5@synthetic.test');
        [$process] = $this->creditProcess($gc, 'LFS.11.997');
        $gc->syncRoles(['Consultant']);

        $this->assertSame($gc->name, $this->getProcess($process->id, $ceo)['credit_manager']);
    }

    /** DEV 5109: no credit manager → null («Por atribuir»), never the creator or the responsible. */
    public function test_an_unassigned_credit_manager_is_null(): void
    {
        $ceo = $this->staff('CEO', 'gc-ceo2@synthetic.test');
        $creator = $this->staff('CreditManager', 'gc-criador@synthetic.test');
        [$process] = $this->creditProcess($creator, 'LFS.11.995');
        $process->forceFill(['credit_manager_id' => null, 'assigned_id' => $creator->id])->save();

        $data = $this->getProcess($process->id, $ceo);

        $this->assertArrayHasKey('credit_manager', $data);
        $this->assertNull($data['credit_manager']);
        $this->assertSame($creator->name, $data['assigned_to']);
    }

    public function test_the_tool_description_separates_responsible_and_credit_manager(): void
    {
        $ceo = $this->staff('CEO', 'gc-ceo3@synthetic.test');
        $def = collect(app(MidaToolRegistry::class)->definitionsForUser($ceo))->firstWhere('function.name', 'get_process');

        $this->assertStringContainsString('assigned_to é o responsável do processo, NÃO o gestor de crédito', $def['function']['description']);
        $this->assertStringContainsString('null = «Por atribuir»', $def['function']['description']);
    }

    private function getProcess(int $id, $user): array
    {
        $result = app(MidaToolRegistry::class)->execute('get_process', ['id' => $id], $user);
        $this->assertTrue($result['ok'], $result['content']);

        return json_decode($result['content'], true);
    }
}

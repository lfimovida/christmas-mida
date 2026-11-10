<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\RealEstateProcess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-100650 (auditoria run 2, #63 e #65) — o processo não passa por cima da
 * Gestão de Imóveis.
 *
 *  - «Voltar a publicar» só desfaz o «Suspender anúncio» do próprio processo.
 *    Uma casa que a gestão desligou ou rejeitou fica fora do site; volta pela
 *    gestão. A casa nunca revista continua a ser aprovada pelo processo.
 *  - Editar a casa a partir do processo segue a regra de Gestão de Imóveis
 *    (LF-100348): já revista, no ar ou com pendentes → pending_changes. A
 *    segunda edição de uma casa no ar não vai directa ao anúncio.
 */
class HouseDeactivationSourceTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    private User $consultant;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        $this->consultant = $this->userWithRole('RealEstateAgent');
        $this->manager = $this->userWithRole('RealEstateManager');
    }

    /** A process in «Anúncio do Imóvel» with an approved house on the site. */
    private function publishedProcess(): RealEstateProcess
    {
        $process = $this->makeAdvertisedProcess($this->consultant);
        $process->house->update(['status' => 'approved']);
        $this->assertTrue($process->house->fresh()->isPubliclyAdvertised());

        return $process->fresh();
    }

    private function resume(RealEstateProcess $process)
    {
        return $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.resume-advertising', ['id' => $process->id]));
    }

    private function advertising(RealEstateProcess $process): array
    {
        return $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['advertising'];
    }

    private function assertOffTheSite(House $house): void
    {
        $house->refresh();
        $this->assertFalse((bool) $house->is_active);
        $this->app['auth']->guard()->logout();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get(route('property-details', ['id' => $house->id]))->assertNotFound();
    }

    // ------------------------------------------------ #63 «Voltar a publicar»

    public function test_the_consultant_cannot_resume_a_house_management_switched_off(): void
    {
        $process = $this->publishedProcess();
        $house = $process->house;

        $this->actingAs($this->manager)
            ->patch(route('admin.houses.toggle-active', $house->id))
            ->assertRedirect();
        $house->refresh();
        $this->assertFalse((bool) $house->is_active);
        $this->assertSame(House::DEACTIVATED_BY_MANAGEMENT, $house->deactivated_by);

        $ad = $this->advertising($process);
        $this->assertFalse($ad['can_resume']);
        $this->assertStringContainsString('Só a gestão', $ad['resume_refusal']);
        $this->assertTrue($ad['house_vetoed']);
        $this->assertFalse($ad['house_veto_resumable']);

        $this->resume($process)->assertSessionHasErrors('reason');
        $this->assertOffTheSite($house);

        // Management can still put it back, and that clears the record.
        $this->actingAs($this->manager)->patch(route('admin.houses.toggle-active', $house->id));
        $house->refresh();
        $this->assertTrue((bool) $house->is_active);
        $this->assertNull($house->deactivated_by);
    }

    public function test_the_consultant_cannot_resume_a_rejected_house(): void
    {
        $process = $this->makeAdvertisedProcess($this->consultant);
        $house = $process->house;
        $house->update(['is_active' => false]);
        $house->forceFill(['deactivated_by' => null])->save();

        $this->actingAs($this->manager)
            ->post(route('admin.houses.reject', $house->id), ['rejection_reason' => 'Fotografias de outra casa.'])
            ->assertRedirect();
        $house->refresh();
        $this->assertSame('rejected', $house->status);
        $this->assertSame(House::DEACTIVATED_BY_REJECTION, $house->deactivated_by);

        $ad = $this->advertising($process);
        $this->assertFalse($ad['can_resume']);
        $this->assertStringContainsString('rejeitado', $ad['house_veto_reason']);
        $this->assertStringContainsString('rejeitado', $ad['resume_refusal']);

        $this->resume($process)->assertSessionHasErrors('reason');
        $this->assertSame('rejected', $house->fresh()->status);
        $this->assertOffTheSite($house);
    }

    /** Anchor: what the process suspended, the process resumes. */
    public function test_the_process_resumes_what_it_suspended_itself(): void
    {
        $process = $this->publishedProcess();
        $house = $process->house;

        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.suspend-advertising', ['id' => $process->id]), ['reason' => 'Pausa pedida pelo proprietário.'])
            ->assertSessionHasNoErrors();
        $house->refresh();
        $this->assertSame(House::DEACTIVATED_BY_PROCESS, $house->deactivated_by);
        $this->assertSame((int) $process->id, (int) $house->deactivated_by_process_id);

        $ad = $this->advertising($process);
        $this->assertTrue($ad['can_resume']);
        $this->assertNull($ad['resume_refusal']);
        $this->assertTrue($ad['house_veto_resumable']);

        $this->resume($process)->assertSessionHasNoErrors();
        $house->refresh();
        $this->assertTrue((bool) $house->is_active);
        $this->assertNull($house->deactivated_by);
        $this->assertNull($house->deactivated_by_process_id);
        $this->get(route('property-details', ['id' => $house->id]))->assertOk();
    }

    /** A suspension that management then confirmed (off → on → off) is management's. */
    public function test_a_management_switch_off_after_the_process_resumed_is_not_the_processs(): void
    {
        $process = $this->publishedProcess();
        $house = $process->house;

        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.suspend-advertising', ['id' => $process->id]), ['reason' => 'Pausa.']);
        $this->resume($process)->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->patch(route('admin.houses.toggle-active', $house->id));

        $this->resume($process)->assertSessionHasErrors('reason');
        $this->assertOffTheSite($house);
    }

    /** Suspend the published house from the process (deactivated_by = process). */
    private function suspendFromProcess(RealEstateProcess $process): void
    {
        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.suspend-advertising', ['id' => $process->id]), ['reason' => 'Pausa.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(House::DEACTIVATED_BY_PROCESS, $process->house->fresh()->deactivated_by);
    }

    /**
     * Review MED-1: approving an agent's requested deactivation on a house the
     * process had already suspended is management's switch-off, although
     * `is_active` does not change.
     */
    public function test_approving_a_requested_deactivation_after_a_process_suspension_is_managements(): void
    {
        $process = $this->publishedProcess();
        $house = $process->house;
        $house->forceFill([
            'status' => 'pending',
            'pending_changes' => ['is_active' => ['old' => true, 'new' => false]],
        ])->saveQuietly();
        $this->suspendFromProcess($process);

        $this->actingAs($this->manager)
            ->post(route('admin.houses.approve', $house->id))
            ->assertRedirect();
        $house->refresh();
        $this->assertSame('approved', $house->status);
        $this->assertSame(House::DEACTIVATED_BY_MANAGEMENT, $house->deactivated_by);
        $this->assertNull($house->deactivated_by_process_id);

        $this->assertFalse($this->advertising($process)['can_resume']);
        $this->resume($process)->assertSessionHasErrors('reason');
        $this->assertOffTheSite($house);
    }

    /**
     * The manager's edit form, as Edit.jsx posts it: every field back plus
     * `is_active` ('0' for a house that is off). Only the title changes.
     */
    private function managerSavesTitle(House $house, string $title): void
    {
        $house->refresh();
        $this->actingAs($this->manager)->put(route('admin.houses.update', $house->id), [
            'title' => $title,
            'listing_type' => $house->listing_type,
            'location' => $house->location,
            'city' => $house->city,
            'property_type' => $house->property_type,
            'price' => $house->price,
            'bedrooms' => $house->bedrooms,
            'bathrooms' => $house->bathrooms,
            'area' => $house->area,
            'is_active' => $house->is_active ? '1' : '0',
        ])->assertSessionHasNoErrors();
        $this->assertSame($title, $house->fresh()->title);
    }

    /** Review MED-2: a typo fix by a manager does not take a process suspension over. */
    public function test_a_manager_title_fix_on_a_suspended_house_keeps_the_suspension_the_processs(): void
    {
        $process = $this->publishedProcess();
        $house = $process->house;
        $this->suspendFromProcess($process);

        $this->managerSavesTitle($house, 'Moradia T3 com jardim');

        $this->assertSame(House::DEACTIVATED_BY_PROCESS, $house->fresh()->deactivated_by);
        $this->resume($process)->assertSessionHasNoErrors();
        $this->assertTrue((bool) $house->fresh()->is_active);
    }

    /** Review MED-2: a typo fix on a never-reviewed process house does not stop the stage publishing it. */
    public function test_a_manager_title_fix_on_a_never_reviewed_house_keeps_it_publishable_by_the_stage(): void
    {
        $process = $this->makeProcess($this->consultant);
        $this->signRgpd($process);
        $this->registerContract($process);
        $this->deliverEnergyCertificate($process);
        $house = $process->house; // pending + off, never reviewed

        $this->managerSavesTitle($house, 'Moradia T3 com jardim');
        $this->assertNull($house->fresh()->deactivated_by);

        $this->actingAs($this->manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $process->id]), ['stage' => 'Anúncio do Imóvel'])
            ->assertSessionHasNoErrors();
        $house->refresh();
        $this->assertSame('approved', $house->status);
        $this->assertTrue((bool) $house->is_active);
    }

    // ------------------------------- «Manter desligada» (Gestão de Imóveis)

    public function test_a_manager_keeps_a_suspended_house_off_and_the_process_can_no_longer_resume_it(): void
    {
        $process = $this->publishedProcess();
        $house = $process->house;
        $this->suspendFromProcess($process);

        $listed = collect($this->actingAs($this->manager)->get(route('admin.houses.index'))
            ->viewData('page')['props']['houses'])->firstWhere('id', $house->id);
        $this->assertTrue($listed['suspended_by_process']);

        $this->actingAs($this->manager)
            ->patch(route('admin.houses.keep-off', $house->id))
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $house->refresh();
        $this->assertSame(House::DEACTIVATED_BY_MANAGEMENT, $house->deactivated_by);
        $this->assertNull($house->deactivated_by_process_id);

        $this->resume($process)->assertSessionHasErrors('reason');
        $this->assertOffTheSite($house);
    }

    public function test_only_management_can_keep_a_house_off(): void
    {
        $house = $this->makeHouse(['agent_id' => $this->consultant->id, 'status' => 'approved', 'is_active' => true]);
        $process = $this->makeProcess($this->consultant, ['house_id' => $house->id]);
        $house->deactivate(House::DEACTIVATED_BY_PROCESS, (int) $process->id);

        // The owning agent (who may switch the house off) still cannot veto the process.
        $this->actingAs($this->consultant)
            ->patch(route('admin.houses.keep-off', $house->id))
            ->assertForbidden();
        $this->assertSame(House::DEACTIVATED_BY_PROCESS, $house->fresh()->deactivated_by);
    }

    public function test_keep_off_refuses_a_house_the_process_did_not_suspend(): void
    {
        $cases = [
            'live' => ['is_active' => true],
            'management' => ['is_active' => false, 'deactivated_by' => House::DEACTIVATED_BY_MANAGEMENT],
            'rejected' => ['is_active' => false, 'status' => 'rejected', 'deactivated_by' => House::DEACTIVATED_BY_REJECTION],
            'unknown' => ['is_active' => false, 'deactivated_by' => null],
        ];
        foreach ($cases as $name => $state) {
            $house = $this->makeHouse(['status' => 'approved', 'location' => 'Rua '.$name]);
            $house->forceFill($state)->saveQuietly();
            $before = $house->fresh()->deactivated_by;

            $this->actingAs($this->manager)
                ->patch(route('admin.houses.keep-off', $house->id))
                ->assertSessionHasErrors('house');
            $this->assertSame($before, $house->fresh()->deactivated_by, $name);
            $this->assertSame($state['is_active'], (bool) $house->fresh()->is_active, $name);
        }

        // As JSON it is a 422.
        $this->actingAs($this->manager)
            ->patchJson(route('admin.houses.keep-off', $house->id))
            ->assertStatus(422);
    }

    /** Another process's suspension: the refusal and the stage confirmation say so. */
    public function test_the_veto_reason_names_another_processs_suspension(): void
    {
        $process = $this->publishedProcess();
        $house = $process->house;
        $house->forceFill([
            'is_active' => false,
            'deactivated_by' => House::DEACTIVATED_BY_PROCESS,
            'deactivated_by_process_id' => $process->id + 1000,
        ])->saveQuietly();

        // LF-100650 (validation): the suspending process no longer exists, so
        // it cannot resume either — the sentence points to management.
        $ad = $this->advertising($process);
        $this->assertFalse($ad['can_resume']);
        $this->assertStringContainsString('processo anterior', $ad['resume_refusal']);
        $this->assertStringContainsString('Só a gestão', $ad['resume_refusal']);
        $this->assertStringContainsString('processo anterior', $ad['house_veto_reason']);
    }

    /** LF-100650 (validation): the process that suspended it was closed; a new one for the house is sent to management. */
    public function test_a_suspension_by_a_closed_process_points_the_new_process_to_management(): void
    {
        $previous = $this->publishedProcess();
        $house = $previous->house;
        $this->suspendFromProcess($previous);
        $previous->update(['stage' => 'Recusado']);
        $this->assertFalse($previous->fresh()->advertises());

        $current = RealEstateProcess::create(array_merge(
            \Illuminate\Support\Arr::except($previous->fresh()->getAttributes(), ['id', 'created_at', 'updated_at']),
            ['stage' => 'Anúncio do Imóvel', 'house_id' => $house->id],
        ));

        $ad = $this->advertising($current->fresh());
        $this->assertFalse($ad['can_resume']);
        $this->assertSame(
            'O anúncio foi suspenso por um processo anterior deste imóvel, que já não está ativo. Só a gestão o pode voltar a ativar, em Gestão de Imóveis.',
            $ad['resume_refusal'],
        );
        $this->resume($current)->assertSessionHasErrors('reason');
        $this->assertOffTheSite($house);
    }

    /** While the suspending process still advertises, the sentence names it. */
    public function test_a_suspension_by_another_advertising_process_names_that_process(): void
    {
        $other = $this->publishedProcess();
        $house = $other->house;
        $this->suspendFromProcess($other);

        $current = RealEstateProcess::create(array_merge(
            \Illuminate\Support\Arr::except($other->fresh()->getAttributes(), ['id', 'created_at', 'updated_at']),
            ['stage' => 'Anúncio do Imóvel', 'house_id' => $house->id],
        ));

        $ad = $this->advertising($current->fresh());
        $this->assertFalse($ad['can_resume']);
        $this->assertStringContainsString('só esse processo o pode retomar', $ad['resume_refusal']);
    }

    /** Houses switched off before the column existed: origin unknown, not resumable. */
    public function test_a_house_switched_off_before_the_column_existed_is_not_resumable(): void
    {
        $process = $this->publishedProcess();
        $house = $process->house;
        $house->forceFill(['is_active' => false, 'deactivated_by' => null])->saveQuietly();

        $this->assertFalse($this->advertising($process)['can_resume']);
        $this->resume($process)->assertSessionHasErrors('reason');
        $this->assertOffTheSite($house);
    }

    /** The never-reviewed house path stays: resume approves and publishes it. */
    public function test_a_never_reviewed_house_is_still_approved_and_published_by_resume(): void
    {
        $process = $this->makeAdvertisedProcess($this->consultant);
        $house = $process->house;
        $house->forceFill(['status' => 'pending', 'is_active' => false, 'deactivated_by' => null])->saveQuietly();

        $this->assertTrue($this->advertising($process)['can_resume']);
        $this->assertFalse($this->advertising($process)['house_vetoed']);

        $this->resume($process)->assertSessionHasNoErrors();
        $house->refresh();
        $this->assertSame('approved', $house->status);
        $this->assertTrue((bool) $house->is_active);
    }

    /** A pending house that management switched off is not approved by the stage either. */
    public function test_entering_the_stage_does_not_publish_a_pending_house_management_switched_off(): void
    {
        $process = $this->makeProcess($this->consultant);
        $this->signRgpd($process);
        $this->registerContract($process);
        $this->deliverEnergyCertificate($process);
        $house = $process->house;
        $house->update(['is_active' => true]); // pending + active (before approvals existed)
        $this->actingAs($this->manager)->patch(route('admin.houses.toggle-active', $house->id));
        $this->assertSame(House::DEACTIVATED_BY_MANAGEMENT, $house->fresh()->deactivated_by);

        $this->actingAs($this->manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $process->id]), ['stage' => 'Anúncio do Imóvel'])
            ->assertSessionHasNoErrors();

        $this->assertSame('pending', $house->fresh()->status);
        $this->assertOffTheSite($house);
    }

    // --------------------------------------- #65 editar a casa pelo processo

    private function housePayload(House $house, array $overrides): array
    {
        return $overrides + [
            'location' => $house->location, 'city' => $house->city, 'district' => $house->district,
            'property_type' => $house->property_type, 'price' => (float) $house->price, 'area' => (float) $house->area,
            'bedrooms' => $house->bedrooms, 'bathrooms' => $house->bathrooms, 'description' => $house->description,
        ];
    }

    public function test_a_second_edit_to_a_live_house_stays_in_pending_changes(): void
    {
        $house = $this->makeHouse(['agent_id' => $this->consultant->id, 'status' => 'approved', 'is_active' => true, 'price' => 500000]);
        $process = $this->makeProcess($this->consultant, ['house_id' => $house->id]);
        $payload = $this->housePayload($house, []);

        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-house', ['id' => $process->id]), ['price' => 400000] + $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame('pending', $house->fresh()->status);
        $this->assertTrue((bool) $house->fresh()->is_active, 'still live after the first edit');

        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-house', ['id' => $process->id]), ['price' => 1, 'description' => "Nova\r\nlinha"] + $payload)
            ->assertSessionHasNoErrors();

        $fresh = $house->fresh();
        $this->assertSame(500000.0, (float) $fresh->price, 'the live listing does not change without approval');
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame('pending', $fresh->status);
        $this->assertEquals(1, $fresh->pending_changes['price']['new']);
        $this->assertEquals(500000, $fresh->pending_changes['price']['old'], '«old» is the live price, never the previous pending «new» (400000)');
        $this->assertSame("Nova\r\nlinha", $fresh->pending_changes['description']['new']);

        // A field sent back at its live value does not undo the pending one.
        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-house', ['id' => $process->id]), ['price' => 500000, 'area' => 120] + $payload)
            ->assertSessionHasNoErrors();
        $fresh = $house->fresh();
        $this->assertEquals(1, $fresh->pending_changes['price']['new']);
        $this->assertEquals(120, $fresh->pending_changes['area']['new']);
        $this->assertSame(500000.0, (float) $fresh->price);
    }

    public function test_a_never_reviewed_offline_house_is_edited_directly(): void
    {
        $house = $this->makeHouse(['agent_id' => $this->consultant->id, 'status' => 'pending', 'is_active' => false, 'price' => 300000]);
        $process = $this->makeProcess($this->consultant, ['house_id' => $house->id]);

        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-house', ['id' => $process->id]), $this->housePayload($house, ['price' => 310000]))
            ->assertSessionHasNoErrors();

        $fresh = $house->fresh();
        $this->assertSame(310000.0, (float) $fresh->price);
        $this->assertNull($fresh->pending_changes);
        $this->assertSame('pending', $fresh->status);
    }

    /** An offline house that was already reviewed (approved, switched off) still goes to approval. */
    public function test_an_approved_offline_house_goes_to_approval(): void
    {
        $house = $this->makeHouse(['agent_id' => $this->consultant->id, 'status' => 'approved', 'is_active' => false, 'price' => 300000]);
        $process = $this->makeProcess($this->consultant, ['house_id' => $house->id]);

        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-house', ['id' => $process->id]), $this->housePayload($house, ['price' => 1]))
            ->assertSessionHasNoErrors();

        $this->assertSame(300000.0, (float) $house->fresh()->price);
        $this->assertEquals(1, $house->fresh()->pending_changes['price']['new']);
    }
}

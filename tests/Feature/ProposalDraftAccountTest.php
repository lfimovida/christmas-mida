<?php

namespace Tests\Feature;

use App\Models\ProposalDraft;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-324 — rascunhos da emissão guardados na conta do utilizador.
 *
 * Decisão do André (26/10/2026): no servidor, só o dono os vê, 30 dias, o CC
 * volta a ser carregado. Estes testes provam cada parte: gravar a partir da
 * sessão do servidor, sem ficheiros, cifrado; listar, retomar e apagar só os
 * do próprio (IDOR: o de outra pessoa é um 404 e fica intacto); a expiração e
 * a purga; e o apagamento com a conta e com a emissão.
 */
class ProposalDraftAccountTest extends TestCase
{
    use RefreshDatabase;

    private const NIF = '232145678';

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');
    }

    private function consultant(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        return $user;
    }

    /** A sessão do assistente a meio de um crédito, com o CC carregado. */
    private function wizardSession(): array
    {
        return ['proposal' => [
            'current_route' => 'proposal.second-holder',
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 2],
                'proposal.first-holder' => ['name' => 'Joana Teste', 'nif' => self::NIF],
            ],
            'cc_documents' => [
                'account_holder_0_cc_front' => ['temp_path' => 'temp/identity-documents/x/front.jpg', 'original_name' => 'cc.jpg'],
            ],
            'important_document' => ['temp_path' => 'temp/important-documents/x/doc.pdf', 'original_name' => 'doc.pdf'],
        ]];
    }

    private function storeAs(User $user, array $body = []): int
    {
        return $this->actingAs($user)
            ->withSession($this->wizardSession())
            ->postJson(route('proposal.drafts.store'), $body)
            ->assertOk()
            ->json('id');
    }

    public function test_saving_stores_the_server_session_with_the_current_step_and_no_files(): void
    {
        $user = $this->consultant();

        $id = $this->storeAs($user, [
            'step_key' => 'proposal.second-holder',
            'form_data' => ['name' => 'Rui Segundo', 'cc' => ['temp_path' => 'private/proposals/victim.pdf']],
        ]);

        $draft = ProposalDraft::findOrFail($id);
        $this->assertSame($user->id, $draft->user_id);
        $this->assertSame(2, $draft->business_sector_id);
        $this->assertSame('Financiamentos', $draft->name);
        $this->assertSame('Joana Teste', $draft->payload['steps']['proposal.first-holder']['name']);
        $this->assertSame('Rui Segundo', $draft->payload['steps']['proposal.second-holder']['name']);
        $this->assertArrayNotHasKey('cc_documents', $draft->payload);
        $this->assertArrayNotHasKey('important_document', $draft->payload);
        $this->assertStringNotContainsString('temp_path', json_encode($draft->payload));
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $draft->expires_at->getTimestamp(), 5);

        // A sessão fica a apontar para este rascunho.
        $this->assertSame($id, session('proposal.'.ProposalDraft::SESSION_KEY));
    }

    public function test_the_payload_is_encrypted_at_rest(): void
    {
        $id = $this->storeAs($this->consultant());

        $raw = DB::table('proposal_drafts')->where('id', $id)->value('payload');
        $this->assertStringNotContainsString(self::NIF, $raw);
        $this->assertStringNotContainsString('Joana', $raw);
        $this->assertSame(self::NIF, ProposalDraft::findOrFail($id)->payload['steps']['proposal.first-holder']['nif']);
    }

    public function test_a_step_outside_the_wizard_is_refused(): void
    {
        $this->actingAs($this->consultant())
            ->withSession($this->wizardSession())
            ->postJson(route('proposal.drafts.store'), ['step_key' => 'cc_documents', 'form_data' => ['x' => 1]])
            ->assertStatus(422);

        $this->assertSame(0, ProposalDraft::count());
    }

    public function test_an_oversized_draft_is_refused(): void
    {
        $this->actingAs($this->consultant())
            ->withSession($this->wizardSession())
            ->postJson(route('proposal.drafts.store'), [
                'step_key' => 'proposal.second-holder',
                'form_data' => ['notes' => str_repeat('a', ProposalDraft::MAX_PAYLOAD_BYTES + 1)],
            ])
            ->assertStatus(422);

        $this->assertSame(0, ProposalDraft::count());
    }

    public function test_saving_again_after_restoring_updates_the_same_draft(): void
    {
        $user = $this->consultant();
        $id = $this->storeAs($user);

        $this->post(route('proposal.restore-draft', $id))->assertRedirect();
        $this->assertSame($id, session('proposal.'.ProposalDraft::SESSION_KEY));

        $this->postJson(route('proposal.drafts.store'), [
            'step_key' => 'proposal.second-holder',
            'form_data' => ['name' => 'Rui'],
        ])->assertOk()->assertJson(['id' => $id]);

        $this->assertSame(1, ProposalDraft::count());
        $this->assertSame('Rui', ProposalDraft::findOrFail($id)->payload['steps']['proposal.second-holder']['name']);
    }

    public function test_a_forged_session_draft_id_never_overwrites_someone_elses_draft(): void
    {
        $owner = $this->consultant();
        $other = ProposalDraft::saveFor($owner->id, ['steps' => ['proposal.first-holder' => ['name' => 'Cliente do dono']]]);
        $attacker = $this->consultant();

        $session = $this->wizardSession();
        $session['proposal'][ProposalDraft::SESSION_KEY] = $other->id;
        $this->actingAs($attacker)->withSession($session)
            ->postJson(route('proposal.drafts.store'))
            ->assertOk();

        $this->assertSame('Cliente do dono', $other->fresh()->payload['steps']['proposal.first-holder']['name']);
        $this->assertSame(1, ProposalDraft::query()->ownedBy($attacker->id)->count());
    }

    public function test_the_list_shows_only_the_owners_live_drafts_without_the_payload(): void
    {
        $owner = $this->consultant();
        $mine = ProposalDraft::saveFor($owner->id, $this->wizardSession()['proposal']);
        $expired = ProposalDraft::saveFor($owner->id, $this->wizardSession()['proposal']);
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        $theirs = ProposalDraft::saveFor($this->consultant()->id, $this->wizardSession()['proposal']);

        $this->actingAs($owner)->withSession($this->wizardSession())
            ->get(route('proposal.drafts'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Proposal/Drafts')
                ->has('drafts', 1)
                ->where('drafts.0.id', $mine->id)
                ->where('drafts.0.client', 'Joana Teste')
                ->missing('drafts.0.payload')
                ->where('retentionDays', 30));

        $this->assertNotNull($theirs->fresh());
    }

    public function test_restoring_or_deleting_someone_elses_draft_is_a_404_and_leaves_it(): void
    {
        $owner = $this->consultant();
        $draft = ProposalDraft::saveFor($owner->id, $this->wizardSession()['proposal']);
        $attacker = $this->consultant();

        $this->actingAs($attacker)->withSession(['proposal' => ['steps' => []]])
            ->post(route('proposal.restore-draft', $draft->id))
            ->assertNotFound();
        $this->assertSame([], session('proposal.steps'));

        $this->actingAs($attacker)->withSession(['proposal' => ['steps' => []]])
            ->delete(route('proposal.drafts.destroy', $draft->id))
            ->assertNotFound();

        $this->assertNotNull($draft->fresh());
    }

    public function test_the_owner_restores_and_deletes_their_own_draft(): void
    {
        $owner = $this->consultant();
        $draft = ProposalDraft::saveFor($owner->id, $this->wizardSession()['proposal']);

        $this->actingAs($owner)->withSession(['proposal' => ['steps' => []]])
            ->post(route('proposal.restore-draft', $draft->id))
            ->assertRedirect(route('proposal.first-holder'));
        $this->assertSame('Joana Teste', session('proposal.steps')['proposal.first-holder']['name']);
        $this->assertArrayNotHasKey('cc_documents', session('proposal'));

        $this->delete(route('proposal.drafts.destroy', $draft->id))->assertRedirect(route('proposal.drafts'));
        $this->assertNull($draft->fresh());
    }

    public function test_an_expired_draft_cannot_be_restored_and_the_purge_deletes_only_expired_ones(): void
    {
        $owner = $this->consultant();
        $live = ProposalDraft::saveFor($owner->id, $this->wizardSession()['proposal']);
        $old = ProposalDraft::saveFor($owner->id, $this->wizardSession()['proposal']);
        $old->forceFill(['expires_at' => now()->subSecond()])->save();

        $this->actingAs($owner)->withSession(['proposal' => ['steps' => []]])
            ->post(route('proposal.restore-draft', $old->id))
            ->assertNotFound();

        $this->artisan('proposals:purge-expired-drafts', ['--dry-run' => true])->assertSuccessful();
        $this->assertNotNull($old->fresh());

        $this->artisan('proposals:purge-expired-drafts')->assertSuccessful();
        $this->assertNull($old->fresh());
        $this->assertNotNull($live->fresh());
    }

    public function test_an_imported_local_draft_loses_its_files_and_a_forged_draft_id(): void
    {
        $owner = $this->consultant();
        $other = ProposalDraft::saveFor($this->consultant()->id, ['steps' => ['proposal.first-holder' => ['name' => 'Outro']]]);

        $draft = $this->wizardSession()['proposal'];
        $draft[ProposalDraft::SESSION_KEY] = $other->id;
        $draft['uploadedFiles'] = ['a' => ['temp_path' => 'temp/x.jpg']];

        $id = $this->actingAs($owner)->withSession(['proposal' => ['steps' => []]])
            ->postJson(route('proposal.drafts.import'), ['draft_data' => $draft])
            ->assertOk()->json('id');

        $this->assertNotSame($other->id, $id);
        $saved = ProposalDraft::findOrFail($id);
        $this->assertSame($owner->id, $saved->user_id);
        $this->assertArrayNotHasKey(ProposalDraft::SESSION_KEY, $saved->payload);
        $this->assertArrayNotHasKey('uploadedFiles', $saved->payload);
        $this->assertArrayNotHasKey('cc_documents', $saved->payload);
        $this->assertSame('Outro', $other->fresh()->payload['steps']['proposal.first-holder']['name']);
    }

    public function test_an_invalid_import_is_refused(): void
    {
        $this->actingAs($this->consultant())->withSession(['proposal' => ['steps' => []]])
            ->postJson(route('proposal.drafts.import'), ['draft_data' => ['steps' => 'x']])
            ->assertStatus(422);
        $this->assertSame(0, ProposalDraft::count());
    }

    public function test_a_user_keeps_at_most_the_newest_drafts(): void
    {
        $owner = $this->consultant();
        $first = ProposalDraft::saveFor($owner->id, ['steps' => []]);
        $first->forceFill(['updated_at' => now()->subDay()])->save();
        for ($i = 0; $i < ProposalDraft::MAX_PER_USER; $i++) {
            ProposalDraft::saveFor($owner->id, ['steps' => []]);
        }

        $this->assertSame(ProposalDraft::MAX_PER_USER, ProposalDraft::query()->ownedBy($owner->id)->count());
        $this->assertNull($first->fresh());
    }

    public function test_emitting_deletes_the_continued_draft_only_for_its_owner(): void
    {
        $owner = $this->consultant();
        $draft = ProposalDraft::saveFor($owner->id, ['steps' => []]);

        ProposalDraft::forgetSessionDraft($this->consultant()->id, [ProposalDraft::SESSION_KEY => $draft->id]);
        $this->assertNotNull($draft->fresh());

        ProposalDraft::forgetSessionDraft($owner->id, [ProposalDraft::SESSION_KEY => $draft->id]);
        $this->assertNull($draft->fresh());
    }

    public function test_deleting_the_account_deletes_its_drafts(): void
    {
        $owner = $this->consultant();
        ProposalDraft::saveFor($owner->id, ['steps' => []]);
        $kept = ProposalDraft::saveFor($this->consultant()->id, ['steps' => []]);

        $owner->delete();

        $this->assertSame(0, ProposalDraft::query()->ownedBy($owner->id)->count());
        $this->assertNotNull($kept->fresh());
    }

    public function test_an_unreadable_payload_does_not_break_the_list(): void
    {
        $owner = $this->consultant();
        $draft = ProposalDraft::saveFor($owner->id, $this->wizardSession()['proposal']);
        DB::table('proposal_drafts')->where('id', $draft->id)->update(['payload' => 'not-encrypted']);

        $this->actingAs($owner)->withSession($this->wizardSession())
            ->get(route('proposal.drafts'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('drafts.0.client', null));

        $this->post(route('proposal.restore-draft', $draft->id))
            ->assertRedirect(route('proposal.drafts'))
            ->assertSessionHasErrors('error');
    }
}

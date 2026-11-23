<?php

namespace Tests\Feature\Mida;

use App\Models\RealEstateOffer;
use App\Models\RealEstateProcess;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1834 (LF-1825, imobiliário) — decide_real_estate_offer: «Aceitar»,
 * «Recusar» e «Retirada» de uma proposta de compra, com o âmbito da página
 * (visibleTo), a regra das propostas (canEdit 'offers') e o estado da
 * proposta verificados antes da pré-visualização; a Mida nunca escolhe a
 * proposta por quem pede.
 */
class MidaRealEstateOfferDecisionToolTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private User $consultant;

    private RealEstateProcess $process;

    private RealEstateOffer $ana;

    private RealEstateOffer $bruno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        $this->process = $this->makeAdvertisedProcess($this->consultant);
        $this->ana = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana Compradora SINTETICO', 'amount' => 220000]);
        $this->bruno = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Bruno Comprador SINTETICO', 'amount' => 235000]);
    }

    /** @return array{0: bool, 1: array} */
    private function tool(User $user, array $args): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute('decide_real_estate_offer', $args + ['process' => $this->process->number], $user);

        return [$result['ok'], json_decode($result['content'], true) ?? []];
    }

    private function offered(User $user): bool
    {
        $names = array_map(fn ($d) => $d['function']['name'] ?? $d['name'] ?? null, app(MidaToolRegistry::class)->definitionsForUser($user));

        return in_array('decide_real_estate_offer', $names, true);
    }

    public function test_offered_only_to_whoever_opens_the_real_estate_processes(): void
    {
        $this->assertTrue($this->offered($this->consultant));
        $this->assertTrue($this->offered($this->userWithRole('RealEstateManager')));
        $this->assertFalse($this->offered($this->userWithRole('CreditManager')), 'CreditManager does not open /imobiliario/processos');
        $this->assertTrue(app(MidaToolRegistry::class)->isWriteTool('decide_real_estate_offer'));
    }

    public function test_without_an_offer_it_lists_them_and_asks_never_picks(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'aceitar', 'dry_run' => true]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('choose_offer', $data['status']);
        $this->assertEqualsCanonicalizing([$this->ana->id, $this->bruno->id], array_column($data['offers'], 'id'));
        $this->assertNull($this->ana->fresh()->accepted_at);
        $this->assertNull($this->bruno->fresh()->accepted_at);
    }

    public function test_an_ambiguous_name_lists_the_matches_instead_of_choosing(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => 'SINTETICO', 'dry_run' => true]);

        $this->assertTrue($ok);
        $this->assertSame('choose_offer', $data['status']);
        $this->assertSame(0, $this->process->offers()->whereNotNull('accepted_at')->count());
    }

    public function test_a_single_name_match_asks_for_the_id_so_the_confirmation_can_write(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => 'bruno', 'dry_run' => true]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('choose_offer', $data['status']);
        $this->assertSame([$this->bruno->id], array_column($data['offers'], 'id'));
        $this->assertArrayNotHasKey('preview', $data);
        $this->assertNull($this->bruno->fresh()->accepted_at);
    }

    public function test_dry_run_previews_and_writes_nothing(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => (string) $this->bruno->id, 'dry_run' => true]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertTrue($data['dry_run']);
        $this->assertSame('#'.$this->bruno->id, $data['preview']['proposta']);
        $this->assertSame('235 000,00 €', $data['preview']['valor']);
        $this->assertNull($this->bruno->fresh()->accepted_at);
    }

    public function test_confirmed_accept_is_the_screens_action_and_undoes_the_previous_acceptance(): void
    {
        [$ok] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => (string) $this->ana->id, 'dry_run' => false]);
        $this->assertTrue($ok);
        $this->assertSame('aceite', $this->ana->fresh()->status());

        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => (string) $this->bruno->id, 'dry_run' => true]);
        $this->assertTrue($ok);
        $this->assertStringContainsString('Ana Compradora SINTETICO', $data['preview']['atenção']);

        [$ok] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => (string) $this->bruno->id, 'dry_run' => false]);
        $this->assertTrue($ok);
        $this->assertSame('aceite', $this->bruno->fresh()->status());
        $this->assertSame('registada', $this->ana->fresh()->status());
        $this->assertSame($this->consultant->id, (int) $this->bruno->fresh()->accepted_by);
    }

    public function test_reject_asks_for_the_reason_then_records_it(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'recusar', 'offer' => 'Ana', 'dry_run' => true]);
        $this->assertTrue($ok);
        $this->assertSame('missing_fields', $data['status']);
        $this->assertSame(['reason'], array_column($data['missing_fields'], 'field'));

        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'recusar', 'offer' => 'Ana', 'reason' => 'Valor abaixo do mínimo do proprietário', 'dry_run' => true]);
        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('choose_offer', $data['status']);
        $this->assertSame([$this->ana->id], array_column($data['offers'], 'id'));
        $this->assertSame('Valor abaixo do mínimo do proprietário', $data['motivo']);

        [$ok] = $this->tool($this->consultant, ['decision' => 'recusar', 'offer' => (string) $this->ana->id, 'reason' => 'Valor abaixo do mínimo do proprietário', 'dry_run' => false]);
        $this->assertTrue($ok);
        $ana = $this->ana->fresh();
        $this->assertSame('recusada', $ana->status());
        $this->assertSame('Valor abaixo do mínimo do proprietário', $ana->rejection_reason);
        $this->assertSame($this->consultant->id, (int) $ana->rejected_by);
    }

    public function test_withdrawn_is_recorded_without_a_reason(): void
    {
        [$ok] = $this->tool($this->consultant, ['decision' => 'retirada', 'offer' => (string) $this->bruno->id, 'dry_run' => false]);

        $this->assertTrue($ok);
        $this->assertSame('retirada', $this->bruno->fresh()->status());
    }

    public function test_a_closed_offer_is_refused_with_its_state_before_the_preview(): void
    {
        $this->ana->update(['rejected_at' => now(), 'rejection_reason' => 'x']);

        foreach (['aceitar', 'recusar', 'retirada'] as $decision) {
            [$ok, $data] = $this->tool($this->consultant, ['decision' => $decision, 'offer' => (string) $this->ana->id, 'reason' => 'y', 'dry_run' => true]);
            $this->assertFalse($ok, $decision);
            $this->assertStringContainsString('Recusada', $data['error'] ?? '', $decision);
        }
    }

    public function test_an_offer_from_the_public_link_not_yet_registered_cannot_be_accepted(): void
    {
        $received = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Carla Link SINTETICO', 'registered_at' => null, 'registered_by' => null]);

        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => (string) $received->id, 'dry_run' => true]);
        $this->assertFalse($ok);
        $this->assertStringContainsString('Só se aceita uma proposta registada e em vigor', $data['error'] ?? '');

        // Recusar uma proposta recebida é o que o ecrã permite.
        [$ok] = $this->tool($this->consultant, ['decision' => 'recusar', 'offer' => (string) $received->id, 'reason' => 'Fora do prazo', 'dry_run' => false]);
        $this->assertTrue($ok);
        $this->assertSame('recusada', $received->fresh()->status());
    }

    public function test_an_offer_of_another_process_is_never_touched(): void
    {
        $otherProcess = $this->makeAdvertisedProcess($this->consultant);
        $foreign = $this->makeRegisteredOffer($otherProcess, ['buyer_name' => 'Diogo Outro SINTETICO']);

        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => (string) $foreign->id, 'dry_run' => false]);

        $this->assertTrue($ok);
        $this->assertSame('choose_offer', $data['status']);
        $this->assertNotContains($foreign->id, array_column($data['offers'], 'id'));
        $this->assertNull($foreign->fresh()->accepted_at);
    }

    public function test_a_process_the_person_does_not_see_is_not_found_and_not_named(): void
    {
        $other = $this->userWithRole('Consultant');

        foreach ([$this->process->number, (string) $this->process->id] as $ref) {
            foreach ([true, false] as $dry) {
                [$ok, $data] = $this->tool($other, ['process' => $ref, 'decision' => 'aceitar', 'offer' => (string) $this->ana->id, 'dry_run' => $dry]);
                $this->assertFalse($ok);
                $this->assertSame('Processo de Imobiliário não encontrado ou sem acesso.', $data['error'] ?? null);
            }
        }
        $this->assertNull($this->ana->fresh()->accepted_at);
    }

    public function test_a_role_that_sees_but_may_not_manage_offers_is_refused_like_the_screen(): void
    {
        $director = $this->userWithRole('FinancialDirector');
        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($director, ['decision' => 'aceitar', 'offer' => (string) $this->ana->id, 'dry_run' => $dry]);
            $this->assertFalse($ok);
            $this->assertSame('Não tem permissão para gerir propostas de compra neste processo de Imobiliário.', $data['error'] ?? null);
        }
        $this->actingAs($director)->post(route('real-estate.process.accept-offer', ['id' => $this->process->id, 'offerId' => $this->ana->id]))->assertForbidden();
        $this->assertNull($this->ana->fresh()->accepted_at);
    }

    public function test_accept_with_a_credit_process_open_on_another_offer_is_refused_before_the_preview(): void
    {
        $this->process->forceFill(['credit_proposal_id' => 999999, 'credit_offer_id' => $this->ana->id])->save();

        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => 'Bruno', 'dry_run' => true]);
        $this->assertFalse($ok);
        $this->assertStringContainsString('Já existe um processo de crédito aberto', $data['error'] ?? '');

        // A mesma proposta sobre a qual o crédito abriu continua a poder ser aceite.
        [$ok] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => (string) $this->ana->id, 'dry_run' => false]);
        $this->assertTrue($ok);
        $this->assertSame('aceite', $this->ana->fresh()->status());
    }

    public function test_accept_before_the_advertising_stage_gets_the_screens_sentence(): void
    {
        $early = $this->makeProcess($this->consultant);
        $offer = $this->makeRegisteredOffer($early);
        $expected = $early->offersBlockReason();
        $this->assertNotNull($expected);

        [$ok, $data] = $this->tool($this->consultant, ['process' => (string) $early->id, 'decision' => 'aceitar', 'offer' => (string) $offer->id, 'dry_run' => true]);

        $this->assertFalse($ok);
        $this->assertSame($expected, $data['error'] ?? null);
    }

    public function test_an_unknown_decision_is_refused(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'apagar', 'offer' => (string) $this->ana->id, 'dry_run' => false]);

        $this->assertFalse($ok);
        $this->assertStringContainsString('aceitar, recusar ou retirada', $data['error'] ?? '');
        $this->assertSame(2, $this->process->offers()->live()->count());
    }

    /** t3z (MED) — uma só proposta e nenhuma indicada: lista, não escolhe. */
    public function test_a_single_eligible_offer_is_still_listed_not_picked(): void
    {
        $this->bruno->update(['withdrawn_at' => now()]);

        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'aceitar', 'dry_run' => true]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('choose_offer', $data['status']);
        $this->assertSame([$this->ana->id], array_column($data['offers'], 'id'));
    }

    /** t3z (MED) — a escrita fica presa ao id pré-visualizado: A retirada + B nova entre preview e confirmação não aceita B. */
    public function test_the_write_needs_the_previewed_id_never_a_name_or_nothing(): void
    {
        $this->bruno->update(['withdrawn_at' => now()]);
        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => 'Ana', 'dry_run' => true]);
        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('choose_offer', $data['status']);
        $this->assertSame([$this->ana->id], array_column($data['offers'], 'id'));
        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => (string) $this->ana->id, 'dry_run' => true]);
        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('#'.$this->ana->id, $data['preview']['proposta']);

        $this->ana->update(['withdrawn_at' => now()]);
        $carla = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana Segunda SINTETICO']);

        foreach (['Ana', '', null] as $ref) {
            [$ok, $data] = $this->tool($this->consultant, array_filter(['decision' => 'aceitar', 'offer' => $ref, 'dry_run' => false], fn ($v) => $v !== null));
            $this->assertFalse($ok, var_export($ref, true));
            $this->assertStringContainsString('id da proposta mostrado na pré-visualização', $data['error'] ?? '');
        }
        [$ok, $data] = $this->tool($this->consultant, ['decision' => 'aceitar', 'offer' => (string) $this->ana->id, 'dry_run' => false]);
        $this->assertFalse($ok);
        $this->assertStringContainsString('Retirada', $data['error'] ?? '');
        $this->assertNull($carla->fresh()->accepted_at);
        $this->assertSame(0, $this->process->offers()->whereNotNull('accepted_at')->count());
    }
}

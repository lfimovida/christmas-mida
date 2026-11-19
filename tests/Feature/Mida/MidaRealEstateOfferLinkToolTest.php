<?php

namespace Tests\Feature\Mida;

use App\Models\RealEstateOfferLink;
use App\Models\RealEstateProcess;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1847 (LF-1825, imobiliário) — manage_real_estate_offer_link: «Criar link
 * de propostas» / «Revogar» no separador Propostas. As regras do ecrã (o
 * processo no âmbito, canEdit 'offers', o bloqueio ao abrir) vêm antes da
 * pré-visualização; um link já aberto não se abre de novo; fechar não apaga
 * propostas; as escritas são as ações reais.
 */
class MidaRealEstateOfferLinkToolTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
        Storage::fake('public');
        Notification::fake();
        $this->consultant = $this->userWithRole('RealEstateAgent');
        $this->process = $this->makeAdvertisedProcess($this->consultant);
    }

    /** @return array{0: bool, 1: array} */
    private function tool(User $user, array $args): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute('manage_real_estate_offer_link', $args + ['process' => (string) ($this->process->number ?? $this->process->id)], $user);

        return [$result['ok'], json_decode($result['content'], true) ?? []];
    }

    private function offered(User $user): bool
    {
        $names = array_map(fn ($d) => $d['function']['name'] ?? $d['name'] ?? null, app(MidaToolRegistry::class)->definitionsForUser($user));

        return in_array('manage_real_estate_offer_link', $names, true);
    }

    public function test_offered_only_to_whoever_opens_the_real_estate_processes_and_it_is_a_write(): void
    {
        $this->assertTrue($this->offered($this->consultant));
        $this->assertTrue($this->offered($this->userWithRole('RealEstateManager')));
        $this->assertFalse($this->offered($this->userWithRole('CreditManager')));
        $this->assertTrue(app(MidaToolRegistry::class)->isWriteTool('manage_real_estate_offer_link'));
    }

    public function test_open_previews_without_writing_then_opens_like_the_screen_and_returns_the_public_url(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['action' => 'abrir', 'dry_run' => true]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertStringStartsWith('ABRIR', $data['preview']['ação']);
        $this->assertDatabaseCount('real_estate_offer_links', 0);

        [$ok, $data] = $this->tool($this->consultant, ['action' => 'abrir', 'dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        $link = RealEstateOfferLink::activeFor($this->process);
        $this->assertNotNull($link);
        $this->assertSame($this->consultant->id, (int) $link->created_by);
        $this->assertSame($link->publicUrl(), $data['url']);
        $this->assertSame('Link de propostas criado. Partilhe-o no anúncio.', $data['message']);
        $this->assertArrayNotHasKey('note', $data);
    }

    public function test_an_open_link_is_returned_and_never_opened_twice(): void
    {
        $link = RealEstateOfferLink::create(['real_estate_process_id' => $this->process->id, 'created_by' => $this->consultant->id]);

        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($this->consultant, ['action' => 'abrir', 'dry_run' => $dry]);
            $this->assertTrue($ok);
            $this->assertSame('already_open', $data['status']);
            $this->assertSame($link->publicUrl(), $data['url']);
        }
        $this->assertDatabaseCount('real_estate_offer_links', 1);
    }

    public function test_close_previews_the_offers_that_stay_then_revokes_like_the_screen(): void
    {
        $link = RealEstateOfferLink::create(['real_estate_process_id' => $this->process->id, 'created_by' => $this->consultant->id]);
        $offer = $this->makeRegisteredOffer($this->process, ['real_estate_offer_link_id' => $link->id]);

        [$ok, $data] = $this->tool($this->consultant, ['action' => 'fechar', 'dry_run' => true]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertStringStartsWith('FECHAR', $data['preview']['ação']);
        $this->assertSame('1 (continuam no processo)', $data['preview']['propostas recebidas por este link']);
        $this->assertTrue($link->fresh()->isOpen(), 'the preview revokes nothing');

        [$ok, $data] = $this->tool($this->consultant, ['action' => 'fechar', 'dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertFalse($link->fresh()->isOpen());
        $this->assertSame($this->consultant->id, (int) $link->fresh()->revoked_by);
        $this->assertNotNull($offer->fresh(), 'offers that came in stay');

        [$ok, $data] = $this->tool($this->consultant, ['action' => 'fechar', 'dry_run' => true]);
        $this->assertFalse($ok);
        $this->assertSame('Este processo não tem nenhum link de propostas aberto.', $data['error'] ?? null);
    }

    public function test_a_process_the_person_does_not_see_is_not_found_and_not_named(): void
    {
        $link = RealEstateOfferLink::create(['real_estate_process_id' => $this->process->id, 'created_by' => $this->consultant->id]);
        $other = $this->userWithRole('RealEstateAgent');

        foreach (['abrir', 'fechar'] as $action) {
            foreach ([true, false] as $dry) {
                [$ok, $data] = $this->tool($other, ['action' => $action, 'dry_run' => $dry]);
                $this->assertFalse($ok);
                $this->assertSame('Processo de Imobiliário não encontrado ou sem acesso.', $data['error'] ?? null);
                $this->assertArrayNotHasKey('url', $data);
            }
        }
        $this->assertTrue($link->fresh()->isOpen());
    }

    public function test_a_role_that_sees_but_may_not_manage_offers_is_refused_like_the_screen(): void
    {
        $director = $this->userWithRole('FinancialDirector');

        foreach (['abrir', 'fechar'] as $action) {
            [$ok, $data] = $this->tool($director, ['action' => $action, 'dry_run' => false]);
            $this->assertFalse($ok);
            $this->assertSame('Não tem permissão para gerir propostas de compra neste processo de Imobiliário.', $data['error'] ?? null);
        }
        $this->assertDatabaseCount('real_estate_offer_links', 0);
        $this->actingAs($director)->post(route('real-estate.process.create-offer-link', ['id' => $this->process->id]))->assertForbidden();
    }

    public function test_opening_while_offers_are_locked_is_refused_with_the_screens_reason(): void
    {
        $this->process->forceFill(['stage' => 'Novo'])->save();
        $reason = $this->process->fresh()->offersBlockReason();
        $this->assertNotNull($reason, 'precondition: offers are locked before the advert');

        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($this->consultant, ['action' => 'abrir', 'dry_run' => $dry]);
            $this->assertFalse($ok);
            $this->assertSame($reason, $data['error'] ?? null);
        }
        $this->assertDatabaseCount('real_estate_offer_links', 0);
    }

    public function test_opening_when_the_property_is_no_longer_advertised_says_the_page_does_not_collect(): void
    {
        $this->process->forceFill(['stage' => 'CPCV'])->save();
        $this->assertNull($this->process->fresh()->offersBlockReason(), 'precondition: offers stay open after the advert');
        $this->assertFalse($this->process->fresh()->advertises(), 'precondition: no longer advertised');

        [$ok, $data] = $this->tool($this->consultant, ['action' => 'abrir', 'dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertStringNotContainsString('Partilhe-o no anúncio', $data['message']);
        $this->assertSame('O link existe mas NÃO está a recolher propostas: a página só abre enquanto o imóvel estiver anunciado no site.', $data['note'] ?? null);
        $this->assertNotNull(RealEstateOfferLink::activeFor($this->process));
    }

    public function test_an_already_open_link_outside_the_advert_says_the_page_does_not_collect(): void
    {
        $link = RealEstateOfferLink::create(['real_estate_process_id' => $this->process->id, 'created_by' => $this->consultant->id]);
        $this->process->forceFill(['stage' => 'CPCV'])->save();
        $this->assertFalse($this->process->fresh()->advertises(), 'precondition: no longer advertised');

        [$ok, $data] = $this->tool($this->consultant, ['action' => 'abrir', 'dry_run' => true]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('already_open', $data['status']);
        $this->assertSame($link->publicUrl(), $data['url']);
        $this->assertSame('O link existe mas NÃO está a recolher propostas: a página só abre enquanto o imóvel estiver anunciado no site.', $data['note'] ?? null);
    }

    public function test_an_unknown_action_is_refused(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['action' => 'apagar', 'dry_run' => false]);

        $this->assertFalse($ok);
        $this->assertSame('Indique action «abrir» ou «fechar».', $data['error'] ?? null);
    }
}

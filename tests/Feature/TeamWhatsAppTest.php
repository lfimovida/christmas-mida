<?php

namespace Tests\Feature;

use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\WhatsAppMessage;
use App\Services\TeamWhatsApp\Conversation;
use App\Models\User;
use App\Services\TeamWhatsApp\TeamWhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-100389 (fase 1) — WhatsApp das equipas de Seguros e Imobiliário.
 *
 * What must hold for the demo, and keep holding when phase 2 starts sending:
 *  - flag off = nothing: no panel, 404 on every route, no settings block;
 *  - «Enviar» stores a `simulated` row and makes NO HTTP call (no Meta), and
 *    never writes a credit row (phase 2: the panel shares whatsapp_messages,
 *    with its own sector);
 *  - who sees and writes follows the page: the policy rules of reviewPolicy
 *    (own / team / ProductionScope, and a coordinator who does not see the
 *    client does not see the conversation), the real-estate visibleTo + note
 *    rule;
 *  - the DEV-only inbound simulator is 404 in production;
 *  - the conversation goes with its policy / process.
 */
class TeamWhatsAppTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private InsuranceType $type;

    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();

        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => \App\Models\BusinessSector::where('slug', 'insurances')->value('id'), 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        Http::fake();
    }

    private function flag(bool $on): void
    {
        config(['features.whatsapp_teams' => $on]);
    }

    private function insuranceUser(string $role, ?User $supervisor = null): User
    {
        return $this->userWithRole($role, $supervisor, ['can_access_insurance' => true]);
    }

    private function policy(User $owner): Policy
    {
        static $n = 0;

        return Policy::create([
            'number' => '41/' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT),
            'start_date' => now()->subMonth()->toDateString(),
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'holder_name' => 'Tomador Teste',
            'taxpayer_number' => '249876543',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $owner->id,
        ]);
    }

    /**
     * LF-1772: free text needs the 24 h window open, i.e. a client message in
     * the last 24 h. Phase-1 tests that write free text open it first.
     */
    private function openWindow(string $subjectType, int $subjectId, string $team): void
    {
        TeamWhatsApp::recordSimulatedInbound(Conversation::of($subjectType, $subjectId), null, 'Olá, tenho uma dúvida.');
    }

    /** The team's own messages (the window-opening inbound row is not one). */
    private function outbound()
    {
        return WhatsAppMessage::allSectors()->where('direction', 'outbound');
    }

    private function propsOf($response): array
    {
        return $response->assertOk()->viewData('page')['props'];
    }

    private function assertNothingLeft(): void
    {
        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::ofSector(WhatsAppMessage::SECTOR_CREDIT)->count(), 'the credit conversation is never touched');
    }

    // ------------------------------------------------------------ flag off

    public function test_flag_off_means_no_panel_no_routes_no_settings(): void
    {
        $this->flag(false);
        $consultant = $this->insuranceUser('Consultant');
        $policy = $this->policy($consultant);
        $process = $this->makeProcess($consultant);
        $ceo = $this->insuranceUser('CEO');

        $this->assertNull($this->propsOf($this->actingAs($consultant)->get(route('proposal.review-policy', ['id' => $policy->id])))['teamWhatsApp']);
        $this->assertNull($this->propsOf($this->actingAs($consultant)->get(route('real-estate.process.detail', ['id' => $process->id])))['teamWhatsApp']);

        $this->actingAs($consultant)->post(route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]), ['body' => 'Olá'])->assertNotFound();
        $this->actingAs($consultant)->post(route('team-whatsapp.send', ['subject' => 'imobiliario', 'id' => $process->id]), ['body' => 'Olá'])->assertNotFound();
        $this->actingAs($consultant)->post(route('team-whatsapp.simulate-inbound', ['subject' => 'imobiliario', 'id' => $process->id]), ['body' => 'Olá'])->assertNotFound();

        $this->assertNull($this->propsOf($this->actingAs($ceo)->get(route('admin.email-settings.index')))['whatsappTeams']);
        $this->actingAs($ceo)->put(route('admin.email-settings.whatsapp-teams'), ['teams' => ['seguros' => ['phone' => '912345678', 'active' => true]]])->assertNotFound();

        $this->assertSame(0, WhatsAppMessage::allSectors()->count());
        $this->assertNothingLeft();
    }

    // ------------------------------------------------------------ policy

    public function test_the_policy_owner_sends_and_it_is_only_recorded_as_a_simulation(): void
    {
        $this->flag(true);
        $consultant = $this->insuranceUser('Consultant');
        $policy = $this->policy($consultant);

        $panel = $this->propsOf($this->actingAs($consultant)->get(route('proposal.review-policy', ['id' => $policy->id])))['teamWhatsApp'];
        $this->assertSame('seguros', $panel['team']);
        $this->assertTrue($panel['can_write']);
        $this->assertTrue($panel['simulation']);
        $this->openWindow('policy', $policy->id, 'seguros');

        $this->actingAs($consultant)
            ->post(route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]), ['body' => '  O seu recibo vence amanhã.  '])
            ->assertRedirect()->assertSessionHasNoErrors();

        $row = $this->outbound()->sole();
        $this->assertSame(['seguros', 'policy', $policy->id, null, 'outbound', 'simulated', 'O seu recibo vence amanhã.', $consultant->id],
            [$row->sector, $row->subject_type, $row->subject_id, $row->proposal_id, $row->direction, $row->status, $row->body, $row->user_id]);
        $this->assertNothingLeft();

        $after = $this->propsOf($this->actingAs($consultant)->get(route('proposal.review-policy', ['id' => $policy->id])))['teamWhatsApp'];
        $this->assertSame('Simulação — não enviado', $after['messages'][1]['status_label']);
        $this->assertSame($consultant->name, $after['messages'][1]['author']);
    }

    public function test_who_may_not_open_the_policy_gets_neither_the_panel_nor_the_route(): void
    {
        $this->flag(true);
        $owner = $this->insuranceUser('Consultant');
        $policy = $this->policy($owner);

        $send = fn (User $u) => $this->actingAs($u)->post(route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]), ['body' => 'x']);

        // Another consultant: the page says 403, the conversation is hidden as 404.
        $send($this->insuranceUser('Consultant'))->assertNotFound();
        // A role the page does not admit at all.
        $send($this->insuranceUser('RealEstateManager'))->assertNotFound();
        // The owner, but without insurance access (the page's insurance.access wall).
        $owner->forceFill(['can_access_insurance' => false])->save();
        $send($owner->fresh())->assertNotFound();

        $this->assertSame(0, WhatsAppMessage::allSectors()->count());
    }

    public function test_a_coordinator_who_does_not_see_the_client_does_not_see_the_conversation(): void
    {
        $this->flag(true);
        $coordinator = $this->insuranceUser('Coordinator');
        $consultant = $this->insuranceUser('Consultant', $coordinator);
        $policy = $this->policy($consultant);
        TeamWhatsApp::recordOutbound($consultant, Conversation::of(TeamWhatsApp::SUBJECT_POLICY, $policy->id), null, 'Mensagem ao cliente');

        $props = $this->propsOf($this->actingAs($coordinator)->get(route('proposal.review-policy', ['id' => $policy->id])));
        $this->assertNull($props['teamWhatsApp'], 'the coordinator opens the policy but not the client conversation (LF-1374)');
        $this->actingAs($coordinator)->post(route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]), ['body' => 'x'])->assertNotFound();

        // The coordinator's OWN policy: they see their client, so the panel too.
        $own = $this->policy($coordinator);
        $this->assertNotNull($this->propsOf($this->actingAs($coordinator)->get(route('proposal.review-policy', ['id' => $own->id])))['teamWhatsApp']);
    }

    public function test_on_a_policy_only_the_owner_team_head_admin_coordinator_and_ceo_write(): void
    {
        $this->flag(true);
        $director = $this->insuranceUser('TeamDirector');
        $owner = $this->insuranceUser('Consultant', $director);
        $policy = $this->policy($owner);
        $url = route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]);
        $this->openWindow('policy', $policy->id, 'seguros');
        $panel = fn (User $u) => $this->propsOf($this->actingAs($u)->get(route('proposal.review-policy', ['id' => $policy->id])))['teamWhatsApp'];

        foreach ([$owner, $this->insuranceUser('CEO'), $this->insuranceUser('AdministrativeCoordinator')] as $writer) {
            $this->assertTrue($panel($writer)['can_write'], $writer->getRoleNames()->first());
            $this->actingAs($writer)->post($url, ['body' => 'ok'])->assertRedirect()->assertSessionHasNoErrors();
        }
        // The owner's team head, through the team view scope.
        $this->assertTrue($director->getTeamViewScope()->pluck('id')->contains($owner->id), 'fixture: the DE sees the owner');
        $this->assertTrue($panel($director)['can_write']);
        $this->actingAs($director)->post($url, ['body' => 'ok'])->assertRedirect()->assertSessionHasNoErrors();

        // The Financial Director sees the policy and the conversation, and only reads.
        $fd = $this->insuranceUser('FinancialDirector');
        $fdPanel = $panel($fd);
        $this->assertNotNull($fdPanel);
        $this->assertFalse($fdPanel['can_write']);
        $this->assertFalse($fdPanel['can_simulate_inbound']);
        $this->actingAs($fd)->post($url, ['body' => 'não'])->assertForbidden();
        $this->actingAs($fd)->post(route('team-whatsapp.simulate-inbound', ['subject' => 'apolice', 'id' => $policy->id]), ['body' => 'não'])->assertForbidden();

        $this->assertSame(0, WhatsAppMessage::allSectors()->where('body', 'não')->count());
    }

    public function test_the_panel_shows_the_policyholder_phone_masked_never_whole(): void
    {
        $this->flag(true);
        $owner = $this->insuranceUser('Consultant');
        $policy = $this->policy($owner);
        // A policyholder captured in-app with the policy's NIF: the record
        // ClientContactResolver finds the phone on (LF-100239's source).
        $sectorId = $this->type->business_sector_id;
        $proposalId = DB::table('proposals')->insertGetId([
            'business_sector_id' => $sectorId,
            'proposal_status_id' => DB::table('proposal_statuses')->insertGetId(['name' => 'Emitida', 'slug' => 'emitida-389', 'business_sector_id' => $sectorId]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $ipId = DB::table('insurance_proposals')->insertGetId([
            'proposal_id' => $proposalId, 'insurance_type_id' => $this->type->id, 'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => DB::table('payment_splittings')->insertGetId(['name' => 'Anual 389', 'order' => 9]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('policyholders')->insert([
            'insurance_proposal_id' => $ipId, 'name' => 'Tomador Teste', 'taxpayer_number' => $policy->taxpayer_number,
            'email' => 'cliente@invalid.example', 'phone_number' => '912345678', 'address' => 'Rua 1', 'zip_code' => '1000-000',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get(route('proposal.review-policy', ['id' => $policy->id]));
        $panel = $this->propsOf($response)['teamWhatsApp'];
        $this->assertTrue($panel['phone_usable']);
        $this->assertSame('+351 9•• ••• 678', $panel['client_phone']);
        $this->assertStringNotContainsString('912345678', json_encode($panel, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('+351912345678', json_encode($panel, JSON_UNESCAPED_UNICODE));

        // The row keeps the real number (phase 2 needs it), the page never shows it.
        $this->openWindow('policy', $policy->id, 'seguros');
        $this->actingAs($owner)->post(route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]), ['body' => 'Olá']);
        $this->assertSame('+351912345678', $this->outbound()->sole()->phone);
    }

    public function test_the_policy_page_still_refuses_as_before(): void
    {
        $this->flag(true);
        $owner = $this->insuranceUser('Consultant');
        $policy = $this->policy($owner);

        $this->actingAs($this->insuranceUser('Consultant'))->get(route('proposal.review-policy', ['id' => $policy->id]))->assertForbidden();
        $this->actingAs($this->insuranceUser('RealEstateManager'))->get(route('proposal.review-policy', ['id' => $policy->id]))->assertNotFound();
        $this->actingAs($owner)->get(route('proposal.review-policy', ['id' => $policy->id]))->assertOk();
    }

    // ------------------------------------------------------------ real estate

    public function test_real_estate_follows_visibility_and_the_note_rule(): void
    {
        $this->flag(true);
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $send = fn (User $u) => $this->actingAs($u)->post(route('team-whatsapp.send', ['subject' => 'imobiliario', 'id' => $process->id]), ['body' => 'Visita quinta?']);

        $panel = $this->propsOf($this->actingAs($consultant)->get(route('real-estate.process.detail', ['id' => $process->id])))['teamWhatsApp'];
        $this->assertSame('imobiliario', $panel['team']);
        $this->assertSame('+351912345678', $panel['client_phone']);
        $this->assertTrue($panel['can_write']);
        $this->openWindow('real_estate_process', $process->id, 'imobiliario');
        $send($consultant)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('+351912345678', $this->outbound()->sole()->phone);

        // Not visible to another consultant: 404, as the page.
        $send($this->userWithRole('Consultant'))->assertNotFound();
        // No role in the module.
        $send($this->userWithRole('CreditManager'))->assertNotFound();

        // Financial Director sees every process but does not write on it.
        $fd = $this->userWithRole('FinancialDirector');
        $fdPanel = $this->propsOf($this->actingAs($fd)->get(route('real-estate.process.detail', ['id' => $process->id])))['teamWhatsApp'];
        $this->assertFalse($fdPanel['can_write']);
        $this->assertFalse($fdPanel['can_simulate_inbound']);
        $send($fd)->assertForbidden();
        $this->actingAs($fd)->post(route('team-whatsapp.simulate-inbound', ['subject' => 'imobiliario', 'id' => $process->id]), ['body' => 'x'])->assertForbidden();

        $this->assertSame(1, $this->outbound()->count());
        $this->assertNothingLeft();
    }

    public function test_empty_or_too_long_messages_are_refused(): void
    {
        $this->flag(true);
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $url = route('team-whatsapp.send', ['subject' => 'imobiliario', 'id' => $process->id]);

        $this->actingAs($consultant)->post($url, ['body' => '   '])->assertSessionHasErrors('body');
        $this->actingAs($consultant)->post($url, ['body' => str_repeat('a', TeamWhatsApp::MAX_BODY + 1)])->assertSessionHasErrors('body');
        $this->assertSame(0, WhatsAppMessage::allSectors()->count());
    }

    // ------------------------------------------------------------ DEV inbound

    public function test_the_inbound_simulator_works_off_production_and_is_404_in_production(): void
    {
        $this->flag(true);
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $url = route('team-whatsapp.simulate-inbound', ['subject' => 'imobiliario', 'id' => $process->id]);

        $this->actingAs($consultant)->post($url, ['body' => 'Quinta está ótimo.'])->assertRedirect()->assertSessionHasNoErrors();
        $row = WhatsAppMessage::allSectors()->sole();
        $this->assertSame(['inbound', 'simulated', null], [$row->direction, $row->status, $row->user_id]);

        $panel = $this->propsOf($this->actingAs($consultant)->get(route('real-estate.process.detail', ['id' => $process->id])))['teamWhatsApp'];
        $this->assertTrue($panel['can_simulate_inbound']);
        $this->assertSame('Maria Proprietária', $panel['messages'][0]['author']);
        $this->assertSame('Simulação — recebida', $panel['messages'][0]['status_label'], 'an inbound message never says «não enviado»');

        $this->app['env'] = 'production';
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $this->actingAs($consultant)->post($url, ['body' => 'outra'])->assertNotFound();
        $this->assertSame(1, WhatsAppMessage::allSectors()->count());
        $this->assertNothingLeft();
    }

    // ------------------------------------------------------------ settings

    public function test_team_numbers_are_saved_from_email_settings(): void
    {
        $this->flag(true);
        $ceo = $this->insuranceUser('CEO');
        $url = route('admin.email-settings.whatsapp-teams');

        $this->actingAs($ceo)->put($url, ['teams' => [
            'seguros' => ['phone' => '912 345 678', 'active' => true],
            'imobiliario' => ['phone' => '', 'active' => false],
        ]])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(['phone' => '+351912345678', 'active' => true], TeamWhatsApp::teamNumber('seguros'));
        $this->assertSame(['phone' => null, 'active' => false], TeamWhatsApp::teamNumber('imobiliario'));

        $settings = $this->propsOf($this->actingAs($ceo)->get(route('admin.email-settings.index')))['whatsappTeams'];
        $this->assertSame(['seguros', 'imobiliario'], array_column($settings, 'team'));

        // Active with no number, and a number that is not one.
        $this->actingAs($ceo)->put($url, ['teams' => ['imobiliario' => ['phone' => '', 'active' => true]]])
            ->assertSessionHasErrors(['teams.imobiliario.phone' => 'Indique o número antes de ativar.']);
        $this->actingAs($ceo)->put($url, ['teams' => ['imobiliario' => ['phone' => 'abc', 'active' => false]]])
            ->assertSessionHasErrors(['teams.imobiliario.phone' => 'Número inválido.']);
        // A mistyped number with «Ativo» ticked was indicated: it is invalid, not missing.
        $this->actingAs($ceo)->put($url, ['teams' => ['imobiliario' => ['phone' => '12345', 'active' => true]]])
            ->assertSessionHasErrors(['teams.imobiliario.phone' => 'Número inválido.']);
        $this->assertSame(['phone' => null, 'active' => false], TeamWhatsApp::teamNumber('imobiliario'));

        // An empty team row is ignored, not a 500.
        $this->actingAs($ceo)->put($url, ['teams' => ['seguros' => []]])->assertRedirect();
        $this->assertSame('+351912345678', TeamWhatsApp::teamNumber('seguros')['phone']);

        // A team that is not one of the two (the credit number is not set here).
        $this->actingAs($ceo)->put($url, ['teams' => ['credito' => ['phone' => '912000000', 'active' => true]]])->assertRedirect();
        $this->assertNull(\App\Models\GeneralSetting::getValue('whatsapp_team_credito_phone'));

        // SuperAdmin also manages them; the Marketing Director opens the Email
        // Settings page but not this block (security review, t44): no props,
        // and a direct PUT is refused without changing anything.
        $superAdmin = $this->insuranceUser('SuperAdmin');
        $this->assertNotNull($this->propsOf($this->actingAs($superAdmin)->get(route('admin.email-settings.index')))['whatsappTeams']);
        $marketing = $this->insuranceUser('MarketingDirector');
        $page = $this->propsOf($this->actingAs($marketing)->get(route('admin.email-settings.index')));
        $this->assertNull($page['whatsappTeams'], 'the Marketing Director opens the page but gets no team numbers');
        $this->actingAs($marketing)->put($url, ['teams' => ['seguros' => ['phone' => '', 'active' => false]]])->assertForbidden();
        $this->assertSame('+351912345678', TeamWhatsApp::teamNumber('seguros')['phone'], 'the Marketing Director cannot change the numbers');

        // The page's own wall: a consultant never reaches it.
        $consultant = $this->insuranceUser('Consultant');
        $refused = $this->actingAs($consultant)->put($url, ['teams' => ['seguros' => ['phone' => '', 'active' => false]]]);
        $this->assertTrue($refused->isForbidden() || $refused->isNotFound() || $refused->isRedirect(), 'answered '.$refused->getStatusCode());
        $this->assertSame('+351912345678', TeamWhatsApp::teamNumber('seguros')['phone'], 'a consultant cannot change the numbers');
    }

    public function test_the_team_number_shows_on_the_panel(): void
    {
        $this->flag(true);
        TeamWhatsApp::saveSettings(['imobiliario' => ['phone' => '+351910000001', 'active' => true]], null);
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);

        $panel = $this->propsOf($this->actingAs($consultant)->get(route('real-estate.process.detail', ['id' => $process->id])))['teamWhatsApp'];
        $this->assertSame('+351910000001', $panel['team_phone']);
        $this->openWindow('real_estate_process', $process->id, 'imobiliario');

        $this->actingAs($consultant)->post(route('team-whatsapp.send', ['subject' => 'imobiliario', 'id' => $process->id]), ['body' => 'Olá']);
        $this->assertSame(['imobiliario', 'real_estate_process', $process->id], [$this->outbound()->sole()->sector, $this->outbound()->sole()->subject_type, $this->outbound()->sole()->subject_id]);
    }

    // ------------------------------------------------------------ lifecycle

    public function test_the_conversation_goes_with_its_policy_or_process(): void
    {
        $consultant = $this->insuranceUser('Consultant');
        $policy = $this->policy($consultant);
        $process = $this->makeProcess($consultant);
        TeamWhatsApp::recordOutbound($consultant, Conversation::of(TeamWhatsApp::SUBJECT_POLICY, $policy->id), null, 'a');
        TeamWhatsApp::recordOutbound($consultant, Conversation::of(TeamWhatsApp::SUBJECT_REAL_ESTATE, $process->id), null, 'b');
        // Same numeric id, other subject type: must survive.
        WhatsAppMessage::create(['sector' => 'imobiliario', 'subject_type' => TeamWhatsApp::SUBJECT_REAL_ESTATE,
            'subject_id' => $policy->id === $process->id ? $process->id + 1 : $policy->id, 'direction' => 'outbound', 'body' => 'c', 'status' => 'simulated']);

        $policy->delete();
        $this->assertSame(0, WhatsAppMessage::allSectors()->where('subject_type', 'policy')->count());
        $this->assertSame(2, WhatsAppMessage::allSectors()->where('subject_type', 'real_estate_process')->count());

        $process->delete();
        $this->assertSame(['c'], WhatsAppMessage::allSectors()->pluck('body')->all());
    }

    public function test_the_demo_seeder_makes_fictitious_records_and_refuses_production(): void
    {
        $this->flag(true);
        $owner = $this->insuranceUser('Consultant');
        $policiesBefore = Policy::count();
        // The catalogue rows the demo policyholder needs (present on DEV/stagings).
        DB::table('proposal_statuses')->insert(['name' => 'Emitida', 'slug' => 'emitida-demo', 'business_sector_id' => $this->type->business_sector_id]);
        DB::table('payment_splittings')->insert(['name' => 'Anual demo', 'order' => 9]);

        $this->artisan('whatsapp-teams:demo-seed', ['--user' => $owner->email])->assertSuccessful();
        $policy = Policy::latest('id')->first();
        $this->assertSame($policiesBefore + 1, Policy::count());
        $this->assertSame(\App\Console\Commands\WhatsAppTeamsDemoSeed::CLIENT, $policy->holder_name);
        $process = \App\Models\RealEstateProcess::latest('id')->first();
        $this->assertSame(\App\Console\Commands\WhatsAppTeamsDemoSeed::CLIENT, $process->owner_name);
        // The demo policy has a proposal: its conversation is the proposal's (phase 2).
        $this->assertNotNull($policy->proposal_id);
        $this->assertSame(['outbound', 'inbound'], WhatsAppMessage::allSectors()->where('sector', 'seguros')->where('proposal_id', $policy->proposal_id)->orderBy('id')->pluck('direction')->all());
        $this->assertSame(['outbound', 'inbound'], WhatsAppMessage::allSectors()->where('subject_type', 'real_estate_process')->where('subject_id', $process->id)->orderBy('id')->pluck('direction')->all());
        $this->assertNothingLeft();

        // The demo policy has a mobile, shown masked (t42's demo snag 3).
        $panel = $this->propsOf($this->actingAs($owner)->get(route('proposal.review-policy', ['id' => $policy->id])))['teamWhatsApp'];
        $this->assertTrue($panel['phone_usable']);
        $this->assertSame('+351 9•• ••• 001', $panel['client_phone']);
        // Clearly fictitious numbers (900 000 00x), and a policy that moves no figures.
        $this->assertSame('0.00', number_format((float) $policy->base_api, 2, '.', ''));
        $this->assertSame(\App\Console\Commands\WhatsAppTeamsDemoSeed::POLICY_PHONE, WhatsAppMessage::allSectors()->where('proposal_id', $policy->proposal_id)->value('phone'));
        $this->assertSame('+351900000002', $process->owner_phone);
        $this->assertSame('+351900000002', WhatsAppMessage::allSectors()->where('subject_type', 'real_estate_process')->where('subject_id', $process->id)->value('phone'));
        $this->assertSame(0, DB::table('policyholders')->where('phone_number', 'like', '%912%')->count());
        $this->assertSame(['Simulação — não enviado', 'Simulação — recebida'], array_column($panel['messages'], 'status_label'));

        // The demo proposal is listed in «Rever» like any other, so its page must
        // open: it belongs to the --user (without a creator it was a 500).
        $this->assertSame($owner->id, (int) DB::table('proposals')->where('id', $policy->proposal_id)->value('creator_id'));
        // Not assertOk(): the page hard-codes business_sector_id 1, and here the
        // seeded sector's id depends on the test order (MySQL keeps the
        // auto-increment across the rolled-back transactions).
        $ceo = $this->insuranceUser('CEO');
        $page = $this->actingAs($ceo)->get(route('proposal.review-insurance-specific', ['id' => $policy->proposal_id]));
        $this->assertFalse($page->isServerError(), 'the demo proposal page answered '.$page->getStatusCode());

        $this->app['env'] = 'production';
        $this->artisan('whatsapp-teams:demo-seed', ['--user' => $owner->email])->assertFailed();
        $this->assertSame($policiesBefore + 1, Policy::count());
    }

    public function test_the_policy_phone_is_masked(): void
    {
        $this->assertSame('+351 9•• ••• 678', TeamWhatsApp::masked('+351912345678'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\ClientContactConsent;
use App\Models\InsuranceClientEmailLog;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\Policyholder;
use App\Models\PolicyStatus;
use App\Models\Proposal;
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
 * LF-1773 — the client's contact authorisation on the policy page: what each
 * profile sees, «Alterar», the WhatsApp gate and the emails in Comunicações.
 */
class InsuranceContactConsentPolicyPageTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private InsuranceType $type;

    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();
        // The app reads insurance as sector id 1 (Proposal::proposalDetails,
        // InsuranceProposalViewAccess); the seeder then finds it by name.
        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances']);
        $this->seedRealEstateWorld();

        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => \App\Models\BusinessSector::where('slug', 'insurances')->value('id'), 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        Http::fake();
        config(['services.insurance_contact_consent.enabled' => true]);
    }

    public function test_the_owner_sees_the_answers_the_origin_and_may_change_them(): void
    {
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);
        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => false], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::CONSULTANT_QUESTIONS, $owner);

        $consent = $this->props($owner, $policy)['contactConsent'];

        $this->assertTrue($consent['email']);
        $this->assertFalse($consent['whatsapp']);
        $this->assertFalse($consent['never_asked']);
        $this->assertStringStartsWith('Declarado pelo consultor (' . $owner->name . ') · ', $consent['origin']);
        $this->assertTrue($consent['can_edit']);
        $this->assertSame(route('proposal.policy-contact-consent', ['id' => $policy->id]), $consent['update_url']);
    }

    public function test_alterar_records_a_new_line_in_the_users_name_with_the_note(): void
    {
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);
        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => false], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::CONSULTANT_QUESTIONS, $owner);

        $this->actingAs($owner)
            ->post(route('proposal.policy-contact-consent', ['id' => $policy->id]), ['email' => false, 'whatsapp' => true, 'note' => '  a cliente prefere WhatsApp  '])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(['email' => false, 'whatsapp' => true], ClientContactConsent::currentFor($holder));
        $this->assertDatabaseHas('client_contact_consents', [
            'consentable_id' => $holder->id,
            'channel' => 'email',
            'granted' => false,
            'source' => ClientContactConsent::SOURCE_CONSULTANT_CHANGED,
            'recorded_by' => $owner->id,
            'note' => 'a cliente prefere WhatsApp',
        ]);
        $history = $this->props($owner, $policy)['contactConsent']['history'];
        $this->assertCount(2, $history);
        $this->assertSame('Alterado pela equipa (' . $owner->name . ')', $history[0]['source_label']);
    }

    public function test_an_old_proposal_reads_por_perguntar_and_can_be_answered_with_alterar(): void
    {
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);

        $consent = $this->props($owner, $policy)['contactConsent'];
        $this->assertNull($consent['email']);
        $this->assertNull($consent['whatsapp']);
        $this->assertTrue($consent['never_asked']);
        // «Por perguntar», not «autorizado (por omissão)»: the two stay apart.
        $this->assertFalse($consent['email_by_default']);

        $this->actingAs($owner)
            ->post(route('proposal.policy-contact-consent', ['id' => $policy->id]), ['email' => true, 'whatsapp' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['email' => true, 'whatsapp' => true], ClientContactConsent::currentFor($holder));
    }

    /** 19/11: a new proposal the client has not answered — email authorised by default, «Sem resposta do cliente». */
    public function test_a_new_proposal_reads_email_by_default_until_the_client_answers(): void
    {
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);
        ClientContactConsent::record($holder, ['whatsapp' => true], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::WIZARD_QUESTIONS, $owner);

        $consent = $this->props($owner, $policy)['contactConsent'];
        $this->assertNull($consent['email']);
        $this->assertTrue($consent['email_by_default']);
        $this->assertTrue($consent['whatsapp']);
        $this->assertFalse($consent['never_asked']);
        $this->assertFalse($consent['client_answered']);
        $this->assertFalse($consent['refused_all']);

        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => true], ClientContactConsent::SOURCE_CLIENT_PAGE, ClientContactConsent::CLIENT_QUESTIONS);
        $consent = $this->props($owner, $policy)['contactConsent'];
        $this->assertFalse($consent['email_by_default']);
        $this->assertTrue($consent['client_answered']);
    }

    /**
     * LF-101104 — `client_answered` means «the client answered at least once»:
     * a later team «Alterar» does not bring «Sem resposta do cliente» back.
     */
    public function test_client_answered_stays_true_after_a_later_team_change(): void
    {
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);
        ClientContactConsent::record($holder, ['whatsapp' => true], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::WIZARD_QUESTIONS, $owner);
        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => false], ClientContactConsent::SOURCE_CLIENT_PAGE, ClientContactConsent::CLIENT_QUESTIONS);
        $this->assertTrue($this->props($owner, $policy)['contactConsent']['client_answered']);

        $this->actingAs($owner)
            ->post(route('proposal.policy-contact-consent', ['id' => $policy->id]), ['email' => true, 'whatsapp' => true, 'note' => 'cliente pediu ao telefone'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(ClientContactConsent::SOURCE_CONSULTANT_CHANGED, ClientContactConsent::latestRowsFor($holder)['whatsapp']->source);
        $consent = $this->props($owner, $policy)['contactConsent'];
        $this->assertTrue($consent['client_answered']);
        $this->assertStringStartsWith('Alterado pela equipa (' . $owner->name . ') · ', $consent['origin']);
    }

    public function test_both_no_in_force_raises_the_red_alert_flag(): void
    {
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);
        ClientContactConsent::record($holder, ['email' => false, 'whatsapp' => false], ClientContactConsent::SOURCE_CLIENT_PAGE, ClientContactConsent::CLIENT_QUESTIONS);

        $this->assertTrue($this->props($owner, $policy)['contactConsent']['refused_all']);
    }

    public function test_alterar_refuses_both_no(): void
    {
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);

        $this->actingAs($owner)
            ->postJson(route('proposal.policy-contact-consent', ['id' => $policy->id]), ['email' => false, 'whatsapp' => false])
            ->assertStatus(422)
            ->assertJsonPath('errors.contact.0', 'Mantém pelo menos uma forma de contacto. Se o cliente não quer nenhuma, cancela a proposta.');
        $this->assertSame(0, $holder->contactConsents()->count());
    }

    /** The client chose both «Não» (policy case): the team may save them unchanged with a note. */
    public function test_alterar_keeps_the_clients_both_no_and_records_the_note(): void
    {
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);
        ClientContactConsent::record($holder, ['email' => false, 'whatsapp' => false], ClientContactConsent::SOURCE_CLIENT_PAGE, ClientContactConsent::CLIENT_QUESTIONS);

        $this->actingAs($owner)
            ->post(route('proposal.policy-contact-consent', ['id' => $policy->id]), ['email' => false, 'whatsapp' => false, 'note' => 'liguei ao cliente, mantém'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('client_contact_consents', ['consentable_id' => $holder->id, 'source' => ClientContactConsent::SOURCE_CONSULTANT_CHANGED, 'note' => 'liguei ao cliente, mantém', 'granted' => false]);
        $this->assertTrue(ClientContactConsent::refusedAll($holder));
    }

    /** Flag off = main: no section, no «Alterar», the Comunicações panel of phase 1. */
    public function test_with_the_flag_off_the_policy_page_is_as_before(): void
    {
        config(['features.whatsapp_teams' => true, 'services.insurance_contact_consent.enabled' => false]);
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);
        ClientContactConsent::record($holder, ['email' => false, 'whatsapp' => false], ClientContactConsent::SOURCE_CLIENT_PAGE, ClientContactConsent::CLIENT_QUESTIONS);
        InsuranceClientEmailLog::create(['policy_id' => $policy->id, 'policyholder_id' => $holder->id, 'email_type_key' => 'policy_created_client', 'recipient_email' => 'c@example.invalid', 'status' => 'sent', 'sent_at' => now()]);

        $props = $this->props($owner, $policy);
        $this->assertNull($props['contactConsent']);
        $this->assertSame('Consentimento WhatsApp por registar (os seguros ainda não o recolhem)', $props['teamWhatsApp']['consent']['label']);
        $this->assertTrue($props['teamWhatsApp']['can_write']);
        $this->assertSame([], array_values(array_filter($props['teamWhatsApp']['timeline'], fn ($i) => $i['channel'] === 'email')));
        $this->assertNull($this->proposalProps($owner, $policy->proposal_id)['contactConsent']);

        $this->actingAs($owner)
            ->post(route('proposal.policy-contact-consent', ['id' => $policy->id]), ['email' => true, 'whatsapp' => true])
            ->assertNotFound();
        $this->actingAs($owner)
            ->post(route('proposal.insurance-contact-consent', ['id' => $policy->proposal_id]), ['email' => true, 'whatsapp' => true])
            ->assertNotFound();
        $this->actingAs($owner)
            ->post(route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]), ['template' => array_key_first(\App\Services\TeamWhatsApp\TeamWhatsAppTemplates::forTeam('seguros', 'Tomador', $owner->name)) ?? 'x'])
            ->assertRedirect();
    }

    public function test_alterar_needs_both_answers(): void
    {
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);

        $this->actingAs($owner)
            ->post(route('proposal.policy-contact-consent', ['id' => $policy->id]), ['email' => true])
            ->assertSessionHasErrors('whatsapp');
        $this->assertSame(0, $holder->contactConsents()->count());
    }

    public function test_who_only_reads_the_policy_sees_the_answers_but_cannot_change_them(): void
    {
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);
        $fd = $this->insuranceUser('FinancialDirector');

        $consent = $this->props($fd, $policy)['contactConsent'];
        $this->assertNotNull($consent);
        $this->assertFalse($consent['can_edit']);
        $this->assertNull($consent['update_url']);

        $this->actingAs($fd)
            ->post(route('proposal.policy-contact-consent', ['id' => $policy->id]), ['email' => false, 'whatsapp' => false])
            ->assertForbidden();
        $this->assertSame(0, $holder->contactConsents()->count());
    }

    public function test_who_does_not_see_the_client_gets_nothing_and_a_404(): void
    {
        $coordinator = $this->insuranceUser('Coordinator');
        $owner = $this->insuranceUser('Consultant', $coordinator);
        [$policy, $holder] = $this->policyWithHolder($owner);

        $this->assertNull($this->props($coordinator, $policy)['contactConsent']);
        $this->actingAs($coordinator)
            ->post(route('proposal.policy-contact-consent', ['id' => $policy->id]), ['email' => false, 'whatsapp' => false])
            ->assertNotFound();
        // Another consultant cannot open the policy at all.
        $this->actingAs($this->insuranceUser('Consultant'))
            ->post(route('proposal.policy-contact-consent', ['id' => $policy->id]), ['email' => false, 'whatsapp' => false])
            ->assertNotFound();
        $this->assertSame(0, $holder->contactConsents()->count());
    }

    public function test_a_policy_with_no_in_app_policyholder_shows_no_section(): void
    {
        $owner = $this->insuranceUser('Consultant');
        $policy = $this->policy($owner, null);

        config(['features.whatsapp_teams' => true]);
        $props = $this->props($owner, $policy);
        $this->assertNull($props['contactConsent']);
        // The panel does not send them to an «Alterar» this page does not have.
        $this->assertStringContainsString('não tem tomador emitido na plataforma', $props['teamWhatsApp']['consent']['label']);
        $this->actingAs($owner)
            ->post(route('proposal.policy-contact-consent', ['id' => $policy->id]), ['email' => true, 'whatsapp' => true])
            ->assertNotFound();
    }

    // ---- WhatsApp gate and emails in Comunicações -------------------------

    public function test_whatsapp_no_closes_the_composer_and_the_routes_refuse(): void
    {
        config(['features.whatsapp_teams' => true]);
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);
        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => false], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::CONSULTANT_QUESTIONS, $owner);
        TeamWhatsApp::recordSimulatedInbound(Conversation::of(TeamWhatsApp::SUBJECT_POLICY, $policy->id), null, 'Olá');

        $panel = $this->props($owner, $policy)['teamWhatsApp'];
        $this->assertFalse($panel['can_write']);
        $this->assertFalse($panel['consent']['ok']);
        $this->assertStringContainsString('o cliente não autorizou este canal', $panel['consent']['label']);
        $this->assertSame('Sem mensagens nem convites por WhatsApp: o cliente não autorizou este canal.', $panel['write_blocked_label']);

        $this->actingAs($owner)
            ->post(route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]), ['body' => 'Olá de volta'])
            ->assertForbidden();
        $this->actingAs($owner)
            ->post(route('team-whatsapp.meeting', ['subject' => 'apolice', 'id' => $policy->id]), [
                'platform' => 'zoom', 'join_url' => 'https://zoom.us/j/123', 'starts_at' => now()->addDay()->format('Y-m-d\TH:i'),
            ])
            ->assertForbidden();
        $this->assertSame(0, WhatsAppMessage::allSectors()->where('direction', 'outbound')->count());
    }

    public function test_whatsapp_yes_or_not_asked_keeps_the_composer(): void
    {
        config(['features.whatsapp_teams' => true]);
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);

        $panel = $this->props($owner, $policy)['teamWhatsApp'];
        $this->assertTrue($panel['can_write']);
        $this->assertStringContainsString('por perguntar', $panel['consent']['label']);
        $this->assertNull($panel['write_blocked_label']);

        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => true], ClientContactConsent::SOURCE_CLIENT_PAGE, ClientContactConsent::CLIENT_QUESTIONS);
        $panel = $this->props($owner, $policy)['teamWhatsApp'];
        $this->assertTrue($panel['can_write']);
        $this->assertTrue($panel['consent']['ok']);

        $this->actingAs($owner)
            ->post(route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]), ['template' => array_key_first(\App\Services\TeamWhatsApp\TeamWhatsAppTemplates::forTeam('seguros', 'Tomador', $owner->name)) ?? 'x'])
            ->assertRedirect();
    }

    public function test_the_client_emails_appear_in_comunicacoes_sent_and_held_back(): void
    {
        config(['features.whatsapp_teams' => true]);
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);
        InsuranceClientEmailLog::create(['policy_id' => $policy->id, 'policyholder_id' => $holder->id, 'email_type_key' => 'policy_created_client', 'recipient_email' => 'c@example.invalid', 'status' => 'sent', 'sent_at' => now()->subDay()]);
        InsuranceClientEmailLog::create(['policy_id' => $policy->id, 'policyholder_id' => $holder->id, 'email_type_key' => 'policy_payment_overdue_client', 'recipient_email' => 'c@example.invalid', 'status' => 'blocked', 'reason' => 'no_email_consent', 'sent_at' => now()]);

        $emails = array_values(array_filter($this->props($owner, $policy)['teamWhatsApp']['timeline'], fn ($i) => $i['channel'] === 'email'));

        $this->assertSame(['Aviso de pagamento em atraso', 'Apólice emitida — pedido de opinião'], array_column($emails, 'body'));
        $this->assertSame(['Não enviado: cliente sem autorização de contacto por email', 'Enviado'], array_column($emails, 'status_label'));
    }

    public function test_the_answers_and_the_email_log_go_with_the_policyholder(): void
    {
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);
        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => true], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::CONSULTANT_QUESTIONS, $owner);
        InsuranceClientEmailLog::create(['policy_id' => null, 'policyholder_id' => $holder->id, 'email_type_key' => 'policy_created_client', 'recipient_email' => 'c@example.invalid', 'status' => 'sent', 'sent_at' => now()]);
        $other = $this->policyWithHolder($owner)[1];
        ClientContactConsent::record($other, ['email' => true, 'whatsapp' => true], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::CONSULTANT_QUESTIONS, $owner);

        $holder->delete();

        $this->assertSame(0, ClientContactConsent::where('consentable_id', $holder->id)->where('consentable_type', $holder->getMorphClass())->count());
        $this->assertSame(0, InsuranceClientEmailLog::where('policyholder_id', $holder->id)->count());
        $this->assertSame(2, $other->contactConsents()->count(), 'another client is untouched');
    }

    // ---- the proposal page (where the review list opens an issued policy) --

    public function test_the_proposal_page_shows_the_answers_and_its_creator_may_change_them(): void
    {
        $owner = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($owner);
        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => false], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::CONSULTANT_QUESTIONS, $owner);

        $consent = $this->proposalProps($owner, $policy->proposal_id)['contactConsent'];
        $this->assertTrue($consent['email']);
        $this->assertFalse($consent['whatsapp']);
        $this->assertTrue($consent['can_edit']);
        $this->assertSame(route('proposal.insurance-contact-consent', ['id' => $policy->proposal_id]), $consent['update_url']);

        $this->actingAs($owner)
            ->post(route('proposal.insurance-contact-consent', ['id' => $policy->proposal_id]), ['email' => false, 'whatsapp' => true, 'note' => 'pediu por telefone'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['email' => false, 'whatsapp' => true], ClientContactConsent::currentFor($holder));
        $this->assertDatabaseHas('client_contact_consents', ['consentable_id' => $holder->id, 'source' => ClientContactConsent::SOURCE_CONSULTANT_CHANGED, 'recorded_by' => $owner->id, 'note' => 'pediu por telefone']);
    }

    public function test_on_the_proposal_page_who_only_reads_cannot_change_and_a_coordinator_sees_nothing(): void
    {
        $coordinator = $this->insuranceUser('Coordinator');
        $owner = $this->insuranceUser('Consultant', $coordinator);
        [$policy, $holder] = $this->policyWithHolder($owner);
        $url = route('proposal.insurance-contact-consent', ['id' => $policy->proposal_id]);

        $fd = $this->insuranceUser('FinancialDirector');
        $consent = $this->proposalProps($fd, $policy->proposal_id)['contactConsent'];
        $this->assertNotNull($consent);
        $this->assertFalse($consent['can_edit']);
        $this->actingAs($fd)->post($url, ['email' => false, 'whatsapp' => false])->assertForbidden();

        // The coordinator opens the proposal with the client anonymised (LF-1374).
        $this->assertNull($this->proposalProps($coordinator, $policy->proposal_id)['contactConsent']);
        $this->actingAs($coordinator)->post($url, ['email' => false, 'whatsapp' => false])->assertNotFound();

        // Another consultant cannot open the proposal.
        $this->actingAs($this->insuranceUser('Consultant'))->post($url, ['email' => false, 'whatsapp' => false])->assertNotFound();

        $this->assertSame(0, $holder->contactConsents()->count());
    }

    /** The client's link is their proof of identity: it never reaches a staff page. */
    public function test_the_client_page_token_never_reaches_the_staff_pages(): void
    {
        $coordinator = $this->insuranceUser('Coordinator');
        $owner = $this->insuranceUser('Consultant', $coordinator);
        [$policy, $holder] = $this->policyWithHolder($owner);
        $token = $holder->contactPreferencesToken();

        foreach ([$owner, $coordinator, $this->insuranceUser('FinancialDirector'), $this->insuranceUser('CEO')] as $user) {
            $html = $this->actingAs($user)->get(route('proposal.review-insurance-specific', ['id' => $policy->proposal_id]))->assertOk()->getContent();
            $this->assertStringNotContainsString($token, $html, $user->getRoleNames()->first() . ' got the token on the proposal page');
            $html = $this->actingAs($user)->get(route('proposal.review-policy', ['id' => $policy->id]))->getContent();
            $this->assertStringNotContainsString($token, $html, $user->getRoleNames()->first() . ' got the token on the policy page');
        }
    }

    /** After the policy is handed to another consultant, the new owner changes it on both pages; the creator on neither. */
    public function test_the_policy_owner_not_the_original_creator_may_change_it_once_issued(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$policy, $holder] = $this->policyWithHolder($creator);
        $newOwner = $this->insuranceUser('Consultant');
        $policy->forceFill(['user_id' => $newOwner->id])->save();
        $body = ['email' => true, 'whatsapp' => true];

        $this->actingAs($creator)->post(route('proposal.insurance-contact-consent', ['id' => $policy->proposal_id]), $body)->assertForbidden();
        $this->actingAs($creator)->post(route('proposal.policy-contact-consent', ['id' => $policy->id]), $body)->assertNotFound();
        $this->assertSame(0, $holder->contactConsents()->count());

        $this->actingAs($newOwner)->post(route('proposal.policy-contact-consent', ['id' => $policy->id]), $body)->assertRedirect()->assertSessionHasNoErrors();
    }

    // ---- helpers -----------------------------------------------------------

    private function proposalProps(User $user, int $proposalId): array
    {
        return $this->actingAs($user)->get(route('proposal.review-insurance-specific', ['id' => $proposalId]))->assertOk()->viewData('page')['props'];
    }

    private function insuranceUser(string $role, ?User $supervisor = null): User
    {
        return $this->userWithRole($role, $supervisor, ['can_access_insurance' => true]);
    }

    private function props(User $user, Policy $policy): array
    {
        return $this->actingAs($user)->get(route('proposal.review-policy', ['id' => $policy->id]))->assertOk()->viewData('page')['props'];
    }

    private function policy(User $owner, ?int $proposalId): Policy
    {
        static $n = 0;

        return Policy::create([
            'number' => '73/' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT),
            'start_date' => now()->subMonth()->toDateString(),
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'holder_name' => 'Tomador Teste',
            'taxpayer_number' => '249876543',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $owner->id,
            'proposal_id' => $proposalId,
        ]);
    }

    /** @return array{0: Policy, 1: Policyholder} */
    private function policyWithHolder(User $owner): array
    {
        $sectorId = 1;
        $proposal = Proposal::create([
            'business_sector_id' => $sectorId,
            'proposal_status_id' => DB::table('proposal_statuses')->insertGetId(['name' => 'Aprovada ' . uniqid(), 'slug' => 'aprovada-' . uniqid(), 'business_sector_id' => $sectorId]),
            'creator_id' => $owner->id,
            'stage' => 'Novo',
            'priority' => 'media',
        ]);
        $detailsId = DB::table('insurance_proposals')->insertGetId([
            'proposal_id' => $proposal->id,
            'insurance_type_id' => $this->type->id,
            'policyholder_first_insured' => true,
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => DB::table('payment_splittings')->value('id')
                ?? DB::table('payment_splittings')->insertGetId(['name' => 'Mensal', 'order' => 0, 'rv_code' => 77]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $holderId = DB::table('policyholders')->insertGetId([
            'name' => 'Tomador Teste',
            'taxpayer_number' => '249876543',
            'email' => 'tomador@example.invalid',
            'phone_number' => '912345678',
            'address' => 'Rua Teste 1',
            'zip_code' => '1000-001',
            'insurance_proposal_id' => $detailsId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$this->policy($owner, $proposal->id), Policyholder::findOrFail($holderId)];
    }
}

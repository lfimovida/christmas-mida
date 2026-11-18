<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\MarketingConsent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1402 — consentimentos de marketing no Centro de Leads: coluna e filtro na
 * lista, e o separador «Consentimentos» com o escopo da lista
 * (Lead::visibleScopeIds) e a exportação reservada a quem exporta leads.
 */
class LeadMarketingConsentCentreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A lista do LeadPoolTest: o Centro de Leads resolve vários papéis
        // pelo nome (assignableUsers) e falha se algum não existir.
        foreach ([
            'CEO', 'SuperAdmin', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
            'OperationsDirector', 'NationalCoordinator', 'FinancialDirector',
            'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector',
            'CreditManager', 'CreditTeamManager', 'NorthCoordinator', 'SouthCoordinator',
            'Trainer', 'Trainee', 'RealEstateManager', 'RealEstateAgent', 'Inactive',
        ] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function lead(string $email, ?User $owner, array $overrides = []): Lead
    {
        return Lead::create(array_merge([
            'source' => 'pessoal',
            'name' => 'Lead ' . $email,
            'email' => $email,
            'interest' => 'seguro',
            'status' => 'novo',
            'owner_id' => $owner?->id,
            'assigned_consultant_id' => $owner?->id,
        ], $overrides));
    }

    /** Sem eventos: nem tokens nem email de confirmação (não é isso que se testa). */
    private function consent(string $email, array $overrides = []): MarketingConsent
    {
        return MarketingConsent::createQuietly(array_merge([
            'email' => $email,
            'name' => 'Nome no formulário',
            'source' => MarketingConsent::SOURCE_CONTACT,
            'consented' => true,
            'consented_at' => now()->subDay(),
            'consent_text' => MarketingConsent::CONSENT_TEXT,
        ], $overrides));
    }

    /** A linha nasceu de um formulário desta lead (morph = a lead). */
    private function linkedTo(Lead $lead): array
    {
        return ['consentable_type' => $lead->getMorphClass(), 'consentable_id' => $lead->id];
    }

    // --- Lista de leads: coluna + filtro ---------------------------------

    public function test_lead_list_carries_the_marketing_state_from_the_leads_own_rows(): void
    {
        $consultant = $this->makeUser('Consultant');
        $confirmed = $this->lead('sim@example.test', $consultant);
        $withdrawn = $this->lead('retirou@example.test', $consultant);
        $none = $this->lead('nunca@example.test', $consultant);

        $this->consent('sim@example.test', ['confirmed_at' => now()] + $this->linkedTo($confirmed));
        // Dois sins confirmados e depois retirados: a retirada carimba todas
        // as linhas do email (MarketingConsent::withdrawAll).
        $this->consent('retirou@example.test', ['confirmed_at' => now(), 'withdrawn_at' => now()] + $this->linkedTo($withdrawn));
        $this->consent('retirou@example.test', ['confirmed_at' => now(), 'withdrawn_at' => now()] + $this->linkedTo($withdrawn));

        $this->actingAs($consultant)
            ->get(route('leads.index', ['view' => 'list']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Leads/Index')
                ->where('leads', function ($leads) use ($confirmed, $withdrawn, $none) {
                    $byId = collect($leads)->keyBy('id');

                    return $byId[$confirmed->id]['marketing_state'] === 'confirmed'
                        && $byId[$confirmed->id]['marketing_state_label'] === 'Sim (confirmado)'
                        && $byId[$withdrawn->id]['marketing_state'] === 'withdrawn'
                        && $byId[$none->id]['marketing_state'] === 'unknown';
                }));
    }

    public function test_register_role_list_reads_the_register_by_email(): void
    {
        $ceo = $this->makeUser('CEO');
        $lead = $this->lead('qualquer@example.test', null);
        $this->consent('qualquer@example.test', ['confirmed_at' => now(), 'source' => MarketingConsent::SOURCE_CONTACT]);

        $this->actingAs($ceo)
            ->get(route('leads.index', ['marketing' => 'confirmed']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leads', fn ($leads) => collect($leads)->pluck('id')->all() === [$lead->id]));
    }

    public function test_list_state_matches_the_single_lead_reading(): void
    {
        $consultant = $this->makeUser('Consultant');
        $leads = [
            $this->lead('a@example.test', $consultant),
            $this->lead('B@Example.test', $consultant),
            $this->lead('c@example.test', $consultant),
        ];
        $this->consent('a@example.test', ['consented' => false, 'consented_at' => null]);
        $this->consent('b@example.test');

        $preloaded = MarketingConsent::decidingForEmails(collect($leads)->pluck('email'));
        foreach ($leads as $lead) {
            $this->assertSame($lead->marketingState(), $lead->marketingStateUsing($preloaded), $lead->email);
        }
    }

    /**
     * LF-100569 — quem confirmou (e nunca retirou) e depois fez outro pedido
     * ainda por confirmar continua autorizado a receber marketing
     * (MarketingConsent::hasActiveConsent). O Centro de Leads tem de dizer o
     * mesmo: «Sim (confirmado)», não o «Pendente» do pedido mais recente.
     */
    public function test_a_confirmed_consent_wins_over_a_newer_unconfirmed_one_for_the_register(): void
    {
        $ceo = $this->makeUser('CEO');
        $confirmedAt = now()->subDays(10)->startOfSecond();
        $lead = $this->lead('cliente@example.test', null, ['source' => Lead::SOURCE_CREDIT_SIMULATOR, 'interest' => 'financiamento']);
        $this->consent('cliente@example.test', [
            'source' => MarketingConsent::SOURCE_CREDIT_PROCESS,
            'consented_at' => $confirmedAt,
            'confirmed_at' => $confirmedAt,
        ]);
        $this->consent('cliente@example.test', ['source' => MarketingConsent::SOURCE_SIMULATOR, 'consented_at' => now()->subDay()] + $this->linkedTo($lead));

        $this->assertTrue(MarketingConsent::hasActiveConsent('cliente@example.test'));
        $this->assertSame('confirmed', $lead->marketingState());

        $this->actingAs($ceo)
            ->get(route('leads.index', ['view' => 'list']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leads', function ($leads) use ($lead) {
                    $row = collect($leads)->firstWhere('id', $lead->id);

                    return $row['marketing_state'] === 'confirmed'
                        && $row['marketing_state_label'] === 'Sim (confirmado)';
                }));

        $this->actingAs($ceo)
            ->get(route('leads.index', ['marketing' => 'confirmed']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leads', fn ($leads) => collect($leads)->pluck('id')->all() === [$lead->id]));

        $this->actingAs($ceo)
            ->get(route('leads.index', ['marketing' => 'pending']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('leads', 0));

        $this->actingAs($ceo)
            ->get(route('leads.show', $lead->id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('lead.marketing_state', 'confirmed')
                ->where('lead.marketing_state_label', 'Sim (confirmado)'));

        $response = $this->actingAs($ceo)->get(route('leads.export', ['origin' => 'simulador']));
        $response->assertOk();
        $lines = array_values(array_filter(explode("\n", ltrim($response->streamedContent(), "\xEF\xBB\xBF"))));
        $header = str_getcsv($lines[0], ';');
        $row = str_getcsv($lines[1], ';');
        $this->assertSame('Sim (confirmado)', $row[array_search('Marketing', $header, true)]);
    }

    /**
     * LF-100569 — a mesma regra para quem só lê as linhas ligadas à lead: a
     * confirmação ligada à lead ganha ao pedido mais recente por confirmar, e
     * o «Desde» do separador é a data dessa confirmação. Uma linha confirmada
     * de outro formulário com o mesmo email continua a não contar (LF-1402).
     */
    public function test_a_confirmed_linked_consent_wins_over_a_newer_unconfirmed_one_for_the_leads_own_rows(): void
    {
        $consultant = $this->makeUser('Consultant');
        $confirmedAt = now()->subDays(10)->startOfSecond();
        $lead = $this->lead('minha@example.test', $consultant, ['source' => Lead::SOURCE_CREDIT_SIMULATOR, 'interest' => 'financiamento']);
        $this->consent('minha@example.test', [
            'source' => MarketingConsent::SOURCE_FINANCING,
            'consented_at' => $confirmedAt,
            'confirmed_at' => $confirmedAt,
        ] + $this->linkedTo($lead));
        $this->consent('minha@example.test', ['source' => MarketingConsent::SOURCE_SIMULATOR, 'consented_at' => now()->subDay()] + $this->linkedTo($lead));

        // Email plantado: a confirmação é de outro formulário, não desta lead.
        $planted = $this->lead('alvo@example.test', $consultant);
        $this->consent('alvo@example.test', ['source' => MarketingConsent::SOURCE_RECRUITMENT, 'confirmed_at' => now()->subDays(5)]);
        $this->consent('alvo@example.test', ['consented_at' => now()->subDay()] + $this->linkedTo($planted));

        $this->actingAs($consultant)
            ->get(route('leads.index', ['view' => 'list']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leads', function ($leads) use ($lead, $planted) {
                    $byId = collect($leads)->keyBy('id');

                    return $byId[$lead->id]['marketing_state'] === 'confirmed'
                        && $byId[$planted->id]['marketing_state'] === 'pending';
                }));

        $this->actingAs($consultant)
            ->get(route('leads.index', ['marketing' => 'confirmed']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leads', fn ($leads) => collect($leads)->pluck('id')->all() === [$lead->id]));

        $this->actingAs($consultant)
            ->get(route('leads.show', $lead->id))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lead.marketing_state', 'confirmed'));

        $this->actingAs($consultant)
            ->get(route('leads.consents'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('consents.data', function ($rows) use ($lead, $planted, $confirmedAt) {
                    $byLead = collect($rows)->keyBy('lead_id');

                    return $byLead[$lead->id]['state'] === 'confirmed'
                        && $byLead[$lead->id]['state_label'] === 'Confirmado'
                        && $byLead[$lead->id]['state_since'] === $confirmedAt->toIso8601String()
                        && $byLead[$planted->id]['state'] === 'pending';
                }));
    }

    /**
     * LF-100569 — as duas pontas da regra, as mesmas do envio: um «não»
     * posterior noutro formulário não é uma retirada (PR #195), por isso a
     * confirmação continua a valer; uma retirada carimba todas as linhas e
     * ganha sempre.
     */
    public function test_only_a_withdrawal_ends_a_confirmed_consent(): void
    {
        $lead = $this->lead('cliente@example.test', null);
        $this->consent('cliente@example.test', ['confirmed_at' => now()->subDays(10)]);
        $this->consent('cliente@example.test', ['consented' => false, 'consented_at' => null]);

        $this->assertTrue(MarketingConsent::hasActiveConsent('cliente@example.test'));
        $this->assertSame('confirmed', $lead->marketingState());

        $this->consent('cliente@example.test', ['consented_at' => now()]);
        MarketingConsent::withdrawAll('cliente@example.test');

        $this->assertFalse(MarketingConsent::hasActiveConsent('cliente@example.test'));
        $this->assertSame('withdrawn', $lead->marketingState());
        $this->assertSame('withdrawn', $lead->marketingStateUsing(MarketingConsent::decidingForEmails(['cliente@example.test'])));
    }

    /**
     * LF-100569 — uma linha ligada à lead mas de OUTRO endereço (o 2.º titular
     * do processo, ou o email antigo antes de a lead ser editada) não decide o
     * estado do email da lead: a retirada desse email carimba só as suas
     * linhas, e uma linha ativa de outra pessoa diria «Sim (confirmado)» a
     * quem já não pode receber marketing.
     */
    public function test_a_linked_row_of_another_address_never_outranks_the_leads_own_withdrawal(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->lead('antigo@example.test', $consultant);
        $this->consent('antigo@example.test', ['confirmed_at' => now()->subDays(10)] + $this->linkedTo($lead));
        $lead->forceFill(['email' => 'novo@example.test'])->save();
        $this->consent('novo@example.test', ['confirmed_at' => now()->subDay()] + $this->linkedTo($lead));
        MarketingConsent::withdrawAll('novo@example.test');

        $this->assertSame('withdrawn', $lead->marketingState());

        foreach ([$consultant, $this->makeUser('CEO')] as $viewer) {
            $this->actingAs($viewer)
                ->get(route('leads.index', ['view' => 'list']))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('leads', fn ($leads) => collect($leads)->firstWhere('id', $lead->id)['marketing_state'] === 'withdrawn'));
        }

        $this->actingAs($consultant)
            ->get(route('leads.consents'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('consents.data.0.lead_id', $lead->id)
                ->where('consents.data.0.state', 'withdrawn'));
    }

    public function test_marketing_filter_keeps_only_leads_in_that_state(): void
    {
        $consultant = $this->makeUser('Consultant');
        $yes = $this->lead('sim@example.test', $consultant);
        $pending = $this->lead('pendente@example.test', $consultant);
        $this->lead('nunca@example.test', $consultant);
        // Email plantado: a linha confirmada é de outro formulário, não desta lead.
        $this->lead('plantada@example.test', $consultant);
        $this->consent('plantada@example.test', ['confirmed_at' => now(), 'source' => MarketingConsent::SOURCE_RECRUITMENT]);

        $this->consent('sim@example.test', ['confirmed_at' => now()] + $this->linkedTo($yes));
        $this->consent('pendente@example.test', $this->linkedTo($pending));

        $this->actingAs($consultant)
            ->get(route('leads.index', ['marketing' => 'confirmed']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.marketing', 'confirmed')
                ->where('leads', fn ($leads) => collect($leads)->pluck('id')->all() === [$yes->id])
                ->where('columns', fn ($columns) => collect($columns)->sum(fn ($c) => count($c['leads'])) === 1));

        $this->actingAs($consultant)
            ->get(route('leads.index', ['marketing' => 'pending']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leads', fn ($leads) => collect($leads)->pluck('id')->all() === [$pending->id]));

        // Um valor inventado não filtra (nem rebenta).
        $this->actingAs($consultant)
            ->get(route('leads.index', ['marketing' => 'xpto']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.marketing', null)
                ->has('leads', 4));
    }

    /**
     * LF-100180 — uma lead só com telefone que marcou a caixa de marketing não
     * tem email para o duplo opt-in: na lista, no filtro e para o registo
     * inteiro lê-se «Sem email para confirmar», nunca «Pendente de
     * confirmação» (que nunca se resolveria) nem «confirmado».
     */
    public function test_phone_only_marketing_yes_is_no_email_in_the_list_and_the_filter(): void
    {
        $consultant = $this->makeUser('Consultant');
        $phoneOnly = Lead::create([
            'source' => Lead::SOURCE_CREDIT_SIMULATOR,
            'name' => 'Só telefone',
            'email' => null,
            'phone' => '912345678',
            'interest' => 'financiamento',
            'status' => 'novo',
            'owner_id' => $consultant->id,
            'assigned_consultant_id' => $consultant->id,
        ]);
        $phoneOnly->creditSimulation()->create([
            'loan_amount' => 180000,
            'term_years' => 30,
            'birth_date_1' => '1990-05-10',
            'data_consent' => true,
            'privacy_consent' => true,
            'marketing_consent' => true,
            'request_email' => false,
            'request_call' => true,
        ]);
        $pending = $this->lead('pendente@example.test', $consultant);
        $this->consent('pendente@example.test', $this->linkedTo($pending));

        foreach ([$consultant, $this->makeUser('CEO')] as $viewer) {
            $this->actingAs($viewer)
                ->get(route('leads.index', ['view' => 'list']))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('leads', function ($leads) use ($phoneOnly) {
                        $row = collect($leads)->firstWhere('id', $phoneOnly->id);

                        return $row['marketing_state'] === 'no_email'
                            && $row['marketing_state_label'] === 'Sem email para confirmar';
                    }));

            $this->actingAs($viewer)
                ->get(route('leads.index', ['marketing' => 'no_email']))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('filters.marketing', 'no_email')
                    ->where('leads', fn ($leads) => collect($leads)->pluck('id')->all() === [$phoneOnly->id]));

            $this->actingAs($viewer)
                ->get(route('leads.index', ['marketing' => 'pending']))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('leads', fn ($leads) => collect($leads)->pluck('id')->all() === [$pending->id]));

            $this->actingAs($viewer)
                ->get(route('leads.show', $phoneOnly->id))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('lead.marketing_state', 'no_email'));
        }

        $this->assertSame('no_email', $phoneOnly->fresh()->marketingState());
    }

    public function test_simulator_lead_page_never_shows_a_swapped_in_targets_consent(): void
    {
        // O consultor atribuído troca o email da lead do simulador pelo de
        // alguém que se candidatou à L&F e confirmou o marketing.
        $consultant = $this->makeUser('Consultant');
        $lead = $this->lead('original@example.test', $consultant, ['source' => Lead::SOURCE_CREDIT_SIMULATOR, 'name' => null]);
        $this->consent('alvo@example.test', ['source' => MarketingConsent::SOURCE_RECRUITMENT, 'confirmed_at' => now()]);
        $lead->forceFill(['email' => 'alvo@example.test'])->save();

        $this->actingAs($consultant)
            ->get(route('leads.show', $lead->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Leads/Show')
                ->where('lead.marketing_state', 'unknown')
                ->where('lead.marketing_state_label', 'Sem registo'));

        // A linha da própria lead continua a contar.
        $this->consent('original@example.test', ['consented' => false, 'consented_at' => null] + $this->linkedTo($lead));
        $this->actingAs($consultant)
            ->get(route('leads.show', $lead->id))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lead.marketing_state', 'declined'));

        // O registo inteiro (CEO) continua a ler por email.
        $this->actingAs($this->makeUser('CEO'))
            ->get(route('leads.show', $lead->id))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lead.marketing_state', 'confirmed'));
    }

    // --- Separador «Consentimentos»: acesso e escopo ---------------------

    public function test_tab_is_refused_outside_the_lead_centre_audience(): void
    {
        // LF-100250: a plataforma não leva estes perfis ao Centro de Leads, e
        // as leads sem dono não lhes abrem o registo.
        $this->lead('livre@example.test', null);
        $this->consent('livre@example.test');

        foreach (['Trainer', 'Trainee', 'AcademyDirector', 'RealEstateAgent', 'CreditManager'] as $role) {
            $user = $this->makeUser($role);
            $this->actingAs($user)->get(route('leads.consents'))->assertForbidden();
            $this->actingAs($user)->get(route('leads.consents.export'))->assertForbidden();
        }
    }

    public function test_lead_centre_offers_the_tab_link_only_to_its_audience(): void
    {
        $this->actingAs($this->makeUser('Consultant'))
            ->get(route('leads.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.consents', true));

        $this->actingAs($this->makeUser('Trainee'))
            ->get(route('leads.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.consents', false));
    }

    public function test_consultant_sees_one_row_per_visible_lead_with_the_lead_name(): void
    {
        $consultant = $this->makeUser('Consultant');
        $other = $this->makeUser('Consultant');
        $mine = $this->lead('minha@example.test', $consultant, ['name' => 'Maria Lead']);
        $this->lead('alheia@example.test', $other);
        $this->lead('semregisto@example.test', $consultant);

        $this->consent('minha@example.test', ['name' => 'Nome de outro formulário'] + $this->linkedTo($mine));
        $this->consent('alheia@example.test');
        $this->consent('candidato@example.test', ['source' => MarketingConsent::SOURCE_RECRUITMENT]);

        $this->actingAs($consultant)
            ->get(route('leads.consents'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Leads/Consents')
                // As leads visíveis com email, com ou sem linha (a mais recente primeiro).
                ->has('consents.data', 2)
                ->where('consents.data.0.email', 'semregisto@example.test')
                ->where('consents.data.0.state', 'unknown')
                ->where('consents.data.0.state_label', 'Sem registo')
                ->where('consents.data.1.email', 'minha@example.test')
                ->where('consents.data.1.name', 'Maria Lead')
                ->where('consents.data.1.lead_id', $mine->id)
                ->where('consents.data.1.state', 'pending')
                ->where('consents.data.0.channel', 'Email')
                ->where('can.export', false)
                ->where('can.seeAllConsents', false)
                ->missing('consents.data.0.source')
                ->missing('consents.data.0.source_label')
                ->missing('consents.data.0.consented_at')
                ->missing('consents.data.0.ip_address')
                ->missing('consents.data.0.token'));
    }

    public function test_a_planted_email_reveals_nothing_from_other_forms(): void
    {
        // Um consultor cria uma lead com o email de alguém que se candidatou à
        // L&F e a quem outro consultor abriu um processo de crédito.
        $consultant = $this->makeUser('Consultant');
        $this->consent('alvo@example.test', [
            'source' => MarketingConsent::SOURCE_RECRUITMENT,
            'name' => 'Candidatura',
            'consented' => false,
            'consented_at' => null,
        ]);
        $this->consent('alvo@example.test', [
            'source' => MarketingConsent::SOURCE_CREDIT_PROCESS,
            'name' => 'Processo de outro consultor',
            'confirmed_at' => now()->subDays(2),
        ]);
        $planted = $this->lead('alvo@example.test', $consultant, ['name' => 'Plantada']);

        $response = $this->actingAs($consultant)->get(route('leads.consents'));
        $response->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('consents.data', 1)
                ->where('consents.data.0.lead_id', $planted->id)
                ->where('consents.data.0.name', 'Plantada')
                // Nada ligado a esta lead: «Sem registo» e sem data.
                ->where('consents.data.0.state', 'unknown')
                ->where('consents.data.0.state_label', 'Sem registo')
                ->where('consents.data.0.state_since', null)
                ->missing('consents.data.0.source')
                ->missing('consents.data.0.source_label')
                ->missing('consents.data.0.consented_at')
                ->missing('consents.data.0.withdrawn_at'));

        $html = $response->getContent();
        foreach (['Recrutamento', 'recruitment', 'Candidatura', 'credit_process', 'Processo de crédito', 'Processo de outro consultor'] as $leak) {
            $this->assertStringNotContainsString($leak, $html, $leak);
        }
    }

    public function test_scoped_search_matches_the_lead_never_the_form_name(): void
    {
        $consultant = $this->makeUser('Consultant');
        $this->lead('pessoa@example.test', $consultant, ['name' => 'Ana Lead']);
        $this->consent('pessoa@example.test', ['name' => 'Nome Secreto do Formulário']);

        $this->actingAs($consultant)
            ->get(route('leads.consents', ['search' => 'Secreto']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('consents.data', 0));

        $this->actingAs($consultant)
            ->get(route('leads.consents', ['search' => 'Ana Lead']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('consents.data', 1));

        $this->actingAs($consultant)
            ->get(route('leads.consents', ['search' => 'pessoa@']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('consents.data', 1));
    }

    /**
     * LF-100890 — the CSV export follows the list's rule. A CreditManager can
     * export leads but does not read the register: a confirmed recruitment row
     * with the same email must not turn the «Marketing» cell into «confirmado»
     * (the screen says the lead has no row of its own). The CEO still reads it.
     */
    public function test_leads_export_marketing_column_follows_the_lists_rule(): void
    {
        $creditManager = $this->makeUser('CreditManager');
        $ceo = $this->makeUser('CEO');
        $lead = $this->lead('alvo@example.test', null, ['source' => Lead::SOURCE_CREDIT_SIMULATOR, 'interest' => 'financiamento']);
        $this->consent('alvo@example.test', ['source' => MarketingConsent::SOURCE_RECRUITMENT, 'confirmed_at' => now()]);

        $cell = function (User $user): string {
            $response = $this->actingAs($user)->get(route('leads.export', ['origin' => 'simulador']));
            $response->assertOk();
            $lines = array_values(array_filter(explode("\n", ltrim($response->streamedContent(), "\xEF\xBB\xBF"))));
            $header = str_getcsv($lines[0], ';');
            $this->assertCount(2, $lines, 'one lead row');

            return str_getcsv($lines[1], ';')[array_search('Marketing', $header, true)];
        };

        $screen = null;
        $this->actingAs($creditManager)
            ->get(route('leads.index'))
            ->assertInertia(function (AssertableInertia $page) use (&$screen, $lead) {
                $page->where('leads', function ($leads) use (&$screen, $lead) {
                    $screen = collect($leads)->firstWhere('id', $lead->id)['marketing_state_label'] ?? null;

                    return $screen !== null;
                });
            });

        $this->assertNotSame('Sim (confirmado)', $cell($creditManager), 'recruitment row leaked through the CSV');
        $this->assertSame($screen, $cell($creditManager), 'CSV = what the list shows the same user');
        $this->assertSame('Sim (confirmado)', $cell($ceo), 'the register role still reads by email');
    }

    public function test_company_wide_lead_role_without_the_register_gets_lead_rows_only(): void
    {
        $national = $this->makeUser('NationalCoordinator');
        $consultant = $this->makeUser('Consultant');
        $lead = $this->lead('lead@example.test', $consultant);
        $this->consent('lead@example.test', $this->linkedTo($lead));
        $this->consent('candidato@example.test', ['source' => MarketingConsent::SOURCE_RECRUITMENT]);

        $this->actingAs($national)
            ->get(route('leads.consents', ['state' => 'pending']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('consents.data', 1)
                ->where('consents.data.0.email', 'lead@example.test')
                ->where('can.seeAllConsents', false));
    }

    public function test_register_roles_see_every_consent_including_non_leads(): void
    {
        $consultant = $this->makeUser('Consultant');
        $this->lead('lead@example.test', $consultant);
        $this->consent('lead@example.test');
        $this->consent('candidato@example.test', ['source' => MarketingConsent::SOURCE_RECRUITMENT, 'name' => 'Candidato']);

        foreach (['CEO', 'MarketingDirector'] as $role) {
            $this->actingAs($this->makeUser($role))
                ->get(route('leads.consents'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->has('consents.data', 2)
                    ->where('consents.data.0.email', 'candidato@example.test')
                    ->where('consents.data.0.name', 'Candidato')
                    ->where('consents.data.0.lead_id', null)
                    ->where('consents.data.0.source_label', 'Recrutamento')
                    ->where('can.seeAllConsents', true));
        }
    }

    public function test_state_filter_and_search(): void
    {
        $ceo = $this->makeUser('CEO');
        $this->consent('ativo@example.test', ['confirmed_at' => now()]);
        $this->consent('pendente@example.test');
        $this->consent('retirado@example.test', ['confirmed_at' => now(), 'withdrawn_at' => now()]);
        $this->consent('recusou@example.test', ['consented' => false, 'consented_at' => null]);

        $expect = [
            'confirmed' => 'ativo@example.test',
            'pending' => 'pendente@example.test',
            'withdrawn' => 'retirado@example.test',
            'declined' => 'recusou@example.test',
        ];
        foreach ($expect as $state => $email) {
            $this->actingAs($ceo)
                ->get(route('leads.consents', ['state' => $state]))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->has('consents.data', 1)
                    ->where('consents.data.0.email', $email)
                    ->where('consents.data.0.state', $state));
        }

        $this->actingAs($ceo)
            ->get(route('leads.consents', ['search' => 'pendente']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('consents.data', 1)
                ->where('consents.data.0.email', 'pendente@example.test'));

        // Um array na pesquisa é ignorado, não um 500.
        $this->actingAs($ceo)
            ->get('/leads/consentimentos?search[]=x&state[]=y')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('consents.data', 4));
    }

    // --- Exportação ------------------------------------------------------

    public function test_export_is_refused_to_who_cannot_export_leads(): void
    {
        foreach (['Consultant', 'MarketingDirector', 'SuperAdmin', 'TeamDirector', 'NationalCoordinator'] as $role) {
            $this->actingAs($this->makeUser($role))
                ->get(route('leads.consents.export'))
                ->assertForbidden();
        }
    }

    public function test_export_carries_exactly_the_rows_of_the_tab(): void
    {
        $ceo = $this->makeUser('CEO');
        $consultant = $this->makeUser('Consultant');
        $this->lead('lead@example.test', $consultant);
        $this->consent('lead@example.test', ['confirmed_at' => now()]);
        $this->consent('candidato@example.test', ['source' => MarketingConsent::SOURCE_RECRUITMENT]);

        $response = $this->actingAs($ceo)->get(route('leads.consents.export'));
        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('lead@example.test', $csv);
        $this->assertStringContainsString('candidato@example.test', $csv);
        $this->assertStringContainsString('Confirmado', $csv);

        $csv = $this->actingAs($ceo)->get(route('leads.consents.export', ['state' => 'pending']))->streamedContent();
        $this->assertStringContainsString('candidato@example.test', $csv);
        $this->assertStringNotContainsString('lead@example.test', $csv);
    }

    public function test_export_log_never_carries_the_search_term(): void
    {
        \Illuminate\Support\Facades\Log::spy();

        $this->actingAs($this->makeUser('CEO'))
            ->get(route('leads.consents.export', ['search' => 'segredo@example.test']))
            ->streamedContent();

        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')
            ->withArgs(fn ($message, $context = []) => str_starts_with($message, 'LF-1402')
                && ! str_contains(json_encode($context), 'segredo')
                && ($context['search_length'] ?? null) === mb_strlen('segredo@example.test'))
            ->once();
    }

    public function test_ceo_export_neutralises_formula_names(): void
    {
        $this->consent('x@example.test', ['name' => '=HYPERLINK("http://evil")']);

        $csv = $this->actingAs($this->makeUser('CEO'))->get(route('leads.consents.export'))->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }
}

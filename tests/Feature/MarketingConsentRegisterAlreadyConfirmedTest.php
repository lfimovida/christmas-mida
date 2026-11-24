<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\MarketingConsent;
use App\Models\ProposalRgpdConsent;
use App\Models\User;
use App\Services\ProcessErasureService;
use App\Notifications\MarketingConsentConfirmationNotification;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1648 — um novo pedido de marketing de um email que já confirmou não pede
 * outra confirmação e lê-se «Confirmado» no registo (separador, filtros e CSV);
 * um email nunca confirmado continua pendente e recebe o seu email.
 */
class MarketingConsentRegisterAlreadyConfirmedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['mail.default' => 'array']);
        $this->seed(EmailNotificationTypesSeeder::class);

        foreach ([
            'CEO', 'SuperAdmin', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
            'OperationsDirector', 'NationalCoordinator', 'FinancialDirector',
            'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector',
            'CreditManager', 'CreditTeamManager', 'NorthCoordinator', 'SouthCoordinator',
            'Trainer', 'Trainee', 'RealEstateManager', 'RealEstateAgent', 'Inactive',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function ceo(): User
    {
        $u = User::factory()->create();
        $u->assignRole('CEO');

        return $u;
    }

    /** Linha já confirmada, sem eventos (não é isso que se testa). */
    private function confirmed(string $email, $at): MarketingConsent
    {
        return MarketingConsent::createQuietly([
            'email' => $email, 'source' => MarketingConsent::SOURCE_CREDIT_PROCESS, 'consented' => true,
            'consented_at' => $at, 'confirmed_at' => $at, 'consent_text' => MarketingConsent::CONSENT_TEXT,
        ]);
    }

    /** As linhas do separador (props Inertia), com o filtro de estado opcional. */
    private function rows(User $user, ?string $state): array
    {
        $rows = [];
        $this->actingAs($user)
            ->get(route('leads.consents', $state ? ['state' => $state] : []))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$rows) {
                $page->where('consents.data', function ($data) use (&$rows) {
                    $rows = json_decode(json_encode($data), true);

                    return true;
                });
            });

        return $rows;
    }

    private function request(string $email): MarketingConsent
    {
        return MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, $email, true);
    }

    public function test_new_request_for_a_confirmed_email_sends_no_confirmation_but_keeps_the_row(): void
    {
        Notification::fake();
        $this->confirmed('ja@example.test', now()->subDays(10));

        $row = $this->request('ja@example.test');

        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 0);
        $this->assertNotNull($row);
        $this->assertNull($row->fresh()->confirmation_sent_at);
        $this->assertNull($row->fresh()->confirmed_at, 'nunca se carimba um clique que não houve');
        $this->assertSame(2, MarketingConsent::where('email', 'ja@example.test')->count());
    }

    public function test_never_confirmed_email_stays_pending_and_gets_its_email(): void
    {
        Notification::fake();
        $row = $this->request('nunca@example.test');

        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 1);
        $this->assertNotNull($row->fresh()->confirmation_sent_at);
        $this->assertSame('pending', $row->fresh()->leadCentreState());
    }

    public function test_register_filters_and_export_read_the_new_request_as_confirmed(): void
    {
        $ceo = $this->ceo();
        $when = now()->subDays(10)->startOfSecond();
        $this->confirmed('ja@example.test', $when);
        $this->request('ja@example.test');
        $this->request('nunca@example.test');

        $emailsFor = fn (?string $state) => $this->rows($ceo, $state);

        $all = collect($emailsFor(null));
        $new = $all->first(fn ($r) => $r['email'] === 'ja@example.test' && $r['confirmed_at'] === null);
        $this->assertSame('confirmed', $new['state']);
        $this->assertSame('Confirmado', $new['state_label']);
        $this->assertStringContainsString($when->format('d/m/Y'), $new['state_hint']);
        $this->assertNull($new['confirmed_at']);

        $pending = collect($emailsFor('pending'))->pluck('email')->all();
        $this->assertSame(['nunca@example.test'], $pending);

        $confirmed = collect($emailsFor('confirmed'));
        $this->assertCount(2, $confirmed->where('email', 'ja@example.test'));
        $this->assertCount(0, $confirmed->where('email', 'nunca@example.test'));

        $csv = $this->actingAs($ceo)->get(route('leads.consents.export', ['state' => 'pending']))->streamedContent();
        $this->assertStringContainsString('nunca@example.test', $csv);
        $this->assertStringNotContainsString('ja@example.test', $csv);

        $csv = $this->actingAs($ceo)->get(route('leads.consents.export', ['state' => 'confirmed']))->streamedContent();
        $this->assertSame(2, substr_count($csv, 'ja@example.test'));
        $this->assertStringNotContainsString('Pendente', $csv);
    }

    public function test_a_withdrawn_address_does_not_inherit_confirmed(): void
    {
        $ceo = $this->ceo();
        $row = $this->confirmed('saiu@example.test', now()->subDays(10));
        MarketingConsent::withdrawAll('saiu@example.test');
        $this->request('saiu@example.test');

        $pending = $this->rows($ceo, 'pending');
        $this->assertSame(['saiu@example.test'], collect($pending)->pluck('email')->all());
    }

    public function test_register_csv_fills_the_confirming_date_for_the_inherited_row(): void
    {
        $when = now()->subDays(10)->startOfSecond();
        $this->confirmed('ja@example.test', $when);
        $this->request('ja@example.test');

        $csv = $this->actingAs($this->ceo())->get(route('leads.consents.export', ['state' => 'confirmed']))->streamedContent();

        $this->assertSame(3, substr_count($csv, $when->format('Y-m-d H:i:s')));
    }

    public function test_admin_page_stats_filters_and_csv_read_the_new_request_as_active(): void
    {
        $ceo = $this->ceo();
        $when = now()->subDays(10)->startOfSecond();
        $this->confirmed('ja@example.test', $when);
        $this->request('ja@example.test');
        $this->request('nunca@example.test');

        $props = [];
        $page = function (array $q) use ($ceo, &$props) {
            $this->actingAs($ceo)->get(route('admin.marketing-consents.index', $q))
                ->assertInertia(function (AssertableInertia $p) use (&$props) {
                    $p->where('stats', function ($stats) use (&$props) {
                        $props['stats'] = json_decode(json_encode($stats), true);

                        return true;
                    })->where('consents.data', function ($d) use (&$props) {
                        $props['rows'] = json_decode(json_encode($d), true);

                        return true;
                    });
                });
        };

        $page([]);
        $this->assertSame(1, $props['stats']['pending']);
        $new = collect($props['rows'])->first(fn ($r) => $r['email'] === 'ja@example.test' && $r['consented_at'] !== null && $r['status'] === 'active' && $r['confirmed_earlier']);
        $this->assertNotNull($new);
        $this->assertSame($when->format('d/m/Y H:i'), $new['confirmed_at']);

        $page(['status' => 'pending']);
        $this->assertSame(['nunca@example.test'], collect($props['rows'])->pluck('email')->all());
        $page(['status' => 'active']);
        $this->assertCount(2, $props['rows']);

        $csv = $this->actingAs($ceo)->get(route('admin.marketing-consents.export', ['status' => 'pending']))->streamedContent();
        $this->assertStringNotContainsString('ja@example.test', $csv);
        $csv = $this->actingAs($ceo)->get(route('admin.marketing-consents.export'))->streamedContent();
        $this->assertSame(3, substr_count($csv, $when->format('Y-m-d H:i:s')));
    }

    /**
     * LF-1819 — validação de 13/11: «Confirmado anteriormente» não aparecia no
     * ecrã de Administração nem no CSV. O ecrã lê confirmed_earlier; os dois CSV
     * levam uma coluna «Nota» com o mesmo texto, só na linha que herda.
     */
    public function test_confirmed_earlier_reaches_the_admin_screen_and_both_csvs(): void
    {
        $ceo = $this->ceo();
        $this->confirmed('ja@example.test', now()->subDays(10));
        $this->request('ja@example.test');
        $this->request('nunca@example.test');

        $this->actingAs($ceo)->get(route('admin.marketing-consents.index'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('consents.data', function ($rows) {
                $rows = collect(json_decode(json_encode($rows), true));
                $earlier = $rows->where('confirmed_earlier', true);

                return $earlier->count() === 1 && $earlier->first()['email'] === 'ja@example.test';
            }));

        $admin = $this->csvRows($this->actingAs($ceo)->get(route('admin.marketing-consents.export'))->streamedContent());
        $note = array_search('Nota', $admin[0], true);
        $this->assertNotFalse($note);
        $notes = array_values(array_filter(array_map(fn ($r) => ($r[$note] ?? '') !== '' ? $r[1] . '=' . $r[$note] : null, array_slice($admin, 1))));
        $this->assertSame(['ja@example.test=Confirmado anteriormente'], $notes);

        $centre = $this->csvRows($this->actingAs($ceo)->get(route('leads.consents.export'))->streamedContent());
        $note = array_search('Nota', $centre[0], true);
        $this->assertNotFalse($note);
        $notes = array_values(array_filter(array_map(fn ($r) => ($r[$note] ?? '') !== '' ? $r[0] : null, array_slice($centre, 1))));
        $this->assertSame(['ja@example.test'], $notes);
        $this->assertStringContainsString('Confirmado anteriormente, a', implode(';', array_merge(...$centre)));
    }

    /** CSV (;) → linhas com as colunas; o BOM sai da primeira. */
    private function csvRows(string $csv): array
    {
        $lines = array_values(array_filter(preg_split('/\r?\n/', ltrim($csv, "\xEF\xBB\xBF"))));

        return array_map(fn ($l) => str_getcsv($l, ';'), $lines);
    }

    /** Vitor 09/11 (a): o contador «Ativos» conta o mesmo que o filtro «Ativo» mostra. */
    public function test_admin_active_counter_counts_the_new_request_of_a_confirmed_email(): void
    {
        $ceo = $this->ceo();
        $this->confirmed('ja@example.test', now()->subDays(10));
        $this->request('ja@example.test');
        $this->request('nunca@example.test');

        $stats = null;
        $rows = null;
        $read = function (array $q) use ($ceo, &$stats, &$rows) {
            $this->actingAs($ceo)->get(route('admin.marketing-consents.index', $q))
                ->assertInertia(function (AssertableInertia $p) use (&$stats, &$rows) {
                    $p->where('stats', function ($s) use (&$stats) { $stats = json_decode(json_encode($s), true); return true; })
                        ->where('consents.data', function ($d) use (&$rows) { $rows = json_decode(json_encode($d), true); return true; });
                });
        };

        $read(['status' => 'active']);
        $this->assertCount(2, $rows);
        $this->assertSame(2, $stats['active'], 'o contador conta o pedido novo que a lista «Ativo» mostra');
        $this->assertSame(1, $stats['pending']);
    }

    /**
     * Vitor 09/11 (b): uma recusa (ou uma linha retirada) de um email que tem
     * outra linha confirmada não mostra no CSV a data de confirmação dessa outra.
     */
    public function test_csv_shows_no_borrowed_confirmation_date_on_a_refused_or_withdrawn_row(): void
    {
        $ceo = $this->ceo();
        $when = now()->subDays(10)->startOfSecond();
        $this->confirmed('ja@example.test', $when)->forceFill(['name' => 'Dono Confirmado'])->saveQuietly();
        MarketingConsent::createQuietly([
            'email' => 'ja@example.test', 'name' => 'Linha Recusada', 'source' => MarketingConsent::SOURCE_CONTACT,
            'consented' => false, 'consent_text' => MarketingConsent::CONSENT_TEXT,
        ]);
        $withdrawn = MarketingConsent::createQuietly([
            'email' => 'ja@example.test', 'name' => 'Linha Retirada', 'source' => MarketingConsent::SOURCE_CONTACT,
            'consented' => true, 'consented_at' => now()->subDays(5), 'consent_text' => MarketingConsent::CONSENT_TEXT,
        ]);
        $withdrawn->forceFill(['withdrawn_at' => now()->subDays(4)])->saveQuietly();
        $inherited = $this->request('ja@example.test');
        $inherited->forceFill(['name' => 'Pedido Novo'])->saveQuietly();

        // Separador «Registo» das leads: Email;Nome;...;Confirmado em (índice 6).
        $byName = collect($this->csvRows($this->actingAs($ceo)->get(route('leads.consents.export'))->streamedContent()))
            ->keyBy(1);
        $this->assertSame('', $byName['Linha Recusada'][6], 'recusa sem data de outra linha');
        $this->assertSame('', $byName['Linha Retirada'][6], 'retirada sem data de outra linha');
        // LF-100723: a linha herdada exporta o nome confirmado, nunca o do pedido.
        $this->assertArrayNotHasKey('Pedido Novo', $byName->all());
        $this->assertSame($when->format('Y-m-d H:i:s'), $byName['Dono Confirmado'][6], 'o pedido herdado mantém a data');

        // Admin → Consentimentos de Marketing: Nome;...;Confirmado em (índice 7).
        $byName = collect($this->csvRows($this->actingAs($ceo)->get(route('admin.marketing-consents.export'))->streamedContent()))
            ->keyBy(0);
        $this->assertSame('', $byName['Linha Recusada'][7]);
        $this->assertSame('', $byName['Linha Retirada'][7]);
        $this->assertArrayNotHasKey('Pedido Novo', $byName->all());
        $this->assertSame($when->format('Y-m-d H:i:s'), $byName['Dono Confirmado'][7]);

        // A página do Admin (coluna «Confirmado em») segue a mesma regra.
        $rows = null;
        $this->actingAs($ceo)->get(route('admin.marketing-consents.index'))
            ->assertInertia(function (AssertableInertia $p) use (&$rows) {
                $p->where('consents.data', function ($d) use (&$rows) { $rows = json_decode(json_encode($d), true); return true; });
            });
        $byName = collect($rows)->keyBy('name');
        $this->assertNull($byName['Linha Recusada']['confirmed_at']);
        $this->assertNull($byName['Linha Retirada']['confirmed_at']);
        $this->assertSame($when->format('d/m/Y H:i'), $byName['Pedido Novo']['confirmed_at']);
    }

    /**
     * Revisão de 77f5d6dd5 (LOW): uma linha antiga com maiúsculas no email
     * decide pelo endereço como o SQL (colação sem maiúsculas) já fazia: o
     * pedido novo lê-se confirmado na linha, como no filtro e no contador.
     */
    public function test_a_mixed_case_confirmed_row_still_decides_for_the_new_request(): void
    {
        $ceo = $this->ceo();
        $old = $this->confirmed('mix@example.test', now()->subDays(10));
        \Illuminate\Support\Facades\DB::table('marketing_consents')->where('id', $old->id)->update(['email' => 'Mix@Example.test']);
        $new = $this->request('mix@example.test');

        $row = collect($this->rows($ceo, null))->firstWhere('id', 'c' . $new->id);
        $this->assertSame('confirmed', $row['state']);
        $this->assertCount(2, $this->rows($ceo, 'confirmed'));

        $rows = null;
        $this->actingAs($ceo)->get(route('admin.marketing-consents.index'))
            ->assertInertia(function (AssertableInertia $p) use (&$rows) {
                $p->where('consents.data', function ($d) use (&$rows) { $rows = json_decode(json_encode($d), true); return true; });
            });
        $this->assertSame('active', collect($rows)->firstWhere('id', $new->id)['status']);
    }

    public function test_send_confirmation_email_skips_an_already_confirmed_address(): void
    {
        Notification::fake();
        $this->confirmed('ja@example.test', now()->subDays(10));
        $row = MarketingConsent::createQuietly([
            'email' => 'ja@example.test', 'source' => MarketingConsent::SOURCE_CONTACT, 'consented' => true,
            'consented_at' => now(), 'consent_text' => MarketingConsent::CONSENT_TEXT, 'token' => 'tok-direct',
        ]);

        $row->sendConfirmationEmail();

        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 0);
    }

    public function test_erasing_the_confirming_credit_process_row_sends_the_held_confirmation(): void
    {
        Notification::fake();
        $credit = MarketingConsent::createQuietly([
            'email' => 'ja@example.test', 'source' => MarketingConsent::SOURCE_CREDIT_PROCESS, 'consented' => true,
            'consented_at' => now()->subDays(90), 'confirmed_at' => now()->subDays(90),
            'consent_text' => MarketingConsent::CONSENT_TEXT,
            'consentable_type' => (new ProposalRgpdConsent)->getMorphClass(), 'consentable_id' => 4242,
        ]);
        $held = $this->request('ja@example.test');
        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 0);

        // O pedido tem mais de 30 dias: o prazo conta desde o envio, não desde o pedido.
        $held->forceFill(['consented_at' => now()->subDays(60)])->saveQuietly();

        ProcessErasureService::deleteRowsFor(['rows' => [], 'consent_ids' => [4242]]);

        $this->assertNull(MarketingConsent::find($credit->id));
        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 1);
        $held = $held->fresh();
        $this->assertNotNull($held->confirmation_sent_at);
        $this->assertFalse($held->confirmTokenExpired());
        $this->assertTrue($held->confirm());
    }

    public function test_a_rolled_back_erasure_sends_no_held_confirmation(): void
    {
        Notification::fake();
        MarketingConsent::createQuietly([
            'email' => 'ja@example.test', 'source' => MarketingConsent::SOURCE_CREDIT_PROCESS, 'consented' => true,
            'consented_at' => now()->subDays(5), 'confirmed_at' => now()->subDays(5),
            'consent_text' => MarketingConsent::CONSENT_TEXT,
            'consentable_type' => (new ProposalRgpdConsent)->getMorphClass(), 'consentable_id' => 4242,
        ]);
        $held = $this->request('ja@example.test');

        \Illuminate\Support\Facades\DB::beginTransaction();
        ProcessErasureService::deleteRowsFor(['rows' => [], 'consent_ids' => [4242]]);
        Notification::assertNothingSent();
        \Illuminate\Support\Facades\DB::rollBack();

        Notification::assertNothingSent();
        $this->assertNull($held->fresh()->confirmation_sent_at);
        $this->assertSame(2, MarketingConsent::count());

        // E com commit, sai uma só vez.
        \Illuminate\Support\Facades\DB::beginTransaction();
        ProcessErasureService::deleteRowsFor(['rows' => [], 'consent_ids' => [4242]]);
        Notification::assertNothingSent();
        \Illuminate\Support\Facades\DB::commit();
        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 1);
    }

    /**
     * LF-100723 — quem sabe um email já confirmado submete um formulário público
     * com o seu nome e telefone. O pedido herda «Ativo» (LF-1648), mas a
     * identidade não: as exportações levam o nome e o telefone que o dono do
     * email confirmou, nunca os do pedido por confirmar.
     */
    public function test_an_unconfirmed_request_on_a_confirmed_email_never_exports_its_own_name_or_phone(): void
    {
        $ceo = $this->ceo();
        $owner = Lead::create(['source' => 'pessoal', 'name' => 'Dono Verdadeiro', 'email' => 'dono@example.test', 'phone' => '+351912000111', 'interest' => 'seguro', 'status' => 'novo']);
        $confirmed = MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, 'dono@example.test', true, $owner, 'Dono Verdadeiro');
        $confirmed->forceFill(['confirmed_at' => now()->subDays(5)])->saveQuietly();

        $forgedOrigin = Lead::create(['source' => 'pessoal', 'name' => 'Intruso Forjado', 'email' => 'outro@example.test', 'phone' => '939999888', 'interest' => 'seguro', 'status' => 'novo']);
        $forged = MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, 'dono@example.test', true, $forgedOrigin, 'Intruso Forjado');
        $this->assertNull($forged->fresh()->confirmed_at);

        $admin = $this->actingAs($ceo)->get(route('admin.marketing-consents.export', ['status' => 'active']))->streamedContent();
        $this->assertSame(2, substr_count($admin, 'dono@example.test'), 'o pedido continua a ler-se Ativo (LF-1648)');
        $this->assertStringNotContainsString('Intruso Forjado', $admin);
        $this->assertStringNotContainsString('939999888', $admin);
        $this->assertSame(2, substr_count($admin, '+351912000111'), 'o telefone é o da linha confirmada');

        $register = $this->actingAs($ceo)->get(route('leads.consents.export', ['state' => 'confirmed']))->streamedContent();
        $this->assertSame(2, substr_count($register, 'dono@example.test'));
        $this->assertStringNotContainsString('Intruso Forjado', $register);
    }

    /**
     * LF-100723 (revisão) — o dono confirmou sem telefone na origem; o formulário
     * forjado cria uma lead nova com esse email e o telefone do intruso. A linha
     * herdada não vai buscar o telefone a essa lead.
     */
    public function test_the_inherited_row_never_takes_the_phone_of_a_later_lead_with_that_email(): void
    {
        $ceo = $this->ceo();
        $this->confirmed('semtel@example.test', now()->subDays(5))->forceFill(['name' => 'Dono Sem Telefone'])->saveQuietly();

        $forgedLead = Lead::create(['source' => 'centro_lf', 'name' => 'Intruso', 'email' => 'semtel@example.test', 'phone' => '939999777', 'interest' => 'seguro', 'status' => 'novo']);
        MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, 'semtel@example.test', true, $forgedLead, 'Intruso');

        $admin = $this->actingAs($ceo)->get(route('admin.marketing-consents.export', ['status' => 'active']))->streamedContent();
        $this->assertSame(2, substr_count($admin, 'semtel@example.test'));
        $this->assertStringNotContainsString('939999777', $admin);
        $this->assertStringNotContainsString('Intruso', $admin);
    }
}

<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Notifications\PolicyPaymentAtRiskNotification;
use App\Services\Mida\MidaToolRegistry;
use App\Services\Reminders\AtRiskAlertService;
use App\Services\Reminders\AtRiskPolicyService;
use App\Services\Reminders\ClientContactVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100353 — decisão do André (20/10, opção a): um Coordenador pode ter
 * carteira própria e vê o nome dos SEUS clientes. NEVER_ROLES continua a
 * esconder o cliente das apólices dos outros.
 *
 * O defeito medido: o sino de «Apólice em risco» dava ao dono o nome que a
 * lista lhe escondia (o Coordenador Nacional de produção tinha 212 recibos e
 * 2 avisos com nome). Aqui, por papel, para uma apólice PRÓPRIA e uma ALHEIA:
 *  - a lista diz o que diz a regra (própria: nome; alheia: nome só fora de
 *    NEVER_ROLES);
 *  - o sino diz exatamente o mesmo que a lista — na base de dados (o que o
 *    sino guarda) e no email.
 *
 * A apólice alheia chega ao papel como cópia (Admin → Definições de Email,
 * recipient_roles), que é o único caminho por onde o aviso da carteira de
 * outro lhe chega.
 */
class AtRiskOwnerSeesOwnClientTest extends TestCase
{
    use RefreshDatabase;

    private const OWN_NUMBER = 'OWN100353';
    private const OWN_HOLDER = 'TOMADORA PROPRIA ZARAGOLHA';
    private const OWN_NIF = '271828182';
    private const OTHER_NUMBER = 'ALH100353';
    private const OTHER_HOLDER = 'TOMADOR ALHEIO VIGARELHO';
    private const OTHER_NIF = '231415926';

    /** Papéis que podem ter carteira — incluindo os quatro de NEVER_ROLES e a Administrativa. */
    private const OWNER_ROLES = [
        'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'AdministrativeCoordinator',
        'CEO', 'FinancialDirector',
    ];

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([...self::OWNER_ROLES, ...ClientContactVisibility::NEVER_ROLES] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->other = $this->user('Consultant', 'Consultor Alheio');

        // firstOrCreate: as migrações podem já semear o tipo; a notificação lê
        // o tipo ativo com esta chave e a configuração dele.
        $emailType = EmailNotificationType::firstOrCreate(
            ['key' => PolicyPaymentAtRiskNotification::TYPE_KEY],
            ['name' => 'Apólice em Risco de Cancelamento', 'category' => 'reminders', 'is_active' => true],
        );
        $emailType->update(['is_active' => true]);
        EmailNotificationSetting::updateOrCreate(['email_notification_type_id' => $emailType->id], [
            'is_enabled' => true,
            'recipient_type' => 'user_related',
            'recipient_roles' => [],
            'recipient_emails' => [],
            'user_related_field' => 'user_id',
        ]);
    }

    /** Lida das constantes: um papel novo em NEVER_ROLES ganha aqui o seu caso. */
    public static function ownerRoles(): array
    {
        $cases = [];
        foreach ([...ClientContactVisibility::NEVER_ROLES, ...self::OWNER_ROLES] as $role) {
            $cases[$role] = [$role];
        }

        return $cases;
    }

    private function user(string $role, ?string $name = null): User
    {
        $user = User::factory()->create(array_filter([
            'name' => $name,
            'email_verified_at' => now(),
            'can_access_insurance' => true,
        ]));
        $user->assignRole($role);

        return $user;
    }

    private function receipt(string $number, string $holder, string $nif, User $owner): void
    {
        DB::table('rvs_snapshot_receipts')->insert([
            'report' => 'overdue',
            'policy_number' => $number,
            'owner_user_id' => $owner->id,
            'holder_name' => $holder,
            'taxpayer_number' => $nif,
            'premium_total' => 321.5,
            'days_overdue' => 40,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** O viewer recebe a cópia da carteira dos outros (como um papel do Admin). */
    private function viewerGetsCopies(string $role): void
    {
        // A configuração que a notificação lê (a do tipo ativo com esta chave).
        EmailNotificationType::where('key', PolicyPaymentAtRiskNotification::TYPE_KEY)
            ->where('is_active', true)->firstOrFail()->setting->update([
            'recipient_type' => 'mixed',
            'recipient_roles' => [$role],
        ]);
    }

    /** A lista «Apólices em Risco» como o viewer a recebe, linha da apólice. */
    private function listRow(User $viewer, string $number): array
    {
        $row = app(AtRiskPolicyService::class)->forViewer($viewer)
            ->list([$viewer->id, $this->other->id], 'overdue')
            ->firstWhere('policy_number', $number);
        $this->assertIsArray($row, "âncora: {$number} tem de estar na lista");

        return $row;
    }

    /** @return array{0: array, 1: string} [dados que o sino guarda, email renderizado] */
    private function bell(User $viewer, User $owner): array
    {
        $sent = Notification::sent($viewer, PolicyPaymentAtRiskNotification::class)
            ->first(fn ($n) => (int) $n->toArray($viewer)['data']['owner_user_id'] === (int) $owner->id);
        $this->assertNotNull($sent, 'âncora: o aviso da carteira de '.$owner->name.' chegou a '.$viewer->getRoleNames()->first());

        return [$sent->toArray($viewer)['data'], (string) $sent->toMail($viewer)->render()];
    }

    /** @dataProvider ownerRoles */
    public function test_sino_e_lista_decidem_o_nome_pela_mesma_funcao(string $role): void
    {
        $viewer = $this->user($role, 'Dono '.$role);
        $this->receipt(self::OWN_NUMBER, self::OWN_HOLDER, self::OWN_NIF, $viewer);
        $this->receipt(self::OTHER_NUMBER, self::OTHER_HOLDER, self::OTHER_NIF, $this->other);
        $this->viewerGetsCopies($role);

        Notification::fake();
        app(AtRiskAlertService::class)->notifyNewlyAtRisk();

        $seesOthers = ! in_array($role, ClientContactVisibility::NEVER_ROLES, true);

        // --- A apólice PRÓPRIA: todos os papéis veem o seu cliente.
        $own = $this->listRow($viewer, self::OWN_NUMBER);
        $this->assertSame(self::OWN_HOLDER, $own['holder_name'], "{$role}: a lista dá o nome do seu cliente");
        $this->assertSame(self::OWN_NIF, $own['nif']);
        $this->assertFalse($own['client_identity_hidden']);

        [$ownBell, $ownMail] = $this->bell($viewer, $viewer);
        $this->assertSame($own['holder_name'], $ownBell['policies'][0]['holder_name'], "{$role}: sino == lista (própria)");
        $this->assertSame($own['holder_name'], $ownBell['holder_name']);
        $this->assertStringContainsString(self::OWN_HOLDER, $ownMail, "{$role}: o email do dono == lista");

        // --- A apólice ALHEIA: só quem está fora de NEVER_ROLES vê o cliente.
        $other = $this->listRow($viewer, self::OTHER_NUMBER);
        $this->assertSame($seesOthers ? self::OTHER_HOLDER : null, $other['holder_name'], "{$role}: a lista e a apólice alheia");
        $this->assertSame($seesOthers ? self::OTHER_NIF : null, $other['nif']);
        $this->assertSame(! $seesOthers, $other['client_identity_hidden']);

        [$otherBell, $otherMail] = $this->bell($viewer, $this->other);
        $this->assertSame($other['holder_name'], $otherBell['policies'][0]['holder_name'], "{$role}: cópia == lista (alheia)");
        $this->assertSame($other['holder_name'], $otherBell['holder_name']);
        $this->assertStringContainsString(self::OTHER_NUMBER, $otherMail, 'âncora: a cópia leva a apólice');
        $seesOthers
            ? $this->assertStringContainsString(self::OTHER_HOLDER, $otherMail)
            : $this->assertStringNotContainsString(self::OTHER_HOLDER, $otherMail, "{$role}: a cópia não dá o nome que a lista esconde");

        // O contacto do cliente não muda com esta regra: quem não o via continua sem ele.
        if (! $seesOthers) {
            $this->assertNull($own['client_phone']);
            $this->assertTrue($own['client_contact_withheld']);
        }
    }

    /** O predicado partilhado, sozinho: dono vê; NEVER_ROLES não vê o dos outros nem o sem dono. */
    public function test_a_funcao_partilhada_decide_pelo_dono(): void
    {
        foreach (ClientContactVisibility::NEVER_ROLES as $role) {
            $viewer = $this->user($role);
            $this->assertFalse(ClientContactVisibility::hidesClientIdentityOf($viewer, $viewer->id), $role);
            $this->assertFalse(ClientContactVisibility::hidesClientIdentityOf($viewer, (string) $viewer->id), $role);
            $this->assertTrue(ClientContactVisibility::hidesClientIdentityOf($viewer, $this->other->id), $role);
            $this->assertTrue(ClientContactVisibility::hidesClientIdentityOf($viewer, null), $role);
        }
        foreach (self::OWNER_ROLES as $role) {
            $this->assertFalse(ClientContactVisibility::hidesClientIdentityOf($this->user($role), $this->other->id), $role);
        }
        $this->assertFalse(ClientContactVisibility::hidesClientIdentityOf(null, $this->other->id));
    }

    /**
     * A página (NorthCoordinator só vê a própria carteira) e a pesquisa: o dono
     * acha o seu cliente pelo nome/NIF; o nome de um alheio não devolve nada.
     */
    public function test_a_pagina_e_a_pesquisa_do_coordenador_dono(): void
    {
        $north = $this->user('NorthCoordinator');
        $this->receipt(self::OWN_NUMBER, self::OWN_HOLDER, self::OWN_NIF, $north);

        $props = $this->actingAs($north)->get(route('reminders.at-risk', ['card' => 'overdue']))
            ->assertOk()->viewData('page')['props'];
        $row = collect($props['policies']['data'])->firstWhere('policy_number', self::OWN_NUMBER);
        $this->assertSame(self::OWN_HOLDER, $row['holder_name']);
        $this->assertFalse($row['client_identity_hidden']);
        $this->assertNull($row['client_phone']);
        $this->assertTrue($props['clientDataHidden'], 'o cargo continua a não ver o cliente dos outros');

        foreach (['ZARAGOLHA', self::OWN_NIF] as $term) {
            $rows = $this->actingAs($north)->get(route('reminders.at-risk', ['search' => $term]))
                ->assertOk()->viewData('page')['props']['policies']['data'];
            $this->assertCount(1, $rows, "o dono acha o seu cliente por «{$term}»");
        }

        // Um Coordenador com equipa não acha o cliente da equipa pelo nome.
        $coord = $this->user('Coordinator');
        $this->other->forceFill(['supervisor_id' => $coord->id])->save();
        $this->receipt(self::OTHER_NUMBER, self::OTHER_HOLDER, self::OTHER_NIF, $this->other);
        foreach (['VIGARELHO', self::OTHER_NIF] as $term) {
            $rows = $this->actingAs($coord)->get(route('reminders.at-risk', ['search' => $term]))
                ->assertOk()->viewData('page')['props']['policies']['data'];
            $this->assertCount(0, $rows, "«{$term}» não pode casar com um cliente da equipa");
        }
        // Âncora: a apólice da equipa está-lhe no âmbito, pelo número.
        $rows = $this->actingAs($coord)->get(route('reminders.at-risk', ['search' => self::OTHER_NUMBER]))
            ->assertOk()->viewData('page')['props']['policies']['data'];
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['holder_name']);
    }

    /** A Mida segue a página: o dono recebe o titular do seu cliente. */
    public function test_a_mida_da_ao_coordenador_dono_o_seu_cliente(): void
    {
        $north = $this->user('NorthCoordinator');
        $this->receipt(self::OWN_NUMBER, self::OWN_HOLDER, self::OWN_NIF, $north);

        $raw = app(MidaToolRegistry::class)->execute('list_at_risk_policies', ['card' => 'overdue'], $north);
        $this->assertTrue($raw['ok'], $raw['content'] ?? '');
        $row = collect(json_decode($raw['content'], true)['policies'])->firstWhere('policy_number', self::OWN_NUMBER);
        $this->assertSame(self::OWN_HOLDER, $row['holder']);

        $raw = app(MidaToolRegistry::class)->execute('search_policy_holder', ['query' => 'ZARAGOLHA'], $north);
        $this->assertTrue($raw['ok'], $raw['content'] ?? '');
        $this->assertSame(1, json_decode($raw['content'], true)['total_matching']);
    }

    /** Uma apólice da plataforma com o cliente nas colunas que o payload serializa. */
    /** A pesquisa por nome procura o tomador da proposta por trás da apólice. */
    private function holderBehind(\App\Models\Policy $policy, User $creator, string $name, string $nif): void
    {
        $proposal = \App\Models\Proposal::factory()->insurance()->create(['creator_id' => $creator->id]);
        $splitting = \App\Models\PaymentSplitting::firstWhere('name', 'Anual')
            ?? \App\Models\PaymentSplitting::forceCreate(['name' => 'Anual', 'order' => 1]);
        $gender = \App\Models\Gender::firstWhere('name', 'Feminino')
            ?? \App\Models\Gender::forceCreate(['name' => 'Feminino']);
        $insurance = \App\Models\InsuranceProposal::forceCreate([
            'proposal_id' => $proposal->id,
            'insurance_type_id' => $policy->insurance_type_id,
            'policyholder_first_insured' => false,
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => $splitting->id,
        ]);
        \App\Models\Policyholder::forceCreate([
            'name' => $name, 'taxpayer_number' => $nif, 'citizen_card' => '12345678', 'citizen_card_expiration' => '2030-01-01',
            'birth_date' => '1980-05-04', 'citizenship' => 'Portuguesa', 'gender_id' => $gender->id,
            'email' => 'tomador'.$policy->id.'@cliente.test', 'phone_number' => '912345678', 'address' => 'Rua 1',
            'zip_code' => '1000-001', 'marital_status' => 'Casado', 'profession' => 'Engenheira', 'weight' => '70',
            'height' => '170', 'health_issues' => 'nenhum', 'insurance_proposal_id' => $insurance->id,
        ]);
        $policy->forceFill(['proposal_id' => $proposal->id])->save();
    }

    private function platformPolicy(User $owner, string $number, string $holder, string $nif): \App\Models\Policy
    {
        \App\Models\BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        $type = \App\Models\InsuranceType::firstWhere('slug', 'vida-353')
            ?? \App\Models\InsuranceType::forceCreate([
                'business_sector_id' => 1, 'name' => 'Vida 353', 'slug' => 'vida-353', 'rv_code' => 'V3',
            ]);
        $active = \App\Models\PolicyStatus::firstWhere('slug', 'active')
            ?? \App\Models\PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        return \App\Models\Policy::create([
            'number' => $number,
            'start_date' => now()->subMonth()->toDateString(),
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'holder_name' => $holder,
            'taxpayer_number' => $nif,
            'insurance_type_id' => $type->id,
            'policy_status_id' => $active->id,
            'user_id' => $owner->id,
        ]);
    }

    /**
     * O mesmo dono decide o detalhe da apólice e a lista «Rever Propostas →
     * Apólices»: o Coordenador recebe o cliente da sua apólice, não o da
     * apólice da equipa. O contacto do detalhe continua fora do cargo.
     */
    public function test_detalhe_e_lista_de_apolices_seguem_o_mesmo_dono(): void
    {
        $coord = $this->user('Coordinator');
        $this->other->forceFill(['supervisor_id' => $coord->id])->save();
        $own = $this->platformPolicy($coord, '07/353001', self::OWN_HOLDER, self::OWN_NIF);
        $team = $this->platformPolicy($this->other, '07/353002', self::OTHER_HOLDER, self::OTHER_NIF);

        $detail = fn (\App\Models\Policy $p) => $this->actingAs($coord)
            ->get(route('proposal.review-policy', ['id' => $p->id]))
            ->assertOk()->viewData('page')['props'];

        $ownProps = $detail($own);
        $this->assertSame(self::OWN_HOLDER, $ownProps['policy']['holder_name'], 'o dono recebe o seu cliente');
        $this->assertSame(self::OWN_NIF, $ownProps['policy']['taxpayer_number']);
        $this->assertNull($ownProps['clientContact'], 'o contacto continua fora do cargo');

        $teamProps = $detail($team);
        $this->assertSame($team->id, $teamProps['policy']['id'], 'âncora: a apólice da equipa abre');
        $this->assertNull($teamProps['policy']['holder_name']);
        $this->assertNull($teamProps['policy']['taxpayer_number']);

        $rows = collect($this->actingAs($coord)
            ->get(route('proposal.review', ['view' => 'policies', 'search' => '07/353']))
            ->assertOk()->viewData('page')['props']['policies']);
        $ownRow = $rows->firstWhere('number', '07/353001');
        $teamRow = $rows->firstWhere('number', '07/353002');
        $this->assertIsArray($ownRow, 'âncora: a apólice própria está na lista');
        $this->assertIsArray($teamRow, 'âncora: a apólice da equipa está na lista');
        $this->assertSame(self::OWN_HOLDER, $ownRow['holder_name']);
        $this->assertNull($teamRow['holder_name']);
        $this->assertNull($teamRow['taxpayer_number']);

        // Revisão de #651 (MED): a pesquisa POR NOME nas apólices de Rever
        // Propostas acha o cliente próprio e nunca o da equipa (senão a caixa
        // confirmava a quem pertence um nome que a linha esconde).
        $this->holderBehind($own, $coord, self::OWN_HOLDER, self::OWN_NIF);
        $this->holderBehind($team, $this->other, self::OTHER_HOLDER, self::OTHER_NIF);
        $search = fn (string $term) => collect($this->actingAs($coord)
            ->get(route('proposal.review', ['view' => 'policies', 'search' => $term]))
            ->assertOk()->viewData('page')['props']['policies'])->pluck('number')->all();
        $this->assertSame(['07/353001'], $search('ZARAGOLHA'), 'o dono acha o seu cliente pelo nome');
        $this->assertSame([], $search('VIGARELHO'), 'o nome do cliente da equipa não casa');
    }

    /**
     * Revisão de #651 (LOW): uma cópia para um ENDEREÇO do Admin que é de um
     * Coordenador decide pelo cargo dele — leva a apólice, nunca o tomador.
     */
    public function test_a_copia_para_um_endereco_de_coordenador_nao_leva_o_nome(): void
    {
        $coord = $this->user('Coordinator', 'Coordenador Endereço');
        $this->receipt(self::OTHER_NUMBER, self::OTHER_HOLDER, self::OTHER_NIF, $this->other);
        EmailNotificationType::where('key', PolicyPaymentAtRiskNotification::TYPE_KEY)
            ->where('is_active', true)->firstOrFail()->setting->update([
            'recipient_type' => 'mixed',
            'recipient_roles' => [],
            'recipient_emails' => [mb_strtoupper($coord->email)],
        ]);

        Notification::fake();
        app(AtRiskAlertService::class)->notifyNewlyAtRisk();

        $mails = [];
        Notification::assertSentOnDemand(PolicyPaymentAtRiskNotification::class, function ($n, $channels, $notifiable) use (&$mails) {
            $mails[] = (string) $n->toMail($notifiable)->render();

            return true;
        });
        $copy = collect($mails)->first(fn ($m) => str_contains($m, self::OTHER_NUMBER));
        $this->assertNotNull($copy, 'âncora: a cópia chegou ao endereço');
        $this->assertStringNotContainsString(self::OTHER_HOLDER, $copy);
    }

    /**
     * Review of #651 (F2): a payload WITHOUT owner_user_id is nobody's book, so
     * the role decides — a coordinator never gets a policyholder's name from a
     * payload that forgot its owner (before: "no owner" counted as "mine").
     * Real sends always carry the owner; this guards future callers.
     */
    public function test_sem_dono_no_payload_decide_o_cargo(): void
    {
        $data = [
            'count'         => 1,
            'policy_number' => self::OTHER_NUMBER,
            'holder_name'   => self::OTHER_HOLDER,
            'policies'      => [[
                'policy_number' => self::OTHER_NUMBER, 'holder_name' => self::OTHER_HOLDER,
                'report_label' => 'Apólices com atraso de pagamento', 'days_overdue' => 3, 'amount' => 12.5,
            ]],
        ];

        foreach (ClientContactVisibility::NEVER_ROLES as $role) {
            $viewer = $this->user($role);
            $this->assertTrue(PolicyPaymentAtRiskNotification::hidesClientFrom($viewer, $data), $role);

            $stored = (new PolicyPaymentAtRiskNotification($data))->toArray($viewer)['data'];
            $this->assertNull($stored['holder_name'], "{$role}: o sino não guarda o nome");
            $this->assertNull($stored['policies'][0]['holder_name'], $role);

            $mail = (string) (new PolicyPaymentAtRiskNotification($data))->toMail($viewer)->render();
            $this->assertStringContainsString(self::OTHER_NUMBER, $mail, 'âncora: o email leva a apólice');
            $this->assertStringNotContainsString(self::OTHER_HOLDER, $mail, "{$role}: o email não leva o nome");
        }

        // Whoever sees every client keeps the name, with or without an owner.
        $consultant = $this->user('Consultant');
        $this->assertFalse(PolicyPaymentAtRiskNotification::hidesClientFrom($consultant, $data));
        $this->assertSame(self::OTHER_HOLDER, (new PolicyPaymentAtRiskNotification($data))->toArray($consultant)['data']['holder_name']);
    }
}

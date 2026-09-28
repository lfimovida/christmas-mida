<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\EmailNotificationService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * LF-100152 — Editar o tipo de destinatário para fora de form_email fazia o
 * email do cliente sair só para staff, em silêncio.
 *
 * `EmailNotificationService::getRecipients()` só incluía o endereço do cliente
 * quando o tipo estava configurado como user_related/mixed com
 * user_related_field = 'form_email'. Esse campo é editável em Administração →
 * Definições de Email; bastava um admin trocar «Por Utilizador Relacionado»
 * por «Por Funções» no `rgpd_consent_request` para o pedido RGPD passar a ir
 * só para dentro de casa — com send() a devolver true, sent_at preenchido, o
 * processo promovido a «RGPD enviado» e o relógio dos 7 dias a contar contra
 * um cliente que nunca recebeu nada.
 *
 * Contrato fixado aqui (decisão registada no PR):
 *  1. a página recusa guardar uma configuração que retire o cliente de um tipo
 *     que o serve (`EmailNotificationType::CLIENT_FACING_KEYS`), nas duas rotas
 *     (update e bulk-update), e diz porquê;
 *  2. os tipos só de staff continuam a aceitar qualquer tipo de destinatário;
 *  3. rede de segurança: uma linha já gravada sem o cliente (antes desta
 *     correcção, ou por fora da página) continua a chegar ao cliente, e fica
 *     um aviso no log a dizer que a configuração foi ignorada nesse ponto.
 */
class EmailSettingsClientRecipientTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    private User $creditManager;

    /** Endereços «To» de cada email que saiu de facto, por ordem. */
    private array $sentTo = [];

    /** Mensagens escritas no log durante o teste: [level, message]. */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');

        $this->creditManager = User::factory()->create(['email' => 'gestora@lf.pt']);
        $this->creditManager->assignRole('CreditManager');

        Event::listen(MessageSending::class, function (MessageSending $event) {
            foreach ($event->message->getTo() as $address) {
                $this->sentTo[] = mb_strtolower($address->getAddress());
            }
        });

        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->logged[] = [$event->level, $event->message];
        });
    }

    // ——— Utilitários ———

    private function type(string $key): EmailNotificationType
    {
        return EmailNotificationType::where('key', $key)->firstOrFail();
    }

    /** Payload da rota, como o ecrã o manda, com o cliente retirado. */
    private function staffOnlyPayload(): array
    {
        return [
            'is_enabled'         => true,
            'recipient_type'     => 'roles',
            'recipient_roles'    => ['CreditManager'],
            'recipient_emails'   => [],
            'user_related_field' => null,
            'include_supervisor' => false,
            'include_assigned'   => false,
        ];
    }

    private function logLines(string $level, string $needle): array
    {
        return array_values(array_filter(
            $this->logged,
            fn (array $l) => $l[0] === $level && str_contains($l[1], $needle)
        ));
    }

    private function makeProposal(): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->creditManager->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'cliente@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    // ——— A página ———

    public function test_update_route_refuses_to_remove_the_client_from_a_client_facing_type(): void
    {
        $type = $this->type('rgpd_consent_request');

        $response = $this->actingAs($this->ceo)
            ->from(route('admin.email-settings.index'))
            ->put(route('admin.email-settings.update', $type->id), $this->staffOnlyPayload());

        $response->assertRedirect(route('admin.email-settings.index'));
        $response->assertSessionHasErrors(
            'user_related_field',
            'A página aceitou retirar o cliente do pedido RGPD sem dizer nada — é exactamente o LF-100152.'
        );

        $setting = $type->setting->fresh();
        $this->assertSame('user_related', $setting->recipient_type, 'A configuração gravada não pode mudar.');
        $this->assertSame('form_email', $setting->user_related_field, 'O cliente continua a ser o destinatário.');

        // E o gatilho real continua a chegar ao cliente.
        $proposal = $this->makeProposal();
        $this->assertTrue(ProposalRgpdConsent::dispatchForProposal($proposal));
        $this->assertContains('cliente@teste.pt', $this->sentTo, 'O pedido RGPD tem de chegar ao cliente.');
    }

    public function test_bulk_update_route_refuses_to_remove_the_client_and_names_the_type(): void
    {
        // A rota que o ecrã usa de facto («Guardar Alterações»): o payload leva
        // todos os tipos, e o que interessa é que o erro aponte para o certo.
        $rgpd = $this->type('rgpd_consent_request');
        $staff = $this->type('funding_stage_changed');

        $response = $this->actingAs($this->ceo)
            ->from(route('admin.email-settings.index'))
            ->post(route('admin.email-settings.bulk-update'), [
                'settings' => [
                    ['id' => $staff->id] + $this->staffOnlyPayload(),
                    ['id' => $rgpd->id] + $this->staffOnlyPayload(),
                ],
            ]);

        $response->assertRedirect(route('admin.email-settings.index'));
        $response->assertSessionHasErrors('settings.1.user_related_field');

        $errors = session('errors')->get('settings.1.user_related_field');
        $this->assertStringContainsString($rgpd->name, $errors[0] ?? '', 'O erro tem de dizer QUAL o tipo.');

        $this->assertSame('form_email', $rgpd->setting->fresh()->user_related_field);
        // Tudo ou nada: o tipo de staff, que vinha antes no payload, também não
        // foi gravado — o ecrã mostra o erro e o admin corrige e volta a guardar.
        $this->assertNotSame('roles', $staff->setting->fresh()->recipient_type);
    }

    public function test_bulk_update_saves_nothing_when_a_save_fails_half_way(): void
    {
        // Revisão adversarial: a validação era «tudo ou nada», a gravação não.
        // Uma avaria a meio do ciclo (BD, evento de modelo) deixava as
        // primeiras linhas gravadas e o ecrã a dizer «Erro ao guardar».
        $staff = $this->type('funding_stage_changed');
        $rgpd = $this->type('rgpd_consent_request');
        $this->assertSame('mixed', $staff->setting->recipient_type, 'Pré-condição do seeder.');

        EmailNotificationSetting::saving(function (EmailNotificationSetting $s) use ($rgpd) {
            if ((int) $s->email_notification_type_id === (int) $rgpd->id) {
                throw new \RuntimeException('avaria simulada a meio da gravação');
            }
        });

        try {
            $this->withoutExceptionHandling()
                ->actingAs($this->ceo)
                ->from(route('admin.email-settings.index'))
                ->post(route('admin.email-settings.bulk-update'), [
                    'settings' => [
                        ['id' => $staff->id] + $this->staffOnlyPayload(),
                        ['id' => $rgpd->id] + [
                            'is_enabled'         => true,
                            'recipient_type'     => 'mixed',
                            'recipient_roles'    => ['CreditManager'],
                            'recipient_emails'   => [],
                            'user_related_field' => 'form_email',
                            'include_supervisor' => false,
                            'include_assigned'   => false,
                        ],
                    ],
                ]);
            $this->fail('A avaria simulada tinha de rebentar a gravação.');
        } catch (\RuntimeException $e) {
            $this->assertSame('avaria simulada a meio da gravação', $e->getMessage());
        }

        $this->assertSame(
            'mixed',
            $staff->setting->fresh()->recipient_type,
            'A primeira linha do payload ficou gravada apesar de a gravação ter falhado — não é «tudo ou nada».'
        );
    }

    /**
     * «Por Funções»/«Por Emails» ignoram o user_related_field, mesmo que venha
     * «form_email»: continua a ser retirar o cliente. E vale para os tipos do
     * Imobiliário que entraram em main depois do LF-100152.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('formEmailIgnoredPayloads')]
    public function test_a_type_that_ignores_the_field_is_refused_even_with_form_email(string $key, string $recipientType): void
    {
        $type = $this->type($key);
        $this->assertTrue($type->isClientFacing(), "{$key} tem de ser um tipo que serve o cliente.");

        $response = $this->actingAs($this->ceo)
            ->from(route('admin.email-settings.index'))
            ->put(route('admin.email-settings.update', $type->id), [
                'recipient_type'     => $recipientType,
                'recipient_roles'    => ['CreditManager'],
                'recipient_emails'   => ['interno@lfimovida.pt'],
                'user_related_field' => 'form_email',
            ] + $this->staffOnlyPayload());

        $response->assertSessionHasErrors('user_related_field');
        $this->assertSame('form_email', $type->setting->fresh()->user_related_field);
        $this->assertTrue($type->setting->fresh()->includesFormEmail(), 'A linha gravada continua a chegar ao cliente.');
    }

    public static function formEmailIgnoredPayloads(): array
    {
        return [
            'RGPD crédito, por funções' => ['rgpd_consent_request', 'roles'],
            'RGPD crédito, por emails' => ['rgpd_consent_request', 'emails'],
            'RGPD imobiliário, por funções' => ['real_estate_rgpd_consent_request', 'roles'],
        ];
    }

    public function test_client_facing_type_still_accepts_internal_copies_via_mixed(): void
    {
        // A única forma legítima de juntar staff a um email do cliente: 'mixed'
        // mantendo form_email. Tem de continuar a passar, e o cliente e a
        // cópia interna têm ambos de sair.
        $type = $this->type('rgpd_consent_request');

        $this->actingAs($this->ceo)
            ->from(route('admin.email-settings.index'))
            ->put(route('admin.email-settings.update', $type->id), [
                'is_enabled'         => true,
                'recipient_type'     => 'mixed',
                'recipient_roles'    => [],
                'recipient_emails'   => ['copia@lf.pt'],
                'user_related_field' => 'form_email',
                'include_supervisor' => false,
                'include_assigned'   => false,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.email-settings.index'));

        $this->assertSame('mixed', $type->setting->fresh()->recipient_type);

        $proposal = $this->makeProposal();
        $this->assertTrue(ProposalRgpdConsent::dispatchForProposal($proposal));
        $this->assertContains('cliente@teste.pt', $this->sentTo);
        $this->assertContains('copia@lf.pt', $this->sentTo);
    }

    public function test_staff_only_types_keep_accepting_any_recipient_type(): void
    {
        // Comportamento da página para tipos só de staff: inalterado.
        $type = $this->type('funding_stage_changed');

        $this->actingAs($this->ceo)
            ->from(route('admin.email-settings.index'))
            ->put(route('admin.email-settings.update', $type->id), $this->staffOnlyPayload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.email-settings.index'));

        $setting = $type->setting->fresh();
        $this->assertSame('roles', $setting->recipient_type);
        $this->assertSame(['CreditManager'], $setting->recipient_roles);
    }

    public function test_settings_page_tells_the_screen_which_types_are_client_facing(): void
    {
        $response = $this->actingAs($this->ceo)->get(route('admin.email-settings.index'));
        $response->assertOk();

        $types = collect($response->viewData('page')['props']['notificationTypes']);
        $byKey = $types->keyBy('key');

        $this->assertTrue($byKey['rgpd_consent_request']['is_client_facing'] ?? false);
        $this->assertTrue($byKey['funding_documents_request']['is_client_facing'] ?? false);
        $this->assertFalse($byKey['funding_stage_changed']['is_client_facing'] ?? true);
    }

    // ——— A rede de segurança em runtime ———

    public function test_a_row_already_saved_without_the_client_still_reaches_the_client_and_warns(): void
    {
        // Linha gravada antes desta correcção (ou por fora da página): o tipo
        // serve o cliente mas a configuração diz «só CreditManager».
        $type = $this->type('rgpd_consent_request');
        $type->setting->update([
            'recipient_type'     => 'roles',
            'recipient_roles'    => ['CreditManager'],
            'recipient_emails'   => [],
            'user_related_field' => null,
        ]);

        $proposal = $this->makeProposal();
        $this->assertTrue(ProposalRgpdConsent::dispatchForProposal($proposal));

        $this->assertContains(
            'cliente@teste.pt',
            $this->sentTo,
            'Hoje o pedido RGPD sai só para a gestora e o processo avança como se o cliente tivesse sido avisado.'
        );
        $this->assertContains('gestora@lf.pt', $this->sentTo, 'A cópia configurada continua a sair.');

        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertNotNull($consent->sent_at, 'O cliente foi mesmo contactado — sent_at é verdadeiro.');
        $this->assertSame('RGPD enviado', $proposal->fresh()->stage);

        $this->assertNotSame(
            [],
            $this->logLines('warning', "'rgpd_consent_request' is client-facing but its recipient configuration does not include the client"),
            'Uma configuração ignorada tem de deixar rasto no log.'
        );
    }

    public function test_runtime_net_survives_a_setting_hydrated_in_bulk(): void
    {
        // Revisão adversarial: fora de produção o AppServiceProvider proíbe
        // lazy loading em modelos hidratados em lote. A rede de segurança lia
        // $setting->notificationType preguiçosamente — numa linha vinda de um
        // ->get() com mais de uma linha rebentava com LazyLoadingViolation,
        // e como send() apanha tudo, o cliente ficava outra vez sem email.
        $rgpd = $this->type('rgpd_consent_request');
        $rgpd->setting->update([
            'recipient_type'     => 'roles',
            'recipient_roles'    => ['CreditManager'],
            'recipient_emails'   => [],
            'user_related_field' => null,
        ]);

        $settings = EmailNotificationSetting::whereIn('email_notification_type_id', [
            $rgpd->id,
            $this->type('funding_stage_changed')->id,
        ])->get();
        $this->assertCount(2, $settings);
        $setting = $settings->firstWhere('email_notification_type_id', $rgpd->id);

        $recipients = EmailNotificationService::getRecipients($setting, null, 'cliente@teste.pt');

        $this->assertContains('cliente@teste.pt', $recipients);
    }
}

<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyRiskAlert;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Notifications\PolicyPaymentAtRiskNotification;
use App\Services\Reminders\ClientContactVisibility;
use App\Services\Rvs\RvsSnapshotSync;
use App\Support\ReleaseClientEarly;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100307 — o sininho das cobranças.
 *
 * O tipo de notificação, o email e a página do sino existiam; nada chamava
 * notify(). Estes testes passam pela porta real — o upload em «Sincronização
 * RVS», com ficheiros no formato da Real Vida — e fixam:
 *  - uma notificação por consultor por sincronização, com a lista das apólices
 *    que entraram em atraso / anulação / recibo anulado (nunca «em cobrança»);
 *  - email só com o tipo ligado em Admin → Definições de Email, sino sempre;
 *  - uma segunda sincronização igual não volta a avisar; sair do risco e voltar
 *    a entrar avisa outra vez.
 */
class RvsSyncRiskAlertsTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $ana;    // consultora com duas apólices a entrar em risco
    private User $bruno;  // consultor com uma em anulação e uma só em cobrança
    private EmailNotificationSetting $setting;

    /** @var string[] */
    private array $tmp = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Consultant', \App\Support\VisualDesignerAccess::ROLE] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->ceo = User::factory()->create(['email_verified_at' => now()]);
        $this->ceo->assignRole('CEO');
        $this->ana = $this->consultant('Ana Consultora');
        $this->bruno = $this->consultant('Bruno Consultor');

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        $type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
        $active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        foreach ([
            '07/100001' => $this->ana,    // atraso
            '07/100002' => $this->ana,    // recibo anulado
            '07/100003' => $this->bruno,  // em anulação
            '07/100004' => $this->bruno,  // só em cobrança — não é risco
        ] as $number => $owner) {
            Policy::create([
                'number' => $number,
                'start_date' => '2025-01-01',
                'is_reactivated' => false,
                'base_api' => 100,
                'complementary_api' => 0,
                'taxpayer_number' => '123456789',
                'insurance_type_id' => $type->id,
                'policy_status_id' => $active->id,
                'user_id' => $owner->id,
            ]);
        }

        $emailType = EmailNotificationType::create([
            'key' => 'policy_payment_at_risk',
            'name' => 'Apólice em Risco de Cancelamento',
            'category' => 'reminders',
            'is_active' => true,
        ]);
        $this->setting = EmailNotificationSetting::create([
            'email_notification_type_id' => $emailType->id,
            'is_enabled' => true,
            'recipient_type' => 'user_related',
            'recipient_roles' => [],
            'recipient_emails' => [],
            'user_related_field' => 'user_id',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function consultant(string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'email_verified_at' => now(),
            'can_access_insurance' => true,
        ]);
        $user->assignRole('Consultant');

        return $user;
    }

    /**
     * Um export da Real Vida para um relatório. O detector reconhece-o pelo
     * conteúdo: Situacao + a coluna exclusiva (Dias Em Atraso / Data Anulação).
     *
     * @param array<int,array{0:string,1:string,2:int}> $rows  [apólice, tomador, dias]
     */
    private function export(string $report, array $rows): UploadedFile
    {
        $situacao = $report === 'cancelled' ? 'anulado' : 'em cobrança';

        $header = ['Tomador', 'NIF', 'Modalidade', 'Apolice', 'Produto', 'Recibo', 'Prémio Total', 'Data Vencimento', 'Situacao'];
        if ($report === 'overdue') {
            $header[] = 'Dias Em Atraso';
        }
        if ($report === 'pending_cancellation') {
            $header[] = 'Data Anulação';
        }

        $data = [$header];
        foreach ($rows as $i => [$apolice, $tomador, $dias]) {
            $line = [$tomador, '123456789', '7', $apolice, 'Vida', "R{$report}{$i}", '45,10', '01-08-2026', $situacao];
            if ($report === 'overdue') {
                $line[] = $dias;
            }
            if ($report === 'pending_cancellation') {
                $line[] = '30-09-2026';
            }
            $data[] = $line;
        }

        $sheet = new Spreadsheet();
        $sheet->getActiveSheet()->fromArray($data, null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'rvs') . '.xlsx';
        (new Xlsx($sheet))->save($path);
        $this->tmp[] = $path;

        return new UploadedFile($path, 'ListaDeRecibos.xlsx', null, null, true);
    }

    /** Os quatro relatórios de uma sincronização «normal». */
    private function fullSync(): array
    {
        return [
            $this->export('overdue', [
                ['100001', 'Cliente Atraso Ana', 40],
                ['999999', 'Cliente Sem Consultor', 12], // só a Real Vida conhece
            ]),
            $this->export('cancelled', [['100002', 'Cliente Anulado Ana', 0]]),
            $this->export('pending_cancellation', [['100003', 'Cliente Anulação Bruno', 0]]),
            $this->export('in_collection', [['100004', 'Cliente Em Cobrança Bruno', 0]]),
        ];
    }

    private function sync(array $files): void
    {
        $this->actingAs($this->ceo)
            ->post(route('rvs.sync.store'), ['files' => $files])
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    /** @return string[] */
    private static function numbers(PolicyPaymentAtRiskNotification $n, User $who): array
    {
        return array_column($n->toArray($who)['data']['policies'], 'policy_number');
    }

    public function test_a_sync_sends_one_notification_per_consultant_with_their_new_at_risk_policies(): void
    {
        Notification::fake();

        $this->sync($this->fullSync());

        // Âncora positiva: a Ana recebe UMA notificação com as DUAS apólices.
        Notification::assertSentToTimes($this->ana, PolicyPaymentAtRiskNotification::class, 1);
        Notification::assertSentTo($this->ana, PolicyPaymentAtRiskNotification::class, function ($n, array $channels) {
            $data = $n->toArray($this->ana)['data'];
            // Pior primeiro: o recibo anulado antes do atraso.
            $this->assertSame(['7/100002', '7/100001'], self::numbers($n, $this->ana));
            $this->assertSame(2, $data['count']);
            // Estados diferentes: a lista toda, sem cartão fixo.
            $this->assertSame(route('reminders.at-risk', [], false), $data['url']);
            $this->assertSame(40, $data['policies'][1]['days_overdue']);
            $this->assertEqualsCanonicalizing(['mail', 'database'], $channels, 'tipo ligado: email E sino');

            return true;
        });

        // O Bruno: só a apólice em anulação; a que está só em cobrança não é risco.
        Notification::assertSentToTimes($this->bruno, PolicyPaymentAtRiskNotification::class, 1);
        Notification::assertSentTo($this->bruno, PolicyPaymentAtRiskNotification::class, function ($n) {
            $this->assertSame(['7/100003'], self::numbers($n, $this->bruno));
            // Uma só apólice conhecida: o clique abre a própria apólice.
            $policyId = Policy::where('number', '07/100003')->value('id');
            $this->assertSame(
                // LF-100389 (tabs): the click lands on «Recibos» (the MB references), Resumo when there are none.
                route('proposal.review-policy', ['id' => $policyId, 'tab' => 'recibos'], false),
                $n->toArray($this->bruno)['data']['url'] ?? null
            );

            return true;
        });

        // Ninguém mais: nem o CEO que sincronizou, nem um dono para a apólice órfã.
        Notification::assertCount(2);
        Notification::assertNotSentTo($this->ceo, PolicyPaymentAtRiskNotification::class);
    }

    public function test_with_the_email_type_disabled_the_bell_still_gets_it_but_no_email(): void
    {
        $this->setting->update(['is_enabled' => false]);
        Notification::fake();

        $this->sync($this->fullSync());

        Notification::assertSentTo($this->ana, PolicyPaymentAtRiskNotification::class, function ($n, array $channels) {
            $this->assertSame(['database'], $channels, 'desligado no Admin: só o sino');

            return true;
        });
        Notification::assertCount(2);
    }

    public function test_a_second_identical_sync_notifies_nobody(): void
    {
        Notification::fake();

        $this->sync($this->fullSync());
        // Âncora: a primeira avisou os dois e deixou registo das três apólices.
        Notification::assertCount(2);
        $this->assertSame(3, PolicyRiskAlert::count());

        $this->sync($this->fullSync());

        Notification::assertCount(2);
        Notification::assertSentToTimes($this->ana, PolicyPaymentAtRiskNotification::class, 1);
        Notification::assertSentToTimes($this->bruno, PolicyPaymentAtRiskNotification::class, 1);
    }

    /**
     * LF-100416: rvs_syncs.at_risk_notified ficava a 0 com utilizadores
     * avisados (27 na validação de 29/09). Conta UTILIZADORES avisados — a
     * Ana tem duas apólices e o Bruno uma: 2 utilizadores, 3 apólices, e é o
     * 2 que tem de ficar gravado.
     */
    public function test_the_sync_row_records_how_many_users_were_notified(): void
    {
        Notification::fake();

        $this->sync($this->fullSync());

        // Âncora: avisou mesmo os dois (e três apólices, que não é o que se conta).
        Notification::assertCount(2);
        $this->assertSame(3, PolicyRiskAlert::count());
        $first = \App\Models\RvsSync::latest('id')->first();
        $this->assertSame(2, (int) $first->at_risk_notified);

        // Uma segunda sincronização igual não avisa ninguém: a sua linha fica
        // a 0, e a da primeira não é tocada.
        $this->sync($this->fullSync());
        $second = \App\Models\RvsSync::latest('id')->first();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(0, (int) $second->at_risk_notified);
        $this->assertSame(2, (int) $first->fresh()->at_risk_notified);
    }

    public function test_a_policy_that_leaves_risk_and_comes_back_notifies_again(): void
    {
        Notification::fake();
        $this->sync($this->fullSync());
        Notification::assertSentToTimes($this->ana, PolicyPaymentAtRiskNotification::class, 1);

        // A 100001 sai do atraso (o relatório passa a ter só a órfã). A 100002
        // continua em «recibos anulados», que esta sincronização não traz.
        $this->sync([$this->export('overdue', [['999999', 'Cliente Sem Consultor', 12]])]);
        Notification::assertSentToTimes($this->ana, PolicyPaymentAtRiskNotification::class, 1);
        $this->assertFalse(PolicyRiskAlert::where('policy_number', '7/100001')->exists());
        $this->assertTrue(PolicyRiskAlert::where('policy_number', '7/100002')->exists(), 'continua em risco');

        // Volta a entrar em atraso: novo aviso, só com ela.
        $this->sync([$this->export('overdue', [['100001', 'Cliente Atraso Ana', 70]])]);
        Notification::assertSentToTimes($this->ana, PolicyPaymentAtRiskNotification::class, 2);
        $last = Notification::sent($this->ana, PolicyPaymentAtRiskNotification::class)->last();
        $this->assertSame(['7/100001'], self::numbers($last, $this->ana));
    }

    public function test_the_real_notification_lands_in_the_bell_and_renders_the_email(): void
    {
        // Sem fake: o canal de base de dados escreve de facto, e o email (mailer
        // «array» em testes) renderiza o template com a lista.
        $this->sync($this->fullSync());

        $stored = $this->ana->fresh()->unreadNotifications;
        $this->assertCount(1, $stored);
        $this->assertSame('policy_payment_at_risk', $stored[0]->data['type']);
        $this->assertSame('2 apólices em risco de cancelamento', $stored[0]->data['title']);
        $this->assertSame(2, $stored[0]->data['data']['count']);

        $mail = (new PolicyPaymentAtRiskNotification($stored[0]->data['data']))->toMail($this->ana)->render();
        $this->assertStringContainsString('7/100002', (string) $mail);
        $this->assertStringContainsString('Cliente Atraso Ana', (string) $mail);
        $this->assertStringContainsString(route('reminders.at-risk'), (string) $mail);
    }

    public function test_a_failed_send_leaves_no_record_and_the_next_sync_retries(): void
    {
        // Sem fake: a fila da plataforma é sync, por isso uma falha no envio
        // sobe até ao notify() do serviço. Simula o servidor de email em baixo
        // só para a Ana.
        $down = true;
        Event::listen(NotificationSending::class, function (NotificationSending $e) use (&$down) {
            if ($down && $e->notifiable->is($this->ana)) {
                throw new \RuntimeException('servidor de email em baixo');
            }
        });

        $this->sync($this->fullSync());

        // Âncora: o Bruno foi avisado e ficou registado; a Ana não ficou.
        $this->assertCount(1, $this->bruno->fresh()->unreadNotifications);
        $this->assertTrue(PolicyRiskAlert::where('user_id', $this->bruno->id)->exists());
        $this->assertCount(0, $this->ana->fresh()->unreadNotifications);
        $this->assertFalse(PolicyRiskAlert::where('user_id', $this->ana->id)->exists(), 'envio falhado não deixa registo');

        $down = false;
        $this->sync($this->fullSync());

        $stored = $this->ana->fresh()->unreadNotifications;
        $this->assertCount(1, $stored, 'a sincronização seguinte volta a tentar');
        $this->assertSame(2, $stored[0]->data['data']['count']);
        $this->assertCount(1, $this->bruno->fresh()->unreadNotifications, 'o Bruno não é avisado duas vezes');
    }

    public function test_an_owner_change_while_at_risk_notifies_the_new_owner_and_drops_the_old_record(): void
    {
        Notification::fake();
        $this->sync($this->fullSync());
        Notification::assertSentToTimes($this->bruno, PolicyPaymentAtRiskNotification::class, 1);

        // A 100001 (em atraso) passa da Ana para o Bruno, continuando em risco.
        Policy::where('number', '07/100001')->update(['user_id' => $this->bruno->id]);
        $this->sync($this->fullSync());

        Notification::assertSentToTimes($this->bruno, PolicyPaymentAtRiskNotification::class, 2);
        $last = Notification::sent($this->bruno, PolicyPaymentAtRiskNotification::class)->last();
        $this->assertSame(['7/100001'], self::numbers($last, $this->bruno));
        Notification::assertSentToTimes($this->ana, PolicyPaymentAtRiskNotification::class, 1);
        $this->assertSame(
            [$this->bruno->id],
            PolicyRiskAlert::where('policy_number', '7/100001')->pluck('user_id')->all(),
            'o registo é do dono atual, não do antigo'
        );

        // Volta para a Ana ainda em risco: ela é a responsável outra vez e é avisada.
        Policy::where('number', '07/100001')->update(['user_id' => $this->ana->id]);
        $this->sync($this->fullSync());

        Notification::assertSentToTimes($this->ana, PolicyPaymentAtRiskNotification::class, 2);
        $last = Notification::sent($this->ana, PolicyPaymentAtRiskNotification::class)->last();
        $this->assertSame(['7/100001'], self::numbers($last, $this->ana));
    }

    /**
     * LF-100429 — uma apólice em nome de uma Designer 3D (externa, sem acesso
     * às apólices) não lhe manda os dados do cliente: conta como sem dono, sem
     * registo, e quem a receber na reatribuição é avisado.
     */
    public function test_a_designer_owner_is_not_notified_and_the_next_owner_is(): void
    {
        Notification::fake();
        $this->bruno->syncRoles([\App\Support\VisualDesignerAccess::ROLE]);

        $this->sync($this->fullSync());

        // Âncora: a Ana continua a ser avisada na mesma sincronização.
        Notification::assertSentToTimes($this->ana, PolicyPaymentAtRiskNotification::class, 1);
        Notification::assertNotSentTo($this->bruno, PolicyPaymentAtRiskNotification::class);
        $this->assertFalse(PolicyRiskAlert::where('policy_number', '7/100003')->exists());

        // A carteira passa para a Ana: a apólice em anulação chega-lhe.
        Policy::where('number', '07/100003')->update(['user_id' => $this->ana->id]);
        $this->sync($this->fullSync());

        Notification::assertSentToTimes($this->ana, PolicyPaymentAtRiskNotification::class, 2);
        $last = Notification::sent($this->ana, PolicyPaymentAtRiskNotification::class)->last();
        $this->assertSame(['7/100003'], self::numbers($last, $this->ana));
    }

    public function test_a_sync_that_overlaps_another_notifying_sync_does_not_notify_twice(): void
    {
        Notification::fake();

        // Outra sincronização está a meio dos avisos: tem o lock.
        $lock = Cache::lock('lf-100307:policy-risk-alerts', 900);
        $this->assertTrue($lock->get());

        $this->sync($this->fullSync());
        Notification::assertNothingSent();
        $this->assertSame(0, PolicyRiskAlert::count(), 'sem registo: fica para a próxima');

        $lock->release();
        $this->sync($this->fullSync());

        // Âncora: livre o lock, os mesmos dados avisam os dois consultores uma vez.
        Notification::assertSentToTimes($this->ana, PolicyPaymentAtRiskNotification::class, 1);
        Notification::assertSentToTimes($this->bruno, PolicyPaymentAtRiskNotification::class, 1);
        Notification::assertCount(2);
    }

    // ---------------------------------------------------------------------
    // LF-100329 — fora do pedido e em fila
    // ---------------------------------------------------------------------

    public function test_the_alert_is_a_queued_notification(): void
    {
        Notification::fake();

        $this->sync($this->fullSync());

        Notification::assertSentTo($this->ana, PolicyPaymentAtRiskNotification::class, function ($n) {
            $this->assertInstanceOf(ShouldQueue::class, $n, 'com um worker de fila, o email sai fora do pedido');

            return true;
        });
    }

    public function test_the_alerts_run_only_after_the_request_ends(): void
    {
        Notification::fake();
        $this->actingAs($this->ceo);

        // A porta do fecho de comissões e da página RVS, sem HTTP: a
        // sincronização acaba e ainda ninguém foi avisado.
        $result = app(RvsSnapshotSync::class)->fromUploadedFiles($this->fullSync(), RvsSnapshotSync::ORIGIN_COMMISSION, $this->ceo->id);
        $this->assertCount(4, $result['imported'], 'âncora: a sincronização correu');
        $this->assertSame(['deferred' => true], $result['risk_alerts']);
        Notification::assertNothingSent();

        // O pedido termina (o que o kernel faz depois de enviar a resposta).
        $this->app->terminate();

        Notification::assertSentToTimes($this->ana, PolicyPaymentAtRiskNotification::class, 1);
        Notification::assertSentToTimes($this->bruno, PolicyPaymentAtRiskNotification::class, 1);
    }

    public function test_the_sync_log_records_the_total_time_of_the_alerts(): void
    {
        Notification::fake();
        Log::spy();

        $this->sync($this->fullSync());

        Log::shouldHaveReceived('info')->withArgs(function ($message, $context = []) {
            return str_contains((string) $message, 'avisos de apólices em risco após a sincronização RVS')
                && $context['notified_users'] === 2
                && is_int($context['duration_ms'] ?? null)
                && $context['duration_ms'] >= 0
                && is_int($context['rvs_sync_id'] ?? null);
        })->once();
    }

    // ---------------------------------------------------------------------
    // LF-100330 — destinatários de Admin → Definições de Email
    // ---------------------------------------------------------------------

    public function test_extra_recipients_configured_in_admin_get_a_copy_by_email_only(): void
    {
        $this->setting->update([
            'recipient_type'     => 'mixed',
            'recipient_roles'    => ['CEO'],
            'recipient_emails'   => ['copia.cobrancas@invalid.example'],
            'user_related_field' => 'user_id',
        ]);
        Notification::fake();

        $this->sync($this->fullSync());

        // Âncora: o dono continua a receber sino E email.
        Notification::assertSentTo($this->ana, PolicyPaymentAtRiskNotification::class, function ($n, array $channels) {
            $this->assertEqualsCanonicalizing(['mail', 'database'], $channels);

            return true;
        });

        // O CEO (papel configurado): um email por consultor, sem sino.
        Notification::assertSentToTimes($this->ceo, PolicyPaymentAtRiskNotification::class, 2);
        Notification::assertSentTo($this->ceo, PolicyPaymentAtRiskNotification::class, function ($n, array $channels) {
            $this->assertSame(['mail'], $channels, 'a carteira do consultor não vai para o sino de outro');

            return true;
        });

        // O endereço configurado: também um por consultor.
        $onDemand = collect(Notification::sentNotifications()[AnonymousNotifiable::class] ?? [])
            ->flatMap(fn ($byClass) => collect($byClass[PolicyPaymentAtRiskNotification::class] ?? []))
            ->filter(fn ($sent) => ($sent['notifiable']->routes['mail'] ?? null) === 'copia.cobrancas@invalid.example');
        $this->assertCount(2, $onDemand, 'um email por consultor para o endereço do Admin');

        // A cópia diz de quem é a carteira; o email do dono não.
        $copy = Notification::sent($this->ceo, PolicyPaymentAtRiskNotification::class)
            ->first(fn ($n) => $n->toArray($this->ceo)['data']['owner_user_id'] === $this->ana->id);
        $this->assertStringContainsString('da carteira de Ana Consultora', (string) $copy->toMail($this->ceo)->render());
        $own = Notification::sent($this->ana, PolicyPaymentAtRiskNotification::class)->first();
        $this->assertStringNotContainsString('da carteira de', (string) $own->toMail($this->ana)->render());
    }

    public function test_with_roles_only_in_admin_the_owner_keeps_the_bell_but_not_the_email(): void
    {
        $this->setting->update([
            'recipient_type'     => 'roles',
            'recipient_roles'    => ['CEO'],
            'user_related_field' => null,
        ]);
        Notification::fake();

        $this->sync($this->fullSync());

        // Âncora: o CEO configurado recebe o email.
        Notification::assertSentToTimes($this->ceo, PolicyPaymentAtRiskNotification::class, 2);
        // O dono não está nos destinatários do email: fica só com o sino.
        Notification::assertSentTo($this->ana, PolicyPaymentAtRiskNotification::class, function ($n, array $channels) {
            $this->assertSame(['database'], $channels, 'o Admin não pôs o consultor nos destinatários');

            return true;
        });
    }

    // ---------------------------------------------------------------------
    // LF-100330 — o recibo anulado que sai do snapshot não se perde
    // ---------------------------------------------------------------------

    public function test_a_cancelled_receipt_that_leaves_the_snapshot_keeps_the_contact_reason(): void
    {
        Notification::fake();
        $anulada = Policy::where('number', '07/100002')->value('id');
        $emCobranca = Policy::where('number', '07/100004')->value('id');

        $this->assertFalse(ClientContactVisibility::for([$anulada], [])->hasReason($anulada, null), 'âncora: antes de sincronizar não há razão');

        $this->sync($this->fullSync());
        $this->assertTrue(ClientContactVisibility::for([$anulada], [])->hasReason($anulada, null), 'no snapshot: razão');

        // A Real Vida deixa de mostrar esse recibo anulado (o relatório só traz
        // o de outra apólice) e a apólice passa a ter um recibo em cobrança.
        $this->sync([
            $this->export('cancelled', [['999999', 'Cliente Sem Consultor', 0]]),
            $this->export('in_collection', [['100002', 'Cliente Anulado Ana', 0], ['100004', 'Cliente Em Cobrança Bruno', 0]]),
        ]);
        $this->assertFalse(
            DB::table('rvs_snapshot_receipts')->where('report', 'cancelled')->where('policy_id', $anulada)->exists(),
            'o recibo anulado já não está no snapshot'
        );

        $this->assertTrue(ClientContactVisibility::for([$anulada], [])->hasReason($anulada, null), 'o recibo anulado fica para sempre');
        $this->assertFalse(ClientContactVisibility::for([$emCobranca], [])->hasReason($emCobranca, null), 'em cobrança continua sem razão');
        $this->assertSame(0, DB::table('policy_payments')->count(), 'a sincronização não escreve na contabilidade das comissões');
    }

    public function test_the_migration_keeps_the_cancelled_receipts_already_in_the_snapshot(): void
    {
        $id = Policy::where('number', '07/100002')->value('id');
        DB::table('rvs_snapshot_receipts')->insert([
            'report' => 'cancelled', 'policy_number' => '7/100002', 'receipt_number' => 'R-ANTES',
            'policy_id' => $id, 'owner_user_id' => $this->ana->id, 'rvs_sync_id' => 41,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('rvs_snapshot_receipts')->insert([
            'report' => 'in_collection', 'policy_number' => '7/100004', 'receipt_number' => 'R-COB',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (require database_path('migrations/2026_09_24_100000_create_rvs_cancelled_receipts_table.php'))->up();

        $rows = DB::table('rvs_cancelled_receipts')->get();
        $this->assertCount(1, $rows, 'só o anulado');
        $this->assertSame('7/100002', $rows[0]->policy_number);
        $this->assertSame('R-ANTES', $rows[0]->receipt_number);
        $this->assertSame($id, (int) $rows[0]->policy_id);
    }

    // ---------------------------------------------------------------------
    // LF-100329 (revisão) — em Apache mod_php o browser não pode esperar
    // pelos avisos. Medido na imagem de dev: sem isto, 8 s de trabalho no
    // «terminating» eram 8 s de espera no cliente, directo e via Traefik.
    // ---------------------------------------------------------------------

    public function test_under_mod_php_the_sync_response_is_self_delimited_so_the_browser_is_freed(): void
    {
        Notification::fake();
        ReleaseClientEarly::$sapi = 'apache2handler';

        try {
            $response = $this->actingAs($this->ceo)
                ->post(route('rvs.sync.store'), ['files' => $this->fullSync()])
                ->assertOk()
                ->assertJson(['success' => true]);

            // Âncora: a resposta diz o seu tamanho exacto e fecha a ligação —
            // o cliente dá-a por completa no último byte, antes dos avisos.
            $this->assertSame((string) strlen($response->getContent()), $response->headers->get('Content-Length'));
            $this->assertSame('close', $response->headers->get('Connection'));
            // O kernel de testes já correu o «terminating»: os avisos saíram.
            Notification::assertSentToTimes($this->ana, PolicyPaymentAtRiskNotification::class, 1);

            // Um pedido que não agendou nada fica como estava.
            $other = $this->actingAs($this->ceo)->post(route('rvs.sync.store'), []);
            $this->assertNull($other->headers->get('Connection'), 'só o pedido que agendou trabalho é mexido');
        } finally {
            ReleaseClientEarly::$sapi = null;
        }
    }

    public function test_fpm_and_streamed_responses_are_left_alone(): void
    {
        $json = response()->json(['ok' => true]);
        ReleaseClientEarly::$sapi = 'apache2handler';
        try {
            $this->assertTrue(ReleaseClientEarly::prepare($json), 'âncora: em mod_php mexe');
            $this->assertSame('close', $json->headers->get('Connection'));

            ReleaseClientEarly::$sapi = 'fpm-fcgi';
            $fpm = response()->json(['ok' => true]);
            $this->assertFalse(ReleaseClientEarly::prepare($fpm), 'FPM já tem fastcgi_finish_request');
            $this->assertNull($fpm->headers->get('Connection'));

            ReleaseClientEarly::$sapi = 'apache2handler';
            $this->assertFalse(ReleaseClientEarly::prepare(new StreamedResponse(fn () => null)), 'um stream não tem tamanho');
        } finally {
            ReleaseClientEarly::$sapi = null;
        }
    }

    // ---------------------------------------------------------------------
    // LF-100330 (revisão)
    // ---------------------------------------------------------------------

    public function test_a_consultant_who_is_also_an_admin_recipient_gets_one_email_for_their_own_portfolio(): void
    {
        $this->setting->update([
            'recipient_type'     => 'mixed',
            'recipient_roles'    => ['Consultant'],
            'recipient_emails'   => [$this->ana->email],
            'user_related_field' => 'user_id',
        ]);
        Notification::fake();

        $this->sync($this->fullSync());

        $toAna = Notification::sent($this->ana, PolicyPaymentAtRiskNotification::class);
        $own = $toAna->filter(fn ($n) => $n->toArray($this->ana)['data']['owner_user_id'] === $this->ana->id);
        $ofBruno = $toAna->filter(fn ($n) => $n->toArray($this->ana)['data']['owner_user_id'] === $this->bruno->id);

        // Âncora: a Ana está na lista pelo papel e recebe a cópia da carteira do Bruno.
        $this->assertCount(1, $ofBruno, 'cópia da carteira do Bruno (papel Consultant)');
        $this->assertSame(['mail'], $ofBruno->first()->via($this->ana));
        // Da sua carteira: uma só notificação (sino + um email), apesar de estar
        // no papel, no endereço E como dona.
        $this->assertCount(1, $own, 'um só aviso da própria carteira');
        $this->assertEqualsCanonicalizing(['mail', 'database'], $own->first()->via($this->ana));
        $this->assertSame(0, collect(Notification::sentNotifications()[AnonymousNotifiable::class] ?? [])->count(), 'o endereço da Ana não gera um envio avulso');
    }

    public function test_the_same_cancelled_receipt_in_two_syncs_is_one_row(): void
    {
        Notification::fake();

        $this->sync($this->fullSync());
        $first = DB::table('rvs_cancelled_receipts')->get();
        $this->assertCount(1, $first, 'âncora: o recibo anulado ficou guardado');

        $this->sync($this->fullSync());
        $rows = DB::table('rvs_cancelled_receipts')->get();
        $this->assertCount(1, $rows, 'a segunda sync não duplica');
        $this->assertSame($first[0]->first_rvs_sync_id, $rows[0]->first_rvs_sync_id, 'a origem é a primeira sync');
        $this->assertGreaterThan((int) $first[0]->last_rvs_sync_id, (int) $rows[0]->last_rvs_sync_id, 'a última sync avança');

        // A migração a correr outra vez (deploy repetido) também não duplica.
        (require database_path('migrations/2026_09_24_100000_create_rvs_cancelled_receipts_table.php'))->up();
        $this->assertSame(1, DB::table('rvs_cancelled_receipts')->count());
    }

    public function test_a_copy_to_a_coordinator_carries_no_client_name(): void
    {
        Role::findOrCreate('NationalCoordinator', 'web');
        $coord = User::factory()->create(['name' => 'Coordenadora Nacional', 'email_verified_at' => now()]);
        $coord->assignRole('NationalCoordinator');
        $this->setting->update([
            'recipient_type'     => 'mixed',
            'recipient_roles'    => ['CEO', 'NationalCoordinator'],
            'user_related_field' => 'user_id',
        ]);
        Notification::fake();

        $this->sync($this->fullSync());

        $ofAna = fn (User $who) => Notification::sent($who, PolicyPaymentAtRiskNotification::class)
            ->first(fn ($n) => $n->toArray($who)['data']['owner_user_id'] === $this->ana->id);

        // Âncora: a cópia do CEO leva o nome do tomador.
        $this->assertStringContainsString('Cliente Atraso Ana', (string) $ofAna($this->ceo)->toMail($this->ceo)->render());

        $html = (string) $ofAna($coord)->toMail($coord)->render();
        $this->assertStringContainsString('100001', $html, 'âncora: a coordenadora recebe a apólice');
        $this->assertStringNotContainsString('Cliente Atraso Ana', $html, 'coordenadores nunca veem o cliente');
        $this->assertStringNotContainsString('Cliente Anulado Ana', $html);
    }
}

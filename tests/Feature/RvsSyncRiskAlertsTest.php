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

        foreach (['CEO', 'Consultant'] as $role) {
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
                route('proposal.review-policy', ['id' => $policyId], false),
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
}

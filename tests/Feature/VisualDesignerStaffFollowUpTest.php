<?php

namespace Tests\Feature;

use App\Http\Controllers\StaffController;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\RoleHistory;
use App\Models\Supervision;
use App\Models\User;
use App\Notifications\ClientBirthdayUpcomingNotification;
use App\Services\Reminders\BirthdayReminderService;
use App\Support\VisualDesignerAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100429 — seguimento do 3D Designer (#428, LF-1437). A primeira pessoa com
 * o papel é uma designer EXTERNA, não paga pela plataforma:
 *  1. o Registo interno não lhe exige (nem grava, no registo) os dados de
 *     pagamento e da estrutura comercial; os outros papéis mantêm as regras;
 *  2. ninguém passa a Designer 3D com apólices ativas em seu nome, e os
 *     emails de aniversários dos clientes não lhe chegam;
 *  3. o histórico de papéis desfaz a equipa de quem passa a Designer 3D, como
 *     o Registo interno.
 * (Os avisos de apólices em risco estão em RvsSyncRiskAlertsTest.)
 */
class VisualDesignerStaffFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }
        Mail::fake();
        Notification::fake();

        $this->ceo = $this->userWithRole('CEO');
    }

    private function userWithRole(string $role, array $attrs = []): User
    {
        $user = User::factory()->create($attrs + ['can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function roleId(string $name): string
    {
        return (string) Role::where('name', $name)->value('id');
    }

    private function policyFor(User $owner, ?string $cancelDate = null): Policy
    {
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        $type = InsuranceType::firstWhere('slug', 'vida-teste') ?? InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
        $status = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        return Policy::create([
            'number' => '07/'.random_int(100000, 999999),
            'start_date' => '2025-01-01',
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id,
            'policy_status_id' => $status->id,
            'user_id' => $owner->id,
            'cancel_date' => $cancelDate,
        ]);
    }

    /** O pedido completo da ficha (caminho do CEO), sem os dados pessoais. */
    private function minimalProfile(User $user, string $role, array $extra = []): array
    {
        return $extra + [
            'email' => $user->email,
            'role' => $this->roleId($role),
            'register_date' => now()->toDateString(),
        ];
    }

    // ── 1. RGPD: registo e ficha sem dados de pagamento ──────────────────────

    public function test_ceo_registers_a_designer_without_payroll_data_and_a_hand_made_post_stores_none(): void
    {
        // Só nome, email e cargo (sem data de nascimento, IBAN, NIF, telefone
        // nem data de entrada): regista, com a entrada de hoje.
        $this->actingAs($this->ceo)->post(route('staff.store'), [
            'name' => 'Designer Externa',
            'email' => 'designer-externa-3@invalid.example',
            'role' => $this->roleId(VisualDesignerAccess::ROLE),
        ])->assertSessionHasNoErrors();

        $designer = User::where('email', 'designer-externa-3@invalid.example')->firstOrFail();
        $this->assertSame([VisualDesignerAccess::ROLE], $designer->getRoleNames()->all());
        $this->assertSame(now()->toDateString(), RoleHistory::where('user_id', $designer->id)->firstOrFail()->start_date->format('Y-m-d'));
        $this->assertSame(now()->toDateString(), substr((string) $designer->register_date, 0, 10));

        // Um pedido feito à mão com os dados todos: fica a ficha, sem eles.
        $leader = $this->userWithRole('TeamDirector');
        $gc = $this->userWithRole('CreditTeamManager');
        $this->actingAs($this->ceo)->post(route('staff.store'), [
            'name' => 'Designer Com Tudo',
            'email' => 'designer-com-tudo-9@invalid.example',
            'role' => $this->roleId(VisualDesignerAccess::ROLE),
            'birth_date' => '1990-01-19',
            'iban' => 'PT50000201231234567890154',
            'taxpayer_number' => '123456789',
            'phone_number' => '912345679',
            'agent_code' => 'AG-DESIGN-9',
            'is_interno' => true,
            'supervisor' => (string) $leader->id,
            'default_credit_manager' => (string) $gc->id,
            'register_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $full = User::where('email', 'designer-com-tudo-9@invalid.example')->firstOrFail();
        // Âncora: o que se pode pedir fica (o telefone é opcional, não proibido).
        $this->assertSame('912345679', $full->phone_number);
        $this->assertSame([VisualDesignerAccess::ROLE], $full->getRoleNames()->all());
        $this->assertNull($full->birth_date);
        $this->assertNull($full->iban);
        $this->assertNull($full->taxpayer_number);
        $this->assertNull($full->agent_code);
        $this->assertFalse((bool) $full->is_interno);
        // LF-1393 (revisão #822, LOW-2) — nem «recebe salário» pelo is_interno do pedido.
        $this->assertFalse((bool) $full->fresh()->receives_salary);
        $this->assertNull($full->supervisor_id);
        $this->assertNull($full->default_credit_manager_id);
        $this->assertFalse(Supervision::where('user_id', $full->id)->exists(), 'fora da estrutura comercial: sem registo interno de supervisão');

        // Um código de agente repetido (escrito antes de mudar o cargo, agora
        // escondido) não trava o registo: não se valida o que não se grava.
        $this->userWithRole('Consultant', ['agent_code' => 'AG-REPETIDO-7']);
        $this->actingAs($this->ceo)->post(route('staff.store'), [
            'name' => 'Designer Codigo Repetido',
            'email' => 'designer-codigo-7@invalid.example',
            'role' => $this->roleId(VisualDesignerAccess::ROLE),
            'agent_code' => 'AG-REPETIDO-7',
        ])->assertSessionHasNoErrors();
        $this->assertNull(User::where('email', 'designer-codigo-7@invalid.example')->value('agent_code'));
    }

    public function test_the_other_roles_keep_the_payroll_fields_required_on_register_and_edit(): void
    {
        $this->actingAs($this->ceo)->post(route('staff.store'), [
            'name' => 'Consultora Sem Dados',
            'email' => 'consultora-sem-dados-4@invalid.example',
            'role' => $this->roleId('Consultant'),
        ])->assertSessionHasErrors(['birth_date', 'iban', 'taxpayer_number', 'phone_number', 'register_date']);
        $this->assertFalse(User::where('email', 'consultora-sem-dados-4@invalid.example')->exists());

        $consultant = $this->userWithRole('Consultant');
        $this->actingAs($this->ceo)
            ->patch(route('staff.update', $consultant->id), $this->minimalProfile($consultant, 'Consultant'))
            ->assertSessionHasErrors(['birth_date', 'iban', 'taxpayer_number', 'phone_number']);

        // A mesma ficha, para uma Designer 3D, grava.
        $designer = $this->userWithRole(VisualDesignerAccess::ROLE, ['phone_number' => '910000001']);
        $this->actingAs($this->ceo)
            ->patch(route('staff.update', $designer->id), $this->minimalProfile($designer, VisualDesignerAccess::ROLE, ['morada' => 'Rua da Designer 7']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Rua da Designer 7', $designer->fresh()->morada);
    }

    // ── 2. Carteira: recusa com apólices ativas ──────────────────────────────

    public function test_a_consultant_with_active_policies_cannot_become_a_designer_on_any_path(): void
    {
        $owner = $this->userWithRole('Consultant', ['phone_number' => '910000002']);
        $this->policyFor($owner);
        $this->policyFor($owner, '2026-01-31'); // anulada: não conta

        // Ficha completa: recusado, e nada da ficha é gravado.
        $this->actingAs($this->ceo)
            ->patch(route('staff.update', $owner->id), $this->minimalProfile($owner, VisualDesignerAccess::ROLE, ['phone_number' => '919999999']))
            ->assertSessionHasErrors(['role_change' => 'Não é possível passar a Designer 3D: tem 1 apólice ativa em seu nome. Reatribua a carteira a outro consultor primeiro.']);
        $this->assertSame(['Consultant'], $owner->fresh()->getRoleNames()->all());
        $this->assertSame('910000002', $owner->fresh()->phone_number);

        // Popup de confirmação do supervisor.
        $this->actingAs($this->ceo)->patch(route('staff.update', $owner->id), [
            'role' => $this->roleId(VisualDesignerAccess::ROLE),
            'supervisor' => '',
            'supervisor_confirmation' => true,
        ])->assertSessionHasErrors('role_change');
        $this->assertSame(['Consultant'], $owner->fresh()->getRoleNames()->all());

        // Histórico de papéis: recusado ANTES de escrever. role_history é MyISAM
        // em dev/prod (ignora o ROLLBACK), por isso conta-se o que chega à BD,
        // não só o estado final (que a transação dos testes InnoDB repõe).
        $historyWrites = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$historyWrites) {
            if (preg_match('/^\s*(insert|update|delete)\b.*`role_history`/is', $query->sql)) {
                $historyWrites[] = $query->sql;
            }
        });
        $open = RoleHistory::create(['user_id' => $owner->id, 'role_name' => 'Consultant', 'start_date' => now()->subYear()->toDateString(), 'end_date' => null, 'changed_by_user_id' => $this->ceo->id]);
        $rows = RoleHistory::where('user_id', $owner->id)->count();
        $this->actingAs($this->ceo)->post(route('staff.role-history.store', $owner->id), [
            'role_name' => VisualDesignerAccess::ROLE,
            'start_date' => now()->toDateString(),
        ])->assertSessionHasErrors('role_change');
        $this->assertSame(['Consultant'], $owner->fresh()->getRoleNames()->all());
        $this->assertSame($rows, RoleHistory::where('user_id', $owner->id)->count());
        $this->assertNull($open->fresh()->end_date, 'a linha aberta não foi fechada');

        // Editar a linha aberta para Designer 3D: recusado, e a linha fica como estava.
        $this->actingAs($this->ceo)->put(route('staff.role-history.update', ['id' => $owner->id, 'historyId' => $open->id]), [
            'role_name' => VisualDesignerAccess::ROLE,
            'start_date' => now()->subYear()->toDateString(),
        ])->assertSessionHasErrors('role_change');
        $this->assertSame(['Consultant'], $owner->fresh()->getRoleNames()->all());
        $this->assertSame('Consultant', $open->fresh()->role_name);
        // Âncora do escutador: a criação da linha aberta foi vista; depois
        // dela, as duas recusas não escreveram nada.
        $this->assertCount(1, $historyWrites, implode("\n", $historyWrites));
        $this->assertMatchesRegularExpression('/^\s*insert/i', $historyWrites[0]);
    }

    public function test_once_the_policies_are_cancelled_or_reassigned_the_change_goes_through(): void
    {
        $owner = $this->userWithRole('Consultant');
        $policy = $this->policyFor($owner);

        $other = $this->userWithRole('Consultant');
        $policy->update(['user_id' => $other->id]);
        $this->policyFor($owner, '2026-01-31');

        $this->actingAs($this->ceo)
            ->patch(route('staff.update', $owner->id), $this->minimalProfile($owner, VisualDesignerAccess::ROLE))
            ->assertSessionHasNoErrors();
        $this->assertSame([VisualDesignerAccess::ROLE], $owner->fresh()->getRoleNames()->all());

        // Quem já é Designer 3D grava a ficha mesmo que uma apólice lhe chegue
        // por outro caminho (a verificação é da MUDANÇA de papel).
        $this->policyFor($owner);
        $this->actingAs($this->ceo)
            ->patch(route('staff.update', $owner->id), $this->minimalProfile($owner->fresh(), VisualDesignerAccess::ROLE, ['morada' => 'Rua Nova 3']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Rua Nova 3', $owner->fresh()->morada);
    }

    // ── 2. Emails: aniversários dos clientes ─────────────────────────────────

    public function test_birthday_reminders_skip_a_policy_owned_by_a_designer(): void
    {
        $type = EmailNotificationType::firstOrCreate(
            ['key' => 'client_birthday_upcoming'],
            ['name' => 'Aniversário de cliente', 'category' => 'reminders', 'is_active' => true],
        );
        $type->update(['is_active' => true]);
        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            ['is_enabled' => true, 'recipient_type' => 'user_related', 'recipient_roles' => [], 'recipient_emails' => [], 'user_related_field' => 'user_id'],
        );

        $consultant = $this->userWithRole('Consultant');
        $designer = $this->userWithRole(VisualDesignerAccess::ROLE);

        $service = Mockery::mock(BirthdayReminderService::class)->makePartial();
        $service->shouldReceive('clients')->andReturn(collect([
            ['owner_user_id' => $consultant->id, 'owner_name' => $consultant->name, 'nif' => '111111111', 'client_key' => '111111111', 'name' => 'Cliente da Consultora', 'birth_date' => '1980-03-12', 'policies' => [1]],
            ['owner_user_id' => $designer->id, 'owner_name' => $designer->name, 'nif' => '222222222', 'client_key' => '222222222', 'name' => 'Cliente da Designer', 'birth_date' => '1981-03-12', 'policies' => [2]],
        ]));
        $this->app->instance(BirthdayReminderService::class, $service);

        $this->artisan('reminders:send-birthdays', ['--date' => '2026-03-12'])->assertSuccessful();

        // Âncora: a consultora recebe o aniversário do seu cliente.
        Notification::assertSentTo($consultant, ClientBirthdayUpcomingNotification::class);
        Notification::assertNotSentTo($designer, ClientBirthdayUpcomingNotification::class);
    }

    // ── 2. Emails: destinatários das Definições de Email ─────────────────────

    public function test_email_recipients_never_include_a_designer_for_a_business_record_only_for_herself(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $designer = $this->userWithRole(VisualDesignerAccess::ROLE);
        $setting = (new EmailNotificationSetting())->forceFill([
            'is_enabled' => true,
            'recipient_type' => 'mixed',
            'recipient_roles' => [VisualDesignerAccess::ROLE],
            'recipient_emails' => [],
            'user_related_field' => 'user_id',
        ]);
        $recipientIds = fn ($model) => collect(\App\Services\EmailNotificationService::getRecipients($setting, $model))
            ->map(fn ($r) => $r instanceof User ? $r->id : $r)->all();

        // Âncora: a apólice de uma consultora chega-lhe (e o papel por role cai).
        $this->assertSame([$consultant->id], $recipientIds((new Policy())->forceFill(['user_id' => $consultant->id])));
        // Uma apólice ainda em nome da designer, ou o papel escolhido por um
        // admin: nada.
        $this->assertSame([], $recipientIds((new Policy())->forceFill(['user_id' => $designer->id])));
        // Um email sobre ela própria (mudança de cargo, registo): chega.
        $setting->user_related_field = 'id';
        $setting->recipient_roles = [];
        $this->assertSame([$designer->id], $recipientIds($designer));
        // Sobre OUTRA pessoa, com o papel escolhido por um admin: não chega.
        $setting->recipient_roles = [VisualDesignerAccess::ROLE];
        $this->assertSame([$consultant->id], $recipientIds($consultant));
    }

    // ── 3. Histórico de papéis desfaz a equipa, como o Registo interno ───────

    public function test_the_role_history_path_dissolves_the_team_of_a_leader_moved_to_designer(): void
    {
        $leader = $this->userWithRole('TeamDirector');
        $member = $this->userWithRole('Consultant', ['supervisor_id' => $leader->id]);
        $supervision = Supervision::create(['user_id' => $member->id, 'supervisor_id' => $leader->id, 'start_date' => now()->subYear(), 'end_date' => null]);
        RoleHistory::create(['user_id' => $leader->id, 'role_name' => 'TeamDirector', 'start_date' => now()->subYear()->toDateString(), 'end_date' => null, 'changed_by_user_id' => $this->ceo->id]);

        $this->actingAs($this->ceo)->post(route('staff.role-history.store', $leader->id), [
            'role_name' => VisualDesignerAccess::ROLE,
            'start_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        // Âncora: o papel mudou pelo histórico.
        $this->assertSame([VisualDesignerAccess::ROLE], $leader->fresh()->getRoleNames()->all());
        $this->assertNull($member->fresh()->supervisor_id);
        $this->assertNotNull($supervision->fresh()->end_date);
    }

    public function test_editing_the_open_history_row_into_designer_also_dissolves_the_team(): void
    {
        $leader = $this->userWithRole('JuniorDistrictDirector');
        $member = $this->userWithRole('Consultant', ['supervisor_id' => $leader->id]);
        $start = now()->subYear()->toDateString();
        $open = RoleHistory::create(['user_id' => $leader->id, 'role_name' => 'JuniorDistrictDirector', 'start_date' => $start, 'end_date' => null, 'changed_by_user_id' => $this->ceo->id]);

        $this->actingAs($this->ceo)->put(route('staff.role-history.update', ['id' => $leader->id, 'historyId' => $open->id]), [
            'role_name' => VisualDesignerAccess::ROLE,
            'start_date' => $start,
        ])->assertSessionHasNoErrors();

        $this->assertSame([VisualDesignerAccess::ROLE], $leader->fresh()->getRoleNames()->all());
        $this->assertNull($member->fresh()->supervisor_id);
    }
}

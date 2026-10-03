<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\FundingBankSelectedNotification;
use App\Notifications\FundingDocumentsSubmittedNotification;
use App\Notifications\FundingRgpdSignedNotification;
use App\Notifications\FundingStageChangedNotification;
use App\Services\EmailNotificationService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100473 — a Gestora de Crédito atribuída ao processo (credit_manager_id)
 * recebe os quatro avisos internos do processo, além de quem já os recebia.
 * Usa as definições reais do seeder (é o que uma instalação nova tem).
 */
class CreditManagerAssignedRecipientTest extends TestCase
{
    use RefreshDatabase;

    private const TYPES = [
        'funding_documents_submitted' => FundingDocumentsSubmittedNotification::class,
        'funding_rgpd_signed'         => FundingRgpdSignedNotification::class,
        'funding_bank_selected'       => FundingBankSelectedNotification::class,
        'funding_stage_changed'       => FundingStageChangedNotification::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'CreditManager', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(EmailNotificationTypesSeeder::class);
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->assignRole($role);

        return $u;
    }

    private function proposal(User $creator, ?User $gestora): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'credit_manager_id'  => $gestora?->id,
            'stage'              => 'RGPD enviado',
            'priority'           => 'media',
        ]);
    }

    private function setting(string $key): EmailNotificationSetting
    {
        return EmailNotificationType::where('key', $key)->firstOrFail()->setting;
    }

    private function sentCount(User $user, string $class): int
    {
        return Notification::sent($user, $class)->count();
    }

    public function test_seeder_turns_the_flag_on_for_the_four_types_only(): void
    {
        foreach (array_keys(self::TYPES) as $key) {
            $this->assertTrue($this->setting($key)->include_credit_manager, $key);
        }
        $this->assertFalse($this->setting('funding_cancelled')->include_credit_manager);
    }

    public function test_assigned_gestora_receives_each_of_the_four_exactly_once(): void
    {
        $gestora = $this->user('Consultant'); // sem papel CreditManager/CEO
        $creator = $this->user('Consultant');
        $proposal = $this->proposal($creator, $gestora);

        foreach (self::TYPES as $key => $class) {
            Notification::fake();
            EmailNotificationService::send($key, ['proposal_id' => $proposal->id], $proposal);
            $this->assertSame(1, $this->sentCount($gestora, $class), $key);
            $this->assertSame(1, $this->sentCount($creator, $class), "{$key}: criador mantém-se");
        }
    }

    public function test_gestora_who_is_also_credit_manager_role_receives_once(): void
    {
        $gestora = $this->user('CreditManager');
        $proposal = $this->proposal($this->user('Consultant'), $gestora);

        foreach (self::TYPES as $key => $class) {
            Notification::fake();
            EmailNotificationService::send($key, ['proposal_id' => $proposal->id], $proposal);
            $this->assertSame(1, $this->sentCount($gestora, $class), $key);
        }
    }

    public function test_no_gestora_assigned_changes_nothing(): void
    {
        $creator = $this->user('Consultant');
        $cm = $this->user('CreditManager');
        $proposal = $this->proposal($creator, null);

        foreach (self::TYPES as $key => $class) {
            Notification::fake();
            $ok = EmailNotificationService::send($key, ['proposal_id' => $proposal->id], $proposal);
            $this->assertTrue($ok, $key);
            $this->assertSame(1, $this->sentCount($creator, $class), $key);
            $this->assertSame(1, $this->sentCount($cm, $class), $key);
        }
    }

    public function test_flag_off_leaves_the_gestora_out(): void
    {
        $gestora = $this->user('Consultant');
        $proposal = $this->proposal($this->user('Consultant'), $gestora);

        foreach (self::TYPES as $key => $class) {
            $s = $this->setting($key);
            $s->include_credit_manager = false;
            $s->save();

            Notification::fake();
            EmailNotificationService::send($key, ['proposal_id' => $proposal->id], $proposal);
            $this->assertSame(0, $this->sentCount($gestora, $class), $key);
        }
    }

    public function test_author_exclusion_applies_to_the_gestora(): void
    {
        $gestora = $this->user('Consultant');
        $proposal = $this->proposal($this->user('Consultant'), $gestora);

        Notification::fake();
        EmailNotificationService::send('funding_stage_changed', ['proposal_id' => $proposal->id], $proposal, null, $gestora->id);
        $this->assertSame(0, $this->sentCount($gestora, FundingStageChangedNotification::class));
    }

    public function test_flag_never_adds_the_gestora_to_a_client_facing_form_email_setting(): void
    {
        $gestora = $this->user('Consultant');
        $proposal = $this->proposal($this->user('Consultant'), $gestora);

        $s = $this->setting('funding_stage_changed');
        $s->recipient_type = 'user_related';
        $s->user_related_field = 'form_email';
        $s->save();

        $recipients = EmailNotificationService::getRecipients($s->fresh(), $proposal, 'cliente@example.com');
        $this->assertSame(['cliente@example.com'], $recipients);
    }

    // --- Revisão A (PR #526) -------------------------------------------------

    public function test_the_actor_who_moves_her_own_process_does_not_get_the_stage_changed_email(): void
    {
        foreach (['Consultant', 'CreditTeamManager'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        Notification::fake();

        $gestora = $this->user('CreditTeamManager');
        $owner = User::factory()->create(['is_interno' => true, 'supervisor_id' => $gestora->id]);
        $owner->assignRole('Consultant');
        $proposal = $this->proposal($owner, $gestora);
        $proposal->forceFill(['stage' => 'Banco Selecionado'])->save();
        $details = \App\Models\FundingProposal::create(['proposal_id' => $proposal->id, 'requested_capital' => 100000]);
        $holder = (new \App\Models\AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Cliente Teste', 'email' => 'cliente.lf100473@example.invalid',
            'phone_number' => '910000000', 'first_holder' => true,
        ]);
        $holder->save();
        (new \App\Models\ProposalRgpdConsent())->forceFill([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'client_email' => 'cliente.lf100473@example.invalid', 'client_name' => 'Cliente Teste',
            'token' => \Illuminate\Support\Str::random(48), 'sent_at' => now()->subDays(2), 'signed_at' => now()->subDay(),
        ])->save();

        $this->actingAs($gestora)
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertSuccessful();
        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
        $this->assertSame(0, $this->sentCount($gestora, FundingStageChangedNotification::class), 'a gestora recebeu o aviso da sua própria ação');
        $this->assertSame(1, $this->sentCount($owner, FundingStageChangedNotification::class), 'o criador deixou de receber');

        // Outro utilizador move o mesmo processo: a gestora é avisada uma vez.
        Notification::fake();
        $ceo = $this->user('CEO');
        $this->actingAs($ceo)
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação de Bancos Enviada'])
            ->assertSuccessful();
        $this->assertSame(1, $this->sentCount($gestora, FundingStageChangedNotification::class));
    }

    public function test_the_flag_is_saved_and_read_back_through_the_single_and_bulk_endpoints(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $admin = $this->user('CEO');
        $type = EmailNotificationType::where('key', 'funding_cancelled')->firstOrFail();
        $base = ['is_enabled' => true, 'recipient_type' => 'roles', 'recipient_roles' => ['CEO']];

        $this->actingAs($admin)->put(route('admin.email-settings.update', $type->id), $base + ['include_credit_manager' => true])
            ->assertSessionHasNoErrors();
        $this->assertTrue($type->setting()->first()->include_credit_manager);

        $this->actingAs($admin)->put(route('admin.email-settings.update', $type->id), $base)
            ->assertSessionHasNoErrors();
        $this->assertFalse($type->setting()->first()->include_credit_manager);

        $this->actingAs($admin)->post(route('admin.email-settings.bulk-update'), [
            'settings' => [$base + ['id' => $type->id, 'include_credit_manager' => true]],
        ])->assertSessionHasNoErrors();
        $this->assertTrue($type->setting()->first()->include_credit_manager);

        $this->actingAs($admin)->post(route('admin.email-settings.bulk-update'), [
            'settings' => [$base + ['id' => $type->id]],
        ])->assertSessionHasNoErrors();
        $this->assertFalse($type->setting()->first()->include_credit_manager);

    }

    public function test_the_migration_turns_the_flag_on_exactly_for_the_four_keys_and_is_idempotent(): void
    {
        EmailNotificationSetting::query()->update(['include_credit_manager' => false]);

        $migration = require base_path('database/migrations/2026_10_03_120000_add_include_credit_manager_to_email_notification_settings.php');
        $migration->up();
        $migration->up();

        $on = EmailNotificationSetting::with('notificationType')->where('include_credit_manager', true)->get()
            ->map(fn ($s) => $s->notificationType->key)->sort()->values()->all();
        $this->assertSame(collect(array_keys(self::TYPES))->sort()->values()->all(), $on);
    }

    public function test_resend_and_return_does_not_email_the_gestora_about_her_own_action(): void
    {
        foreach (['Consultant', 'CreditTeamManager'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        $this->seed(\Database\Seeders\FundingRequiredDocumentsSeeder::class);

        $gestora = $this->user('CreditTeamManager');
        $owner = User::factory()->create(['is_interno' => true, 'supervisor_id' => $gestora->id]);
        $owner->assignRole('Consultant');
        $proposal = $this->proposal($owner, $gestora);
        $proposal->forceFill(['stage' => 'Banco Selecionado'])->save();
        $details = \App\Models\FundingProposal::create(['proposal_id' => $proposal->id, 'requested_capital' => 100000]);
        $holder = (new \App\Models\AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Cliente Teste', 'email' => 'cliente.lf100473@example.invalid',
            'phone_number' => '910000000', 'first_holder' => true,
        ]);
        $holder->save();
        (new \App\Models\ProposalRgpdConsent())->forceFill([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'client_email' => 'cliente.lf100473@example.invalid', 'client_name' => 'Cliente Teste',
            'token' => \Illuminate\Support\Str::random(48), 'sent_at' => now()->subDays(2), 'signed_at' => now()->subDay(),
        ])->save();

        Notification::fake();
        $this->actingAs($gestora)
            ->post(route('process.docs-request.resend', ['proposalId' => $proposal->id]), ['return_to_docs_requested' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
        $this->assertSame(0, $this->sentCount($gestora, FundingStageChangedNotification::class));
        $this->assertSame(1, $this->sentCount($owner, FundingStageChangedNotification::class));
    }
}

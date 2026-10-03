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
}

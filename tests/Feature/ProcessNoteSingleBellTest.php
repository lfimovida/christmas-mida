<?php

namespace Tests\Feature;

use App\Mail\ProcessNoteAlertMail;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\ProcessNoteAddedNotification;
use App\Notifications\ProcessNoteSiteAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100453 — uma nota enviada por «cliente + consultor» (Email + Site) dava ao
 * consultor dois sinos idênticos (cópia gerida + LF-332) e, quando o autor era
 * o próprio consultor responsável, um email directo a si mesmo.
 * Decisão do André (03/10): A (um sino por nota e utilizador) + D (o autor não
 * recebe o email directo). Os dois emails do consultor ficam (B/C por decidir).
 */
class ProcessNoteSingleBellTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        foreach (['CEO', 'CreditManager', 'Consultant', 'SuperAdmin'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->assignRole($role);
        return $u;
    }

    private function proposal(User $creator, ?User $assignee = null): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }
        $p = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $creator->id,
            'assigned_id' => $assignee?->id,
            'stage' => 'Novo',
            'priority' => 'media',
        ]);
        $f = new FundingProposal();
        $f->forceFill(['proposal_id' => $p->id, 'requested_capital' => 100000])->save();
        $h = new AccountHolder();
        $h->forceFill([
            'name' => 'Cliente Teste', 'birth_date' => '1980-01-01', 'email' => 'cliente@exemplo.pt',
            'phone_number' => '910000000', 'funding_proposal_id' => $f->id, 'first_holder' => true,
        ])->save();
        return $p;
    }

    private function note(User $author, Proposal $p, string $to = 'cliente,consultor'): void
    {
        $this->actingAs($author)->post("/processos/{$p->id}/notes", [
            'note' => 'Nota de teste.',
            'assigned_to' => $to,
            'delivery_channels' => ['email', 'site'],
        ])->assertSuccessful();
    }

    private function bells(User $u): int
    {
        return Notification::sent($u, ProcessNoteAddedNotification::class)->count()
            + Notification::sent($u, ProcessNoteSiteAlertNotification::class)->count();
    }

    private function directTo(string $email): int
    {
        return Mail::sent(ProcessNoteAlertMail::class, fn ($m) => $m->hasTo($email))->count();
    }

    public function test_consultor_gets_one_bell_but_both_emails_and_others_unchanged(): void
    {
        Mail::fake();
        Notification::fake();
        $gc = $this->user('CreditManager');
        $consultor = $this->user('Consultant');
        $cm = $this->user('CreditManager');
        $ceo = $this->user('CEO');
        $p = $this->proposal($consultor, $consultor);

        $this->note($gc, $p);

        $this->assertSame(1, $this->bells($consultor), 'consultor: um só sino');
        $this->assertSame(1, Notification::sent($consultor, ProcessNoteAddedNotification::class)->count());
        $this->assertSame(0, Notification::sent($consultor, ProcessNoteSiteAlertNotification::class)->count());
        // os dois emails ficam: cópia gerida (mesma notificação, canal mail) + directo
        $this->assertSame(1, $this->directTo($consultor->email));
        $this->assertSame(1, $this->directTo('cliente@exemplo.pt'));

        foreach ([$cm, $ceo] as $u) {
            $this->assertSame(1, Notification::sent($u, ProcessNoteAddedNotification::class)->count());
            $this->assertSame(1, $this->bells($u));
            $this->assertSame(0, $this->directTo($u->email));
        }
        $this->assertSame(0, $this->bells($gc), 'o autor não recebe sino');
    }

    public function test_user_without_managed_bell_still_gets_the_lf332_bell(): void
    {
        Mail::fake();
        Notification::fake();
        $gc = $this->user('CreditManager');
        $creator = $this->user('Consultant');
        $assignee = $this->user('Consultant'); // responsável, mas não é o criador
        $p = $this->proposal($creator, $assignee);

        $this->note($gc, $p, 'consultor');

        $this->assertSame(1, Notification::sent($assignee, ProcessNoteSiteAlertNotification::class)->count());
        $this->assertSame(0, Notification::sent($assignee, ProcessNoteAddedNotification::class)->count());
        $this->assertSame(1, $this->bells($assignee));
    }

    public function test_author_who_is_also_the_consultor_gets_no_direct_email(): void
    {
        Mail::fake();
        Notification::fake();
        $author = $this->user('CreditManager');
        $p = $this->proposal($author, $author);

        $this->note($author, $p, 'consultor');

        $this->assertSame(0, $this->directTo($author->email));
        $this->assertSame(0, $this->bells($author));
    }
}

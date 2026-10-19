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
use Illuminate\Notifications\DatabaseNotification;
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
        return $this->bellsOf($u, ProcessNoteAddedNotification::class)
            + $this->bellsOf($u, ProcessNoteSiteAlertNotification::class);
    }

    private function bellsOf(User $u, string $type): int
    {
        return DatabaseNotification::where('notifiable_id', $u->id)->where('type', $type)->count();
    }

    private function directTo(string $email): int
    {
        return Mail::sent(ProcessNoteAlertMail::class, fn ($m) => $m->hasTo($email))->count();
    }

    public function test_consultor_gets_one_bell_but_both_emails_and_others_unchanged(): void
    {
        Mail::fake();
        $gc = $this->user('CreditManager');
        $consultor = $this->user('Consultant');
        $cm = $this->user('CreditManager');
        $ceo = $this->user('CEO');
        $p = $this->proposal($consultor, $consultor);

        $this->note($gc, $p);

        $this->assertSame(1, $this->bells($consultor), 'consultor: um só sino');
        $this->assertSame(1, $this->bellsOf($consultor, ProcessNoteAddedNotification::class));
        $this->assertSame(0, $this->bellsOf($consultor, ProcessNoteSiteAlertNotification::class));
        // os dois emails ficam: cópia gerida (mesma notificação, canal mail) + directo
        $this->assertSame(1, $this->directTo($consultor->email));
        $this->assertSame(1, $this->directTo('cliente@exemplo.pt'));

        foreach ([$cm, $ceo] as $u) {
            $this->assertSame(1, $this->bellsOf($u, ProcessNoteAddedNotification::class));
            $this->assertSame(1, $this->bells($u));
            $this->assertSame(0, $this->directTo($u->email));
        }
        $this->assertSame(0, $this->bells($gc), 'o autor não recebe sino');
    }

    /**
     * LF-100516 — o sino (e o email gerido) da nota levam o número do processo e
     * o autor, nunca o nome do cliente: ficava na lista de notificações mesmo
     * depois de o processo ser eliminado.
     */
    public function test_note_bell_and_managed_email_carry_no_client_name(): void
    {
        Mail::fake();
        $gc = $this->user('CreditManager');
        $consultor = $this->user('Consultant');
        $ceo = $this->user('CEO');
        $p = $this->proposal($consultor, $this->user('Consultant'));

        $this->note($gc, $p, 'consultor');

        $rows = DatabaseNotification::whereIn('notifiable_id', [$consultor->id, $ceo->id, $p->assigned_id])
            ->whereIn('type', [ProcessNoteAddedNotification::class, ProcessNoteSiteAlertNotification::class])
            ->get();
        $this->assertGreaterThanOrEqual(2, $rows->count(), 'fixture: há sinos da nota');
        foreach ($rows as $row) {
            $this->assertSame($p->id, (int) $row->data['data']['proposal_id']);
            $this->assertArrayNotHasKey('client_name', $row->data['data']);
            $this->assertStringNotContainsString('Cliente Teste', json_encode($row->data, JSON_UNESCAPED_UNICODE));
        }

        // As linhas antigas ainda trazem client_name: o email também não o mostra.
        $html = (new ProcessNoteAddedNotification(
            ['proposal_id' => $p->id, 'proposal_number' => 'LFS.10.001', 'client_name' => 'Cliente Teste', 'author_name' => 'Autora', 'note' => 'x'],
            $p,
        ))->toMail($ceo)->render();
        $this->assertStringContainsString('LFS.10.001', (string) $html);
        $this->assertStringNotContainsString('Cliente Teste', (string) $html);
    }

    public function test_user_without_managed_bell_still_gets_the_lf332_bell(): void
    {
        Mail::fake();
        $gc = $this->user('CreditManager');
        $creator = $this->user('Consultant');
        $assignee = $this->user('Consultant'); // responsável, mas não é o criador
        $p = $this->proposal($creator, $assignee);

        $this->note($gc, $p, 'consultor');

        $this->assertSame(1, $this->bellsOf($assignee, ProcessNoteSiteAlertNotification::class));
        $this->assertSame(0, $this->bellsOf($assignee, ProcessNoteAddedNotification::class));
        $this->assertSame(1, $this->bells($assignee));
    }

    public function test_author_who_is_also_the_consultor_gets_no_direct_email(): void
    {
        Mail::fake();
        $author = $this->user('CreditManager');
        $p = $this->proposal($author, $author);

        $this->note($author, $p, 'consultor');

        $this->assertSame(0, $this->directTo($author->email));
        $this->assertSame(0, $this->bells($author));
    }

    public function test_failed_managed_email_still_leaves_exactly_one_bell(): void
    {
        // LF-100506: o canal database corre antes do mail, por isso o sino
        // gerido fica gravado mesmo com o email a rebentar — e o LF-332 não
        // duplica (exactamente 1 sino). Antes era ao contrário: sem sino
        // gerido, o LF-332 cobria o buraco.
        Mail::extend('boom', fn () => new class extends \Symfony\Component\Mailer\Transport\AbstractTransport {
            protected function doSend(\Symfony\Component\Mailer\SentMessage $message): void
            {
                throw new \Symfony\Component\Mailer\Exception\TransportException('relay down');
            }
            public function __toString(): string
            {
                return 'boom';
            }
        });
        config(['mail.mailers.boom' => ['transport' => 'boom'], 'mail.default' => 'boom']);

        $gc = $this->user('CreditManager');
        $consultor = $this->user('Consultant');
        $p = $this->proposal($consultor, $consultor);

        $this->note($gc, $p, 'consultor');

        $this->assertSame(1, $this->bellsOf($consultor, ProcessNoteAddedNotification::class));
        $this->assertSame(0, $this->bellsOf($consultor, ProcessNoteSiteAlertNotification::class));
        $this->assertSame(1, $this->bells($consultor));
    }

    public function test_rgpd_withdrawn_process_keeps_the_lf332_bell_as_on_main(): void
    {
        Mail::fake();
        $gc = $this->user('CreditManager');
        $consultor = $this->user('Consultant');
        $p = $this->proposal($consultor, $consultor);
        $p->forceFill(['stage' => 'Recusado RGPD'])->save();

        $this->note($gc, $p, 'consultor');

        $this->assertSame(0, $this->bellsOf($consultor, ProcessNoteAddedNotification::class));
        $this->assertSame(1, $this->bells($consultor));
    }

    public function test_disabled_managed_type_keeps_the_lf332_bell(): void
    {
        Mail::fake();
        \App\Models\EmailNotificationType::where('key', 'process_note_added')->first()
            ->setting->forceFill(['is_enabled' => false])->save();
        $gc = $this->user('CreditManager');
        $consultor = $this->user('Consultant');
        $p = $this->proposal($consultor, $consultor);

        $this->note($gc, $p, 'consultor');

        $this->assertSame(0, $this->bellsOf($consultor, ProcessNoteAddedNotification::class));
        $this->assertSame(1, $this->bellsOf($consultor, ProcessNoteSiteAlertNotification::class));
    }

    public function test_second_note_in_the_same_second_is_not_covered_by_the_first_notes_bell(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-10-03 12:00:00'));
        $gc = $this->user('CreditManager');
        $consultor = $this->user('Consultant');
        $p = $this->proposal($consultor, $consultor);

        $this->note($gc, $p, 'consultor'); // 1.ª nota: sino gerido gravado
        $this->assertSame(1, $this->bellsOf($consultor, ProcessNoteAddedNotification::class));

        Mail::extend('boom', fn () => new class extends \Symfony\Component\Mailer\Transport\AbstractTransport {
            protected function doSend(\Symfony\Component\Mailer\SentMessage $message): void
            {
                throw new \Symfony\Component\Mailer\Exception\TransportException('relay down');
            }
            public function __toString(): string
            {
                return 'boom';
            }
        });
        config(['mail.mailers.boom' => ['transport' => 'boom'], 'mail.default' => 'boom']);
        app('mail.manager')->purge();

        $this->note($gc, $p, 'consultor'); // 2.ª nota, mesmo segundo, email falha

        // LF-100506: o sino gerido da 2.ª nota é gravado antes do email que
        // falha; o da 1.ª nota não a cobre (note_id), por isso há dois sinos
        // geridos e nenhum LF-332.
        $this->assertSame(2, $this->bellsOf($consultor, ProcessNoteAddedNotification::class));
        $this->assertSame(0, $this->bellsOf($consultor, ProcessNoteSiteAlertNotification::class));
        \Illuminate\Support\Carbon::setTestNow();
    }
}

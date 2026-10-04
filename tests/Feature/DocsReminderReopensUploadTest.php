<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Models\WhatsAppMessage;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1461 — o cliente submeteu com 1 documento em falta. A faixa do processo
 * oferecia «Reenviar Pedido», que o servidor recusa ("já foi submetida"); o
 * caminho certo é o lembrete, que envia só o que falta e cujo link tem de
 * aceitar esse documento sem desfazer a submissão.
 */
class DocsReminderReopensUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    /** One holder, every required slot filled except the last one. */
    private function submittedWithOneMissing(string $stage = 'Documentos em validação', bool $submitted = true): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id'   => 2,
            'proposal_status_id'   => $status->id,
            'creator_id'           => $this->creditManager->id,
            'stage'                => $stage,
            'priority'             => 'media',
            'docs_request_token'   => 'tok' . uniqid(),
            'docs_request_sent_at' => now()->subDays(5),
            'docs_submitted_at'    => $submitted ? now()->subDays(4) : null,
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Crédito Pessoal', 'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'João Silva', 'email' => 'joao@teste.pt', 'phone_number' => '912345678', 'first_holder' => true,
        ]);
        $holder->save();
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id, 'client_email' => 'joao@teste.pt',
            'client_name' => 'João Silva', 'token' => 'rgpd' . uniqid(),
            'sent_at' => now()->subDays(6), 'signed_at' => now()->subDays(6),
        ])->save();

        $reqs = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('is_required', true)->orderBy('order')->get();
        foreach ($reqs->slice(0, $reqs->count() - 1) as $req) {
            Document::create([
                'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
                'funding_required_document_id' => $req->id,
                'name' => 'ficheiro.pdf', 'path' => 'documents/ficheiro.pdf', 'submitted_at' => now(),
            ]);
        }
        $this->missingReq = $reqs->last();
        $this->holderId = $holder->id;

        return $proposal->fresh();
    }

    private FundingRequiredDocument $missingReq;
    private int $holderId;

    private function remind(Proposal $p)
    {
        return $this->actingAs($this->creditManager)->post("/processos/{$p->id}/docs/lembrete");
    }

    private function enableWhatsApp(): void
    {
        GeneralSetting::updateOrCreate(['key' => 'whatsapp_enabled'], ['value' => 'true', 'type' => 'boolean']);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.LF1461']]], 200)]);
        config([
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token' => 'EAAtest-access-token',
            'services.whatsapp.language' => 'pt_PT',
        ]);
        $type = EmailNotificationType::where('key', 'funding_documents_reminder')->firstOrFail();
        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            ['is_enabled' => true, 'channel' => 'both', 'recipient_type' => 'roles']
        );
    }

    public function test_resend_request_is_still_refused_once_submitted_and_says_what_to_do(): void
    {
        $p = $this->submittedWithOneMissing();

        $this->actingAs($this->creditManager)->post("/processos/{$p->id}/docs-request/resend")
            ->assertSessionHasErrors(['docs_resend' => 'A documentação já foi submetida pelo cliente. Se faltam documentos, usa «Lembrar cliente» (envia só o que falta e o link do cliente volta a aceitar esses documentos).']);
    }

    public function test_reminder_sends_only_the_missing_list_by_email_and_whatsapp(): void
    {
        $this->enableWhatsApp();
        $mails = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Notifications\Events\NotificationSent::class, function ($e) use (&$mails) {
            if ($e->channel === 'mail') {
                $mails[] = [$e->notification, $e->notifiable];
            }
        });
        $p = $this->submittedWithOneMissing();
        AccountHolder::whereKey($this->holderId)->update(['whatsapp_opt_in' => true]);

        $this->remind($p)->assertSessionHas('success');

        $this->assertSame(1, ProposalEmailLog::where('proposal_id', $p->id)->where('email_type_key', 'funding_documents_reminder')->count());
        $this->assertCount(1, $mails);
        [$notification, $notifiable] = $mails[0];
        $body = (string) $notification->toMail($notifiable)->render();
        $others = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('is_required', true)->where('id', '!=', $this->missingReq->id)->get();
        $this->assertStringContainsString(e($this->missingReq->title), $body);
        $this->assertStringContainsString(route('public.docs.show', ['token' => $p->docs_request_token]), $body);
        foreach ($others as $other) {
            if (!str_contains($this->missingReq->title, $other->title) && !str_contains($other->title, $this->missingReq->title)) {
                $this->assertStringNotContainsString(e($other->title), $body, 'a validated/filled slot must not be asked again');
            }
        }
        $this->assertSame(1, WhatsAppMessage::where('proposal_id', $p->id)->where('type_key', 'funding_documents_reminder')->count());

        // #514: nothing about the process moves.
        $fresh = $p->fresh();
        $this->assertSame('Documentos em validação', $fresh->stage);
        $this->assertNotNull($fresh->docs_submitted_at);
        $this->assertEquals($p->docs_request_sent_at, $fresh->docs_request_sent_at);
    }

    public function test_client_link_still_open_and_accepts_the_missing_slot_without_unsubmitting(): void
    {
        Storage::fake('private');
        $p = $this->submittedWithOneMissing();
        $this->remind($p)->assertSessionHas('success');

        $this->get(route('public.docs.show', ['token' => $p->docs_request_token]))
            ->assertOk()
            ->assertInertia(function ($page) {
                $page->where('isSubmitted', true)->where('isApproved', false);
                $slots = collect($page->toArray()['props']['requiredDocuments'])->flatMap(fn ($d) => collect($d['slots'])->map(fn ($s) => $s + ['req' => $d['id']]));
                $empty = $slots->filter(fn ($s) => $s['uploaded'] === [])->pluck('req')->all();
                $this->assertSame([$this->missingReq->id], $empty);
            });

        $this->post(route('public.docs.upload', ['token' => $p->docs_request_token]), [
            'required_document_id' => $this->missingReq->id,
            'account_holder_id'    => $this->holderId,
            'file'                 => UploadedFile::fake()->create('em-falta.pdf', 50, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $doc = Document::where('proposal_id', $p->id)->where('funding_required_document_id', $this->missingReq->id)->firstOrFail();
        $this->assertNull($doc->submitted_at, 'a new upload waits for the client\'s Submeter');
        $fresh = $p->fresh();
        $this->assertEquals($p->docs_submitted_at, $fresh->docs_submitted_at);
        $this->assertSame('Documentos em validação', $fresh->stage);
    }

    public function test_not_submitted_process_still_uses_the_resend_endpoint(): void
    {
        $p = $this->submittedWithOneMissing(stage: 'Documentos requisitados', submitted: false);

        $this->actingAs($this->creditManager)->post("/processos/{$p->id}/docs-request/resend")
            ->assertSessionMissing('errors');
    }

    public function test_closed_process_refuses_the_reminder_and_the_upload(): void
    {
        Storage::fake('private');
        $p = $this->submittedWithOneMissing(stage: 'Cancelado');

        $this->remind($p)->assertSessionHasErrors('docs_reminder');
        $this->assertSame(0, ProposalEmailLog::where('proposal_id', $p->id)->count());

        $this->post(route('public.docs.upload', ['token' => $p->docs_request_token]), [
            'required_document_id' => $this->missingReq->id,
            'account_holder_id'    => $this->holderId,
            'file'                 => UploadedFile::fake()->create('x.pdf', 50, 'application/pdf'),
        ])->assertSessionHasErrors('file');
    }

    /** proposal.docsRequest as the process page ships it. */
    private function docsRequestProps(Proposal $p): array
    {
        $r = $this->actingAs($this->creditManager)->get(route('process.detail', ['processId' => $p->id]));
        $r->assertOk();

        return json_decode(json_encode($r->viewData('page')['props']['proposal']['docsRequest']), true);
    }

    public function test_page_offers_the_reminder_only_when_the_server_would_accept_it(): void
    {
        $p = $this->submittedWithOneMissing();
        $props = $this->docsRequestProps($p);
        $this->assertTrue($props['can_remind']);
        $this->assertCount(1, $props['missing_documents']);

        // Pending RGPD: the reminder is refused, so the button must not show.
        ProposalRgpdConsent::where('proposal_id', $p->id)->update(['signed_at' => null]);
        $this->assertFalse($this->docsRequestProps($p)['can_remind']);
        $this->remind($p)->assertSessionHasErrors('docs_reminder');
    }

    public function test_page_hides_the_reminder_on_a_closed_process(): void
    {
        $p = $this->submittedWithOneMissing(stage: 'Cancelado');
        $this->assertFalse($this->docsRequestProps($p)['can_remind']);
        $this->remind($p)->assertSessionHasErrors('docs_reminder');
    }

    public function test_missing_list_covers_the_second_holder_too(): void
    {
        $p = $this->submittedWithOneMissing();
        $details = $p->proposalDetails ?? FundingProposal::where('proposal_id', $p->id)->first();
        $h2 = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'Maria Santos', 'email' => 'maria@teste.pt', 'phone_number' => '912345679', 'first_holder' => false,
        ]);
        $h2->save();
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id' => $p->id, 'account_holder_id' => $h2->id, 'client_email' => 'maria@teste.pt',
            'client_name' => 'Maria Santos', 'token' => 'rgpd' . uniqid(),
            'sent_at' => now()->subDays(6), 'signed_at' => now()->subDays(6),
        ])->save();

        $props = $this->docsRequestProps($p);
        $this->assertTrue($props['can_remind']);
        // holder 1 lacks 1; holder 2 lacks every per-holder slot he owns.
        $this->assertGreaterThan(1, count($props['missing_documents']));
    }
}

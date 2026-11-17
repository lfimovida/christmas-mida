<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\PortalRobotSession;
use App\Models\ProcessClientEmail;
use App\Models\ProcessClientEmailLink;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\RealEstateCpcvSignatureRequest;
use App\Models\RealEstateListingContractRequest;
use App\Models\RealEstateOfferChoiceRequest;
use App\Models\RealEstateProcess;
use App\Models\RealEstatePropertyDocsRequest;
use App\Models\User;
use App\Services\DocumentStorageService;
use App\Services\EmailNotificationService;
use App\Services\PortalRobot\PortalRobotSessionService;
use App\Services\RgpdConsentWithdrawalService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-100646 — quanto tempo vive um link enviado ao cliente:
 *  - depois de corrigido o email, os links que ficaram na caixa antiga morrem,
 *    e quem os abrir lê o que tem de fazer (leads 17);
 *  - as cópias de um email de cliente vão sem o link dele (lead 20);
 *  - o link do contrato de angariação fecha com o processo e o upload tem
 *    throttle (lead 32).
 */
class ClientLinksLifetimeTest extends TestCase
{
    use MakesRealEstateProcesses;
    use \Tests\Concerns\MakesClientLinkProcesses;
    use RefreshDatabase;

    private User $ceo;

    /** @var array<string, string> email «To» => HTML de tudo o que saiu para lá */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRealEstateWorld();
        $this->seed(EmailNotificationTypesSeeder::class);
        Storage::fake(DocumentStorageService::DISK);

        $this->ceo = $this->userWithRole('CEO');

        Event::listen(MessageSending::class, function (MessageSending $event) {
            foreach ($event->message->getTo() as $address) {
                $to = mb_strtolower($address->getAddress());
                $this->sent[$to] = ($this->sent[$to] ?? '') . $event->message->getHtmlBody();
            }
        });
    }





    private function assertLinkUnavailable(string $url): void
    {
        $this->get($url)
            ->assertNotFound()
            ->assertInertia(fn ($page) => $page->component('Errors/Public404')->where('linkUnavailable', true));
    }

    private function mixedCopies(string $key): void
    {
        EmailNotificationType::where('key', $key)->firstOrFail()->setting->update([
            'is_enabled' => true,
            'recipient_type' => 'mixed',
            'recipient_roles' => ['CreditManager'],
            'recipient_emails' => ['copia@invalid.example'],
            'user_related_field' => 'form_email',
        ]);
    }

    // ——— Lead 17: crédito ———

    public function test_correcting_the_first_holder_email_kills_the_links_left_in_the_old_mailbox(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $consent = $this->signedConsent($proposal, $holder);
        $oldDocs = $proposal->docs_request_token;
        $oldBank = $proposal->bank_choice_token;
        $oldConsent = $consent->token;

        $this->correctEmail($proposal, $holder, 'novo@invalid.example')->assertSessionHasNoErrors();
        auth()->logout();

        $fresh = $proposal->fresh();
        $this->assertNotSame($oldDocs, $fresh->docs_request_token);
        $this->assertNotSame($oldBank, $fresh->bank_choice_token);
        $this->assertNotEmpty($fresh->docs_request_token);
        $this->assertNotEmpty($fresh->bank_choice_token);
        $this->assertNotSame($oldConsent, $consent->fresh()->token);

        $this->assertLinkUnavailable(route('public.docs.show', ['token' => $oldDocs]));
        $this->assertLinkUnavailable(route('public.bank-choice.show', ['token' => $oldBank]));
        $this->assertLinkUnavailable(route('public.rgpd.show', ['token' => $oldConsent]));

        // O novo abre, e a retirada continua alcançável pelo link novo.
        $this->get(route('public.docs.show', ['token' => $fresh->docs_request_token]))->assertOk();
        $this->get(route('public.rgpd.show', ['token' => $consent->fresh()->token]))->assertOk();
        $this->assertStringContainsString(
            $consent->fresh()->token,
            (string) ProposalRgpdConsent::withdrawUrlForRecipient($fresh, 'novo@invalid.example')
        );
    }

    public function test_an_upload_from_a_tab_left_open_reads_as_a_dead_link_and_stores_nothing(): void
    {
        $proposal = $this->makeCreditProcess();
        $oldDocs = $proposal->docs_request_token;
        $documents = Document::count();

        $this->correctEmail($proposal, $this->holder($proposal, true), 'novo@invalid.example');
        auth()->logout();

        $this->post(route('public.docs.submit', ['token' => $oldDocs]))
            ->assertNotFound()
            ->assertInertia(fn ($page) => $page->where('linkUnavailable', true));
        $this->assertSame($documents, Document::count());
    }

    public function test_correcting_the_second_holder_email_leaves_the_first_holder_links_alone(): void
    {
        $proposal = $this->makeCreditProcess();
        $second = $this->holder($proposal, false);
        $firstConsent = $this->signedConsent($proposal, $this->holder($proposal, true));
        $secondConsent = $this->signedConsent($proposal, $second);

        $this->correctEmail($proposal, $second, 'novo@invalid.example')->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame($proposal->docs_request_token, $fresh->docs_request_token);
        $this->assertSame($proposal->bank_choice_token, $fresh->bank_choice_token);
        $this->assertSame($firstConsent->token, $firstConsent->fresh()->token);
        $this->assertNotSame($secondConsent->token, $secondConsent->fresh()->token);
    }

    public function test_saving_the_holder_with_the_same_email_rotates_nothing(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $consent = $this->signedConsent($proposal, $holder);

        $this->correctEmail($proposal, $holder, 'ANTIGO@invalid.example')->assertSessionHasNoErrors();

        $this->assertSame($proposal->docs_request_token, $proposal->fresh()->docs_request_token);
        $this->assertSame($consent->token, $consent->fresh()->token);
    }

    public function test_a_process_that_never_got_a_link_does_not_gain_one(): void
    {
        $proposal = $this->makeCreditProcess(['docs_request_token' => null, 'bank_choice_token' => null]);

        $this->correctEmail($proposal, $this->holder($proposal, true), 'novo@invalid.example')->assertSessionHasNoErrors();

        $this->assertNull($proposal->fresh()->docs_request_token);
        $this->assertNull($proposal->fresh()->bank_choice_token);
    }

    public function test_a_signed_holder_gets_the_new_withdrawal_link_at_the_new_address(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $consent = $this->signedConsent($proposal, $holder);
        $old = route('public.rgpd.show', ['token' => $consent->token]);

        $this->correctEmail($proposal, $holder, 'novo@invalid.example')
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'foi enviado para o novo endereço'));
        auth()->logout();

        $new = route('public.rgpd.show', ['token' => $consent->fresh()->token]);
        $this->assertNotSame($old, $new);
        $this->assertStringContainsString($new, html_entity_decode($this->sent['novo@invalid.example']));
        $this->assertArrayNotHasKey('antigo@invalid.example', $this->sent);
        $this->assertLinkUnavailable($old);
        $this->get($new)->assertOk()->assertInertia(fn ($page) => $page->where('clientData.email', 'novo@invalid.example'));
        // A prova do que foi assinado fica como estava.
        $this->assertSame('antigo@invalid.example', $consent->fresh()->client_email);
    }

    public function test_staff_are_warned_when_the_new_withdrawal_link_did_not_go_out(): void
    {
        EmailNotificationType::where('key', 'rgpd_consent_confirmed')->firstOrFail()->setting->update(['is_enabled' => false]);
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $this->signedConsent($proposal, $holder);

        $this->correctEmail($proposal, $holder, 'novo@invalid.example')
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'não saiu'))
            ->assertSessionMissing('success');
    }

    public function test_a_holder_who_never_signed_gets_no_confirmation(): void
    {
        $proposal = $this->makeCreditProcess();

        $this->correctEmail($proposal, $this->holder($proposal, true), 'novo@invalid.example')
            ->assertSessionHas('success', fn ($m) => ! str_contains($m, 'foi enviado'));

        $this->assertSame([], $this->sent);
    }

    public function test_a_partial_withdrawal_already_recorded_is_not_confirmed_again(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $consent = $this->signedConsent($proposal, $holder);
        DB::table('rgpd_withdrawal_requests')->insert([
            'kind' => RgpdConsentWithdrawalService::PARTIAL_KIND_CREDIT,
            'consent_id' => $consent->id,
            'proposal_id' => $proposal->id,
            'stopped' => '[]',
            'requested_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->correctEmail($proposal, $holder, 'novo@invalid.example')->assertSessionHasNoErrors();

        $this->assertArrayNotHasKey('novo@invalid.example', $this->sent);
    }

    public function test_a_holder_who_moved_off_a_shared_address_keeps_his_withdrawal_link(): void
    {
        $proposal = $this->makeCreditProcess();
        $first = $this->holder($proposal, true);
        $second = $this->holder($proposal, false);
        $second->forceFill(['email' => $first->email])->save();
        $consent = $this->signedConsent($proposal, $first);
        $this->signedConsent($proposal, $second);
        $this->assertNull(ProposalRgpdConsent::withdrawUrlForHolder($proposal, $first->id), 'Caixa partilhada: sem link.');

        $this->correctEmail($proposal, $first, 'novo@invalid.example')->assertSessionHasNoErrors();

        $this->assertStringContainsString(
            $consent->fresh()->token,
            (string) ProposalRgpdConsent::withdrawUrlForHolder($proposal->fresh(), $first->id)
        );
        $this->assertNull(ProposalRgpdConsent::withdrawUrlForRecipient($proposal->fresh(), 'novo2@invalid.example'));
    }

    public function test_the_reply_links_of_that_holder_rotate_even_for_a_second_holder(): void
    {
        $proposal = $this->makeCreditProcess();
        $second = $this->holder($proposal, false);
        $email = ProcessClientEmail::create([
            'proposal_id' => $proposal->id,
            'subject' => 'Assunto',
            'body' => 'Corpo',
            'user_id' => $this->ceo->id,
            'status' => 'sent',
        ]);
        $link = fn (AccountHolder $holder, string $status) => ProcessClientEmailLink::create([
            'process_client_email_id' => $email->id,
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'recipient_name' => $holder->name,
            'recipient_email' => $holder->email,
            'status' => $status,
            'token' => ProcessClientEmailLink::generateUniqueToken(),
            'expires_at' => now()->addDays(30),
        ]);
        $mine = $link($second, ProcessClientEmailLink::STATUS_SENT);
        $other = $link($this->holder($proposal, true), ProcessClientEmailLink::STATUS_SENT);
        $oldToken = $mine->token;

        $this->correctEmail($proposal, $second, 'novo@invalid.example')->assertSessionHasNoErrors();
        auth()->logout();

        $this->assertNotSame($oldToken, $mine->fresh()->token);
        $this->assertSame($other->token, $other->fresh()->token);
        $this->assertLinkUnavailable(route('public.client-email-reply.show', ['token' => $oldToken]));
    }

    public function test_the_portal_email_sends_the_docs_link_only_to_the_addressee(): void
    {
        $proposal = $this->makeCreditProcess();

        $this->assertTrue($proposal->isLinkAddressee($this->holder($proposal, true)));
        $this->assertFalse($proposal->isLinkAddressee($this->holder($proposal, false)));

        // O template só mostra o link quando falhou algum documento.
        // Main now sends this through notifyClosed(), using closureData().
        $session = new PortalRobotSession;
        $session->forceFill(['portal' => 'at', 'status' => 'failed', 'reason' => 'collect_timeout', 'documents' => ['at_irs']]);
        $firstData = PortalRobotSessionService::closureData($session, $proposal, $this->holder($proposal, true));
        $secondData = PortalRobotSessionService::closureData($session, $proposal, $this->holder($proposal, false));
        $this->assertSame(route('public.docs.show', ['token' => $proposal->docs_request_token]), $firstData['docs_url']);
        $this->assertNull($secondData['docs_url']);
    }

    // ——— Lead 17: imobiliário ———


    public function test_correcting_the_owner_email_kills_the_links_left_in_the_old_mailbox(): void
    {
        $process = $this->ownerProcess();
        $oldEmail = $process->owner_email;
        $consent = $process->activeRgpdConsent();
        $document = Document::create([
            'name' => 'recebido.pdf', 'path' => 'x/recebido.pdf', 'size' => 1, 'url' => '',
            'is_public' => false, 'is_sensitive' => true,
            'document_type' => 'listing_contract_received', 'real_estate_process_id' => $process->id,
        ]);
        $contract = RealEstateListingContractRequest::create([
            'real_estate_process_id' => $process->id, 'sent_at' => now(), 'document_id' => $document->id, 'uploaded_at' => now(),
        ]);
        $docs = RealEstatePropertyDocsRequest::create(['real_estate_process_id' => $process->id, 'sent_at' => now()]);
        $choice = RealEstateOfferChoiceRequest::create(['real_estate_process_id' => $process->id, 'offers_snapshot' => [], 'sent_at' => now()]);
        $ownerCpcv = RealEstateCpcvSignatureRequest::create([
            'real_estate_process_id' => $process->id, 'recipient_name' => 'Dono', 'recipient_email' => strtoupper((string) $oldEmail), 'sent_at' => now(),
        ]);
        $buyerCpcv = RealEstateCpcvSignatureRequest::create([
            'real_estate_process_id' => $process->id, 'recipient_name' => 'Comprador', 'recipient_email' => 'comprador@invalid.example', 'sent_at' => now(),
        ]);

        $old = [
            route('public.real-estate-listing-contract.show', ['token' => $contract->token]),
            route('public.real-estate-property-docs.show', ['token' => $docs->token]),
            route('public.real-estate-offer-choice.show', ['token' => $choice->token]),
            route('public.real-estate-cpcv.show', ['token' => $ownerCpcv->token]),
            route('public.real-estate-rgpd.show', ['token' => $consent->token]),
        ];

        $this->actingAs($this->ceo)->patch(route('real-estate.process.update-owner', ['id' => $process->id]), [
            'owner_name' => $process->owner_name, 'owner_email' => 'novo@invalid.example', 'owner_phone' => '912345678',
        ])->assertSessionHasNoErrors();
        auth()->logout();

        foreach ($old as $url) {
            $this->assertLinkUnavailable($url);
        }

        // O CPCV do comprador não estava na caixa do proprietário.
        $this->assertSame($buyerCpcv->token, $buyerCpcv->fresh()->token);
        // O ficheiro recebido continua por validar, no mesmo pedido.
        $this->assertTrue($contract->fresh()->awaitsValidation());
        $this->assertSame($contract->id, RealEstateListingContractRequest::activeFor($process)->id);
        // E o link novo é o que o próximo envio leva.
        $this->get($contract->fresh()->publicUrl())->assertOk();
        $this->assertStringContainsString(
            $consent->fresh()->token,
            (string) \App\Models\RealEstateRgpdConsent::withdrawUrlForProcess($process->fresh(), 'novo@invalid.example')
        );
    }

    public function test_a_signed_owner_gets_the_new_withdrawal_link_at_the_new_address(): void
    {
        $process = $this->ownerProcess();
        $consent = $process->activeRgpdConsent();
        $old = route('public.real-estate-rgpd.show', ['token' => $consent->token]);
        $oldEmail = (string) $process->owner_email;

        $this->actingAs($this->ceo)->patch(route('real-estate.process.update-owner', ['id' => $process->id]), [
            'owner_name' => $process->owner_name, 'owner_email' => 'novo@invalid.example', 'owner_phone' => '912345678',
        ])->assertSessionHas('success', fn ($m) => str_contains($m, 'reenvie-os') && str_contains($m, 'foi enviado para o novo endereço'));
        auth()->logout();

        $new = route('public.real-estate-rgpd.show', ['token' => $consent->fresh()->token]);
        $this->assertNotSame($old, $new);
        $this->assertStringContainsString($new, html_entity_decode($this->sent['novo@invalid.example']));
        $this->assertArrayNotHasKey(mb_strtolower($oldEmail), $this->sent);
        $this->assertLinkUnavailable($old);
        $this->get($new)->assertOk()->assertInertia(fn ($page) => $page->where('clientData.email', 'novo@invalid.example'));
    }

    public function test_clearing_the_owner_email_warns_staff_and_mails_nobody(): void
    {
        $process = $this->ownerProcess();

        $this->actingAs($this->ceo)->patch(route('real-estate.process.update-owner', ['id' => $process->id]), [
            'owner_name' => $process->owner_name, 'owner_email' => '', 'owner_phone' => '912345678',
        ])->assertSessionHas('warning', fn ($m) => str_contains($m, 'Preencha o email') && ! str_contains($m, 'próximo email'));

        $this->assertSame([], $this->sent);
    }

    /** @dataProvider sameAddressSpellings */
    public function test_a_spelling_difference_in_the_owner_email_rotates_nothing_and_sends_nothing(string $stored): void
    {
        $process = $this->ownerProcess();
        $process->forceFill(['owner_email' => $stored])->save();
        $consent = $process->activeRgpdConsent();
        $contract = RealEstateListingContractRequest::create(['real_estate_process_id' => $process->id, 'sent_at' => now()]);

        $this->actingAs($this->ceo)->patch(route('real-estate.process.update-owner', ['id' => $process->id]), [
            'owner_name' => $process->owner_name, 'owner_email' => 'dono@invalid.example', 'owner_phone' => '919999999',
        ])->assertSessionHasNoErrors();

        $this->assertSame($consent->token, $consent->fresh()->token);
        $this->assertSame($contract->token, $contract->fresh()->token);
        $this->assertSame([], $this->sent);
    }

    public static function sameAddressSpellings(): array
    {
        return [
            'maiúsculas' => ['Dono@Invalid.Example'],
            'espaços' => ['  dono@invalid.example '],
        ];
    }

    public function test_a_spelling_difference_in_the_holder_email_rotates_nothing(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $consent = $this->signedConsent($proposal, $holder);
        $holder->forceFill(['email' => ' antigo@invalid.example '])->save();

        $this->correctEmail($proposal, $holder, 'antigo@invalid.example')->assertSessionHasNoErrors();

        $this->assertSame($proposal->docs_request_token, $proposal->fresh()->docs_request_token);
        $this->assertSame($consent->token, $consent->fresh()->token);
        $this->assertSame([], $this->sent);
    }

    public function test_clearing_the_email_with_nothing_signed_asks_for_the_address_not_a_resend(): void
    {
        $process = $this->makeProcess($this->userWithRole('Consultant'), ['stage' => 'Angariação do Imóvel']);

        $this->actingAs($this->ceo)->patch(route('real-estate.process.update-owner', ['id' => $process->id]), [
            'owner_name' => $process->owner_name, 'owner_email' => '', 'owner_phone' => '912345678',
        ])->assertSessionHas('success', fn ($m) => str_contains($m, 'Preencha o email') && ! str_contains($m, 'reenvie-os'));

        $this->assertSame([], $this->sent);
    }

    public function test_the_reissued_owner_mail_carries_the_link_and_no_personal_data(): void
    {
        $process = $this->ownerProcess();
        $consent = $process->activeRgpdConsent();
        $consent->update(['client_nif' => '123456789', 'client_phone' => '919876543', 'client_name' => 'Maria Reservada']);
        $process->forceFill(['owner_name' => 'Maria Reservada', 'owner_nif' => '123456789', 'owner_phone' => '919876543'])->save();

        $this->actingAs($this->ceo)->patch(route('real-estate.process.update-owner', ['id' => $process->id]), [
            'owner_name' => 'Maria Reservada', 'owner_email' => 'novo@invalid.example', 'owner_phone' => '919876543',
        ])->assertSessionHasNoErrors();

        $html = html_entity_decode($this->sent['novo@invalid.example']);
        $this->assertStringContainsString(route('public.real-estate-rgpd.show', ['token' => $consent->fresh()->token]), $html);
        foreach (['123456789', '919876543', 'Maria Reservada', 'Obrigado'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $this->assertStringContainsString('foi atualizado para este endereço', $html);
    }

    public function test_the_reissued_holder_mail_carries_the_link_and_no_personal_data(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $consent = $this->signedConsent($proposal, $holder);
        $consent->update(['client_nif' => '123456789', 'client_phone' => '919876543', 'client_name' => 'Joana Reservada']);

        $this->correctEmail($proposal, $holder, 'novo@invalid.example')->assertSessionHasNoErrors();

        $html = html_entity_decode($this->sent['novo@invalid.example']);
        $this->assertStringContainsString(route('public.rgpd.show', ['token' => $consent->fresh()->token]), $html);
        foreach (['123456789', '919876543', 'Joana Reservada', 'Obrigado', 'pedido de documentos'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $this->assertStringContainsString('foi atualizado para este endereço', $html);
    }

    public function test_a_copy_of_the_reissued_mail_carries_no_link(): void
    {
        $this->mixedCopies('rgpd_consent_confirmed');
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $consent = $this->signedConsent($proposal, $holder);

        $this->correctEmail($proposal, $holder, 'novo@invalid.example')->assertSessionHasNoErrors();

        $this->assertStringNotContainsString((string) $consent->fresh()->token, $this->sent['copia@invalid.example']);
        $this->assertStringContainsString('Cópia interna', html_entity_decode($this->sent['copia@invalid.example']));
    }

    public function test_correcting_to_an_address_shared_with_a_co_holder_sends_no_link(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $this->signedConsent($proposal, $holder);

        $this->correctEmail($proposal, $holder, 'segundo@invalid.example')
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'partilhado'))
            ->assertSessionMissing('success');

        $this->assertSame([], $this->sent);
    }

    /** A rede do LF-100152 junta o cliente a uma linha antiga: o flash diz a verdade. */
    public function test_a_row_without_form_email_still_reaches_the_client_so_the_claim_holds(): void
    {
        EmailNotificationType::where('key', 'rgpd_consent_confirmed')->firstOrFail()->setting->update([
            'is_enabled' => true,
            'recipient_type' => 'roles',
            'recipient_roles' => ['CreditManager'],
            'user_related_field' => null,
        ]);
        $this->userWithRole('CreditManager', null, ['email' => 'gestora@invalid.example']);
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $this->signedConsent($proposal, $holder);

        $this->correctEmail($proposal, $holder, 'novo@invalid.example')
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'foi enviado para o novo endereço'));

        $this->assertArrayHasKey('novo@invalid.example', $this->sent);
    }

    public function test_the_expiry_job_warns_a_co_holder_at_his_current_address(): void
    {
        $proposal = $this->makeCreditProcess(['stage' => 'RGPD enviado', 'docs_request_token' => null, 'bank_choice_token' => null]);
        (new ProposalStatus)->forceFill(['slug' => 'funding-rgpd-rejected', 'name' => 'Recusado RGPD', 'business_sector_id' => 2])->save();
        $first = $this->holder($proposal, true);
        $second = $this->holder($proposal, false);
        ProposalRgpdConsent::create([
            'proposal_id' => $proposal->id, 'account_holder_id' => $first->id, 'client_email' => $first->email,
            'client_name' => $first->name, 'sent_at' => now()->subDays(30),
        ]);
        $this->signedConsent($proposal, $second);
        $second->forceFill(['email' => 'novo-segundo@invalid.example'])->save();

        $this->artisan('rgpd:check-expired')->assertSuccessful();

        $this->assertArrayHasKey('novo-segundo@invalid.example', $this->sent);
        $this->assertArrayNotHasKey('segundo@invalid.example', $this->sent);
    }

    public function test_the_reissued_owner_mail_points_to_the_consultant_and_the_credit_one_to_a_reply(): void
    {
        $process = $this->ownerProcess();
        $this->actingAs($this->ceo)->patch(route('real-estate.process.update-owner', ['id' => $process->id]), [
            'owner_name' => $process->owner_name, 'owner_email' => 'novo@invalid.example', 'owner_phone' => '912345678',
        ])->assertSessionHasNoErrors();
        $owner = html_entity_decode($this->sent['novo@invalid.example']);
        $this->assertStringContainsString('contacte o seu consultor', $owner);
        $this->assertStringNotContainsString('respondendo a esta mensagem', $owner);

        $this->sent = [];
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $this->signedConsent($proposal, $holder);
        $this->correctEmail($proposal, $holder, 'novo-credito@invalid.example')->assertSessionHasNoErrors();
        $client = html_entity_decode($this->sent['novo-credito@invalid.example']);
        $this->assertStringContainsString('respondendo a esta mensagem', $client);
        $this->assertStringNotContainsString('contacte o seu consultor', $client);
    }

    public function test_a_refusal_warns_signed_co_holders_at_their_current_address(): void
    {
        $proposal = $this->makeCreditProcess(['stage' => 'RGPD enviado', 'docs_request_token' => null, 'bank_choice_token' => null]);
        (new ProposalStatus)->forceFill(['slug' => 'funding-rgpd-rejected', 'name' => 'Recusado RGPD', 'business_sector_id' => 2])->save();
        $first = $this->holder($proposal, true);
        $second = $this->holder($proposal, false);
        $pending = ProposalRgpdConsent::create([
            'proposal_id' => $proposal->id, 'account_holder_id' => $first->id, 'client_email' => $first->email,
            'client_name' => $first->name, 'sent_at' => now(),
        ]);
        $this->signedConsent($proposal, $second);
        $second->forceFill(['email' => 'novo-segundo@invalid.example'])->save();

        $this->post(route('public.rgpd.reject', ['token' => $pending->token]));

        $this->assertArrayHasKey('novo-segundo@invalid.example', $this->sent);
        $this->assertArrayNotHasKey('segundo@invalid.example', $this->sent);
    }

    // ——— Lead 20: cópias ———

    public function test_copies_of_a_client_email_do_not_carry_his_links_but_he_does(): void
    {
        $this->mixedCopies('funding_documents_request');
        $staff = $this->userWithRole('CreditManager', null, ['email' => 'gestora@invalid.example']);
        $proposal = $this->makeCreditProcess();
        $url = route('public.docs.show', ['token' => $proposal->docs_request_token]);
        $withdraw = route('public.rgpd.show', ['token' => Str::random(64)]);

        $this->assertTrue(EmailNotificationService::send('funding_documents_request', [
            'client_name' => 'Primeiro',
            'upload_url' => $url,
            'rgpd_withdraw_url' => $withdraw,
            'documents' => [],
        ], $proposal, 'antigo@invalid.example'));

        // Quem recebe não mudou.
        $this->assertEqualsCanonicalizing(
            ['antigo@invalid.example', 'copia@invalid.example', 'gestora@invalid.example'],
            array_keys($this->sent)
        );

        $client = html_entity_decode($this->sent['antigo@invalid.example']);
        $this->assertStringContainsString($url, $client);
        $this->assertStringContainsString($withdraw, $client);
        $this->assertStringNotContainsString('Cópia interna', $client);

        foreach (['copia@invalid.example', 'gestora@invalid.example'] as $copy) {
            $html = html_entity_decode($this->sent[$copy]);
            $this->assertStringNotContainsString($proposal->docs_request_token, $html, $copy);
            $this->assertStringNotContainsString($withdraw, $html, $copy);
            $this->assertStringContainsString('Cópia interna', $html, $copy);
        }

        // Nem no sino: a notificação guarda o payload.
        $stored = json_encode($staff->notifications()->first()?->data);
        $this->assertNotFalse($stored);
        $this->assertStringNotContainsString($proposal->docs_request_token, (string) $stored);
    }

    public function test_the_real_rgpd_request_reaches_copies_without_the_signing_link(): void
    {
        $this->mixedCopies('rgpd_consent_request');
        $proposal = $this->makeCreditProcess(['stage' => 'Novo', 'docs_request_token' => null, 'bank_choice_token' => null]);

        ProposalRgpdConsent::dispatchForProposal($proposal);

        $token = ProposalRgpdConsent::where('proposal_id', $proposal->id)
            ->where('client_email', 'antigo@invalid.example')->value('token');
        $this->assertNotEmpty($token);
        $this->assertStringContainsString($token, $this->sent['antigo@invalid.example']);
        $this->assertArrayHasKey('copia@invalid.example', $this->sent);
        $this->assertStringNotContainsString($token, $this->sent['copia@invalid.example']);
    }

    /** Sem link, sem botão morto: o template mostra a nota em vez dele. */
    public function test_every_template_with_a_client_link_drops_the_button_in_a_copy(): void
    {
        foreach ([
            'rgpd-consent-request', 'rgpd-consent-reminder', 'funding-documents-request',
            'funding-documents-rejected', 'funding-documents-reminder', 'funding-property-documents-request',
            'funding-property-documents-reminder', 'funding-additional-docs-request',
            'real-estate-rgpd-consent-request', 'real-estate-listing-contract-request',
            'real-estate-property-documents-request', 'real-estate-property-document-rejected',
            'real-estate-offer-choice-request', 'real-estate-cpcv-signature-request',
            'marketing-consent-confirmation',
        ] as $template) {
            $html = view('emails.notifications.' . $template, [
                'data' => ['client_link_removed' => true, 'client_name' => 'Primeiro', 'documents' => []],
                'relatedModel' => null,
                'notifiable' => null,
            ])->render();

            $this->assertStringNotContainsString('href="#"', $html, $template);
            $this->assertStringContainsString('Cópia interna', $html, $template);
        }
    }

    // ——— Lead 32: contrato de angariação ———


    public function test_the_contract_link_closes_with_the_process_and_reopens_with_it(): void
    {
        $process = $this->ownerProcess();
        $request = $this->openContract($process);
        $show = route('public.real-estate-listing-contract.show', ['token' => $request->token]);
        $document = route('public.real-estate-listing-contract.document', ['token' => $request->token]);
        $upload = route('public.real-estate-listing-contract.upload', ['token' => $request->token]);

        $this->get($show)->assertOk()->assertInertia(fn ($page) => $page->where('state', 'pending'));
        $this->get($document)->assertOk();

        $request->update(['document_id' => Document::create([
            'name' => 'recebido-do-dono.pdf', 'path' => 'x/r.pdf', 'size' => 1, 'url' => '', 'is_public' => false,
            'is_sensitive' => true, 'real_estate_process_id' => $process->id,
        ])->id, 'uploaded_at' => now()]);
        $process->forceFill(['stage' => 'Expirado'])->save();
        $documents = Document::count();

        $this->get($show)->assertOk()->assertInertia(fn ($page) => $page
            ->where('state', 'expired')
            ->where('clientName', null)
            ->where('terms', null)
            ->where('uploadedName', null));
        $this->get($document)->assertNotFound();
        $this->post($upload, ['file' => UploadedFile::fake()->create('c.pdf', 10, 'application/pdf')])->assertNotFound();
        $this->assertSame($documents, Document::count());

        // Um processo reaberto volta a abrir: a pergunta é feita à porta.
        $process->forceFill(['stage' => 'Angariação do Imóvel'])->save();
        $this->get($document)->assertOk();
    }

    public function test_the_contract_upload_is_throttled_per_link(): void
    {
        $request = $this->openContract($this->ownerProcess());
        $upload = route('public.real-estate-listing-contract.upload', ['token' => $request->token]);

        foreach (range(1, 5) as $ignored) {
            $this->post($upload, [])->assertSessionHasErrors('file');
        }

        $this->post($upload, [])->assertStatus(429);
    }

    // LF-100646 × LF-100876: a rota do contrato leva os dois limitadores — o da
    // main (public-token-upload, 30/120) e o do contrato (5 no link, 30 no IP).

    public function test_the_contract_route_runs_both_limiters_with_hashed_keys(): void
    {
        $route = collect(app('router')->getRoutes())->first(fn ($r) => $r->getName() === 'public.real-estate-listing-contract.upload');
        $this->assertContains('throttle:public-token-upload', $route->gatherMiddleware());
        $this->assertContains('throttle:public-real-estate-listing-contract', $route->gatherMiddleware());

        $request = $this->openContract($this->ownerProcess());
        \Illuminate\Routing\Middleware\ThrottleRequests::shouldHashKeys(false);
        try {
            $this->post(route('public.real-estate-listing-contract.upload', ['token' => $request->token]), []);

            $hash = hash('sha256', $request->token);
            $ip = '127.0.0.1';
            // Um pedido conta nos quatro baldes: os dois limitadores correram.
            foreach (['public-token-upload:token-upload:'.$hash, 'public-token-upload:token-upload-ip:'.$ip,
                'public-real-estate-listing-contract:re-contract-token:'.$hash, 'public-real-estate-listing-contract:re-contract-ip:'.$ip] as $key) {
                $this->assertSame(1, \Illuminate\Support\Facades\RateLimiter::attempts($key), $key);
            }
            // E nenhum guarda o token em claro.
            foreach (['public-token-upload:token-upload:', 'public-real-estate-listing-contract:re-contract-token:'] as $prefix) {
                $this->assertSame(0, \Illuminate\Support\Facades\RateLimiter::attempts($prefix.$request->token), $prefix);
            }
        } finally {
            \Illuminate\Routing\Middleware\ThrottleRequests::shouldHashKeys(true);
        }
    }

    public function test_another_contract_link_keeps_its_own_count(): void
    {
        $first = $this->openContract($this->ownerProcess());
        $second = $this->openContract($this->ownerProcess());
        $uploadFirst = route('public.real-estate-listing-contract.upload', ['token' => $first->token]);

        foreach (range(1, 5) as $ignored) {
            $this->post($uploadFirst, [])->assertSessionHasErrors('file');
        }
        $this->post($uploadFirst, [])->assertStatus(429);

        // Mesmo IP, outro link: o balde do link é outro (e o IP vai em 6 de 30).
        $this->post(route('public.real-estate-listing-contract.upload', ['token' => $second->token]), [])
            ->assertSessionHasErrors('file');
    }

    public function test_the_contract_upload_has_an_ip_ceiling_across_links(): void
    {
        // Variar o token não abre baldes sem fim: 30 por minuto no IP (tokens
        // desconhecidos dão 404, mas contam), o 31.º é 429.
        foreach (range(1, 30) as $ignored) {
            $this->post(route('public.real-estate-listing-contract.upload', ['token' => \Illuminate\Support\Str::random(64)]), [])
                ->assertNotFound();
        }

        $this->post(route('public.real-estate-listing-contract.upload', ['token' => \Illuminate\Support\Str::random(64)]), [])
            ->assertStatus(429);
    }

    public function test_the_page_gets_the_field_error_instead_of_a_raw_429(): void
    {
        $request = $this->openContract($this->ownerProcess());
        $upload = route('public.real-estate-listing-contract.upload', ['token' => $request->token]);

        foreach (range(1, 5) as $ignored) {
            $this->post($upload, [], ['X-Inertia' => 'true'])->assertSessionHasErrors('file');
        }

        $this->post($upload, [], ['X-Inertia' => 'true'])
            ->assertRedirect()
            ->assertSessionHasErrors(['file' => 'Está a enviar muitos ficheiros seguidos. Aguarde um minuto e carregue os restantes.']);
    }

    // LF-100646 (adv-2 t41, MED): uma recusa/expiração ou uma retirada não é
    // rodada quando o email muda; o link antigo abre a página do estado, mas as
    // props não podem levar os dados do titular nem o endereço corrigido.
    public static function closedConsentStates(): array
    {
        return [
            'expirado (cron, nunca assinado)' => [false, 'expired'],
            'retirado depois de assinar' => [true, 'withdrawn'],
            'retirado, apagamento pendente' => [true, 'withdrawal_pending'],
        ];
    }

    /** @dataProvider closedConsentStates */
    public function test_an_old_closed_consent_link_does_not_carry_the_corrected_email(bool $signed, string $state): void
    {
        $proposal = $this->makeCreditProcess(['docs_request_token' => null, 'bank_choice_token' => null]);
        $holder = $this->holder($proposal, true);
        $consent = ProposalRgpdConsent::create([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'client_email' => $holder->email, 'client_name' => $holder->name,
            'sent_at' => now()->subDays(10), 'signed_at' => $signed ? now()->subDays(9) : null,
        ]);
        $consent->forceFill(['rejected_at' => now()->subDay()])->save();
        if ($state === 'withdrawal_pending') {
            \Illuminate\Support\Facades\DB::table('rgpd_withdrawal_erasures')->insert([
                'proposal_id' => $proposal->id, 'consent_id' => $consent->id, 'mida_plan' => '[]',
                'attempts' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $oldToken = $consent->token;

        $this->correctEmail($proposal, $holder, 'corrigido@invalid.example')->assertSessionHasNoErrors();
        auth()->logout();
        $this->assertSame($oldToken, $consent->fresh()->token, 'controlo: a recusada não é rodada');

        $response = $this->get(route('public.rgpd.show', ['token' => $oldToken]))->assertOk();
        $response->assertInertia(fn ($page) => $page->where('state', $state)->where('clientData', null));
        $this->assertStringNotContainsString('corrigido@invalid.example', $response->getContent());
    }
}

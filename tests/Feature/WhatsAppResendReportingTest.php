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
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppUnmatchedMessage;
use App\Services\RgpdConsentWithdrawalService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What the "Reenviar" buttons tell the gestor, and what removing a titular
 * takes with it (LF-152).
 *
 * These three cases all share one shape: something happened to the client that
 * the screen did not report, or reported as its opposite. They are here and not
 * in the browser because reaching them for real means messaging a real handset.
 */
class WhatsAppResendReportingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The channel ships OFF (2026_09_24_120000): every test that exercises a
        // send has to turn it on, exactly as an admin does.
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

        Http::preventStrayRequests();

        config([
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token'           => 'EAAtest-access-token',
            'services.whatsapp.language'        => 'pt_PT',
        ]);

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        foreach (array_keys(config('services.whatsapp.templates')) as $key) {
            $type = EmailNotificationType::where('key', $key)->first();
            if ($type) {
                // 'user_related' + form_email is what the seeder really ships
                // for the client-facing types, and it is what makes the email
                // half actually reach the titular. With 'roles' (and no roles)
                // getRecipients returns nothing, every email "fails", and the
                // happy path can never be observed.
                EmailNotificationSetting::updateOrCreate(
                    ['email_notification_type_id' => $type->id],
                    [
                        'is_enabled'          => true,
                        'channel'             => 'both',
                        'recipient_type'      => 'user_related',
                        'user_related_field'  => 'form_email',
                    ]
                );
            }
        }
    }

    /**
     * Stub Meta's send endpoint.
     *
     * Called per test and never from setUp: Http::fake() MERGES stubs and the
     * first registered pattern wins, so a default installed in setUp silently
     * beats the failure stub a test registers later — the "refused send" case
     * then ran green against a 200 and proved nothing.
     */
    private function fakeMeta(int $status = 200): void
    {
        Http::fake([
            'graph.facebook.com/*' => $status === 200
                ? Http::response(['messages' => [['id' => 'wamid.OK']]], 200)
                : Http::response(['error' => ['message' => 'template paused']], $status),
        ]);
    }

    private function makeStatus(): ProposalStatus
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2,
            ])->save();
        }

        return $status;
    }

    /** @return array{0: Proposal, 1: AccountHolder, 2: User} */
    private function makeProcess(string $email = 'joana@teste.pt', string $phone = '912345678'): array
    {
        $manager = tap(User::factory()->create())->assignRole('CreditManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $this->makeStatus()->id,
            'creator_id' => $manager->id, 'stage' => 'RGPD enviado',
            'priority' => 'media', 'number' => '9100',
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição',
            'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Joana Martins',
            'email' => $email, 'phone_number' => $phone, 'nif' => '245678913',
            'whatsapp_opt_in' => true, 'first_holder' => true,
        ]);
        $holder->save();

        return [$proposal->fresh(), $holder->fresh(), $manager];
    }

    // -----------------------------------------------------------------
    // 1. A bad email no longer throws away the channel that still works
    // -----------------------------------------------------------------

    public function test_the_rgpd_resend_goes_by_whatsapp_when_the_email_is_unusable(): void
    {
        $this->fakeMeta();

        [$proposal, $holder, $manager] = $this->makeProcess(email: 'nao-e-um-email');

        $this->actingAs($manager)
            ->post(route('process.holder.rgpd-resend', [
                'proposalId' => $proposal->id, 'holderId' => $holder->id,
            ]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning');

        // The client was actually written to, on the one channel left open.
        $this->assertDatabaseHas('whatsapp_messages', [
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'type_key'          => 'rgpd_consent_request',
            'status'            => 'sent',
        ]);
    }

    public function test_the_warning_names_the_email_as_the_thing_still_to_fix(): void
    {
        $this->fakeMeta();

        [$proposal, $holder, $manager] = $this->makeProcess(email: 'nao-e-um-email');

        $this->actingAs($manager)->post(route('process.holder.rgpd-resend', [
            'proposalId' => $proposal->id, 'holderId' => $holder->id,
        ]));

        $warning = session('warning');
        $this->assertStringContainsString('não saiu', $warning);
        $this->assertStringContainsString('WhatsApp', $warning);
        // The whole point: it must stop the gestor clicking again.
        $this->assertStringContainsString('segundo WhatsApp', $warning);
    }

    public function test_a_bad_email_still_blocks_when_whatsapp_cannot_carry_it(): void
    {
        $this->fakeMeta();

        [$proposal, $holder, $manager] = $this->makeProcess(email: 'nao-e-um-email');
        $holder->forceFill(['whatsapp_opt_in' => false])->save();

        $this->actingAs($manager)
            ->post(route('process.holder.rgpd-resend', [
                'proposalId' => $proposal->id, 'holderId' => $holder->id,
            ]))
            ->assertSessionHasErrors('rgpd_resend');

        $this->assertDatabaseCount('whatsapp_messages', 0);
    }

    public function test_a_good_email_and_whatsapp_report_both_channels(): void
    {
        $this->fakeMeta();

        [$proposal, $holder, $manager] = $this->makeProcess();

        $this->actingAs($manager)->post(route('process.holder.rgpd-resend', [
            'proposalId' => $proposal->id, 'holderId' => $holder->id,
        ]))->assertSessionHas('success');

        $this->assertStringContainsString('por email e WhatsApp', (string) session('success'));
    }

    public function test_a_refused_whatsapp_is_never_claimed_as_delivered(): void
    {
        $this->fakeMeta(400);

        [$proposal, $holder, $manager] = $this->makeProcess();

        $this->actingAs($manager)->post(route('process.holder.rgpd-resend', [
            'proposalId' => $proposal->id, 'holderId' => $holder->id,
        ]))->assertSessionHas('success');

        // The email went; the WhatsApp did not, and the sentence must not say it did.
        $this->assertStringNotContainsString('WhatsApp', session('success'));
        $this->assertDatabaseHas('whatsapp_messages', [
            'proposal_id' => $proposal->id, 'status' => 'failed',
        ]);
    }

    // -----------------------------------------------------------------
    // 2. "The email failed" never again means "the client got nothing"
    // -----------------------------------------------------------------

    public function test_a_docs_resend_whose_email_fails_reports_the_whatsapp_that_went(): void
    {
        $this->fakeMeta();

        [$proposal, $holder, $manager] = $this->makeProcess(email: 'nao-e-um-email');

        // The docs request is only allowed once every holder has signed.
        ProposalRgpdConsent::create([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'client_name' => $holder->name, 'client_email' => $holder->email,
            'sent_at' => now(), 'signed_at' => now(),
        ]);

        $this->actingAs($manager)
            ->post(route('process.docs-request.resend', ['proposalId' => $proposal->id]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning');

        $this->assertDatabaseHas('whatsapp_messages', [
            'proposal_id' => $proposal->id,
            'type_key'    => 'funding_documents_request',
            'status'      => 'sent',
        ]);
    }

    public function test_a_docs_resend_that_reaches_nobody_is_still_an_error(): void
    {
        $this->fakeMeta();

        [$proposal, $holder, $manager] = $this->makeProcess(email: 'nao-e-um-email');
        $holder->forceFill(['whatsapp_opt_in' => false])->save();

        ProposalRgpdConsent::create([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'client_name' => $holder->name, 'client_email' => $holder->email,
            'sent_at' => now(), 'signed_at' => now(),
        ]);

        $this->actingAs($manager)
            ->post(route('process.docs-request.resend', ['proposalId' => $proposal->id]))
            ->assertSessionHasErrors('docs_resend');
    }

    // -----------------------------------------------------------------
    // 3. Removing a titular takes his WhatsApp trail with him
    // -----------------------------------------------------------------

    /** @return array{0: Proposal, 1: AccountHolder, 2: AccountHolder, 3: User} */
    private function makeProcessWithSecondHolder(string $secondPhone = '933333333'): array
    {
        [$proposal, $first, $manager] = $this->makeProcess();

        $second = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $first->funding_proposal_id,
            'name' => 'Paulo Ramos', 'email' => 'paulo@teste.pt',
            'phone_number' => $secondPhone, 'nif' => '212345678',
            'whatsapp_opt_in' => true, 'first_holder' => false,
            // Only a titular added mid-process may be removed again.
            'added_at' => now(), 'added_by_user_id' => $manager->id,
        ]);
        $second->save();

        return [$proposal->fresh(), $first->fresh(), $second->fresh(), $manager];
    }

    private function logMessage(Proposal $proposal, ?AccountHolder $holder, string $phone, string $body): WhatsAppMessage
    {
        $m = new WhatsAppMessage();
        $m->forceFill([
            'direction' => 'inbound', 'phone' => $phone, 'body' => $body,
            'status' => 'received', 'proposal_id' => $proposal->id,
            'account_holder_id' => $holder?->id, 'type_key' => null,
        ])->save();

        return $m->fresh();
    }

    public function test_removing_a_titular_anonymises_his_messages(): void
    {
        $this->fakeMeta();

        [$proposal, $first, $second, $manager] = $this->makeProcessWithSecondHolder();

        $his = $this->logMessage($proposal, $second, '+351933333333', 'Aqui vai o meu recibo');

        $this->actingAs($manager)
            ->delete(route('process.remove-holder', [
                'proposalId' => $proposal->id, 'holderId' => $second->id,
            ]))
            ->assertSessionHasNoErrors();

        $his->refresh();
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $his->body);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $his->phone);
    }

    public function test_the_remaining_titular_keeps_his_conversation(): void
    {
        $this->fakeMeta();

        [$proposal, $first, $second, $manager] = $this->makeProcessWithSecondHolder();

        $hers = $this->logMessage($proposal, $first, '+351912345678', 'Bom dia, tenho uma dúvida');

        $this->actingAs($manager)->delete(route('process.remove-holder', [
            'proposalId' => $proposal->id, 'holderId' => $second->id,
        ]));

        $hers->refresh();
        $this->assertSame('Bom dia, tenho uma dúvida', $hers->body);
        $this->assertSame('+351912345678', $hers->phone);
    }

    public function test_held_messages_from_his_number_are_swept_too(): void
    {
        $this->fakeMeta();

        [$proposal, $first, $second, $manager] = $this->makeProcessWithSecondHolder();

        $held = new WhatsAppUnmatchedMessage();
        $held->forceFill(['phone' => '+351933333333', 'body' => 'Olá?', 'wa_message_id' => 'wamid.HELD'])->save();

        $this->actingAs($manager)->delete(route('process.remove-holder', [
            'proposalId' => $proposal->id, 'holderId' => $second->id,
        ]));

        $held->refresh();
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $held->body);
    }

    public function test_a_shared_handset_keeps_the_held_messages_of_whoever_stays(): void
    {
        $this->fakeMeta();
        // A couple on one number: the held messages are not necessarily his, and
        // wiping them to settle his removal would destroy hers.
        [$proposal, $first, $second, $manager] = $this->makeProcessWithSecondHolder(secondPhone: '912345678');

        $held = new WhatsAppUnmatchedMessage();
        $held->forceFill(['phone' => '+351912345678', 'body' => 'Enviei agora', 'wa_message_id' => 'wamid.SHARED'])->save();

        $this->actingAs($manager)->delete(route('process.remove-holder', [
            'proposalId' => $proposal->id, 'holderId' => $second->id,
        ]));

        $held->refresh();
        $this->assertSame('Enviei agora', $held->body);
    }
}

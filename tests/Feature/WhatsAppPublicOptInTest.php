<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-152 — the WhatsApp opt-in given by the CLIENT himself.
 *
 * Until this, `whatsapp_opt_in` could only ever be set by a member of staff
 * ticking a box: the app asserted a consent instead of recording one.
 *
 * The public /financiamento form used to carry the box too. It no longer does:
 * since LF-100248 that form captures a LEAD, not a process — there is no holder
 * at that moment to consent, and the RGPD request only goes out later, when
 * someone converts the lead. The signing page is therefore the first place the
 * client can authorise the channel, and these tests cover it.
 *
 * What these tests are actually protecting:
 *   • the answer is stored AS GIVEN, with its provenance (where, when, what
 *     wording, from which address), so it can be demonstrated and not merely
 *     claimed;
 *   • ticking it NEVER gates a submission;
 *   • and — the sharp edge — an absent field means "leave alone" and never
 *     "withdraw". The opt-in is pre-existing stored state, unlike the marketing
 *     answer next to it, so a request that simply does not mention it must not
 *     silently take a live consent away.
 */
class WhatsAppPublicOptInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.default' => 'array']);

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        foreach ([
            ['funding-pending-validation', 'Pendente de Validação'],
            ['funding-rgpd-rejected', 'Recusado RGPD'],
        ] as [$slug, $name]) {
            if (!ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill([
                    'slug' => $slug, 'name' => $name, 'business_sector_id' => 2,
                ])->save();
            }
        }
    }

    private function latestHolder(): AccountHolder
    {
        return AccountHolder::latest('id')->firstOrFail();
    }

    // -----------------------------------------------------------------
    // Public RGPD signing page
    // -----------------------------------------------------------------

    public function test_the_signing_page_records_the_consent_as_given_there(): void
    {
        [$consent, $holder] = $this->makePendingConsent();

        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), $this->acceptPayload([
            'whatsapp_opt_in' => true,
        ]))->assertSessionHasNoErrors();

        $fresh = $holder->fresh();
        $this->assertTrue((bool) $fresh->whatsapp_opt_in);
        $this->assertSame(AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE, $fresh->whatsapp_opt_in_source);
        $this->assertSame(AccountHolder::WHATSAPP_CONSENT_TEXT, $fresh->whatsapp_opt_in_text);
        $this->assertNull($fresh->whatsapp_opt_in_by);
        $this->assertNotNull($fresh->whatsapp_opt_in_at);
    }

    /** Unticking the box on the signing page is the client's way back out. */
    public function test_unticking_on_the_signing_page_withdraws_the_consent(): void
    {
        [$consent, $holder] = $this->makePendingConsent(optIn: true, source: AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE);

        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), $this->acceptPayload([
            'whatsapp_opt_in' => false,
        ]))->assertSessionHasNoErrors();

        $fresh = $holder->fresh();
        $this->assertFalse((bool) $fresh->whatsapp_opt_in);
        foreach (['whatsapp_opt_in_at', 'whatsapp_opt_in_by', 'whatsapp_opt_in_source', 'whatsapp_opt_in_text', 'whatsapp_opt_in_ip'] as $column) {
            $this->assertNull($fresh->{$column}, "{$column} tem de sair com o consentimento que documenta");
        }
    }

    /**
     * The trap this whole validation rule exists for: a signing request that
     * simply does not carry the field — a cached page, a POST from outside the
     * browser — must not read as a withdrawal.
     */
    public function test_a_signature_without_the_field_leaves_a_standing_consent_alone(): void
    {
        [$consent, $holder] = $this->makePendingConsent(optIn: true, source: AccountHolder::WHATSAPP_SOURCE_STAFF);

        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), $this->acceptPayload())
            ->assertSessionHasNoErrors();

        $fresh = $holder->fresh();
        $this->assertTrue((bool) $fresh->whatsapp_opt_in, 'ausente significa «não mexer», nunca «retirar»');
        $this->assertSame(AccountHolder::WHATSAPP_SOURCE_STAFF, $fresh->whatsapp_opt_in_source);
    }

    public function test_an_explicit_null_is_refused_on_the_signing_page(): void
    {
        [$consent, $holder] = $this->makePendingConsent(optIn: true, source: AccountHolder::WHATSAPP_SOURCE_STAFF);

        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), $this->acceptPayload([
            'whatsapp_opt_in' => null,
        ]))->assertSessionHasErrors('whatsapp_opt_in');

        $this->assertTrue((bool) $holder->fresh()->whatsapp_opt_in, 'o consentimento tem de ficar de pé');
    }

    /** Re-confirming a consent already given is not a new consent. */
    public function test_signing_with_the_box_already_ticked_does_not_restamp_the_evidence(): void
    {
        [$consent, $holder] = $this->makePendingConsent(
            optIn: true,
            source: AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE,
            optInAt: now()->subMonth(),
        );
        $original = $holder->fresh()->whatsapp_opt_in_at;

        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), $this->acceptPayload([
            'whatsapp_opt_in' => true,
        ]))->assertSessionHasNoErrors();

        $fresh = $holder->fresh();
        $this->assertEquals(
            $original->toDateTimeString(),
            $fresh->whatsapp_opt_in_at->toDateTimeString(),
            'a data é o registo de QUANDO autorizou, não de quando voltou a passar pela página'
        );
        $this->assertSame(
            AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE,
            $fresh->whatsapp_opt_in_source,
            'voltar a assinar não reetiqueta um consentimento que o cliente já deu'
        );
    }

    /**
     * The team records the consent (so the RGPD request can go by WhatsApp),
     * then the client gives it himself on the signing page: the proof becomes
     * his, not "registado pela equipa".
     */
    public function test_a_team_recorded_consent_confirmed_by_the_client_becomes_his(): void
    {
        [$consent, $holder] = $this->makePendingConsent(
            optIn: true,
            source: AccountHolder::WHATSAPP_SOURCE_STAFF,
            optInAt: now()->subWeek(),
        );

        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), $this->acceptPayload([
            'whatsapp_opt_in' => true,
        ]))->assertSessionHasNoErrors();

        $fresh = $holder->fresh();
        $this->assertTrue((bool) $fresh->whatsapp_opt_in);
        $this->assertSame(AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE, $fresh->whatsapp_opt_in_source);
        $this->assertSame(AccountHolder::WHATSAPP_CONSENT_TEXT, $fresh->whatsapp_opt_in_text);
        $this->assertNull($fresh->whatsapp_opt_in_by);
        $this->assertTrue($fresh->whatsapp_opt_in_at->isToday(), 'a data passa a ser a da assinatura do cliente');
    }

    /** The page has to be told the current state, or it cannot render it. */
    public function test_the_signing_page_is_given_the_current_state_and_its_source(): void
    {
        [$consent] = $this->makePendingConsent(optIn: true, source: AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE);

        $this->get(route('public.rgpd.show', ['token' => $consent->token]))
            ->assertInertia(fn ($page) => $page
                ->where('whatsappOptIn.granted', true)
                ->where('whatsappOptIn.source', AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE));
    }

    // -----------------------------------------------------------------
    // Helpers
    /**
     * LF-100200 (varredura do #309, 28/09): num processo já retirado — e por
     * isso expurgado — o link público não escreve mais nada. Aceitar o
     * consentimento pendente (de um co-titular) reescrevia nome, NIF e
     * telefone; o opt-in do WhatsApp gravava a prova com o IP.
     */
    public function test_a_withdrawn_process_takes_no_acceptance_and_no_whatsapp_opt_in_from_the_public_link(): void
    {
        [$pending, $pendingHolder] = $this->makePendingConsent();
        [$signed, $signedHolder] = $this->makePendingConsent();
        $signed->forceFill(['signed_at' => now()->subDay()])->save();

        // Âncora: com o processo vivo, o opt-in pelo link assinado grava-se.
        $this->post(route('public.rgpd.whatsapp', ['token' => $signed->token]), ['whatsapp_opt_in' => true])
            ->assertSessionHasNoErrors();
        $this->assertTrue((bool) $signedHolder->fresh()->whatsapp_opt_in);
        $signedHolder->fresh()->forceFill(['whatsapp_opt_in' => false, 'whatsapp_opt_in_at' => null, 'whatsapp_opt_in_source' => null, 'whatsapp_opt_in_text' => null, 'whatsapp_opt_in_ip' => null])->save();

        Proposal::whereKey([$pending->proposal_id, $signed->proposal_id])->update(['stage' => 'Recusado RGPD']);

        $this->post(route('public.rgpd.accept', ['token' => $pending->token]), $this->acceptPayload())
            ->assertNotFound();
        $this->assertNull($pending->fresh()->signed_at);
        $this->assertNull($pending->fresh()->client_nif);

        $this->post(route('public.rgpd.whatsapp', ['token' => $signed->token]), ['whatsapp_opt_in' => true])
            ->assertNotFound();
        $this->assertFalse((bool) $signedHolder->fresh()->whatsapp_opt_in);
        $this->assertNull($signedHolder->fresh()->whatsapp_opt_in_ip);
    }

    /**
     * Mas RETIRAR a permissão continua possível num processo «Recusado RGPD»:
     * uma recusa ou um prazo expirado fecham o processo sem expurgo, o canal
     * pode ter ficado ligado, e retirar tem de ser tão fácil como dar.
     */
    public function test_the_whatsapp_opt_out_still_works_on_a_refused_process(): void
    {
        [$signed, $holder] = $this->makePendingConsent(optIn: true, source: AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE);
        $signed->forceFill(['signed_at' => now()->subDay()])->save();
        Proposal::whereKey($signed->proposal_id)->update(['stage' => 'Recusado RGPD']);
        $this->assertTrue((bool) $holder->fresh()->whatsapp_opt_in);

        $this->post(route('public.rgpd.whatsapp', ['token' => $signed->token]), ['whatsapp_opt_in' => false])
            ->assertRedirect();

        $fresh = $holder->fresh();
        $this->assertFalse((bool) $fresh->whatsapp_opt_in);
        $this->assertNull($fresh->whatsapp_opt_in_ip);
    }

    // -----------------------------------------------------------------

    private function acceptPayload(array $overrides = []): array
    {
        return array_merge([
            'name'           => 'Joana Martins',
            'email'          => 'joana@teste.pt',
            'nif'            => '245678913',
            'phone'          => '912345678',
            'terms_accepted' => true,
        ], $overrides);
    }

    /** @return array{0: ProposalRgpdConsent, 1: AccountHolder} */
    private function makePendingConsent(
        bool $optIn = false,
        ?string $source = null,
        $optInAt = null
    ): array {
        $proposal = new Proposal();
        $proposal->forceFill([
            'business_sector_id'   => 2,
            'proposal_status_id'   => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'stage'                => 'RGPD enviado',
        ])->save();

        $details = new FundingProposal();
        $details->forceFill([
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);
        $proposal->proposalDetails()->save($details);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id'    => $details->id,
            'name'                   => 'Joana Martins',
            'email'                  => 'joana@teste.pt',
            'phone_number'           => '912345678',
            'first_holder'           => true,
            'whatsapp_opt_in'        => $optIn,
            'whatsapp_opt_in_at'     => $optIn ? ($optInAt ?? now()->subDay()) : null,
            'whatsapp_opt_in_source' => $optIn ? $source : null,
            'whatsapp_opt_in_text'   => $optIn ? AccountHolder::WHATSAPP_CONSENT_TEXT : null,
            'whatsapp_opt_in_ip'     => $optIn ? '198.51.100.7' : null,
        ])->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_name'       => 'Joana Martins',
            'client_email'      => 'joana@teste.pt',
            'token'             => bin2hex(random_bytes(16)),
            'sent_at'           => now()->subDay(),
        ])->save();

        return [$consent->fresh(), $holder->fresh()];
    }

    // ---- Art. 7(3): retirar tem de ser tão fácil como dar -----------------

    /**
     * After signing, the client can drop the WhatsApp permission on its own.
     *
     * The only withdrawal this page offered cancelled the whole RGPD consent —
     * and with it the financing process. Someone who simply did not want the
     * messages any more had to blow up his own application to stop them. This
     * pins that the narrow withdrawal exists, clears the evidence with it, and
     * leaves the process and the signed consent alone.
     */
    public function test_the_client_can_withdraw_only_the_whatsapp_permission(): void
    {
        [$consent, $holder] = $this->makePendingConsent();
        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), $this->acceptPayload([
            'whatsapp_opt_in' => true,
        ]))->assertSessionHasNoErrors();

        $this->assertTrue((bool) $holder->fresh()->whatsapp_opt_in);

        $this->post(route('public.rgpd.whatsapp', ['token' => $consent->token]), ['whatsapp_opt_in' => false])
            ->assertRedirect(route('public.rgpd.show', ['token' => $consent->token]));

        $holder->refresh();
        $this->assertFalse((bool) $holder->whatsapp_opt_in);
        // Nothing may survive that still reads as a permission.
        $this->assertNull($holder->whatsapp_opt_in_at);
        $this->assertNull($holder->whatsapp_opt_in_source);
        $this->assertNull($holder->whatsapp_opt_in_text);
        $this->assertNull($holder->whatsapp_opt_in_ip);

        // The consent itself, and therefore the process, is untouched.
        $this->assertNotNull($consent->fresh()->signed_at);
    }

    /** And can grant it again later — the same control, the other way. */
    public function test_the_client_can_grant_it_again_after_withdrawing(): void
    {
        [$consent, $holder] = $this->makePendingConsent();
        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), $this->acceptPayload());

        $this->post(route('public.rgpd.whatsapp', ['token' => $consent->token]), ['whatsapp_opt_in' => true])
            ->assertRedirect();

        $holder->refresh();
        $this->assertTrue((bool) $holder->whatsapp_opt_in);
        $this->assertSame(AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE, $holder->whatsapp_opt_in_source);
        $this->assertNotNull($holder->whatsapp_opt_in_at);
    }

    /**
     * A consent that was never signed has no channel to speak of, and a page
     * showing that state must not be able to turn one on.
     */
    public function test_an_unsigned_consent_cannot_have_its_whatsapp_changed(): void
    {
        [$consent, $holder] = $this->makePendingConsent();

        $this->post(route('public.rgpd.whatsapp', ['token' => $consent->token]), ['whatsapp_opt_in' => true])
            ->assertNotFound();

        $this->assertFalse((bool) $holder->fresh()->whatsapp_opt_in);
    }

    /**
     * LF-100724 — uma retirada que acaba entre a verificação de entrada e a
     * escrita (corrida): o opt-in e o IP não voltam depois do expurgo. Simula-se
     * a retirada no instante em que a transação do pedido abre.
     */
    public function test_a_grant_racing_an_rgpd_withdrawal_writes_nothing_back(): void
    {
        [$consent, $holder] = $this->makePendingConsent();
        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), $this->acceptPayload());
        $this->post(route('public.rgpd.whatsapp', ['token' => $consent->token]), ['whatsapp_opt_in' => false]);
        $this->assertFalse((bool) $holder->fresh()->whatsapp_opt_in);

        $done = false;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use ($consent, &$done) {
            if ($done) {
                return;
            }
            $done = true;
            \Illuminate\Support\Facades\DB::table('proposals')->where('id', $consent->proposal_id)->update(['stage' => 'Recusado RGPD']);
        });

        $this->post(route('public.rgpd.whatsapp', ['token' => $consent->token]), ['whatsapp_opt_in' => true])
            ->assertNotFound();

        $this->assertTrue($done, 'a retirada simulada correu dentro do pedido');
        $holder->refresh();
        $this->assertFalse((bool) $holder->whatsapp_opt_in);
        $this->assertNull($holder->whatsapp_opt_in_ip);
    }
}

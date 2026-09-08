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
 * ticking a box: the app asserted a consent instead of recording one, and the
 * RGPD request — the first message of a process — could never go by WhatsApp
 * because at the moment it is dispatched nobody had authorised anything.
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

    private function financingPayload(array $overrides = []): array
    {
        return array_merge([
            'requested_capital' => 150000,
            'financing_type'    => 'Nova Aquisição',
            'client_name'       => 'Diogo Ferreira',
            'client_email'      => 'diogo.ferreira@example.com',
            'client_phone'      => '912345680',
        ], $overrides);
    }

    private function latestHolder(): AccountHolder
    {
        return AccountHolder::latest('id')->firstOrFail();
    }

    // -----------------------------------------------------------------
    // Public financing form
    // -----------------------------------------------------------------

    public function test_the_public_form_records_the_consent_with_its_provenance(): void
    {
        $this->post(route('financiamento.store'), $this->financingPayload([
            'whatsapp_opt_in' => true,
        ]))->assertSessionHasNoErrors();

        $holder = $this->latestHolder();

        $this->assertTrue((bool) $holder->whatsapp_opt_in);
        $this->assertNotNull($holder->whatsapp_opt_in_at, 'um consentimento sem data não se demonstra');
        $this->assertNull(
            $holder->whatsapp_opt_in_by,
            'numa rota pública não há utilizador autenticado — a origem é que identifica o acto'
        );
        $this->assertSame(AccountHolder::WHATSAPP_SOURCE_PUBLIC_FORM, $holder->whatsapp_opt_in_source);
        $this->assertSame(AccountHolder::WHATSAPP_CONSENT_TEXT, $holder->whatsapp_opt_in_text);
        $this->assertNotNull($holder->whatsapp_opt_in_ip);
    }

    public function test_not_ticking_the_box_leaves_no_consent_and_no_evidence(): void
    {
        $this->post(route('financiamento.store'), $this->financingPayload())
            ->assertSessionHasNoErrors();

        $holder = $this->latestHolder();

        $this->assertFalse((bool) $holder->whatsapp_opt_in);
        foreach (['whatsapp_opt_in_at', 'whatsapp_opt_in_by', 'whatsapp_opt_in_source', 'whatsapp_opt_in_text', 'whatsapp_opt_in_ip'] as $column) {
            $this->assertNull($holder->{$column}, "{$column} não pode ficar preenchido sem consentimento");
        }
    }

    /**
     * A financing request must never be refused over the WhatsApp box — the same
     * rule the marketing consent next to it already states. The unusable number
     * is surfaced to the team on the holder card instead.
     */
    public function test_an_unusable_phone_does_not_block_the_submission(): void
    {
        $this->post(route('financiamento.store'), $this->financingPayload([
            'client_phone'    => '600000000', // nine digits, not a Portuguese number
            'whatsapp_opt_in' => true,
        ]))->assertSessionHasNoErrors();

        $holder = $this->latestHolder();

        $this->assertTrue((bool) $holder->whatsapp_opt_in, 'a resposta do cliente guarda-se como ele a deu');
        $this->assertNull(
            PhoneNumber::toE164($holder->phone_number),
            'este é precisamente o caso que o cartão do titular tem de sinalizar'
        );
    }

    public function test_an_explicit_null_is_refused_on_the_public_form(): void
    {
        $this->post(route('financiamento.store'), $this->financingPayload([
            'whatsapp_opt_in' => null,
        ]))->assertSessionHasErrors('whatsapp_opt_in');

        $this->assertSame(0, Proposal::where('business_sector_id', 2)->count());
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
        [$consent, $holder] = $this->makePendingConsent(optIn: true, source: AccountHolder::WHATSAPP_SOURCE_PUBLIC_FORM);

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
            source: AccountHolder::WHATSAPP_SOURCE_PUBLIC_FORM,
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
            AccountHolder::WHATSAPP_SOURCE_PUBLIC_FORM,
            $fresh->whatsapp_opt_in_source,
            'assinar o RGPD não reetiqueta a origem de um consentimento dado noutro sítio'
        );
    }

    /** The page has to be told the current state, or it cannot render it. */
    public function test_the_signing_page_is_given_the_current_state_and_its_source(): void
    {
        [$consent] = $this->makePendingConsent(optIn: true, source: AccountHolder::WHATSAPP_SOURCE_PUBLIC_FORM);

        $this->get(route('public.rgpd.show', ['token' => $consent->token]))
            ->assertInertia(fn ($page) => $page
                ->where('whatsappOptIn.granted', true)
                ->where('whatsappOptIn.source', AccountHolder::WHATSAPP_SOURCE_PUBLIC_FORM));
    }

    // -----------------------------------------------------------------
    // Helpers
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
}

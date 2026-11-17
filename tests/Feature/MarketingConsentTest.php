<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\Lead;
use App\Models\MarketingConsent;
use App\Models\Proposal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-255 — the marketing-communications checkbox on the public forms.
 *
 * What matters legally is not that the box exists but that the answer is stored
 * as given: an opt-in only when actually ticked, a decline recorded when not,
 * and the submission going through either way.
 */
class MarketingConsentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // ContactController refuses to run without a configured recipient and
        // bails out early on the "log" mail driver.
        config([
            'mail.contact.contact' => 'geral@lfimovida.pt',
            'mail.default' => 'array',
        ]);
    }

    private function contactPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Ana Silva',
            'phone' => '912345678',
            'email' => 'Ana.Silva@Example.com',
            'message' => 'Gostaria de mais informações.',
        ], $overrides);
    }

    public function test_contact_form_records_an_opt_in_when_the_box_is_ticked(): void
    {
        $this->post(route('contact.store'), $this->contactPayload([
            'marketing_consent' => true,
        ]))->assertRedirect(route('about'));

        $consent = MarketingConsent::latestFor('ana.silva@example.com');

        $this->assertNotNull($consent);
        $this->assertTrue($consent->consented);
        $this->assertNotNull($consent->consented_at);
        $this->assertSame(MarketingConsent::SOURCE_CONTACT, $consent->source);
        $this->assertSame('Ana Silva', $consent->name);
        // The wording shown is stored so an old consent stays evidenced.
        $this->assertSame(MarketingConsent::CONSENT_TEXT, $consent->consent_text);
    }

    public function test_contact_form_records_a_decline_when_the_box_is_left_unticked(): void
    {
        $this->post(route('contact.store'), $this->contactPayload([
            'marketing_consent' => false,
        ]))->assertRedirect(route('about'));

        $consent = MarketingConsent::latestFor('ana.silva@example.com');

        $this->assertNotNull($consent, 'A decline must be recorded too — it doubles as a suppression list.');
        $this->assertFalse($consent->consented);
        $this->assertNull($consent->consented_at);
    }

    public function test_contact_form_still_submits_when_the_field_is_absent_entirely(): void
    {
        // Consent is optional: omitting it must never be a validation error, and
        // must never be read as a yes.
        $this->post(route('contact.store'), $this->contactPayload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('about'));

        $this->assertFalse(MarketingConsent::latestFor('ana.silva@example.com')->consented);
    }

    public function test_recruitment_form_links_the_consent_to_the_candidate(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private'); // LF-319: the form now carries a CV
        $this->post(route('recrutamento.store'), [
            'nomeCompleto' => 'Bruno Costa',
            'email' => 'bruno.costa@gmail.com',
            'contacto' => '+351912345678',
            'localidade' => 'Lisboa',
            'curriculo' => \Illuminate\Http\UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n%%EOF\n"),
            'marketing_consent' => true,
        ])->assertSessionHasNoErrors();

        $candidate = AcademyCandidate::where('email', 'bruno.costa@gmail.com')->firstOrFail();
        $consent = MarketingConsent::latestFor('bruno.costa@gmail.com');

        $this->assertNotNull($consent);
        $this->assertTrue($consent->consented);
        $this->assertSame(MarketingConsent::SOURCE_RECRUITMENT, $consent->source);
        $this->assertTrue($consent->consentable->is($candidate));
    }

    public function test_recruitment_form_defaults_to_no_consent(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private'); // LF-319: the form now carries a CV
        $this->post(route('recrutamento.store'), [
            'nomeCompleto' => 'Carla Dias',
            'email' => 'carla.dias@gmail.com',
            'contacto' => '+351912345679',
            'localidade' => 'Lisboa',
            'curriculo' => \Illuminate\Http\UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n%%EOF\n"),
        ])->assertSessionHasNoErrors();

        $this->assertFalse(MarketingConsent::latestFor('carla.dias@gmail.com')->consented);
    }

    public function test_financing_form_links_the_consent_to_the_lead(): void
    {
        // LF-100248 — the financing form creates a lead, not a process, so the
        // consent row points at the lead.
        $this->post(route('financiamento.store'), [
            'requested_capital' => 150000,
            'financing_type' => 'Nova Aquisição',
            'client_name' => 'Diogo Ferreira',
            'client_email' => 'Diogo.Ferreira@Example.com',
            'client_phone' => '912345680',
            'marketing_consent' => true,
        ])->assertSessionHasNoErrors();

        $lead = Lead::where('email', 'diogo.ferreira@example.com')->firstOrFail();
        $consent = MarketingConsent::latestFor('diogo.ferreira@example.com');

        $this->assertNotNull($consent);
        $this->assertTrue($consent->consented);
        $this->assertSame(MarketingConsent::SOURCE_FINANCING, $consent->source);
        $this->assertTrue($consent->consentable->is($lead));
        $this->assertSame(0, Proposal::count());
    }

    public function test_consent_is_never_inferred_from_a_previous_submission(): void
    {
        $this->post(route('contact.store'), $this->contactPayload([
            'marketing_consent' => true,
        ]));

        $this->post(route('contact.store'), $this->contactPayload([
            'marketing_consent' => false,
        ]));

        // Both answers are kept, and the newest one is what counts.
        $this->assertSame(2, MarketingConsent::where('email', 'ana.silva@example.com')->count());
        $this->assertFalse(MarketingConsent::latestFor('ana.silva@example.com')->consented);
    }

    /**
     * The front end is where "never pre-checked" can silently break, and there
     * is no JS test runner here — so guard the two properties that make it true
     * by reading the source. Cheap, but it catches the change that matters: a
     * default flipped to true would turn every submission into a fabricated
     * opt-in, and nothing else in the suite would notice.
     */
    public function test_the_checkbox_component_cannot_default_to_checked(): void
    {
        $component = file_get_contents(resource_path('js/Components/MarketingConsentCheckbox.jsx'));

        // Controlled by the parent, and an absent/undefined prop resolves to
        // false rather than to a truthy default.
        $this->assertStringContainsString('checked={checked === true}', $component);

        // defaultChecked would make it tick itself regardless of parent state.
        $this->assertStringNotContainsString('defaultChecked', $component);
    }

    public static function publicFormSources(): array
    {
        return [
            'contacto' => ['js/Pages/About.jsx'],
            'recrutamento' => ['js/Pages/Recrutamento.jsx'],
            'financiamento' => ['js/Pages/Financiamento.jsx'],
            'simulador vida pleno' => ['js/Components/Simulator/SimulatorVP.jsx'],
            'simulador vida habitação' => ['js/Components/Simulator/SimulatorVH.jsx'],
            'simulador saúde' => ['js/Components/Simulator/SimulatorHealth.jsx'],
            'simulador acidentes pessoais' => ['js/Components/Simulator/SimulatorPersonalAccidents.jsx'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publicFormSources')]
    public function test_every_public_form_starts_the_consent_unchecked(string $source): void
    {
        $form = file_get_contents(resource_path($source));

        $this->assertStringContainsString(
            'marketing_consent: false',
            $form,
            "{$source} must initialise marketing_consent to false — a pre-ticked box is not consent.",
        );
        $this->assertStringNotContainsString('marketing_consent: true', $form);
    }

    public function test_email_is_normalised_so_one_person_is_one_identity(): void
    {
        $this->post(route('contact.store'), $this->contactPayload([
            'email' => '  MiXeD.Case@Example.COM ',
            'marketing_consent' => true,
        ]));

        $this->assertDatabaseHas('marketing_consents', [
            'email' => 'mixed.case@example.com',
            'consented' => true,
        ]);
    }
}

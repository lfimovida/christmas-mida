<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * LF-100144 — the public simulator routes are unauthenticated, CSRF-exempt and
 * unthrottled, and the body they receive is the simulator form: name, NIF, date
 * of birth, profession and the health questionnaire (Art. 9 RGPD). None of it
 * may reach laravel.log, which has its own retention, its own backups and its
 * own readers, and which the RGPD purge routine cannot reach.
 *
 * The assertions read the log file that was actually written, rather than a
 * spy, because the thing being tested is what lands on disk.
 */
class SimulatorLogPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private string $logPath;

    /** Values that must never appear in the log. */
    private const NIF          = '512345678';
    private const BIRTH_DATE   = '1978-04-17';
    private const HOLDER_NAME  = 'Aurelio Nascimento Peixoto';
    private const EMAIL        = 'aurelio.peixoto@example.invalid';
    private const PHONE        = '912345678';

    protected function setUp(): void
    {
        parent::setUp();

        // Route the whole application log into a file this test owns.
        $this->logPath = storage_path('logs/simulator-log-privacy-test.log');
        @unlink($this->logPath);

        config([
            'logging.default'                    => 'privacy_test',
            'logging.channels.privacy_test'      => [
                'driver' => 'single',
                'path'   => $this->logPath,
                'level'  => 'debug',
            ],
        ]);

        Http::fake([
            '*authentication/authenticate*' => Http::response(['token' => 'fake-token'], 200),
            '*' => Http::response([
                'premium'  => 12.34,
                'coverage' => 50000,
            ], 200),
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->logPath);
        parent::tearDown();
    }

    private function logContents(): string
    {
        $this->assertFileExists($this->logPath, 'The simulation request wrote nothing to the log at all.');

        return (string) file_get_contents($this->logPath);
    }

    private function vpPayload(): array
    {
        return [
            'numberOfInsurances'        => 1,
            'birthDay1Insurance'        => self::BIRTH_DATE,
            'capital'                   => 150000,
            'deadLine'                  => 30,
            'policyHolderName'          => self::HOLDER_NAME,
            'policyHolderNIF'           => self::NIF,
            'policyHolderNIFIsForeign'  => false,
            'profession'                => 'Enfermeiro',
            'email'                     => self::EMAIL,
            'phone'                     => self::PHONE,
        ];
    }

    public function test_public_vp_simulation_does_not_write_client_data_to_the_log(): void
    {
        $this->post(route('simulate-vp-public'), $this->vpPayload());

        $log = $this->logContents();

        $this->assertStringNotContainsString(self::NIF, $log, 'The client NIF was written to laravel.log.');
        $this->assertStringNotContainsString(self::BIRTH_DATE, $log, 'The client date of birth was written to laravel.log.');
        $this->assertStringNotContainsString(self::HOLDER_NAME, $log, 'The client name was written to laravel.log.');
        $this->assertStringNotContainsString(self::EMAIL, $log, 'The client email was written to laravel.log.');
        $this->assertStringNotContainsString(self::PHONE, $log, 'The client phone number was written to laravel.log.');
        $this->assertStringNotContainsString('Enfermeiro', $log, 'The client profession was written to laravel.log.');
    }

    public function test_public_vp_simulation_still_logs_the_simulation_type_and_shape(): void
    {
        $this->post(route('simulate-vp-public'), $this->vpPayload());

        $log = $this->logContents();

        // The diagnostic value has to survive: which simulator ran, which
        // fields the browser sent, and the non-identifying quote parameters.
        $this->assertStringContainsString('VP Public Simulation Request', $log);
        $this->assertStringContainsString('policyHolderNIF', $log, 'Field names are the diagnostic and must still be logged.');
        $this->assertStringContainsString('birthDay1Insurance', $log);
        $this->assertStringContainsString('field_count', $log);
        $this->assertStringContainsString('150000', $log, 'The allowlisted capital should still be logged by value.');
    }

    public function test_public_health_simulation_does_not_write_the_health_questionnaire_to_the_log(): void
    {
        $this->post(route('simulate-health-public'), [
            'birthDate'        => self::BIRTH_DATE,
            'policyHolderNIF'  => self::NIF,
            'policyHolderName' => self::HOLDER_NAME,
            'policyHolderAge'  => 47,
            'amount'           => 25000,
            'email'            => self::EMAIL,
            'quoteQuestions'   => [
                ['questionId' => 1, 'answer' => 'SIM_TEM_DIABETES'],
                ['questionId' => 2, 'answer' => 'FUMADOR_HA_20_ANOS'],
            ],
        ]);

        $log = $this->logContents();

        $this->assertStringNotContainsString(self::NIF, $log);
        $this->assertStringNotContainsString(self::BIRTH_DATE, $log);
        $this->assertStringNotContainsString(self::HOLDER_NAME, $log);
        $this->assertStringNotContainsString('SIM_TEM_DIABETES', $log, 'A health-questionnaire answer (Art. 9 RGPD) was written to laravel.log.');
        $this->assertStringNotContainsString('FUMADOR_HA_20_ANOS', $log, 'A health-questionnaire answer (Art. 9 RGPD) was written to laravel.log.');

        $this->assertStringContainsString('Health Public Simulation Request', $log);
    }

    /**
     * LF-100177 added a 422 path (validateHealthRequest) in front of the four
     * health endpoints. A rejected request is still the visitor's form: the
     * ages, the NIF and the contact must not land in the log on that path
     * either (revisão #272).
     */
    public function test_a_rejected_health_simulation_does_not_write_the_form_to_the_log(): void
    {
        $response = $this->postJson(route('simulate-health-public'), [
            'policyHolderNIF'          => self::NIF,
            'policyHolderNIFIsForeign' => false,
            'policyHolderAge'          => '67',
            'amount'                   => '0',
            'houseHolders'             => [['age' => '15', 'relationship' => '2']],
            'email'                    => self::EMAIL,
            'phone'                    => self::PHONE,
            'marketing_consent'        => false,
        ]);

        $response->assertStatus(422);

        $log = $this->logContents();

        $this->assertStringNotContainsString(self::NIF, $log, 'The NIF was written to laravel.log on the 422 path.');
        $this->assertStringNotContainsString(self::EMAIL, $log, 'The email was written to laravel.log on the 422 path.');
        $this->assertStringNotContainsString(self::PHONE, $log, 'The phone was written to laravel.log on the 422 path.');
        $this->assertStringNotContainsString('"67"', $log, 'The policyholder age was written to laravel.log on the 422 path.');
        $this->assertStringNotContainsString('"15"', $log, 'A household member age was written to laravel.log on the 422 path.');

        $this->assertStringContainsString('Health Public Simulation Request', $log);
    }

    public function test_public_personal_accidents_simulation_does_not_write_client_data_to_the_log(): void
    {
        $this->post(route('simulate-personal-accidents-public'), [
            'birthday'         => self::BIRTH_DATE,
            'policyHolderNIF'  => self::NIF,
            'policyHolderName' => self::HOLDER_NAME,
            'professionCode'   => 42,
            'payment'          => 1,
            'quoteQuestions'   => [
                ['questionId' => 7, 'answer' => 'DOENCA_CARDIACA'],
            ],
        ]);

        $log = $this->logContents();

        $this->assertStringNotContainsString(self::NIF, $log);
        $this->assertStringNotContainsString(self::BIRTH_DATE, $log);
        $this->assertStringNotContainsString(self::HOLDER_NAME, $log);
        $this->assertStringNotContainsString('DOENCA_CARDIACA', $log, 'A health-questionnaire answer (Art. 9 RGPD) was written to laravel.log.');

        $this->assertStringContainsString('Personal Accidents Public Simulation Request', $log);
    }

    /**
     * The recruitment form is the other public, unauthenticated route that used
     * to log its whole body.
     *
     * NOTE: its validation uses `email:rfc,dns` and libphonenumber, so the
     * fixture has to be a domain with a real MX record and a number that really
     * parses — a `.invalid` address, a bare national number, or even
     * `example.com` (which publishes a null MX) is rejected before the
     * controller runs, and the assertions would then pass vacuously.
     * Nothing is actually sent: phpunit.xml pins MAIL_MAILER=array.
     */
    public function test_public_recruitment_form_does_not_write_the_candidate_to_the_log(): void
    {
        $candidateEmail = 'candidatura.teste.rgpd@lfimovida.pt';
        $candidatePhone = '+351912345678';

        // The `dns` half of the rule does a live MX lookup, so this route
        // cannot be exercised at all without working DNS. Skip loudly rather
        // than let the assertions below pass on an empty request.
        if (!checkdnsrr('lfimovida.pt', 'MX')) {
            $this->markTestSkipped('recrutamento.store validates email with `dns`, and DNS is not resolving here.');
        }

        \Illuminate\Support\Facades\Storage::fake('private'); // LF-319: the form now carries a CV
        $response = $this->post(route('recrutamento.store'), [
            'nomeCompleto' => self::HOLDER_NAME,
            'email'        => $candidateEmail,
            'contacto'     => $candidatePhone,
            'localidade' => 'Lisboa',
            'curriculo' => \Illuminate\Http\UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n%%EOF\n"),
        ]);

        $response->assertSessionHasNoErrors();

        $log = $this->logContents();

        $this->assertStringNotContainsString(self::HOLDER_NAME, $log, 'The candidate name was written to laravel.log.');
        $this->assertStringNotContainsString($candidateEmail, $log, 'The candidate email was written to laravel.log.');
        $this->assertStringNotContainsString($candidatePhone, $log, 'The candidate phone number was written to laravel.log.');

        $this->assertStringContainsString('Recruitment form submitted', $log);
    }
}

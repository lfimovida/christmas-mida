<?php

namespace Tests\Feature;

use App\Http\Controllers\ProcessManagementController;
use App\Models\AccountHolder;
use App\Services\Mida\MidaToolRegistry;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-101113 — o 2.º titular não pode ter o email do 1.º em nenhum caminho de
 * criação: cada titular recebe o seu pedido de consentimento RGPD nesse email.
 * O assistente clássico já recusava no passo do 2.º titular (LF-101112); faltavam
 * o «Criar processo» da gestão, a Mida (create_credit_process, que usa o mesmo
 * store) e a emissão final do assistente quando o 1.º titular é editado depois.
 */
class CreditHolderEmailDifferentTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpProcessEmail();
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);
        Mail::fake();
    }

    private static function payload(array $over = []): array
    {
        return array_merge([
            'requested_capital' => 180000,
            'client_name' => 'Rui Tavares',
            'client_birth_date' => '1985-04-10',
            'client_email' => 'rui.tavares@cliente.test',
            'client_phone' => '912000201',
            'has_second_holder' => true,
            'second_holder_name' => 'Marta Tavares',
            'second_holder_birth_date' => '1987-08-22',
            'second_holder_email' => 'Rui.Tavares@Cliente.test',
            'second_holder_phone' => '912000202',
        ], $over);
    }

    public function test_the_manager_create_refuses_the_1st_holders_email_for_the_2nd_in_any_case(): void
    {
        $manager = $this->staff('CreditManager', 'create-same-email@synthetic.test');

        $this->actingAs($manager)->post(route('process.store'), self::payload())
            ->assertSessionHasErrors(['second_holder_email' => ProcessManagementController::SAME_HOLDER_EMAIL_MESSAGE]);

        $this->assertSame(0, AccountHolder::count(), 'nothing is created');
    }

    public function test_the_manager_create_with_two_emails_creates_both_holders(): void
    {
        $manager = $this->staff('CreditManager', 'create-two-emails@synthetic.test');

        $this->actingAs($manager)->post(route('process.store'), self::payload(['second_holder_email' => 'marta.tavares@cliente.test']))
            ->assertSessionDoesntHaveErrors();

        $this->assertEqualsCanonicalizing(
            ['rui.tavares@cliente.test', 'marta.tavares@cliente.test'],
            AccountHolder::pluck('email')->all()
        );
    }

    public function test_mida_refuses_before_the_preview(): void
    {
        $user = $this->staff('CEO', 'mida-same-email@synthetic.test');
        $this->actingAs($user);

        $result = app(MidaToolRegistry::class)->execute('create_credit_process', self::payload(['dry_run' => true]), $user);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString(ProcessManagementController::SAME_HOLDER_EMAIL_MESSAGE, $result['content']);
        $this->assertStringNotContainsString('CRIAR um novo processo', $result['content'], 'no confirmation is offered');
    }

    public function test_mida_previews_two_different_emails(): void
    {
        $user = $this->staff('CEO', 'mida-two-emails@synthetic.test');
        $this->actingAs($user);

        $result = app(MidaToolRegistry::class)->execute('create_credit_process', self::payload(['second_holder_email' => 'marta.tavares@cliente.test', 'dry_run' => true]), $user);

        $this->assertTrue($result['ok'], $result['content']);
        $this->assertStringContainsString('CRIAR um novo processo', $result['content']);
    }

    private function emitWith(string $firstEmail, string $secondEmail)
    {
        $consultant = $this->staff('Consultant', 'emit-'.md5($firstEmail.$secondEmail).'@synthetic.test');
        $holder = fn (string $name, string $email) => ['name' => $name, 'birth_date' => '1990-01-01', 'email' => $email, 'phone_number' => '912000203'];

        return $this->actingAs($consultant)->withSession(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 2],
                // holder 1 edited back to holder 2's email after holder 2 was posted
                'proposal.first-holder' => $holder('Rui Tavares', $firstEmail) + ['add_next_holder' => true],
                'proposal.second-holder' => $holder('Marta Tavares', $secondEmail),
            ],
            'current_route' => 'proposal.funding-emit',
            'previous_route' => 'proposal.funding-details',
            'creator_id' => $consultant->id,
        ]])->postJson(route('proposal.funding-emit-post'));
    }

    /** t44 LOW: the same back-edit is caught one step earlier, on funding details. */
    public function test_funding_details_sends_a_shared_email_back_to_the_2nd_holder_step(): void
    {
        $consultant = $this->staff('Consultant', 'details-same-email@synthetic.test');
        $holder = fn (string $name, string $email) => ['name' => $name, 'birth_date' => '1990-01-01', 'email' => $email, 'phone_number' => '912000204'];
        $session = fn (string $first) => ['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 2],
                'proposal.first-holder' => $holder('Rui Tavares', $first) + ['add_next_holder' => true],
                'proposal.second-holder' => $holder('Marta Tavares', 'marta@cliente.test'),
            ],
            'current_route' => 'proposal.funding-details',
            'previous_route' => 'proposal.second-holder',
            'creator_id' => $consultant->id,
        ]];

        $this->actingAs($consultant)->withSession($session('Marta@Cliente.test'))
            ->post(route('proposal.funding-details-post'), ['requested_capital' => 150000])
            ->assertRedirect(route('proposal.second-holder'))
            ->assertSessionHasErrors(['email' => ProcessManagementController::SAME_HOLDER_EMAIL_MESSAGE]);
        $this->assertArrayNotHasKey('proposal.funding-details', session('proposal')['steps']);

        $this->actingAs($consultant)->withSession($session('rui@cliente.test'))
            ->post(route('proposal.funding-details-post'), ['requested_capital' => 150000])
            ->assertRedirect(route('proposal.funding-cc-upload'));
    }

    public function test_the_wizard_emit_refuses_one_email_for_both_holders(): void
    {
        $this->emitWith('marta@cliente.test', 'Marta@Cliente.test')
            ->assertStatus(422)
            ->assertJson(['error' => ProcessManagementController::SAME_HOLDER_EMAIL_MESSAGE]);

        $this->assertSame(0, AccountHolder::count());
    }

    public function test_the_wizard_emit_does_not_stop_two_different_emails_on_this_rule(): void
    {
        $response = $this->emitWith('rui@cliente.test', 'marta@cliente.test');

        // It fails further on (no funding details in this session); never on this rule.
        $this->assertStringNotContainsString(ProcessManagementController::SAME_HOLDER_EMAIL_MESSAGE, (string) $response->getContent());
        $this->assertStringNotContainsString(ProcessManagementController::SAME_HOLDER_EMAIL_MESSAGE, json_encode(session('errors')?->getBag('default')->all() ?? []));
    }
}

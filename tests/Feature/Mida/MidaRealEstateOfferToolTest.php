<?php

namespace Tests\Feature\Mida;

use App\Models\RealEstateOffer;
use App\Models\RealEstateProcess;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1830 (LF-1825, imobiliário) — add_real_estate_offer: «Registar proposta»
 * do processo de Imobiliário, com o âmbito da página (visibleTo), a regra da
 * própria ação (storeOffer → canEdit 'offers') e o bloqueio da etapa
 * (offersBlockReason), tudo antes da pré-visualização.
 */
class MidaRealEstateOfferToolTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        $this->process = $this->makeAdvertisedProcess($this->consultant);
    }

    /** @return array{0: bool, 1: array} */
    private function tool(User $user, array $args): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute('add_real_estate_offer', $args, $user);

        return [$result['ok'], json_decode($result['content'], true) ?? []];
    }

    private function offered(User $user): bool
    {
        $names = array_map(fn ($d) => $d['function']['name'] ?? $d['name'] ?? null, app(MidaToolRegistry::class)->definitionsForUser($user));

        return in_array('add_real_estate_offer', $names, true);
    }

    private function offer(array $extra = []): array
    {
        return $extra + ['process' => $this->process->number, 'buyer_name' => 'João Comprador SINTETICO', 'amount' => 225000];
    }

    public function test_offered_only_to_whoever_opens_the_real_estate_processes(): void
    {
        $this->assertTrue($this->offered($this->consultant));
        $this->assertTrue($this->offered($this->userWithRole('RealEstateManager')));
        $this->assertFalse($this->offered($this->userWithRole('CreditManager')), 'CreditManager does not open /imobiliario/processos');
        $this->assertTrue(app(MidaToolRegistry::class)->isWriteTool('add_real_estate_offer'));
    }

    public function test_dry_run_previews_and_writes_nothing(): void
    {
        [$ok, $data] = $this->tool($this->consultant, $this->offer(['dry_run' => true]));

        $this->assertTrue($ok, json_encode($data));
        $this->assertTrue($data['dry_run']);
        $this->assertStringContainsString('João Comprador SINTETICO', json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, RealEstateOffer::count());
    }

    public function test_missing_buyer_or_amount_is_asked_not_invented(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['process' => $this->process->number, 'dry_run' => true]);

        $this->assertTrue($ok);
        $this->assertSame('missing_fields', $data['status']);
        $this->assertEqualsCanonicalizing(['buyer_name', 'amount'], array_column($data['missing_fields'], 'field'));
        $this->assertSame(0, RealEstateOffer::count());
    }

    public function test_confirmed_write_registers_the_offer_as_the_person_like_the_screen(): void
    {
        [$ok, $data] = $this->tool($this->consultant, $this->offer(['buyer_email' => 'joao@example.test', 'wants_our_credit' => true, 'dry_run' => false]));

        $this->assertTrue($ok, json_encode($data));
        $offer = $this->process->offers()->sole();
        $this->assertSame('João Comprador SINTETICO', $offer->buyer_name);
        $this->assertEquals(225000, (float) $offer->amount);
        $this->assertTrue((bool) $offer->wants_our_credit);
        $this->assertSame(RealEstateOffer::SOURCE_CONSULTANT, $offer->source);
        $this->assertSame($this->consultant->id, (int) $offer->registered_by);
        $this->assertSame('registada', $offer->status());
    }

    public function test_by_id_works_too(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['process' => (string) $this->process->id] + $this->offer(['dry_run' => false]));

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame(1, $this->process->offers()->count());
    }

    public function test_a_process_the_person_does_not_see_is_not_found_and_not_named(): void
    {
        $other = $this->userWithRole('Consultant');

        foreach ([$this->process->number, (string) $this->process->id] as $ref) {
            foreach ([true, false] as $dry) {
                [$ok, $data] = $this->tool($other, ['process' => $ref] + $this->offer(['dry_run' => $dry]));
                $this->assertFalse($ok);
                $this->assertSame('Processo de Imobiliário não encontrado ou sem acesso.', $data['error'] ?? null);
            }
        }
        $this->assertSame(0, RealEstateOffer::count());
    }

    public function test_a_role_that_sees_but_may_not_manage_offers_is_refused_like_the_screen(): void
    {
        // The Financial Director sees every process (SEE_ALL_ROLES) but canEdit refuses her.
        $director = $this->userWithRole('FinancialDirector');
        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($director, $this->offer(['dry_run' => $dry]));
            $this->assertFalse($ok);
            $this->assertSame('Não tem permissão para registar propostas de compra neste processo de Imobiliário.', $data['error'] ?? null);
        }
        $this->actingAs($director)->post(route('real-estate.process.store-offer', ['id' => $this->process->id]), ['buyer_name' => 'X', 'amount' => 1])->assertForbidden();
        $this->assertSame(0, RealEstateOffer::count());
    }

    public function test_before_the_advertising_stage_the_screens_sentence_refuses_before_the_preview(): void
    {
        $early = $this->makeProcess($this->consultant); // «Novo», sem RGPD nem contrato
        $expected = $early->offersBlockReason();
        $this->assertNotNull($expected);

        [$ok, $data] = $this->tool($this->consultant, ['process' => (string) $early->id] + $this->offer(['dry_run' => true]));

        $this->assertFalse($ok);
        $this->assertSame($expected, $data['error'] ?? null);
        $this->assertSame(0, RealEstateOffer::count());
    }

    /** t3z (MED) — «250.000» é 250 mil: lido como tal, mostrado como tal, gravado como tal. */
    public function test_a_pt_pt_amount_is_read_once_previewed_as_read_and_stored_the_same(): void
    {
        [$ok, $data] = $this->tool($this->consultant, $this->offer(['amount' => '250.000', 'dry_run' => true]));
        $this->assertTrue($ok, json_encode($data));
        $this->assertStringContainsString('250 000,00 €', json_encode($data, JSON_UNESCAPED_UNICODE));

        foreach (['250.000' => 250000.0, '250.000,50' => 250000.5, '1500,5' => 1500.5, 225000 => 225000.0] as $given => $stored) {
            [$ok, $data] = $this->tool($this->consultant, $this->offer(['amount' => $given, 'dry_run' => false]));
            $this->assertTrue($ok, json_encode($data));
            $this->assertEquals($stored, (float) $this->process->offers()->latest('id')->value('amount'), "amount {$given}");
        }
    }

    public function test_an_amount_with_more_than_one_reading_is_refused_before_the_preview(): void
    {
        foreach (['1e5', '250,000', '250000.555', 'duzentos mil', '-100', 0] as $amount) {
            [$ok, $data] = $this->tool($this->consultant, $this->offer(['amount' => $amount, 'dry_run' => true]));
            $this->assertFalse($ok, "amount {$amount}");
            $this->assertStringContainsString('Valor da proposta inválido', $data['error'] ?? '', "amount {$amount}");
        }
        $this->assertSame(0, RealEstateOffer::count());
    }

    public function test_the_screens_validation_still_applies(): void
    {
        [$ok] = $this->tool($this->consultant, $this->offer(['buyer_email' => 'nao-e-email', 'dry_run' => false]));

        $this->assertFalse($ok);
        $this->assertSame(0, RealEstateOffer::count());
    }
}

<?php

namespace Tests\Feature\Mida;

use App\Models\House;
use App\Models\RealEstateProcess;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1833 (LF-1825, imobiliário) — create_real_estate_process: «Criar
 * processo» de Imobiliário, oferecido a quem abre o módulo, com a regra do
 * ecrã para ligar um imóvel existente (attachableHousesQuery) antes da
 * pré-visualização, o que falta perguntado, preço/área com uma só leitura e
 * a escrita pela ação real (store), sempre em nome de quem pede.
 */
class MidaCreateRealEstateProcessToolTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private const TOOL = 'create_real_estate_process';

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
    }

    /** @return array{0: bool, 1: array} */
    private function tool(User $user, array $args): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute(self::TOOL, $args, $user);

        return [$result['ok'], json_decode($result['content'], true) ?? []];
    }

    private function offered(User $user): bool
    {
        $names = array_map(fn ($d) => $d['function']['name'] ?? $d['name'] ?? null, app(MidaToolRegistry::class)->definitionsForUser($user));

        return in_array(self::TOOL, $names, true);
    }

    private function newHouse(array $extra = []): array
    {
        return $extra + [
            'owner_name' => 'Rui Proprietário SINTETICO',
            'owner_email' => 'Rui.Proprietario@Example.test',
            'house_location' => 'Rua do Teste 5',
            'house_city' => 'Vila Real',
            'house_property_type' => 'Apartamento T2',
            'house_price' => 185000,
            'house_area' => 92,
        ];
    }

    public function test_offered_only_to_whoever_opens_the_real_estate_processes(): void
    {
        $this->assertTrue($this->offered($this->consultant));
        $this->assertTrue($this->offered($this->userWithRole('RealEstateManager')));
        $this->assertFalse($this->offered($this->userWithRole('CreditManager')), 'CreditManager does not open /imobiliario/processos');
        $this->assertTrue(app(MidaToolRegistry::class)->isWriteTool(self::TOOL));
    }

    public function test_dry_run_previews_and_creates_nothing(): void
    {
        [$ok, $data] = $this->tool($this->consultant, $this->newHouse(['dry_run' => true]));

        $this->assertTrue($ok, json_encode($data));
        $this->assertTrue($data['dry_run']);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Rui Proprietário SINTETICO', $json);
        $this->assertStringContainsString('185 000,00 €', $json);
        $this->assertSame(0, RealEstateProcess::count());
        $this->assertSame(0, House::count());
    }

    public function test_missing_owner_and_new_house_fields_are_asked_not_invented(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['dry_run' => true]);

        $this->assertTrue($ok);
        $this->assertSame('missing_fields', $data['status']);
        $this->assertEqualsCanonicalizing(
            ['owner_name', 'house_location', 'house_city', 'house_property_type', 'house_price', 'house_area'],
            array_column($data['missing_fields'], 'field')
        );
        $this->assertSame(0, RealEstateProcess::count());
    }

    public function test_confirmed_write_creates_the_process_and_a_pending_house_like_the_screen(): void
    {
        [$ok, $data] = $this->tool($this->consultant, $this->newHouse(['notes' => 'Primeiro contacto por telefone.', 'priority' => 'alta', 'dry_run' => false]));

        $this->assertTrue($ok, json_encode($data));
        $process = RealEstateProcess::sole();
        $this->assertSame($process->id, $data['process_id']);
        $this->assertSame('/imobiliario/processos/detalhe/'.$process->id, $data['url']);
        $this->assertSame('Novo', $process->stage);
        $this->assertSame('alta', $process->priority);
        $this->assertSame('rui.proprietario@example.test', $process->owner_email, 'the screen lower-cases the email');
        $this->assertSame($this->consultant->id, (int) $process->creator_id);
        $this->assertSame($this->consultant->id, (int) $process->assigned_user_id);
        $house = $process->house;
        $this->assertSame('pending', $house->status);
        $this->assertFalse((bool) $house->is_active);
        $this->assertEquals(185000, (float) $house->price);
        $this->assertSame($this->consultant->id, (int) $house->agent_id);
        $this->assertSame(1, $process->notes()->count());
    }

    public function test_an_attachable_existing_house_is_linked(): void
    {
        $house = $this->makeHouse(['agent_id' => $this->consultant->id]);

        [$ok, $data] = $this->tool($this->consultant, ['owner_name' => 'Ana SINTETICA', 'house_id' => $house->id, 'dry_run' => true]);
        $this->assertTrue($ok, json_encode($data));
        $this->assertStringContainsString('existente', json_encode($data, JSON_UNESCAPED_UNICODE));

        [$ok, $data] = $this->tool($this->consultant, ['owner_name' => 'Ana SINTETICA', 'house_id' => $house->id, 'dry_run' => false]);
        $this->assertTrue($ok, json_encode($data));
        $this->assertSame($house->id, (int) RealEstateProcess::sole()->house_id);
        $this->assertSame(1, House::count());
    }

    public function test_a_house_the_person_may_not_attach_is_refused_and_not_described(): void
    {
        $someone = $this->userWithRole('Consultant');
        $theirs = $this->makeHouse(['agent_id' => $someone->id, 'location' => 'Rua Secreta 9']);
        $busy = $this->makeHouse(['agent_id' => $this->consultant->id]);
        $this->makeProcess($this->consultant, ['house_id' => $busy->id]); // already has an active process

        foreach ([$theirs->id, $busy->id, 999999, 'abc'] as $id) {
            foreach ([true, false] as $dry) {
                [$ok, $data] = $this->tool($this->consultant, ['owner_name' => 'Ana SINTETICA', 'house_id' => $id, 'dry_run' => $dry]);
                $this->assertFalse($ok, "house {$id}");
                $this->assertStringContainsString('não pode ser ligado a um processo novo', $data['error'] ?? '');
                $this->assertStringNotContainsString('Rua Secreta', json_encode($data, JSON_UNESCAPED_UNICODE));
            }
        }
        $this->assertSame(1, RealEstateProcess::count());
    }

    public function test_a_price_or_area_with_more_than_one_reading_is_refused_before_the_preview(): void
    {
        foreach (['house_price' => ['250,000', '1e5', '250000.555', 'duzentos mil', 0, -5], 'house_area' => ['92,555', '1e2', 0]] as $field => $values) {
            foreach ($values as $value) {
                [$ok, $data] = $this->tool($this->consultant, $this->newHouse([$field => $value, 'dry_run' => true]));
                $this->assertFalse($ok, "{$field} {$value}");
            }
        }
        [$ok, $data] = $this->tool($this->consultant, $this->newHouse(['house_price' => '250000', 'house_area' => 92.5, 'dry_run' => false]));
        $this->assertTrue($ok, json_encode($data));
        $this->assertEquals(250000, (float) House::sole()->price);
        $this->assertEquals(92.5, (float) House::sole()->area);
    }

    /** t3z/t40 (LOW) — com MidaEuroAmount, «250.000» é 250 mil e «92,5» m² é 92,5: lido, mostrado e gravado assim. */
    public function test_a_pt_pt_price_and_area_are_read_once_and_the_preview_names_the_deal(): void
    {
        [$ok, $data] = $this->tool($this->consultant, $this->newHouse(['house_price' => '250.000', 'house_area' => '92,5', 'dry_run' => true]));
        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('250 000,00 €', $data['preview']['preço pedido']);
        $this->assertSame('92,50 m²', $data['preview']['área bruta']);
        $this->assertSame('venda', $data['preview']['negócio']);

        [$ok, $data] = $this->tool($this->consultant, $this->newHouse(['house_listing_type' => 'rent', 'house_price' => 950, 'dry_run' => true]));
        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('arrendamento', $data['preview']['negócio']);

        [$ok, $data] = $this->tool($this->consultant, $this->newHouse(['house_price' => '250.000', 'house_area' => '92,5', 'dry_run' => false]));
        $this->assertTrue($ok, json_encode($data));
        $this->assertEquals(250000, (float) House::sole()->price);
        $this->assertEquals(92.5, (float) House::sole()->area);
    }

    public function test_the_screens_validation_still_applies(): void
    {
        [$ok] = $this->tool($this->consultant, $this->newHouse(['owner_nif' => '12345', 'dry_run' => false]));

        $this->assertFalse($ok);
        $this->assertSame(0, RealEstateProcess::count());
        $this->assertSame(0, House::count());
    }

    public function test_a_role_that_does_not_open_the_module_cannot_create_even_if_called(): void
    {
        [$ok] = $this->tool($this->userWithRole('CreditManager'), $this->newHouse(['dry_run' => false]));

        $this->assertFalse($ok);
        $this->assertSame(0, RealEstateProcess::count());
    }
}

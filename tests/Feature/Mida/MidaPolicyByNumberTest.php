<?php

namespace Tests\Feature\Mida;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100959 (quality round 11, DEV 16/11): «a minha proposta mais recente» →
 * 07/QA297 (id 1412); the follow-up called get_policy with id 297, taken from
 * the number, and answered about 07/083539. get_policy now takes the number.
 */
class MidaPolicyByNumberTest extends TestCase
{
    use RefreshDatabase;

    private int $typeId;

    private int $statusId;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $sector = BusinessSector::create(['name' => 'Seguros', 'slug' => 'seguros']);
        $this->typeId = InsuranceType::forceCreate(['business_sector_id' => $sector->id, 'name' => 'Vida Habitação', 'slug' => 'vida-habitacao', 'rv_code' => 'VH'])->id;
        $this->statusId = PolicyStatus::forceCreate(['name' => 'Ativa'])->id;
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function policy(string $number, User $owner): Policy
    {
        return Policy::create([
            'number' => $number, 'start_date' => '2026-03-01', 'base_api' => 100, 'complementary_api' => 0,
            'taxpayer_number' => '123456789', 'insurance_type_id' => $this->typeId, 'policy_status_id' => $this->statusId, 'user_id' => $owner->id,
        ]);
    }

    private function getPolicy(array $args, User $user): array
    {
        $result = app(MidaToolRegistry::class)->execute('get_policy', $args, $user);

        return [$result['ok'], json_decode($result['content'], true)];
    }

    public function test_the_number_finds_its_own_policy_not_the_one_whose_id_it_ends_with(): void
    {
        $ceo = $this->user('CEO');
        $other = $this->policy('07/083539', $ceo);
        $asked = $this->policy('07/QA'.$other->id, $ceo);

        [$ok, $data] = $this->getPolicy(['policy_number' => '07/QA'.$other->id], $ceo);
        $this->assertTrue($ok, json_encode($data));
        $this->assertSame($asked->id, $data['id']);
        $this->assertSame('07/QA'.$other->id, $data['number']);

        [$ok, $data] = $this->getPolicy(['policy_number' => ' 07/083539 '], $ceo);
        $this->assertTrue($ok);
        $this->assertSame($other->id, $data['id'], 'surrounding spaces are not part of the number');

        // The number wins over an id the model also sent.
        [$ok, $data] = $this->getPolicy(['policy_number' => '07/QA'.$other->id, 'id' => $other->id], $ceo);
        $this->assertSame($asked->id, $data['id']);

        // The id from another tool still works.
        [$ok, $data] = $this->getPolicy(['id' => $asked->id], $ceo);
        $this->assertTrue($ok);
        $this->assertSame($asked->id, $data['id']);
    }

    public function test_the_number_never_widens_who_sees_a_policy(): void
    {
        $ceo = $this->user('CEO');
        $consultant = $this->user('Consultant');
        $this->policy('07/700001', $ceo);
        $own = $this->policy('07/700002', $consultant);

        [$ok, $data] = $this->getPolicy(['policy_number' => '07/700001'], $consultant);
        $this->assertFalse($ok);
        $this->assertStringContainsString('não encontrada', $data['error']);
        $this->assertStringNotContainsString('07/700001', json_encode($data));

        [$ok, $data] = $this->getPolicy(['policy_number' => '07/700002'], $consultant);
        $this->assertTrue($ok);
        $this->assertSame($own->id, $data['id']);

        // A partial number is not a match: no LIKE, no guessing.
        [$ok] = $this->getPolicy(['policy_number' => '700002'], $consultant);
        $this->assertFalse($ok);

        // A malformed number from the model is a refusal, never a PHP error
        // and never a fallback to the id sent alongside it.
        foreach ([['07/700002'], ['n' => '07/700002'], 7.5, true] as $bad) {
            [$ok, $data] = $this->getPolicy(['policy_number' => $bad, 'id' => $own->id], $consultant);
            $this->assertFalse($ok, json_encode($bad));
            // Not «Erro ao executar a ferramenta» (a caught PHP error, reported to GlitchTip).
            $this->assertStringContainsString('não encontrada', $data['error'], json_encode($bad));
        }
    }

    public function test_two_policies_with_the_same_number_are_never_guessed(): void
    {
        $ceo = $this->user('CEO');
        $this->policy('07/800001', $ceo);
        $this->policy('07/800001', $this->user('Consultant'));

        [$ok, $data] = $this->getPolicy(['policy_number' => '07/800001'], $ceo);
        $this->assertFalse($ok);
        $this->assertStringContainsString('mais de uma apólice', $data['error']);
    }

    public function test_the_tool_definition_prefers_the_number(): void
    {
        $def = collect(app(MidaToolRegistry::class)->definitionsForUser($this->user('CEO')))
            ->firstWhere('function.name', 'get_policy')['function'] ?? null;
        $this->assertNotNull($def);
        $this->assertArrayHasKey('policy_number', $def['parameters']['properties']);
        $this->assertArrayNotHasKey('required', $def['parameters'], 'id must not be required: the number is enough');
    }
}

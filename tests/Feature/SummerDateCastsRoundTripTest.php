<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\House;
use App\Models\RealEstateLead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1440 — o mesmo mecanismo do LF-328 (#230), em quatro campos que o
 * utilizador edita: nascimento e validade do CC do candidato (Academia) e as
 * datas da lead do agente imobiliário.
 *
 * Um cast `date` nu serializa a meia-noite de Lisboa convertida em UTC: no
 * verão 2026-07-15 chegava ao formulário como 2026-07-14T23:00:00Z. O
 * <input type="date"> mostrava-o VAZIO, o estado do formulário guardava-o e
 * reenviava-o, e a coluna DATE ficava com o dia anterior — em cada gravação,
 * mesmo com a data intocada. No inverno (Lisboa = UTC) não se via.
 *
 * Os testes correm em Europe/Lisbon (o fuso de dev e das stagings; o .env da
 * suite diz UTC, onde o recuo não acontece), usam datas de verão e repetem o
 * que os formulários fazem: ler o prop, reenviá-lo sem mexer, gravar outro campo.
 */
class SummerDateCastsRoundTripTest extends TestCase
{
    use RefreshDatabase;

    private const BIRTH = '1990-07-15';

    private const CC_VALID_UNTIL = '2031-08-20';

    private const INQUIRY = '2026-07-15';

    private const FOLLOW_UP = '2026-08-28';

    private string $previousPhpTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousPhpTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Europe/Lisbon']);
        date_default_timezone_set('Europe/Lisbon');

        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('RealEstateAgent', 'web');
    }

    protected function tearDown(): void
    {
        // O fuso do PHP é global ao processo: não pode passar para o teste seguinte.
        date_default_timezone_set($this->previousPhpTimezone);

        parent::tearDown();
    }

    public function test_candidate_page_sends_the_dates_as_plain_ymd_and_an_untouched_save_keeps_them(): void
    {
        $ceo = User::factory()->create(['email_verified_at' => now(), 'can_access_insurance' => true]);
        $ceo->assignRole('CEO');

        $candidate = AcademyCandidate::create([
            'nome_completo' => 'Candidata Verão',
            'email' => 'candidata.lf1440@gmail.com',
            'contacto' => '+351912345678',
            'data_nascimento' => self::BIRTH,
            'validade_cc' => self::CC_VALID_UNTIL,
            'status' => 'pending',
            'recruitment_stage' => 'novo',
        ]);

        $props = $this->actingAs($ceo)
            ->get(route('academy.candidates.show', $candidate->id))
            ->assertOk()
            ->viewData('page')['props']['candidate'];

        // O que Candidates/Show.jsx põe no <input type="date"> — tal e qual.
        $this->assertSame(self::BIRTH, $props['data_nascimento']);
        $this->assertSame(self::CC_VALID_UNTIL, $props['validade_cc']);

        // Grava só o nome, com as datas como vieram.
        $this->patch(route('academy.candidates.update', $candidate->id), [
            'nome_completo' => 'Candidata Verão (renomeada)',
            'email' => $candidate->email,
            'contacto' => $candidate->contacto,
            'data_nascimento' => $props['data_nascimento'],
            'validade_cc' => $props['validade_cc'],
        ])->assertSessionHasNoErrors();

        $candidate->refresh();
        $this->assertSame('Candidata Verão (renomeada)', $candidate->nome_completo);
        $this->assertSame(self::BIRTH, $candidate->data_nascimento->toDateString());
        $this->assertSame(self::CC_VALID_UNTIL, $candidate->validade_cc->toDateString());
    }

    public function test_lead_page_sends_the_dates_as_plain_ymd_and_an_untouched_save_keeps_them(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole('RealEstateAgent');

        $house = House::create([
            'title' => 'Casa de verão',
            'listing_type' => 'buy',
            'location' => 'Rua Teste 1',
            'city' => 'Lisboa',
            'property_type' => 'apartment',
            'price' => 300000,
            'bedrooms' => 2,
            'bathrooms' => 1,
            'area' => 90,
            'agent_id' => $agent->id,
            'is_active' => true,
        ]);

        $lead = RealEstateLead::create([
            'house_id' => $house->id,
            'agent_id' => $agent->id,
            'name' => 'Cliente Verão',
            'email' => 'cliente.verao@example.invalid',
            'phone' => '912000000',
            'inquiry_date' => self::INQUIRY,
            'follow_up_date' => self::FOLLOW_UP,
            'status' => 'interested',
            'source' => 'whatsapp_contact',
        ]);

        $props = $this->actingAs($agent)
            ->get(route('real-estate-agent.leads'))
            ->assertOk()
            ->viewData('page')['props']['leads'];
        $row = collect($props['data'] ?? $props)->firstWhere('id', $lead->id);

        // O que RealEstateAgent/Leads.jsx põe nos <input type="date"> ao editar.
        $this->assertSame(self::INQUIRY, $row['inquiry_date']);
        $this->assertSame(self::FOLLOW_UP, $row['follow_up_date']);

        // Grava só as notas, com as datas como vieram.
        $this->put(route('real-estate-agent.leads.update', $lead->id), [
            'name' => $row['name'],
            'email' => $row['email'],
            'phone' => $row['phone'],
            'inquiry_date' => $row['inquiry_date'],
            'status' => $row['status'],
            'notes' => 'Visita marcada',
            'follow_up_date' => $row['follow_up_date'],
        ])->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertSame('Visita marcada', $lead->notes);
        $this->assertSame(self::INQUIRY, $lead->inquiry_date->toDateString());
        $this->assertSame(self::FOLLOW_UP, $lead->follow_up_date->toDateString());
    }
}

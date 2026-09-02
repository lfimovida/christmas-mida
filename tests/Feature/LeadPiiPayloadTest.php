<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\ProposalRgpdConsent;
use App\Models\RealEstateLead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1130 — o IP e o user-agent de visitantes públicos não podem sair no payload.
 *
 * `POST /api/real-estate/leads` é público e grava `ip_address`/`user_agent` de quem
 * carrega no contacto por WhatsApp. A página de leads do agente imobiliário paginava
 * modelos `RealEstateLead` completos para dentro da prop Inertia e o modelo não tinha
 * `$hidden`, por isso esses dois campos — dados pessoais à luz do RGPD, e que nenhum
 * ecrã usa — chegavam ao browser do agente.
 *
 * Até ao LF-1129 (PR #241) as colunas guardavam o IP do proxy Traefik, inútil mas
 * inofensivo; com os trusted proxies corrigidos passam a ser IPs reais dos visitantes.
 *
 * Estes testes fixam as duas metades da correção: a projeção explícita de colunas no
 * controlador e o `$hidden` no modelo (defesa em profundidade), mais o equivalente em
 * `ProposalRgpdConsent`, cujo `signed_ip`/`rejected_ip` é prova de auditoria que fica
 * na base de dados.
 */
class LeadPiiPayloadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Nenhum asset de produção é compilado em ambiente de teste.
        $this->withoutVite();

        foreach (['RealEstateAgent', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function makeAgent(): User
    {
        $agent = User::factory()->create();
        $agent->assignRole('RealEstateAgent');

        return $agent;
    }

    private function makeHouse(User $agent): House
    {
        $house = new House();
        $house->forceFill([
            'title'         => 'T2 na Baixa',
            'listing_type'  => 'buy',
            'location'      => 'Baixa',
            'city'          => 'Lisboa',
            'property_type' => 'Apartamento',
            'price'         => 250000,
            'bedrooms'      => 2,
            'bathrooms'     => 1,
            'area'          => 80,
            'agent_id'      => $agent->id,
        ]);
        $house->save();

        return $house;
    }

    private function makeLead(User $agent, House $house): RealEstateLead
    {
        $lead = new RealEstateLead();
        $lead->forceFill([
            'house_id'     => $house->id,
            'agent_id'     => $agent->id,
            'source'       => 'whatsapp_contact',
            'ip_address'   => '203.0.113.77',
            'user_agent'   => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)',
            'name'         => 'Maria Visitante',
            'email'        => 'maria@example.test',
            'phone'        => '912000000',
            'inquiry_date' => now()->toDateString(),
            'status'       => 'interested',
            'notes'        => 'Quer visitar ao sábado.',
        ]);
        $lead->save();

        return $lead;
    }

    /**
     * O payload da página de leads não pode conter `ip_address` nem `user_agent`.
     */
    public function test_leads_payload_does_not_expose_visitor_ip_or_user_agent(): void
    {
        $agent = $this->makeAgent();
        $house = $this->makeHouse($agent);
        $this->makeLead($agent, $house);

        $response = $this->actingAs($agent)->get(route('real-estate-agent.leads'));
        $response->assertOk();

        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('RealEstateAgent/Leads')
            ->has('leads.data', 1)
            ->missing('leads.data.0.ip_address')
            ->missing('leads.data.0.user_agent')
        );

        // Rede de segurança: nem sequer os valores podem aparecer no HTML da resposta
        // (a prop Inertia é serializada para o atributo data-page).
        $response->assertDontSee('203.0.113.77');
        $response->assertDontSee('iPhone OS 17_0', false);
    }

    /**
     * ...e continua a enviar tudo o que a página realmente usa.
     */
    public function test_leads_payload_still_carries_every_field_the_page_renders(): void
    {
        $agent = $this->makeAgent();
        $house = $this->makeHouse($agent);
        $lead  = $this->makeLead($agent, $house);

        $this->actingAs($agent)
            ->get(route('real-estate-agent.leads'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('RealEstateAgent/Leads')
                ->where('leads.data.0.id', $lead->id)
                ->where('leads.data.0.name', 'Maria Visitante')
                ->where('leads.data.0.email', 'maria@example.test')
                ->where('leads.data.0.phone', '912000000')
                ->where('leads.data.0.status', 'interested')
                ->where('leads.data.0.notes', 'Quer visitar ao sábado.')
                ->where('leads.data.0.house_id', $house->id)
                ->where('leads.data.0.house.title', 'T2 na Baixa')
                ->where('leads.data.0.house.location', 'Baixa')
                ->has('leads.data.0.inquiry_date')
                ->has('leads.data.0.follow_up_date')
                ->has('houses', 1)
            );
    }

    /**
     * Defesa em profundidade: mesmo que alguém volte a passar o modelo inteiro para
     * uma prop, a serialização já não inclui os campos.
     */
    public function test_real_estate_lead_model_hides_ip_and_user_agent_when_serialized(): void
    {
        $agent = $this->makeAgent();
        $house = $this->makeHouse($agent);
        $lead  = $this->makeLead($agent, $house);

        $serialized = $lead->fresh()->toArray();

        $this->assertArrayNotHasKey('ip_address', $serialized);
        $this->assertArrayNotHasKey('user_agent', $serialized);
        $this->assertSame('Maria Visitante', $serialized['name']);

        // As colunas continuam a existir na base de dados (recolha técnica/antifraude).
        $this->assertSame('203.0.113.77', $lead->fresh()->ip_address);
    }

    /**
     * Irmão do mesmo problema: o consentimento RGPD guarda o IP/user-agent da assinatura
     * e da recusa. Nenhum ecrã os mostra, e a serialização também não os deve emitir.
     */
    public function test_rgpd_consent_model_hides_signature_ip_and_user_agent(): void
    {
        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'signed_ip'           => '198.51.100.9',
            'signed_user_agent'   => 'Mozilla/5.0 (Windows NT 10.0)',
            'rejected_ip'         => '198.51.100.10',
            'rejected_user_agent' => 'Mozilla/5.0 (X11; Linux x86_64)',
        ]);

        $serialized = $consent->toArray();

        $this->assertArrayNotHasKey('signed_ip', $serialized);
        $this->assertArrayNotHasKey('signed_user_agent', $serialized);
        $this->assertArrayNotHasKey('rejected_ip', $serialized);
        $this->assertArrayNotHasKey('rejected_user_agent', $serialized);

        // Os atributos continuam legíveis no servidor — o código de negócio testa
        // `rejected_ip !== null` para distinguir uma recusa explícita.
        $this->assertSame('198.51.100.10', $consent->rejected_ip);
    }
}

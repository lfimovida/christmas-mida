<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\RealEstateCampaign;
use App\Models\RealEstateProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * Campanhas em registo manual e as leads que chegam por elas — LF-100243.
 *
 * O que estes testes seguram:
 *  - o registo é **manual** e não toca em serviço nenhum;
 *  - o estado (agendada / a decorrer / terminada) e a contagem de leads são
 *    **derivados** — nenhum é coluna, por isso nenhum pode ficar velho;
 *  - a lead vai para o **Centro de Leads** e não para um segundo sítio;
 *  - apagar uma campanha **não apaga leads**, e a frase que o utilizador lê
 *    diz o que aconteceu de facto.
 */
class RealEstateCampaignTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
    }

    private function openProcess(): RealEstateProcess
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $this->signRgpd($process);
        $this->registerContract($process);

        return $process->fresh();
    }

    public function test_a_campaign_is_registered_with_name_channel_investment_and_dates(): void
    {
        $process = $this->openProcess();

        $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-campaign', ['id' => $process->id]), [
                'name' => 'Meta — Moradia Vila Real',
                'channel' => 'meta',
                'investment' => 150.50,
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-09-30',
                'notes' => 'Público: 30-55, raio 40 km.',
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('real_estate_campaigns', [
            'real_estate_process_id' => $process->id,
            'name' => 'Meta — Moradia Vila Real',
            'channel' => 'meta',
            'investment' => '150.50',
        ]);
    }

    public function test_an_unknown_channel_is_refused(): void
    {
        $process = $this->openProcess();

        $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-campaign', ['id' => $process->id]), [
                'name' => 'Qualquer coisa',
                'channel' => 'tiktok',
            ])
            ->assertSessionHasErrors('channel');
    }

    public function test_the_end_date_cannot_precede_the_start(): void
    {
        $process = $this->openProcess();

        $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-campaign', ['id' => $process->id]), [
                'name' => 'Campanha',
                'channel' => 'meta',
                'starts_at' => '2026-09-10',
                'ends_at' => '2026-09-01',
            ])
            ->assertSessionHasErrors('ends_at');
    }

    /**
     * O estado é calculado das datas, não guardado: a mesma campanha responde
     * «agendada», «a decorrer» e «terminada» conforme o dia em que se pergunta,
     * sem ninguém lhe tocar.
     */
    public function test_the_status_follows_the_calendar_without_anyone_touching_the_row(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create([
            'name' => 'Campanha',
            'channel' => 'meta',
            'starts_at' => '2026-09-10',
            'ends_at' => '2026-09-20',
        ]);

        $this->assertSame('agendada', $campaign->status(\Carbon\Carbon::parse('2026-09-01')));
        $this->assertSame('a_decorrer', $campaign->status(\Carbon\Carbon::parse('2026-09-15')));
        $this->assertSame('terminada', $campaign->status(\Carbon\Carbon::parse('2026-09-21')));

        // A linha na base não mudou entre as três respostas.
        $this->assertSame($campaign->updated_at->toDateTimeString(), $campaign->fresh()->updated_at->toDateTimeString());
    }

    public function test_a_campaign_without_dates_says_so_instead_of_guessing(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'outro']);

        $this->assertSame('sem_datas', $campaign->status());
    }

    // --------------------------------------------------------------- leads

    public function test_a_campaign_lead_goes_into_the_lead_centre(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);

        $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-campaign-lead', ['id' => $process->id, 'campaignId' => $campaign->id]), [
                'name' => 'João Comprador',
                'email' => 'joao@example.test',
            ])
            ->assertSessionHasNoErrors();

        $lead = Lead::where('real_estate_campaign_id', $campaign->id)->firstOrFail();

        $this->assertSame('João Comprador', $lead->name);
        $this->assertSame('imobiliario', $lead->interest);
        $this->assertSame('novo', $lead->status);
        // Atribuída ao consultor do processo, como qualquer lead dele.
        $this->assertSame($process->assigned_user_id, $lead->assigned_consultant_id);
        // E é mesmo uma lead do Centro de Leads, não uma tabela paralela.
        $this->assertSame(1, Lead::count());
    }

    public function test_a_lead_with_no_contact_at_all_is_refused(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);

        $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-campaign-lead', ['id' => $process->id, 'campaignId' => $campaign->id]), [
                'name' => 'Sem contacto',
            ])
            ->assertSessionHasErrors('email');

        $this->assertSame(0, Lead::count());
    }

    /**
     * «Leads Recebidas» é a contagem das leads que existem, não um número
     * guardado. O XD mostra «23» num campo; guardá-lo era garantir que ficava
     * errado.
     */
    public function test_the_lead_count_is_counted_and_not_stored(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);

        foreach (['A', 'B', 'C'] as $n) {
            Lead::create([
                'name' => $n, 'email' => strtolower($n) . '@example.test',
                'interest' => 'imobiliario', 'status' => 'novo',
                'real_estate_campaign_id' => $campaign->id,
            ]);
        }

        $payload = $this->actingAs($process->assignee)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['campaigns'][0];

        $this->assertSame(3, $payload['leads_count']);
        // O número e a lista são a mesma coisa — não podem discordar.
        $this->assertCount(3, $payload['leads']);

        Lead::where('name', 'A')->delete();

        $payload = $this->actingAs($process->assignee)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['campaigns'][0];

        $this->assertSame(2, $payload['leads_count']);
    }

    /** Apagar a campanha não apaga as leads, e a frase di-lo. */
    public function test_deleting_a_campaign_keeps_its_leads_and_says_so(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);
        Lead::create([
            'name' => 'Fica', 'email' => 'fica@example.test',
            'interest' => 'imobiliario', 'status' => 'novo',
            'real_estate_campaign_id' => $campaign->id,
        ]);

        $this->actingAs($process->assignee)
            ->delete(route('real-estate.process.delete-campaign', ['id' => $process->id, 'campaignId' => $campaign->id]))
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1 leads') && str_contains($m, 'Centro de Leads'));

        $this->assertDatabaseMissing('real_estate_campaigns', ['id' => $campaign->id]);
        $this->assertSame(1, Lead::count());
        $this->assertNull(Lead::first()->real_estate_campaign_id);
    }

    /** Sem leads a frase não inventa um número. */
    public function test_deleting_an_empty_campaign_says_only_that(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);

        $this->actingAs($process->assignee)
            ->delete(route('real-estate.process.delete-campaign', ['id' => $process->id, 'campaignId' => $campaign->id]))
            ->assertSessionHas('success', 'Campanha removida.');
    }

    /** «Analisar leads» abre o Centro de Leads filtrado — e o filtro funciona. */
    public function test_the_lead_centre_filters_by_campaign(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);
        $manager = $this->userWithRole('CEO');

        Lead::create(['name' => 'Da campanha', 'email' => 'a@example.test', 'interest' => 'imobiliario', 'status' => 'novo', 'real_estate_campaign_id' => $campaign->id]);
        Lead::create(['name' => 'Doutro sítio', 'email' => 'b@example.test', 'interest' => 'seguro', 'status' => 'novo']);

        $props = $this->actingAs($manager)
            ->get(route('leads.index', ['campanha' => $campaign->id]))
            ->viewData('page')['props'];

        $this->assertCount(1, $props['leads']);
        $this->assertSame('Da campanha', $props['leads'][0]['name']);
        $this->assertSame($campaign->id, $props['filters']['campaign_id']);
        $this->assertSame('C', $props['filters']['campaign_name']);
    }

    /**
     * Uma campanha apagada (ou um id inventado) no URL: o ecrã mostra todas as
     * leads e NÃO diz que está filtrado por uma campanha que não existe.
     */
    public function test_an_unknown_campaign_id_does_not_pretend_to_filter(): void
    {
        $manager = $this->userWithRole('CEO');
        Lead::create(['name' => 'Qualquer', 'email' => 'a@example.test', 'interest' => 'seguro', 'status' => 'novo']);

        $props = $this->actingAs($manager)
            ->get(route('leads.index', ['campanha' => 99999]))
            ->viewData('page')['props'];

        $this->assertCount(1, $props['leads']);
        $this->assertNull($props['filters']['campaign_id']);
        $this->assertNull($props['filters']['campaign_name']);
    }

    // ----------------------------------------------------- portão e acessos

    public function test_campaigns_are_closed_while_the_rgpd_gate_is_closed(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);

        $this->actingAs($consultant)
            ->post(route('real-estate.process.store-campaign', ['id' => $process->id]), [
                'name' => 'C', 'channel' => 'meta',
            ])
            ->assertSessionHasErrors('marketing');

        $this->assertSame(0, RealEstateCampaign::count());
    }

    public function test_a_stranger_cannot_touch_the_campaigns(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);
        $stranger = $this->userWithRole('Consultant');

        $this->actingAs($stranger)
            ->post(route('real-estate.process.store-campaign', ['id' => $process->id]), ['name' => 'X', 'channel' => 'meta'])
            ->assertNotFound();

        $this->actingAs($stranger)
            ->delete(route('real-estate.process.delete-campaign', ['id' => $process->id, 'campaignId' => $campaign->id]))
            ->assertNotFound();
    }

    /**
     * O cartão mostra exactamente as leads que o Centro de Leads mostraria a
     * esse utilizador.
     *
     * Estava a mostrar mais: `$c->leads` sem filtro nenhum. Medido na revisão,
     * um Gestor(a) de Imobiliário via 1 lead no cartão e 0 no Centro de Leads
     * para a mesma campanha — e «Analisar leads» levava-o de uma lista com
     * gente para uma faixa a dizer «(0)». Dois ecrãs a discordar sobre o que um
     * papel pode ver é como uma regra de visibilidade se perde.
     */
    public function test_the_card_and_the_lead_centre_agree_on_what_a_role_may_see(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);

        // Uma lead de outra pessoa, atribuída e fora do pool: o Centro de
        // Leads esconde-a a quem não é da estrutura dela.
        $outsider = $this->userWithRole('Consultant');
        Lead::create([
            'name' => 'De outra pessoa', 'email' => 'x@example.test',
            'interest' => 'imobiliario', 'status' => 'novo',
            'owner_id' => $outsider->id, 'assigned_consultant_id' => $outsider->id,
            'real_estate_campaign_id' => $campaign->id,
        ]);

        $manager = $this->userWithRole('RealEstateManager');

        $card = $this->actingAs($manager)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['campaigns'][0];

        $centre = $this->actingAs($manager)
            ->get(route('leads.index', ['campanha' => $campaign->id]))
            ->viewData('page')['props'];

        // O número do cartão e o número do Centro de Leads são o mesmo número.
        $this->assertSame(count($centre['leads']), $card['leads_count']);
        $this->assertCount($card['leads_count'], $card['leads']);
    }

    /** E quem PODE ver continua a ver — o filtro não é um mudo geral. */
    public function test_a_company_wide_role_still_sees_the_campaign_leads(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);
        $outsider = $this->userWithRole('Consultant');
        Lead::create([
            'name' => 'De outra pessoa', 'email' => 'x@example.test',
            'interest' => 'imobiliario', 'status' => 'novo',
            'owner_id' => $outsider->id, 'assigned_consultant_id' => $outsider->id,
            'real_estate_campaign_id' => $campaign->id,
        ]);

        $card = $this->actingAs($this->userWithRole('CEO'))
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['campaigns'][0];

        $this->assertSame(1, $card['leads_count']);
    }

    /**
     * O nome de uma campanha não se lê a adivinhar ids.
     *
     * O nome diz de que imóvel e de que proprietário se trata. As leads sempre
     * estiveram com escopo; o nome não estava.
     */
    public function test_the_campaign_name_is_not_readable_by_someone_without_the_process(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'SEGREDO — Moradia da Dra. M.', 'channel' => 'meta']);
        $stranger = $this->userWithRole('Consultant');

        $props = $this->actingAs($stranger)
            ->get(route('leads.index', ['campanha' => $campaign->id]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertNull($props['filters']['campaign_name']);
        $this->assertNull($props['filters']['campaign_id']);
    }

    /** Os contadores por origem contam o que a lista mostra, não outra coisa. */
    public function test_the_origin_counters_follow_the_campaign_filter(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);
        $manager = $this->userWithRole('CEO');

        Lead::create(['name' => 'Da campanha', 'email' => 'a@example.test', 'interest' => 'imobiliario', 'status' => 'novo', 'real_estate_campaign_id' => $campaign->id]);
        Lead::create(['name' => 'Doutro sítio', 'email' => 'b@example.test', 'interest' => 'seguro', 'status' => 'novo']);

        $props = $this->actingAs($manager)
            ->get(route('leads.index', ['campanha' => $campaign->id]))
            ->viewData('page')['props'];

        $todas = collect($props['origins'])->firstWhere('id', 'todas');
        $this->assertCount(1, $props['leads']);
        // A faixa dizia «(1)» e a aba logo abaixo dizia «2»: dois números sobre
        // a mesma lista, um deles a contar o que a lista não mostra.
        $this->assertSame(1, $todas['count']);
    }

    /** Uma campanha REALMENTE apagada não finge filtrar (o id existiu). */
    public function test_a_deleted_campaign_id_does_not_pretend_to_filter(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);
        $id = $campaign->id;
        $campaign->delete();

        $props = $this->actingAs($this->userWithRole('CEO'))
            ->get(route('leads.index', ['campanha' => $id]))
            ->viewData('page')['props'];

        $this->assertNull($props['filters']['campaign_id']);
        $this->assertNull($props['filters']['campaign_name']);
    }

    /** Registar uma lead é uma escrita, e segue o mesmo portão da campanha. */
    public function test_registering_a_lead_is_closed_while_the_rgpd_gate_is_closed(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        // A campanha é plantada à mão: pelo ecrã não se conseguiria criar uma
        // com o portão fechado, e é precisamente o buraco que isto guarda.
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);

        $this->actingAs($consultant)
            ->post(route('real-estate.process.store-campaign-lead', ['id' => $process->id, 'campaignId' => $campaign->id]), [
                'name' => 'Alguém', 'email' => 'alguem@example.test',
            ])
            ->assertSessionHasErrors('marketing');

        $this->assertSame(0, Lead::count());
    }

    /** Um estranho não edita nem regista leads. */
    public function test_a_stranger_cannot_update_a_campaign_or_register_a_lead(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);
        $stranger = $this->userWithRole('Consultant');

        $this->actingAs($stranger)
            ->patch(route('real-estate.process.update-campaign', ['id' => $process->id, 'campaignId' => $campaign->id]),
                ['name' => 'X', 'channel' => 'meta'])
            ->assertNotFound();

        $this->actingAs($stranger)
            ->post(route('real-estate.process.store-campaign-lead', ['id' => $process->id, 'campaignId' => $campaign->id]),
                ['name' => 'A', 'email' => 'a@example.test'])
            ->assertNotFound();

        $this->assertSame('C', $campaign->fresh()->name);
        $this->assertSame(0, Lead::count());
    }

    /** Uma campanha de outro processo não se toca por este. */
    public function test_a_campaign_of_another_process_cannot_be_reached(): void
    {
        $mine = $this->openProcess();
        $manager = $this->userWithRole('RealEstateManager');
        $other = $this->openProcess();
        $otherCampaign = $other->campaigns()->create(['name' => 'Outra', 'channel' => 'meta']);

        $this->actingAs($manager)
            ->delete(route('real-estate.process.delete-campaign', ['id' => $mine->id, 'campaignId' => $otherCampaign->id]))
            ->assertNotFound();

        $this->assertDatabaseHas('real_estate_campaigns', ['id' => $otherCampaign->id]);
    }
}

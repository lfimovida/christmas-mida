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

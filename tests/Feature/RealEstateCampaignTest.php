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
                // Relative to today: a campaign cannot predate its process,
                // and the process is opened now.
                'starts_at' => now()->toDateString(),
                'ends_at' => now()->addDays(29)->toDateString(),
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
                // Both after the process opened, so the only error is the order.
                'starts_at' => now()->addDays(10)->toDateString(),
                'ends_at' => now()->addDay()->toDateString(),
            ])
            ->assertSessionHasErrors(['ends_at' => 'A data de fim não pode ser anterior à de início nem à abertura do processo (' . $process->created_at->format('d-m-Y') . ').']);
        $this->assertSame(0, $process->campaigns()->count());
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

    /**
     * The lead is the process consultant's. When someone else registers it,
     * the consultant hears about it in the bell — once; registering your own
     * lead notifies nobody.
     */
    public function test_the_consultant_is_told_when_someone_else_registers_a_campaign_lead(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'Meta Setembro', 'channel' => 'meta']);
        $manager = $this->userWithRole('RealEstateManager');

        $this->actingAs($manager)
            ->post(route('real-estate.process.store-campaign-lead', ['id' => $process->id, 'campaignId' => $campaign->id]), [
                'name' => 'Rita Compradora',
                'phone' => '912345678',
            ])
            ->assertSessionHasNoErrors();

        $consultant = $process->assignee->fresh();
        $bell = $consultant->notifications()->where('data->type', 'real_estate_campaign_lead')->get();
        $this->assertCount(1, $bell);
        $this->assertSame('Meta Setembro', $bell->first()->data['data']['campaign_name']);
        $this->assertSame(0, $manager->notifications()->count());

        // Registering your own lead notifies nobody.
        $this->actingAs($consultant)
            ->post(route('real-estate.process.store-campaign-lead', ['id' => $process->id, 'campaignId' => $campaign->id]), [
                'name' => 'Outra Pessoa',
                'phone' => '913000000',
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $consultant->notifications()->where('data->type', 'real_estate_campaign_lead')->count());
    }

    /**
     * A campaign lead reads «Campanha de Imobiliário» as its origin — on the
     * lead page and in the CSV — not «Pessoais», and keeps it after the
     * campaign is deleted. Its `source` stays `pessoal` (tabs and reports).
     */
    public function test_a_campaign_lead_reads_campanha_de_imobiliario_as_its_origin(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);
        $ceo = $this->userWithRole('CEO');

        $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-campaign-lead', ['id' => $process->id, 'campaignId' => $campaign->id]),
                ['name' => 'Da Campanha', 'phone' => '912345678'])
            ->assertSessionHasNoErrors();
        $lead = Lead::where('name', 'Da Campanha')->firstOrFail();
        $this->assertSame('pessoal', $lead->source);
        $other = Lead::create(['name' => 'Pessoal Normal', 'phone' => '913333333', 'source' => 'pessoal', 'status' => 'novo']);

        $label = fn (Lead $l) => $this->actingAs($ceo)->get(route('leads.show', ['id' => $l->id]))
            ->viewData('page')['props']['lead']['source_label'];
        $this->assertSame('Campanha de Imobiliário', $label($lead));
        $this->assertSame('Pessoais', $label($other));

        $csv = $this->actingAs($ceo)->get(route('leads.export', ['origin' => 'todas']))->streamedContent();
        $this->assertMatchesRegularExpression('/"?Da Campanha"?;[^\n]*;"?Campanha de Imobiliário"?;/', $csv);
        $this->assertMatchesRegularExpression('/"?Pessoal Normal"?;[^\n]*;Pessoais;/', $csv);

        // Deleting the campaign does not turn it back into «Pessoais».
        $campaign->delete();
        $this->assertSame('Campanha de Imobiliário', $label($lead->fresh()));
    }

    /** The CSV export follows the campaign banner: only that campaign's leads. */
    public function test_the_export_follows_the_campaign_filter(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);
        $ceo = $this->userWithRole('CEO');
        Lead::create(['name' => 'Da Campanha', 'phone' => '911111111', 'source' => 'pessoal', 'status' => 'novo', 'real_estate_campaign_id' => $campaign->id]);
        Lead::create(['name' => 'Fora Da Campanha', 'phone' => '922222222', 'source' => 'pessoal', 'status' => 'novo']);

        $csv = $this->actingAs($ceo)->get(route('leads.export', ['origin' => 'todas', 'campanha' => $campaign->id]))->streamedContent();
        $this->assertStringContainsString('Da Campanha', $csv);
        $this->assertStringNotContainsString('Fora Da Campanha', $csv);

        // Control: without the filter both are exported.
        $all = $this->actingAs($ceo)->get(route('leads.export', ['origin' => 'todas']))->streamedContent();
        $this->assertStringContainsString('Fora Da Campanha', $all);
    }

    /**
     * A campaign cannot start (or end) before the process existed — 2020 on a
     * process opened this week was accepted — but it CAN start before today:
     * campaigns are registered by hand, often after they are already running.
     */
    public function test_campaign_dates_cannot_predate_the_process(): void
    {
        $process = $this->openProcess();
        $opened = $process->created_at->copy();
        $store = fn (array $dates) => $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-campaign', ['id' => $process->id]), ['name' => 'C', 'channel' => 'meta'] + $dates);

        $store(['starts_at' => '2020-01-01', 'ends_at' => '2020-02-01'])
            ->assertSessionHasErrors(['starts_at', 'ends_at']);
        $store(['ends_at' => $opened->copy()->subDay()->toDateString()])
            ->assertSessionHasErrors('ends_at');
        $this->assertSame(0, $process->campaigns()->count());

        // The day the process opened is fine, and so is any day after it —
        // including days already in the past by the time it is registered.
        $this->travel(10)->days();
        $store(['starts_at' => $opened->toDateString(), 'ends_at' => $opened->copy()->addDays(3)->toDateString()])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $process->campaigns()->count());

        $this->assertSame($opened->toDateString(), $this->actingAs($process->assignee)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['campaigns_min_date']);
    }

    /**
     * A campaign lead's phone is a Portuguese number: 9 digits once spaces and
     * a +351 / 00351 prefix are removed. An 8-digit number was accepted and
     * stored as «+91111111».
     */
    public function test_a_campaign_lead_phone_must_have_nine_digits(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);
        $post = fn (string $phone) => $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-campaign-lead', ['id' => $process->id, 'campaignId' => $campaign->id]),
                ['name' => 'Pessoa', 'phone' => $phone]);

        foreach (['91111111', '9123456789', '+44 20 7946 0958'] as $bad) {
            $post($bad)->assertSessionHasErrors(['phone' => 'O telefone tem de ter 9 dígitos (ex.: 912 345 678).']);
        }
        $this->assertSame(0, Lead::count());

        foreach (['912 345 678', '+351 912 345 679', '00351912345670'] as $good) {
            $post($good)->assertSessionHasNoErrors();
        }
        $this->assertSame(
            ['+351912345678', '+351912345679', '+351912345670'],
            Lead::orderBy('id')->pluck('phone')->all()
        );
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

        // Uma lead, singular — «As 1 leads» era o que se lia, aqui e na
        // confirmação do browser.
        $this->actingAs($process->assignee)
            ->delete(route('real-estate.process.delete-campaign', ['id' => $process->id, 'campaignId' => $campaign->id]))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'A lead que tinha fica no Centro de Leads')
                && ! str_contains($m, '1 leads'));

        $this->assertDatabaseMissing('real_estate_campaigns', ['id' => $campaign->id]);
        $this->assertSame(1, Lead::count());
        $this->assertNull(Lead::first()->real_estate_campaign_id);
    }

    /** Com mais do que uma, a frase vai ao plural e conta. */
    public function test_deleting_a_campaign_with_several_leads_counts_them(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);
        foreach (['a', 'b', 'c'] as $n) {
            Lead::create([
                'name' => $n, 'email' => $n . '@example.test',
                'interest' => 'imobiliario', 'status' => 'novo',
                'real_estate_campaign_id' => $campaign->id,
            ]);
        }

        $this->actingAs($process->assignee)
            ->delete(route('real-estate.process.delete-campaign', ['id' => $process->id, 'campaignId' => $campaign->id]))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'As 3 leads que tinha ficam'));
    }

    /**
     * A frase do apagar conta o MESMO que o cartão mostrou.
     *
     * A caixa de confirmação do browser usa o `leads_count` do payload, já
     * escopado desde o M4; o flash do servidor contava sem escopo. A mesma
     * frase, duas aritméticas — o mesmo defeito do plural, uma camada abaixo.
     * Reproduzido: a caixa não dizia nada sobre leads e o flash a seguir dizia
     * «A lead que tinha fica no Centro de Leads».
     */
    public function test_the_delete_message_counts_what_the_card_showed(): void
    {
        $process = $this->openProcess();
        $campaign = $process->campaigns()->create(['name' => 'C', 'channel' => 'meta']);

        // Uma lead de outra pessoa: o Centro de Leads esconde-a ao Gestor(a).
        $outsider = $this->userWithRole('Consultant');
        Lead::create([
            'name' => 'De outra pessoa', 'email' => 'x@example.test',
            'interest' => 'imobiliario', 'status' => 'novo',
            'owner_id' => $outsider->id, 'assigned_consultant_id' => $outsider->id,
            'real_estate_campaign_id' => $campaign->id,
        ]);

        $manager = $this->userWithRole('RealEstateManager');

        // O que a caixa de confirmação vai dizer…
        $card = $this->actingAs($manager)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['campaigns'][0];
        $this->assertSame(0, $card['leads_count']);

        // …e o que o flash diz a seguir. Zero é zero nos dois.
        $this->actingAs($manager)
            ->delete(route('real-estate.process.delete-campaign', ['id' => $process->id, 'campaignId' => $campaign->id]))
            ->assertSessionHas('success', 'Campanha removida.');

        // A lead sobrevive à mesma — o que muda é o que se conta a quem olha.
        $this->assertSame(1, Lead::count());
        $this->assertNull(Lead::first()->real_estate_campaign_id);
    }

    /** E a quem a vê, os dois dizem um. */
    public function test_a_viewer_who_sees_the_lead_is_told_about_it(): void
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

        $ceo = $this->userWithRole('CEO');

        $card = $this->actingAs($ceo)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['campaigns'][0];
        $this->assertSame(1, $card['leads_count']);

        $this->actingAs($ceo)
            ->delete(route('real-estate.process.delete-campaign', ['id' => $process->id, 'campaignId' => $campaign->id]))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'A lead que tinha fica no Centro de Leads'));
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

    // ------------------------------- a frase da recusa é de quem a mostra

    /**
     * Cada bloco explica o SEU bloqueio, e a explicação não muda de assunto
     * conforme o ramo do portão que disparou.
     *
     * O defeito que isto guarda não falhava nada: o cartão colava
     * `gateBlockReason()` — uma frase escrita para o cartão de ETAPA — à sua
     * própria, e lia-se «O processo não pode avançar para além de «Angariação
     * do Imóvel» sem o consentimento RGPD assinado pelo proprietário. As
     * campanhas abrem quando isso estiver tratado.» Duas metades sobre
     * assuntos diferentes, gramaticais, que ninguém escreveu juntas — porque
     * uma vive num modelo que outro ramo reescreveu e a outra num literal de
     * JSX, e nenhum dos autores viu a junção.
     *
     * Por isso o teste **não fixa o texto de hoje**. Exige três invariantes:
     *
     *  1. cada frase nomeia o seu assunto (campanhas / flyers / marketing);
     *  2. nenhuma nomeia a etapa do portão — se voltar a pedir emprestada a
     *     frase do avanço de etapa, «Angariação do Imóvel» reaparece;
     *  3. a **moldura** (o que vem antes dos dois pontos) é a MESMA nos dois
     *     ramos do portão. A regra das campanhas não muda quando o proprietário
     *     assina o RGPD, por isso a frase sobre as campanhas também não pode
     *     mudar de assunto — só a causa, depois dos dois pontos, muda.
     */
    public function test_each_blocked_card_explains_its_own_lock_in_its_own_words(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');

        $frames = [];
        $causes = [];

        foreach (['sem_rgpd', 'rgpd_assinado_sem_contrato'] as $state) {
            $process = $this->makeProcess($consultant);
            if ($state === 'rgpd_assinado_sem_contrato') {
                $this->signRgpd($process);
                $process = $process->fresh();
            }

            $props = $this->actingAs($consultant)
                ->get(route('real-estate.process.detail', ['id' => $process->id]))
                ->viewData('page')['props']['process'];

            $reasons = [
                'campanhas' => $props['campaigns_locked_reason'],
                'flyers' => $props['flyers_locked_reason'],
                'marketing' => $props['marketing']['locked_reason'],
            ];

            foreach ($reasons as $subject => $reason) {
                $this->assertNotNull($reason, "{$subject} devia estar fechado em «{$state}».");

                // 1 — a frase é sobre o assunto do cartão.
                $this->assertStringContainsString(
                    $subject,
                    mb_strtolower($reason),
                    "A recusa de «{$subject}» não fala de {$subject} («{$state}»)."
                );

                // 2 — e não é a frase do cartão de etapa emprestada.
                $this->assertStringNotContainsString(
                    RealEstateProcess::GATE_STAGE,
                    $reason,
                    "A recusa de «{$subject}» voltou a pedir emprestada a frase do avanço de etapa."
                );

                // 3 — a causa entra LIGADA, não justaposta.
                $this->assertStringContainsString(': falta ', $reason);

                $frames[$subject][$state] = \Illuminate\Support\Str::before($reason, ': falta ');
                $causes[$subject][$state] = \Illuminate\Support\Str::after($reason, ': falta ');
            }
        }

        // 3 (continuação) — a moldura é estável nos dois ramos do portão…
        foreach ($frames as $subject => $byState) {
            $this->assertSame(
                $byState['sem_rgpd'],
                $byState['rgpd_assinado_sem_contrato'],
                "A moldura da recusa de «{$subject}» mudou com o ramo do portão que disparou."
            );
        }

        // …e a CAUSA muda, que é para o que ela serve. Sem este controlo, uma
        // frase que ignorasse o portão por completo passaria nos três pontos
        // acima.
        foreach ($causes as $subject => $byState) {
            $this->assertNotSame(
                $byState['sem_rgpd'],
                $byState['rgpd_assinado_sem_contrato'],
                "A causa da recusa de «{$subject}» não acompanhou o estado do portão."
            );
        }
        $this->assertStringContainsString('RGPD', $causes['campanhas']['sem_rgpd']);
        $this->assertStringContainsString('contrato', $causes['campanhas']['rgpd_assinado_sem_contrato']);
    }

    /** Aberto o portão, não há recusa nenhuma a mostrar. */
    public function test_no_card_claims_to_be_locked_once_the_gate_is_open(): void
    {
        $process = $this->openProcess();

        $props = $this->actingAs($process->assignee)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process'];

        $this->assertNull($props['campaigns_locked_reason']);
        $this->assertNull($props['flyers_locked_reason']);
        $this->assertNull($props['marketing']['locked_reason']);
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

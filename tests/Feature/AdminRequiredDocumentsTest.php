<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\PropertyChecklistConfirmation;
use App\Models\PropertyRequiredDocument;
use App\Models\RealEstateProcess;
use App\Models\User;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * Admin → Documentos Exigidos — LF-100242.
 *
 * O ecrã que faltava dos dois lados: até aqui mudar qualquer das duas
 * checklists obrigava a uma migração e a um deploy.
 */
class AdminRequiredDocumentsTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();

        $this->ceo = $this->userWithRole('CEO');
    }

    private function save(array $payload, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->ceo)
            ->post(route('admin.required-documents.update'), $payload);
    }

    private function genericItems(): array
    {
        return PropertyRequiredDocument::forType(PropertyRequiredDocument::GENERIC_TYPE)->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'title' => $row->title,
                'subtitle' => $row->subtitle,
                'is_required' => (bool) $row->is_required,
            ])->all();
    }

    public function test_the_screen_shows_both_checklists(): void
    {
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->actingAs($this->ceo)
            ->get(route('admin.required-documents.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/RequiredDocuments')
                ->where('property.groups.0.type', PropertyRequiredDocument::GENERIC_TYPE)
                ->where('property.groups.0.items.0.title', 'Caderneta Predial')
                ->has('funding.groups')
                ->where('funding.fallbackType', 'Crédito Pessoal'));
    }

    public function test_only_the_ceo_superadmin_and_credit_manager_get_in(): void
    {
        // LF-1494: the credit manager keeps the credit lists.
        $this->actingAs($this->userWithRole('CreditManager'))
            ->get(route('admin.required-documents.index'))
            ->assertOk();

        $this->actingAs($this->userWithRole('CreditTeamManager'))
            ->get(route('admin.required-documents.index'))
            ->assertRedirect(route('homepage'));

        $this->actingAs($this->userWithRole('Consultant'))
            ->get(route('admin.required-documents.index'))
            ->assertRedirect(route('homepage'));

        $this->actingAs($this->userWithRole('RealEstateManager'))
            ->get(route('admin.required-documents.index'))
            ->assertRedirect(route('homepage'));

        $this->actingAs($this->userWithRole('SuperAdmin'))
            ->get(route('admin.required-documents.index'))
            ->assertOk();
    }

    public function test_the_property_list_can_be_changed_without_a_migration(): void
    {
        $items = $this->genericItems();
        $items[] = ['id' => null, 'title' => 'Declaração de não dívida ao condomínio', 'subtitle' => 'Pedida à administração.', 'is_required' => false];
        array_shift($items); // a L&F decide que a caderneta deixa de ser pedida

        $this->save([
            'list' => 'property',
            'type' => PropertyRequiredDocument::GENERIC_TYPE,
            'items' => $items,
        ])->assertSessionHasNoErrors();

        $fresh = PropertyRequiredDocument::forType(PropertyRequiredDocument::GENERIC_TYPE)->get();
        $this->assertSame(6, $fresh->count());
        $this->assertFalse($fresh->contains('title', 'Caderneta Predial'));
        $this->assertSame('Declaração de não dívida ao condomínio', $fresh->last()->title);
        // A ordem é a ordem do ecrã.
        $this->assertSame([1, 2, 3, 4, 5, 6], $fresh->pluck('order')->all());
    }

    public function test_a_line_with_uploaded_files_cannot_be_removed(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $item = PropertyRequiredDocument::forType(PropertyRequiredDocument::GENERIC_TYPE)->first();

        Document::create([
            'name' => 'caderneta.pdf',
            'path' => 'real-estate-processes/' . $process->id . '/documentos-imovel/1.pdf',
            'size' => 10,
            'url' => '',
            'is_public' => false,
            'document_type' => RealEstateProcess::PROPERTY_DOCUMENT_TYPE,
            'real_estate_process_id' => $process->id,
            'property_required_document_id' => $item->id,
            'created_by' => $consultant->id,
        ]);

        $items = array_values(array_filter($this->genericItems(), fn ($i) => $i['id'] !== $item->id));

        $this->save([
            'list' => 'property',
            'type' => PropertyRequiredDocument::GENERIC_TYPE,
            'items' => $items,
        ])->assertSessionHasErrors('items');

        $this->assertDatabaseHas('property_required_documents', ['id' => $item->id]);
    }

    public function test_the_generic_property_list_cannot_be_emptied(): void
    {
        $this->save([
            'list' => 'property',
            'type' => PropertyRequiredDocument::GENERIC_TYPE,
            'items' => [],
        ])->assertSessionHasErrors('items');

        $this->assertSame(6, PropertyRequiredDocument::forType(PropertyRequiredDocument::GENERIC_TYPE)->count());
    }

    public function test_repeated_titles_are_refused(): void
    {
        $items = $this->genericItems();
        $items[] = ['id' => null, 'title' => 'caderneta predial', 'subtitle' => null, 'is_required' => true];

        $this->save([
            'list' => 'property',
            'type' => PropertyRequiredDocument::GENERIC_TYPE,
            'items' => $items,
        ])->assertSessionHasErrors('items');
    }

    public function test_a_property_type_can_get_its_own_list(): void
    {
        $this->save([
            'list' => 'property',
            'type' => 'Terreno',
            'items' => [['id' => null, 'title' => 'Certidão de Teor Matricial', 'subtitle' => null, 'is_required' => true]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, PropertyRequiredDocument::forType('Terreno')->count());
        // A genérica fica intacta.
        $this->assertSame(6, PropertyRequiredDocument::forType(PropertyRequiredDocument::GENERIC_TYPE)->count());
    }

    public function test_every_financing_type_is_listed_even_without_a_list_of_its_own(): void
    {
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->actingAs($this->ceo)
            ->get(route('admin.required-documents.index'))
            ->assertOk()
            ->assertInertia(function ($page) {
                $groups = collect($page->toArray()['props']['funding']['groups'])->keyBy('type');
                // Every type the platform offers, in its order, by its screen label.
                $this->assertSame(array_keys(\App\Support\FinancingType::LABELS), $groups->keys()->take(count(\App\Support\FinancingType::LABELS))->all());
                $this->assertSame('Crédito ao Consumo (Empresarial)', $groups['Crédito ao Consumo']['label']);
                $this->assertSame('Crédito Empresarial (Hipotecário)', $groups['Crédito Empresarial']['label']);
                $this->assertSame('Crédito Pessoal (Novo Banco)', $groups['Crédito Pessoal']['label']);
                $this->assertCount(0, $groups['Crédito ao Consumo']['items']);
                $this->assertTrue($groups['Crédito Empresarial']['documents_paused']);
                $this->assertFalse($groups['Crédito ao Consumo']['documents_paused']);
                $this->assertSame('Crédito Pessoal (Novo Banco)', $page->toArray()['props']['funding']['fallbackLabel']);
            });
    }

    public function test_the_credit_manager_only_keeps_the_credit_financing_lists(): void
    {
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $gc = $this->userWithRole('CreditManager');

        $this->actingAs($gc)->get(route('admin.required-documents.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('tabs', ['funding']));
        $this->actingAs($this->ceo)->get(route('admin.required-documents.index'))
            ->assertInertia(fn ($page) => $page->where('tabs', ['property', 'funding', 'funding_property']));

        // The credit lists: yes.
        $this->save(['list' => 'funding', 'type' => 'Crédito ao Consumo', 'items' => [
            ['id' => null, 'title' => 'Certidão Permanente', 'subtitle' => null, 'is_required' => true, 'is_per_holder' => false],
        ]], $gc)->assertSessionHasNoErrors();
        $this->assertSame(1, FundingRequiredDocument::where('financing_type', 'Crédito ao Consumo')->count());

        // Everything else on the page: no.
        $before = $this->genericItems();
        $this->save(['list' => 'property', 'type' => PropertyRequiredDocument::GENERIC_TYPE, 'items' => []], $gc)->assertForbidden();
        $this->save(['list' => 'funding_property', 'type' => '*', 'items' => []], $gc)->assertForbidden();
        $this->actingAs($gc)->post(route('admin.required-documents.confirm'))->assertForbidden();
        $this->actingAs($gc)->post(route('admin.required-documents.property-auto'), ['enabled' => false])->assertForbidden();
        $this->assertSame($before, $this->genericItems());
        $this->assertFalse(PropertyChecklistConfirmation::isConfirmed());
    }

    public function test_the_company_list_counts_per_managing_partner(): void
    {
        $this->actingAs($this->ceo)->get(route('admin.required-documents.index'))
            ->assertInertia(function ($page) {
                $groups = collect($page->toArray()['props']['funding']['groups'])->keyBy('type');
                $this->assertTrue($groups['Crédito Empresarial']['company']);
                $this->assertFalse($groups['Nova Aquisição']['company']);
            });
    }

    // ——— The documents request mode per type (Ricardo, 15/10/2026) ———

    public function test_each_type_starts_in_the_mode_it_had_before(): void
    {
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->assertSame('own', \App\Support\FundingDocumentsMode::mode('Nova Aquisição'));
        $this->assertSame('fallback', \App\Support\FundingDocumentsMode::mode('Crédito ao Consumo'), 'it borrowed Crédito Pessoal silently');
        $this->assertSame('paused', \App\Support\FundingDocumentsMode::mode('Crédito Empresarial'));
        $this->assertSame('fallback', \App\Support\FundingDocumentsMode::mode('Transferência BBVA'), 'legacy free-text types keep the Crédito Pessoal list');
        $this->assertSame('fallback', \App\Support\FundingDocumentsMode::mode(''));

        $pessoal = FundingRequiredDocument::forType('Crédito Pessoal')->pluck('title')->all();
        $this->assertSame($pessoal, \App\Support\FundingDocumentsMode::rows('Crédito ao Consumo')->pluck('title')->all());
        $this->assertSame($pessoal, \App\Support\FundingDocumentsMode::rows('Transferência BBVA')->pluck('title')->all());
        $this->assertSame([], \App\Support\FundingDocumentsMode::rows('Crédito Empresarial')->all());
        $this->assertTrue(\App\Support\FundingDocumentsMode::paused('Crédito Empresarial'));
        $this->assertFalse(\App\Support\FundingDocumentsMode::paused('Crédito ao Consumo'));
    }

    public function test_the_mode_is_changed_on_the_page_and_publishing_needs_a_list(): void
    {
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $gc = $this->userWithRole('CreditManager');
        $post = fn (array $p) => $this->actingAs($gc)->post(route('admin.required-documents.funding-mode'), $p);

        // Empty list: cannot be published.
        $post(['type' => 'Crédito Empresarial', 'mode' => 'own'])->assertSessionHasErrors('mode');
        $this->assertSame('paused', \App\Support\FundingDocumentsMode::mode('Crédito Empresarial'));

        // With a list, it can; the processes then ask for exactly that list.
        $this->save(['list' => 'funding', 'type' => 'Crédito Empresarial', 'items' => [
            ['id' => null, 'title' => 'Certidão Permanente', 'subtitle' => null, 'is_required' => true, 'is_per_holder' => false],
        ]], $gc)->assertSessionHasNoErrors();
        $post(['type' => 'Crédito Empresarial', 'mode' => 'own'])->assertSessionHasNoErrors();
        $this->assertSame('own', \App\Support\FundingDocumentsMode::mode('Crédito Empresarial'));
        $this->assertFalse(\App\Support\FundingDocumentsMode::paused('Crédito Empresarial'));
        $this->assertSame(['Certidão Permanente'], \App\Support\FundingDocumentsMode::rows('Crédito Empresarial')->pluck('title')->all());

        // The Consumo list can be paused (nothing asked) and pointed back at Crédito Pessoal.
        $post(['type' => 'Crédito ao Consumo', 'mode' => 'paused'])->assertSessionHasNoErrors();
        $this->assertTrue(\App\Support\FundingDocumentsMode::paused('Crédito ao Consumo'));
        $this->assertSame([], \App\Support\FundingDocumentsMode::rows('Crédito ao Consumo')->all());
        $post(['type' => 'Crédito ao Consumo', 'mode' => 'fallback'])->assertSessionHasNoErrors();
        $this->assertFalse(\App\Support\FundingDocumentsMode::paused('Crédito ao Consumo'));

        // Crédito Pessoal cannot borrow itself; unknown types and modes are refused.
        $post(['type' => 'Crédito Pessoal', 'mode' => 'fallback'])->assertSessionHasErrors('mode');
        $post(['type' => 'Transferência BBVA', 'mode' => 'paused'])->assertSessionHasErrors('type');
        $post(['type' => 'Nova Aquisição', 'mode' => 'later'])->assertSessionHasErrors('mode');

        // The page reports the mode of each type.
        $this->actingAs($gc)->get(route('admin.required-documents.index'))
            ->assertInertia(function ($page) {
                $groups = collect($page->toArray()['props']['funding']['groups'])->keyBy('type');
                $this->assertSame('own', $groups['Crédito Empresarial']['mode']);
                $this->assertSame('fallback', $groups['Crédito ao Consumo']['mode']);
                $this->assertSame(0, $groups['Crédito Empresarial']['waiting']);
            });
    }

    public function test_a_type_with_clients_mid_documents_cannot_be_paused(): void
    {
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $sectorId = \App\Models\BusinessSector::firstOrCreate(['name' => 'Financiamentos'], ['slug' => 'financiamentos'])->id;
        $status = \App\Models\ProposalStatus::where('slug', 'funding-pending-validation')->first()
            ?? tap(new \App\Models\ProposalStatus(), fn ($s) => $s->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => $sectorId])->save());
        $open = \App\Models\Proposal::create(['business_sector_id' => $sectorId, 'proposal_status_id' => $status->id, 'creator_id' => $this->ceo->id, 'stage' => 'Documentos requisitados', 'priority' => 'media']);
        \App\Models\FundingProposal::create(['proposal_id' => $open->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 1000]);
        $closed = \App\Models\Proposal::create(['business_sector_id' => $sectorId, 'proposal_status_id' => $status->id, 'creator_id' => $this->ceo->id, 'stage' => 'Simulação banco', 'priority' => 'media']);
        \App\Models\FundingProposal::create(['proposal_id' => $closed->id, 'financing_type' => 'Transferência', 'requested_capital' => 1000]);

        $post = fn (array $p) => $this->actingAs($this->ceo)->post(route('admin.required-documents.funding-mode'), $p);

        // A client holds an active link on a Nova Aquisição: no pause.
        $post(['type' => 'Nova Aquisição', 'mode' => 'paused'])->assertSessionHasErrors('mode');
        $this->assertSame('own', \App\Support\FundingDocumentsMode::mode('Nova Aquisição'));
        // The list switch itself stays possible (the detail page repairs it).
        $post(['type' => 'Nova Aquisição', 'mode' => 'fallback'])->assertSessionHasNoErrors();
        // Past the documents phase the type can be paused.
        $post(['type' => 'Transferência', 'mode' => 'paused'])->assertSessionHasNoErrors();

        $this->actingAs($this->ceo)->get(route('admin.required-documents.index'))
            ->assertInertia(function ($page) {
                $groups = collect($page->toArray()['props']['funding']['groups'])->keyBy('type');
                $this->assertSame(1, $groups['Nova Aquisição']['in_documents_phase']);
                $this->assertSame(0, $groups['Transferência']['in_documents_phase']);
            });
    }

    public function test_legacy_free_text_types_are_not_listed_but_keep_their_rows(): void
    {
        $this->seed(FundingRequiredDocumentsSeeder::class);
        (new FundingRequiredDocument())->forceFill(['financing_type' => 'Transferência BBVA', 'title' => 'Extrato do crédito atual', 'order' => 1, 'is_required' => true, 'is_per_holder' => false])->save();

        $this->actingAs($this->ceo)->get(route('admin.required-documents.index'))
            ->assertInertia(function ($page) {
                $this->assertSame(array_keys(\App\Support\FinancingType::LABELS), array_column($page->toArray()['props']['funding']['groups'], 'type'));
            });
        $this->assertSame(['Extrato do crédito atual'], \App\Support\FundingDocumentsMode::rows('Transferência BBVA')->pluck('title')->all());
    }

    public function test_a_published_list_cannot_be_emptied(): void
    {
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->save(['list' => 'funding', 'type' => 'Nova Aquisição', 'items' => []])
            ->assertSessionHasErrors('items');
        $this->assertTrue(FundingRequiredDocument::forType('Nova Aquisição')->exists());

        // Paused first, then it can.
        \App\Support\FundingDocumentsMode::setMode('Nova Aquisição', 'paused');
        $this->save(['list' => 'funding', 'type' => 'Nova Aquisição', 'items' => []])
            ->assertSessionHasNoErrors();
        $this->assertFalse(FundingRequiredDocument::forType('Nova Aquisição')->exists());
    }

    public function test_a_type_without_a_list_gets_its_first_one_here(): void
    {
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->save(['list' => 'funding', 'type' => 'Crédito ao Consumo', 'items' => [
            ['id' => null, 'title' => 'Certidão Permanente', 'subtitle' => null, 'is_required' => true, 'is_per_holder' => false],
            ['id' => null, 'title' => 'IES dos últimos 2 anos', 'subtitle' => null, 'is_required' => true, 'is_per_holder' => false],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(['Certidão Permanente', 'IES dos últimos 2 anos'],
            FundingRequiredDocument::forType('Crédito ao Consumo')->pluck('title')->all());
    }

    public function test_the_funding_list_is_editable_too_including_per_holder(): void
    {
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $items = FundingRequiredDocument::forType('Crédito Pessoal')->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'title' => $row->title,
                'subtitle' => $row->subtitle,
                'is_required' => (bool) $row->is_required,
                'is_per_holder' => (bool) $row->is_per_holder,
            ])->all();
        $items[] = ['id' => null, 'title' => 'Comprovativo de IBAN', 'subtitle' => null, 'is_required' => true, 'is_per_holder' => false];

        $this->save(['list' => 'funding', 'type' => 'Crédito Pessoal', 'items' => $items])
            ->assertSessionHasNoErrors();

        $added = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('title', 'Comprovativo de IBAN')->sole();
        $this->assertFalse((bool) $added->is_per_holder);
    }

    public function test_creating_a_per_type_list_warns_about_the_processes_it_will_govern(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant, ['stage' => 'Requisição de Documentos do Imóvel']);
        $type = $process->house->property_type;

        // M1 — quem grava tem de ver a consequência, não descobri-la depois.
        $this->save([
            'list' => 'property',
            'type' => $type,
            'items' => [['id' => null, 'title' => 'Certidão de Infraestruturas', 'subtitle' => null, 'is_required' => true]],
        ])->assertSessionHas('warning', fn (string $warning) => str_contains($warning, '1 processo'));
    }

    public function test_a_closed_process_is_not_counted_in_the_warning(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant, ['stage' => 'Requisição de Documentos do Imóvel']);
        $type = $process->house->property_type;
        $process->forceFill(['stage' => 'Recusado', 'closed_at' => now()])->save();

        $this->save([
            'list' => 'property',
            'type' => $type,
            'items' => [['id' => null, 'title' => 'Certidão de Infraestruturas', 'subtitle' => null, 'is_required' => true]],
        ])->assertSessionMissing('warning');
    }

    public function test_making_the_list_shorter_lets_a_stuck_process_move_on(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant, ['stage' => 'Requisição de Documentos do Imóvel']);
        $this->signRgpd($process);
        $this->registerContract($process);
        // Seeded straight into the stage: send the owner's link, as entering it does.
        \Illuminate\Support\Facades\Notification::fake();
        \App\Models\RealEstatePropertyDocsRequest::dispatchForProcess($process);

        // Só um documento entregue, de seis.
        $first = PropertyRequiredDocument::forType(PropertyRequiredDocument::GENERIC_TYPE)->first();
        Document::create([
            'name' => 'caderneta.pdf',
            'path' => 'real-estate-processes/' . $process->id . '/documentos-imovel/1.pdf',
            'size' => 10,
            'url' => '',
            'is_public' => false,
            'document_type' => RealEstateProcess::PROPERTY_DOCUMENT_TYPE,
            'real_estate_process_id' => $process->id,
            'property_required_document_id' => $first->id,
            'created_by' => $consultant->id,
            // A team upload is approved on arrival (uploadPropertyDocument).
            'review_status' => 'approved',
            'submitted_at' => now(),
        ]);
        $this->assertSame('Requisição de Documentos do Imóvel', $process->fresh()->stage);

        // A L&F decide que, afinal, só a caderneta é obrigatória.
        // array_replace e não `+`: a união guarda o operando da ESQUERDA, por
        // isso `['is_required' => …] + $i` funcionava por acaso e o contrário
        // não — a mesma armadilha que escondeu o url do documento no payload.
        $items = array_map(
            fn (array $i) => array_replace($i, ['is_required' => $i['id'] === $first->id]),
            $this->genericItems()
        );

        $this->save([
            'list' => 'property',
            'type' => PropertyRequiredDocument::GENERIC_TYPE,
            'items' => $items,
        ])->assertSessionHasNoErrors();

        // LF-100383 — nothing moves on its own any more: the shorter list
        // un-sticks the round, and «Concluir e aprovar» is what moves it.
        $fresh = $process->fresh();
        $this->assertSame('Requisição de Documentos do Imóvel', $fresh->stage);
        $this->assertSame('approve', $fresh->propertyDocumentsValidationSummary()['ready']);

        $this->actingAs($consultant)
            ->post(route('real-estate.process.finalize-property-documents', ['id' => $process->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame('Marketing do Imóvel', $process->fresh()->stage);
    }

    // ------------------------------------------------------------------- M2
    // O aviso «lista inicial, a confirmar» tem de poder calar-se por
    // confirmação, e não só por alguém estragar a lista.

    public function test_the_lf_can_silence_the_banner_by_confirming_without_touching_the_list(): void
    {
        $this->assertTrue(PropertyChecklistConfirmation::shouldWarnInitialList());

        $this->actingAs($this->ceo)
            ->post(route('admin.required-documents.confirm'))
            ->assertSessionHasNoErrors();

        // A lista continua exactamente igual à semeada...
        $this->assertTrue(PropertyRequiredDocument::listIsUntouched());
        // ...e mesmo assim o aviso cala-se, porque já não é sugestão nossa.
        $this->assertFalse(PropertyChecklistConfirmation::shouldWarnInitialList());
    }

    public function test_a_confirmation_records_who_and_when_and_what(): void
    {
        $this->actingAs($this->ceo)->post(route('admin.required-documents.confirm'));

        $confirmation = PropertyChecklistConfirmation::current();

        $this->assertSame($this->ceo->id, $confirmation->confirmed_by);
        $this->assertNotNull($confirmation->confirmed_at);
        $this->assertStringContainsString('Caderneta Predial', $confirmation->confirmed_titles);
    }

    public function test_editing_the_list_after_confirming_never_brings_the_banner_back(): void
    {
        $this->actingAs($this->ceo)->post(route('admin.required-documents.confirm'));

        PropertyRequiredDocument::forType(PropertyRequiredDocument::GENERIC_TYPE)->first()
            ->update(['title' => 'Outro documento qualquer']);
        $this->assertFalse(PropertyChecklistConfirmation::shouldWarnInitialList());

        // E nem sequer desfazer a edição o traz de volta: confirmada é confirmada.
        PropertyRequiredDocument::query()->delete();
        $this->seed(\Database\Seeders\PropertyRequiredDocumentsSeeder::class);
        $this->assertTrue(PropertyRequiredDocument::listIsUntouched());
        $this->assertFalse(PropertyChecklistConfirmation::shouldWarnInitialList());
    }

    public function test_the_screen_and_the_process_agree_on_the_banner(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);

        $this->actingAs($this->ceo)->get(route('admin.required-documents.index'))
            ->assertInertia(fn ($page) => $page->where('property.isInitialList', true)->where('property.confirmation', null));
        $this->actingAs($consultant)->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->assertInertia(fn ($page) => $page->where('process.property_documents_initial_list', true));

        $this->actingAs($this->ceo)->post(route('admin.required-documents.confirm'));

        $this->actingAs($this->ceo)->get(route('admin.required-documents.index'))
            ->assertInertia(fn ($page) => $page
                ->where('property.isInitialList', false)
                ->where('property.confirmation.confirmed_by', $this->ceo->name));
        $this->actingAs($consultant)->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->assertInertia(fn ($page) => $page->where('process.property_documents_initial_list', false));
    }

    public function test_the_confirmation_line_stops_claiming_a_list_that_has_since_changed(): void
    {
        $this->actingAs($this->ceo)->post(route('admin.required-documents.confirm'));

        // Logo a seguir, a frase é verdade: é esta a lista confirmada.
        $this->actingAs($this->ceo)->get(route('admin.required-documents.index'))
            ->assertInertia(fn ($page) => $page->where('property.confirmation.still_matches', true));

        // Depois de a editarem, «confirmada por X em Y» seria verdade sobre um
        // estado que já não existe — o mesmo género de frase certa-mas-enganadora
        // que este trabalho todo andou a apagar.
        PropertyRequiredDocument::forType(PropertyRequiredDocument::GENERIC_TYPE)->first()
            ->update(['title' => 'Caderneta Predial (nova redação)']);

        $this->actingAs($this->ceo)->get(route('admin.required-documents.index'))
            ->assertInertia(fn ($page) => $page
                ->where('property.confirmation.still_matches', false)
                // O aviso «lista inicial» continua calado, e bem: a partir da
                // confirmação as edições são da L&F, não sugestões nossas.
                ->where('property.isInitialList', false));
    }

    public function test_acrescentar_uma_lista_por_tipo_tambem_desfaz_a_correspondencia(): void
    {
        $this->actingAs($this->ceo)->post(route('admin.required-documents.confirm'));

        PropertyRequiredDocument::create([
            'property_type' => 'Terreno',
            'order' => 1,
            'title' => 'Certidão de Teor Matricial',
            'is_required' => true,
        ]);

        $this->actingAs($this->ceo)->get(route('admin.required-documents.index'))
            ->assertInertia(fn ($page) => $page->where('property.confirmation.still_matches', false));
    }

    public function test_only_the_ceo_and_superadmin_can_confirm(): void
    {
        $this->actingAs($this->userWithRole('RealEstateManager'))
            ->post(route('admin.required-documents.confirm'))
            ->assertRedirect(route('homepage'));

        $this->assertFalse(PropertyChecklistConfirmation::isConfirmed());
    }
}

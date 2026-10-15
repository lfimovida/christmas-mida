<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\GeneralSetting;
use App\Models\PropertyChecklistConfirmation;
use App\Models\PropertyRequiredDocument;
use App\Models\RealEstateProcess;
use App\Services\PropertyDocumentRequestService;
use App\Services\RealEstateStageAutoAdvance;
use App\Support\FinancingType;
use App\Support\FundingDocumentsMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Admin → Documentos Exigidos (LF-100242).
 *
 * **O ecrã que faltava dos dois lados.** O crédito guarda a sua checklist em
 * `funding_required_documents` desde maio, mas nunca teve ecrã: mudar a lista de
 * documentos pedidos ao cliente obriga hoje a escrever uma migração e a fazer
 * deploy. O imobiliário nasce agora com a mesma tabela — e seria o mesmo
 * problema outra vez.
 *
 * Com este ecrã a L&F passa a mandar nas duas listas sem nos pedir nada: o dia
 * em que o Francisco responder à Q3 do épico (que documentos compõem a
 * «Requisição de Documentos do Imóvel») a resposta é uma edição aqui.
 *
 * Duas regras de segurança que o ecrã impõe e a tabela não:
 *  - uma linha que já tem ficheiros carregados **não se apaga**. As FKs são
 *    `nullOnDelete`, por isso apagá-la deixaria os ficheiros no disco sem dizer
 *    a que documento pertencem. Desativa-se tornando-a não obrigatória, ou
 *    renomeia-se — nunca se apaga por baixo de quem já entregou.
 *  - a lista genérica do imóvel não pode ficar vazia: um processo sem checklist
 *    nenhuma nunca mais avançaria sozinho para o marketing.
 */
class RequiredDocumentsController extends Controller
{
    /**
     * LF-1494 (Ricardo, 15/10): the credit manager only keeps the credit
     * financing lists; the real-estate lists, their confirmation and the
     * property switch stay with the CEO and SuperAdmin.
     */
    private function onlyFundingLists(): bool
    {
        return ! Auth::user()?->hasAnyRole(['CEO', 'SuperAdmin']);
    }

    private function refuseUnlessFullAccess(): void
    {
        abort_if($this->onlyFundingLists(), 403, 'Só podes gerir os documentos de financiamento do crédito.');
    }

    public function index()
    {
        return Inertia::render('Admin/RequiredDocuments', [
            'tabs' => $this->onlyFundingLists() ? ['funding'] : ['property', 'funding', 'funding_property'],
            'property' => [
                'genericType' => PropertyRequiredDocument::GENERIC_TYPE,
                'genericTypeLabel' => PropertyRequiredDocument::GENERIC_TYPE_LABEL,
                'groups' => $this->propertyGroups(),
                // M2 — o aviso «lista inicial, a confirmar» só faz sentido
                // enquanto a lista for de facto a nossa sugestão E ninguém a
                // tiver confirmado. Depois de a L&F lhe mexer, ou de a
                // confirmar, repeti-lo é mentira.
                'isInitialList' => PropertyChecklistConfirmation::shouldWarnInitialList(),
                'confirmation' => ($c = PropertyChecklistConfirmation::current()) ? [
                    'confirmed_by' => $c->confirmer?->name,
                    'confirmed_at_formatted' => $c->confirmed_at?->format('d-m-Y H:i'),
                    // A lista de hoje ainda é a que foi confirmada? Sem isto, a
                    // frase «confirmada por X em Y» ficava a descrever uma lista
                    // que já mudou.
                    'still_matches' => $c->matchesCurrentList(),
                ] : null,
                // Tipos de imóvel já usados nos imóveis registados, para o
                // ecrã sugerir uma lista em vez de pedir texto livre.
                'suggestedTypes' => DB::table('houses')
                    ->whereNotNull('property_type')
                    ->where('property_type', '!=', '')
                    ->distinct()
                    ->orderBy('property_type')
                    ->pluck('property_type')
                    ->all(),
            ],
            'funding' => [
                'groups' => $this->fundingGroups(),
                'fallbackType' => FundingDocumentsMode::FALLBACK_TYPE,
                'fallbackLabel' => FinancingType::label(FundingDocumentsMode::FALLBACK_TYPE),
            ],
            // LF-1460 — os documentos do imóvel que o banco pede para a
            // avaliação, e o interruptor «pedir na escolha do banco».
            'fundingProperty' => [
                'group' => $this->fundingPropertyGroup(),
                'autoRequest' => PropertyDocumentRequestService::autoRequestEnabled(),
                'typesWithoutProperty' => FinancingType::WITHOUT_PROPERTY,
            ],
        ]);
    }

    /**
     * LF-1460 — liga/desliga o pedido automático dos documentos do imóvel
     * quando o cliente escolhe o banco. Desligado, a gestora pede-os à mão no
     * processo (Banco Selecionado).
     */
    public function updatePropertyAutoRequest(Request $request)
    {
        $this->refuseUnlessFullAccess();

        $validated = $request->validate(['enabled' => 'required|boolean']);

        GeneralSetting::updateOrCreate(
            ['key' => PropertyDocumentRequestService::AUTO_SETTING_KEY],
            [
                'value' => $validated['enabled'] ? 'true' : 'false',
                'type' => 'boolean',
                'description' => 'Crédito: pedir ao cliente os documentos do imóvel automaticamente quando ele escolhe o banco. Desligado, a gestora pede-os à mão em «Banco Selecionado».',
            ]
        );

        return redirect()->back()->with('success', $validated['enabled']
            ? 'O pedido dos documentos do imóvel passa a sair sozinho quando o cliente escolhe o banco.'
            : 'O pedido dos documentos do imóvel passa a ser feito pela gestora, no processo.');
    }

    /** A lista do imóvel do crédito (uma só, para todos os tipos com imóvel). */
    private function fundingPropertyGroup(): array
    {
        $rows = FundingRequiredDocument::query()->propertySlots()->get();
        $uploadCounts = Document::query()
            ->whereIn('funding_required_document_id', $rows->pluck('id'))
            ->select('funding_required_document_id', DB::raw('COUNT(*) as total'))
            ->groupBy('funding_required_document_id')
            ->pluck('total', 'funding_required_document_id');

        return [
            'type' => FundingRequiredDocument::PROPERTY_LIST_TYPE,
            'label' => 'Documentos do imóvel para a avaliação bancária',
            'items' => $rows->map(fn (FundingRequiredDocument $row) => [
                'id' => $row->id,
                'title' => $row->title,
                'subtitle' => $row->subtitle,
                'is_required' => (bool) $row->is_required,
                'order' => $row->order,
                'uploads' => (int) ($uploadCounts[$row->id] ?? 0),
            ])->values()->all(),
        ];
    }

    /**
     * «A L&F confirmou esta lista» — cala o aviso sem obrigar a estragar nada.
     *
     * Guarda os títulos tal como estavam nesse dia: a lista pode mudar depois,
     * e o rasto continua a dizer ao que a confirmação se referia.
     */
    public function confirm()
    {
        $this->refuseUnlessFullAccess();

        PropertyChecklistConfirmation::create([
            'confirmed_by' => Auth::id(),
            'confirmed_at' => now(),
            'confirmed_titles' => PropertyChecklistConfirmation::snapshotTitles(),
        ]);

        return redirect()->back()->with('success', 'Checklist de documentos do imóvel confirmada.');
    }

    /** As linhas do imóvel, agrupadas por tipo, com a contagem de ficheiros. */
    private function propertyGroups(): array
    {
        $uploadCounts = Document::query()
            ->whereNotNull('property_required_document_id')
            ->select('property_required_document_id', DB::raw('COUNT(*) as total'))
            ->groupBy('property_required_document_id')
            ->pluck('total', 'property_required_document_id');

        return PropertyRequiredDocument::orderByRaw('property_type = ? DESC', [PropertyRequiredDocument::GENERIC_TYPE])
            ->orderBy('property_type')
            ->orderBy('order')
            ->get()
            ->groupBy('property_type')
            ->map(fn ($rows, $type) => [
                'type' => $type,
                'label' => $type === PropertyRequiredDocument::GENERIC_TYPE
                    ? PropertyRequiredDocument::GENERIC_TYPE_LABEL
                    : $type,
                'items' => $rows->map(fn (PropertyRequiredDocument $row) => [
                    'id' => $row->id,
                    'title' => $row->title,
                    'subtitle' => $row->subtitle,
                    'is_required' => (bool) $row->is_required,
                    'order' => $row->order,
                    'uploads' => (int) ($uploadCounts[$row->id] ?? 0),
                ])->values(),
            ])
            ->values()
            ->all();
    }

    /**
     * The credit lists, one per financing type. Every type the platform offers
     * is listed (FinancingType::LABELS, in that order, by its screen label),
     * including the ones with no list of their own yet, so a list can be
     * created for them here; any other stored type follows.
     */
    private function fundingGroups(): array
    {
        $uploadCounts = Document::query()
            ->whereNotNull('funding_required_document_id')
            ->select('funding_required_document_id', DB::raw('COUNT(*) as total'))
            ->groupBy('funding_required_document_id')
            ->pluck('total', 'funding_required_document_id');

        $rowsByType = FundingRequiredDocument::orderBy('financing_type')
            // LF-1460: a lista do imóvel tem secção própria.
            ->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', '!=', FundingRequiredDocument::KIND_PROPERTY))
            ->orderBy('order')
            ->get()
            ->groupBy('financing_type');

        $group = fn (string $type, $rows) => [
            'type' => $type,
            'label' => FinancingType::label($type),
            'items' => collect($rows)->map(fn (FundingRequiredDocument $row) => [
                'id' => $row->id,
                'title' => $row->title,
                'subtitle' => $row->subtitle,
                'is_required' => (bool) $row->is_required,
                'is_per_holder' => (bool) $row->is_per_holder,
                'order' => $row->order,
                'uploads' => (int) ($uploadCounts[$row->id] ?? 0),
            ])->values(),
            // What the processes of this type ask the client for (own list,
            // the «Crédito Pessoal» one, or nothing while paused) — chosen here.
            'mode' => FundingDocumentsMode::mode($type),
            'documents_paused' => FundingDocumentsMode::paused($type),
            // Processes that signed every RGPD and are waiting for a request:
            // the number the publish confirmation quotes.
            'waiting' => $this->waitingForRequest($type),
            // Processes whose client holds an active documents link: pausing
            // would empty his page, and a list switch changes what he sees.
            'in_documents_phase' => $this->inDocumentsPhase($type)->count(),
            // LF-1494: per-person documents are «um por sócio-gerente».
            'company' => FinancingType::isCompany($type),
        ];

        $groups = [];
        foreach (array_keys(FinancingType::LABELS) as $type) {
            $groups[] = $group($type, $rowsByType->get($type, []));
        }
        foreach ($rowsByType as $type => $rows) {
            if (! array_key_exists($type, FinancingType::LABELS)) {
                $groups[] = $group((string) $type, $rows);
            }
        }

        return $groups;
    }

    /**
     * Processes of a type sitting in «RGPD enviado» with no documents request
     * sent yet: once the type is published, the credit team sends it from each
     * process («Reenviar pedido»); nothing goes out by itself.
     */
    private function waitingForRequest(string $type): int
    {
        return (int) \App\Models\Proposal::query()
            ->where('stage', 'RGPD enviado')
            ->whereNull('docs_request_sent_at')
            ->whereIn('id', FundingProposal::where('financing_type', $type)->select('proposal_id'))
            ->count();
    }

    /**
     * Processes of a type sitting in the documents phase (the client has an
     * active upload link): «Documentos requisitados» / «Documentos em validação».
     */
    private function inDocumentsPhase(string $type): \Illuminate\Support\Collection
    {
        return \App\Models\Proposal::query()
            ->whereIn('stage', \App\Models\Proposal::DOCS_WINDOW_STAGES)
            ->whereIn('id', FundingProposal::where('financing_type', $type)->select('proposal_id'))
            ->orderBy('id')
            ->get(['id', 'number']);
    }

    /**
     * The documents request mode of a financing type: its own list, the
     * «Crédito Pessoal» list, or paused (Ricardo, 15/10/2026).
     */
    public function updateFundingMode(Request $request)
    {
        $validated = $request->validate([
            'type' => ['required', 'string', \Illuminate\Validation\Rule::in(array_keys(FinancingType::LABELS))],
            'mode' => ['required', 'string', \Illuminate\Validation\Rule::in(FundingDocumentsMode::MODES)],
        ], [
            'type.in' => 'Esse tipo de financiamento não existe.',
        ]);

        $type = $validated['type'];
        $mode = $validated['mode'];
        $label = FinancingType::label($type);

        if ($mode === FundingDocumentsMode::OWN && ! FundingRequiredDocument::forType($type)->exists()) {
            throw ValidationException::withMessages(['mode' => 'A lista do «' . $label . '» está vazia: acrescenta e guarda pelo menos um documento antes de a publicar.']);
        }
        if ($mode === FundingDocumentsMode::FALLBACK && $type === FundingDocumentsMode::FALLBACK_TYPE) {
            throw ValidationException::withMessages(['mode' => 'O «' . $label . '» é a própria lista de recurso.']);
        }
        // Pausing while a client holds an active link would leave him a page
        // with nothing to upload and the 30-day auto-cancel still running.
        if ($mode === FundingDocumentsMode::PAUSED && FundingDocumentsMode::mode($type) !== FundingDocumentsMode::PAUSED) {
            $open = $this->inDocumentsPhase($type);
            if ($open->isNotEmpty()) {
                $numbers = $open->take(5)->map(fn ($p) => 'N° GC ' . ($p->number ?? $p->id))->implode(', ') . ($open->count() > 5 ? '…' : '');
                throw ValidationException::withMessages(['mode' => $open->count() . ' processo(s) de «' . $label . '» ' . ($open->count() === 1 ? 'está' : 'estão')
                    . ' a meio dos documentos (' . $numbers . '): não é possível pôr o pedido em pausa enquanto o cliente tiver o link ativo. Conclui ou devolve esses processos primeiro.']);
            }
        }

        FundingDocumentsMode::setMode($type, $mode);

        return redirect()->back()->with('success', match ($mode) {
            FundingDocumentsMode::OWN => 'A lista do «' . $label . '» passa a ser pedida aos clientes.',
            FundingDocumentsMode::FALLBACK => 'Os processos de «' . $label . '» passam a usar a lista do «' . FinancingType::label(FundingDocumentsMode::FALLBACK_TYPE) . '».',
            default => 'O pedido de documentos do «' . $label . '» fica em pausa: nada é pedido ao cliente.',
        });
    }

    /**
     * Guarda uma lista inteira de uma vez (a de um tipo): a ordem é a ordem das
     * linhas no ecrã, as linhas sem id são novas e as que desapareceram são
     * apagadas — se puderem.
     */
    public function update(Request $request)
    {
        $validated = $request->validate([
            'list' => 'required|in:property,funding,funding_property',
            'type' => 'required|string|max:100',
            'items' => 'present|array|max:60',
            'items.*.id' => 'nullable|integer',
            'items.*.title' => 'required|string|max:255',
            'items.*.subtitle' => 'nullable|string|max:255',
            'items.*.is_required' => 'required|boolean',
            'items.*.is_per_holder' => 'nullable|boolean',
        ], [
            'items.*.title.required' => 'Cada documento precisa de um nome.',
            'items.*.title.max' => 'O nome do documento não pode exceder 255 caracteres.',
        ]);

        if ($validated['list'] !== 'funding') {
            $this->refuseUnlessFullAccess();
        }

        $isProperty = $validated['list'] === 'property';
        // LF-1460 — a lista do imóvel do crédito: linhas de funding_required_documents
        // com kind 'imovel' e tipo '*', sempre uma por processo (não por titular).
        $isFundingProperty = $validated['list'] === 'funding_property';
        $model = $isProperty ? PropertyRequiredDocument::class : FundingRequiredDocument::class;
        $typeColumn = $isProperty ? 'property_type' : 'financing_type';
        $type = $isFundingProperty ? FundingRequiredDocument::PROPERTY_LIST_TYPE : trim($validated['type']);

        if ($type === '') {
            throw ValidationException::withMessages(['type' => 'Indica o tipo a que esta lista se aplica.']);
        }
        // O '*' é a lista do imóvel do crédito: a lista de um tipo de
        // financiamento não a pode reescrever (nem criar um tipo com esse nome).
        if ($validated['list'] === 'funding' && $type === FundingRequiredDocument::PROPERTY_LIST_TYPE) {
            throw ValidationException::withMessages(['type' => 'Esse nome de tipo está reservado.']);
        }

        // Nomes repetidos dentro da mesma lista tornariam a checklist ambígua
        // para quem a preenche (duas linhas «Caderneta Predial»).
        //
        // A chave é a MESMA que o cruzamento por título usa
        // (PropertyRequiredDocument::titleKey). Terem sido duas normalizações
        // diferentes abriu o H2: este guarda não colapsava espaços, o
        // cruzamento colapsava, e «Caderneta  Predial» passava aqui como título
        // distinto para depois colidir lá — um ficheiro a satisfazer duas
        // linhas obrigatórias e a etapa a avançar sozinha em falso. Quem
        // pergunta «são o mesmo título?» pergunta num sítio só.
        $titles = array_map(fn (array $i) => PropertyRequiredDocument::titleKey($i['title']), $validated['items']);
        if (count($titles) !== count(array_unique($titles))) {
            throw ValidationException::withMessages(['items' => 'Há documentos repetidos nesta lista.']);
        }

        // A published credit list cannot be emptied from under the processes
        // that use it: pause it (or point it at «Crédito Pessoal») first.
        if ($validated['list'] === 'funding'
            && $validated['items'] === []
            && FundingDocumentsMode::mode($type) === FundingDocumentsMode::OWN
            && FundingRequiredDocument::forType($type)->exists()) {
            throw ValidationException::withMessages([
                'items' => 'Esta lista está publicada: para a deixar vazia, muda primeiro o «Pedido de documentos» para «Em pausa» ou para a lista do «'
                    . FinancingType::label(FundingDocumentsMode::FALLBACK_TYPE) . '».',
            ]);
        }

        if ($isProperty
            && $type === PropertyRequiredDocument::GENERIC_TYPE
            && $validated['items'] === []) {
            throw ValidationException::withMessages([
                'items' => 'A lista genérica não pode ficar vazia — é a que serve os imóveis sem lista própria.',
            ]);
        }

        $existing = $model::where($typeColumn, $type)
            ->when($validated['list'] === 'funding', fn ($q) => $q->where(fn ($k) => $k->whereNull('kind')->orWhere('kind', '!=', FundingRequiredDocument::KIND_PROPERTY)))
            ->when($isFundingProperty, fn ($q) => $q->where('kind', FundingRequiredDocument::KIND_PROPERTY))
            ->get()
            ->keyBy('id');
        $keptIds = collect($validated['items'])->pluck('id')->filter()->map(fn ($id) => (int) $id);

        // Linhas removidas no ecrã: só saem se ninguém tiver carregado nada
        // para elas. As FKs são nullOnDelete — apagar uma linha com ficheiros
        // deixava-os órfãos, sem nome nenhum.
        $toDelete = $existing->reject(fn ($row) => $keptIds->contains($row->id));
        $blocked = $toDelete->filter(fn ($row) => $row->uploadedDocuments()->exists());

        if ($blocked->isNotEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'Não é possível remover «' . $blocked->pluck('title')->implode('», «')
                    . '»: já há ficheiros carregados para esse documento. Torna-o não obrigatório em vez de o remover.',
            ]);
        }

        DB::transaction(function () use ($validated, $model, $typeColumn, $type, $existing, $toDelete, $isProperty, $isFundingProperty) {
            foreach ($toDelete as $row) {
                $row->delete();
            }

            foreach ($validated['items'] as $index => $item) {
                $attributes = [
                    $typeColumn => $type,
                    'order' => $index + 1,
                    'title' => trim($item['title']),
                    'subtitle' => ($item['subtitle'] ?? null) !== null ? trim((string) $item['subtitle']) : null,
                    'is_required' => (bool) $item['is_required'],
                ];

                if ($isFundingProperty) {
                    // Documentos do imóvel: um por processo, marcados pela chave.
                    $attributes['is_per_holder'] = false;
                    $attributes['kind'] = FundingRequiredDocument::KIND_PROPERTY;
                } elseif (! $isProperty) {
                    // Só o crédito tem «um por titular».
                    $attributes['is_per_holder'] = (bool) ($item['is_per_holder'] ?? true);
                }

                $current = $item['id'] ? $existing->get((int) $item['id']) : null;

                if ($current) {
                    $current->fill($attributes)->save();
                } else {
                    $model::create($attributes);
                }
            }
        });

        // A checklist mudou: um processo que já tinha tudo o que agora é pedido
        // avança sozinho, e um que passou a ter mais para entregar fica onde
        // está (nunca recua). Só os processos ainda na requisição de documentos
        // são reavaliados — é a única etapa que depende da checklist.
        if ($isProperty) {
            $this->reevaluateRealEstateProcesses();
        }

        $redirect = redirect()->back()->with('success', 'Lista de documentos guardada.');

        // M1 — passar a haver uma lista própria para um tipo de imóvel muda a
        // lista **por baixo** dos processos desse tipo que já estavam a correr.
        // Os documentos entregues continuam visíveis no processo (o cruzamento
        // por título trata disso), mas se a lista nova pedir documentos que
        // ninguém entregou, a checklist deixa de estar completa — e isso é uma
        // consequência que quem grava tem de ver, não descobrir depois.
        if ($isProperty && ($affected = $this->affectedProcessCount($type)) > 0) {
            $redirect->with('warning', $affected === 1
                ? 'Atenção: 1 processo a decorrer passa a usar esta lista. Os documentos já entregues continuam visíveis no processo, mas se a lista pedir documentos novos a checklist deixa de estar completa.'
                : "Atenção: {$affected} processos a decorrer passam a usar esta lista. Os documentos já entregues continuam visíveis em cada processo, mas se a lista pedir documentos novos a checklist deixa de estar completa.");
        }

        return $redirect;
    }

    /**
     * Quantos processos a decorrer passam a ser governados por esta lista.
     *
     * A genérica serve os imóveis cujo tipo não tem lista própria; uma lista de
     * tipo serve os imóveis desse tipo. Conta só processos abertos — os
     * fechados já não mudam de etapa.
     */
    private function affectedProcessCount(string $type): int
    {
        $query = RealEstateProcess::query()
            ->active()
            ->whereHas('house', function ($q) use ($type) {
                if ($type === PropertyRequiredDocument::GENERIC_TYPE) {
                    // A genérica governa quem não tem lista própria.
                    $ownTypes = PropertyRequiredDocument::query()
                        ->where('property_type', '!=', PropertyRequiredDocument::GENERIC_TYPE)
                        ->distinct()
                        ->pluck('property_type');

                    $q->where(function ($inner) use ($ownTypes) {
                        $inner->whereNull('property_type')->orWhereNotIn('property_type', $ownTypes);
                    });

                    return;
                }

                $q->where('property_type', $type);
            });

        return $query->count();
    }

    /**
     * Reavalia os processos parados na «Requisição de Documentos do Imóvel»
     * depois de a checklist mudar. Só esses: é a única etapa cujo avanço
     * depende da lista.
     */
    private function reevaluateRealEstateProcesses(): void
    {
        RealEstateProcess::query()
            ->where('stage', 'Requisição de Documentos do Imóvel')
            ->where('auto_advance_enabled', true)
            ->with('house')
            ->chunkById(100, function ($processes) {
                foreach ($processes as $process) {
                    try {
                        RealEstateStageAutoAdvance::evaluate($process);
                    } catch (\Throwable $e) {
                        Log::warning('Reavaliação do avanço automático falhou', [
                            'process_id' => $process->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });
    }
}

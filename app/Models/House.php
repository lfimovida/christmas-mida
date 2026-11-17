<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class House extends Model
{
    use HasFactory, SoftDeletes;
    
    protected $fillable = [
        'title', 'listing_type', 'location', 'city', 'district',
        'property_type', 'price', 'bedrooms', 'bathrooms', 'area',
        'lot_size', 'year_built', 'energy_rating', 'description',
        'location_description', 'is_highlighted', 'highlight_message',
        'is_active', 'agent_id', 'agent_photo', 'agent_name',
        'agent_rating', 'agent_max_rating', 'latitude', 'longitude',
        'status', 'pending_changes', 'private_notes'
    ];
    
    protected $casts = [
        'price' => 'decimal:2',
        'area' => 'decimal:2',
        'lot_size' => 'decimal:2',
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
        'agent_rating' => 'decimal:1',
        'is_highlighted' => 'boolean',
        'is_active' => 'boolean',
        'year_built' => 'integer',
        'bedrooms' => 'integer',
        'bathrooms' => 'integer',
        'pending_changes' => 'array',
        'energy_certificate_override_at' => 'datetime',
    ];
    
    // Relationships
    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }
    
    public function images()
    {
        return $this->hasMany(HouseImage::class)->orderBy('order');
    }
    
    /** LF-1554 — visitas virtuais, pela ordem que o consultor escolheu. */
    public function virtualTours()
    {
        return $this->hasMany(HouseVirtualTour::class)->orderBy('order')->orderBy('id');
    }

    public function leads()
    {
        return $this->hasMany(RealEstateLead::class);
    }

    public function realEstateProcesses()
    {
        return $this->hasMany(RealEstateProcess::class);
    }
    
    public function documents()
    {
        return $this->hasMany(Document::class)->orderBy('created_at', 'desc');
    }
    
    public function publicDocuments()
    {
        return $this->hasMany(Document::class)->where('is_public', true)->orderBy('created_at', 'desc');
    }

    // ------------------------------------------------ Certificado Energético
    //
    // LF-1502 (André, 21/10): uma casa só passa a publicada (is_active) com o
    // Certificado Energético, ou com uma exceção explícita da gestão, que fica
    // registada (quem, quando). As colunas NÃO estão em $fillable de propósito:
    // nem o pedido nem as alterações pendentes do agente as escrevem; só os
    // métodos abaixo.
    //
    // A regra guarda as PASSAGENS a publicada (criar ativa, ativar, aprovar).
    // Uma casa que já estava no ar sem certificado fica como está (decisão do
    // card) e aparece listada à gestão (lacksEnergyCertificateWhilePublished).

    public const ENERGY_CERTIFICATE_TITLE = 'Certificado Energético';

    public const ENERGY_CERTIFICATE_REFUSAL = 'Esta casa não pode ser publicada sem o Certificado Energético. '
        . 'Carregue-o na ficha da casa ou, se a gestão autorizar, marque a exceção «Publicar sem Certificado Energético».';

    public function energyCertificateDocument()
    {
        return $this->belongsTo(Document::class, 'energy_certificate_document_id');
    }

    public function energyCertificateOverrideBy()
    {
        return $this->belongsTo(User::class, 'energy_certificate_override_by');
    }

    /**
     * Tem certificado: o documento marcado na Gestão de Imóveis (e ainda desta
     * casa), ou o «Certificado Energético» entregue num processo de
     * Imobiliário desta casa (os documentos do processo ficam no processo,
     * nunca com house_id — ver RealEstateProcessController).
     */
    public function hasEnergyCertificate(): bool
    {
        return in_array((int) $this->id, self::idsWithEnergyCertificate([(int) $this->id]), true);
    }

    /**
     * hasEnergyCertificate() para um conjunto de casas, em 3 consultas no total
     * (a listagem da Gestão de Imóveis não é paginada: por casa eram 2-3).
     *
     * @param  list<int>  $houseIds
     * @return list<int> as que têm certificado
     */
    public static function idsWithEnergyCertificate(array $houseIds): array
    {
        if ($houseIds === []) {
            return [];
        }

        // O documento marcado na ficha, e ainda desta casa.
        $marked = Document::query()
            ->join('houses', 'houses.energy_certificate_document_id', '=', 'documents.id')
            ->whereColumn('documents.house_id', 'houses.id')
            ->whereIn('houses.id', $houseIds)
            ->pluck('houses.id');

        // O slot «Certificado Energético» entregue num processo desta casa.
        $slotIds = PropertyRequiredDocument::query()->get(['id', 'title'])
            ->filter(fn ($d) => PropertyRequiredDocument::titleKey($d->title) === PropertyRequiredDocument::titleKey(self::ENERGY_CERTIFICATE_TITLE))
            ->pluck('id');
        $delivered = $slotIds->isEmpty() ? collect() : Document::query()
            ->join('real_estate_processes', 'real_estate_processes.id', '=', 'documents.real_estate_process_id')
            ->whereIn('documents.property_required_document_id', $slotIds)
            ->whereIn('real_estate_processes.house_id', $houseIds)
            ->pluck('real_estate_processes.house_id');

        return $marked->merge($delivered)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function energyCertificateOverridden(): bool
    {
        return $this->energy_certificate_override_at !== null;
    }

    /** Pode passar a publicada? */
    public function mayBePublished(): bool
    {
        return $this->energyCertificateOverridden() || $this->hasEnergyCertificate();
    }

    /**
     * Entrar no «Anúncio do Imóvel» publicaria esta casa (nunca revista) sem o
     * certificado: o processo recusa a etapa com esta frase.
     */
    public function advertisingNeedsEnergyCertificate(): bool
    {
        return $this->status === 'pending' && ! $this->hasPendingChanges() && ! $this->mayBePublished();
    }

    public const ENERGY_CERTIFICATE_STAGE_REFUSAL = 'O imóvel não pode ir para o site sem o Certificado Energético. '
        . 'Entregue-o na checklist de documentos do processo (ou carregue-o na ficha da casa) ou peça à gestão a exceção «Publicar sem Certificado Energético», e volte a mudar a etapa.';

    /**
     * Rede de segurança (revisão do #830): nenhuma escrita passa uma casa que
     * já existe de fora do site para dentro dele sem o certificado ou a
     * exceção, venha de onde vier. Os caminhos conhecidos (Gestão de Imóveis,
     * etapa do processo, «Voltar a publicar») recusam antes, com a sua frase;
     * isto só apanha o caminho que alguém se esqueça de guardar.
     */
    protected static function booted(): void
    {
        static::updating(function (House $house) {
            if ($house->isDirty('is_active') && $house->is_active && ! $house->getOriginal('is_active')
                && ! $house->mayBePublished()) {
                throw new \DomainException(self::ENERGY_CERTIFICATE_REFUSAL);
            }

            // LF-100650 — quem desligou a casa. Ligar limpa sempre; desligar
            // sem dizer quem (o interruptor da Gestão de Imóveis, uma
            // desativação aprovada lá, o formulário da gestão) é a gestão.
            // O processo e a rejeição dizem-no explicitamente (deactivate()).
            if ($house->isDirty('is_active')) {
                if ($house->is_active) {
                    $house->deactivated_by = null;
                    $house->deactivated_by_process_id = null;
                } elseif (! $house->isDirty('deactivated_by')) {
                    $house->deactivated_by = self::DEACTIVATED_BY_MANAGEMENT;
                    $house->deactivated_by_process_id = null;
                }
            }
        });
    }

    // ------------------------------------------- quem desligou (LF-100650)
    //
    // `is_active` é um interruptor só, e três pessoas diferentes o desligam:
    // o processo («Suspender anúncio»), a gestão (Gestão de Imóveis) e a
    // rejeição. O «Voltar a publicar» do processo só pode desfazer o primeiro
    // — e só o processo que suspendeu. As colunas não estão em $fillable: só
    // deactivate() e o hook acima as escrevem.

    /** O «Suspender anúncio» de um processo (deactivated_by_process_id diz qual). */
    public const DEACTIVATED_BY_PROCESS = 'process';

    /** O interruptor da Gestão de Imóveis (gestão ou o agente dono a tirar do ar). */
    public const DEACTIVATED_BY_MANAGEMENT = 'management';

    /** A gestão rejeitou a casa (Admin\HouseController::reject). */
    public const DEACTIVATED_BY_REJECTION = 'rejected';

    /** Desliga a casa dizendo quem o fez; os outros campos vão no mesmo save. */
    public function deactivate(string $by, ?int $processId = null, array $attributes = []): void
    {
        $this->fill($attributes);
        $this->forceFill([
            'is_active' => false,
            'deactivated_by' => $by,
            'deactivated_by_process_id' => $by === self::DEACTIVATED_BY_PROCESS ? $processId : null,
        ])->save();
    }

    /**
     * Este processo pode pôr a casa de volta no site com «Voltar a publicar»?
     * Só se foi ELE que a suspendeu. Uma casa desligada pela gestão, rejeitada
     * ou desligada antes de esta coluna existir (NULL: origem desconhecida)
     * fica como está — volta a ligá-la a gestão, em Gestão de Imóveis.
     */
    public function resumableByProcess(RealEstateProcess $process): bool
    {
        return ! $this->is_active
            && $this->status !== 'rejected'
            && $this->deactivated_by === self::DEACTIVATED_BY_PROCESS
            && (int) $this->deactivated_by_process_id === (int) $process->id;
    }

    /**
     * Uma casa que nunca foi revista: `pending` SEM `pending_changes`, e que a
     * gestão não desligou nem rejeitou. É a que entrar na etapa de anúncio
     * aprova (approveForAdvertising).
     */
    public function awaitsFirstApproval(): bool
    {
        return $this->status === 'pending'
            && ! $this->hasPendingChanges()
            && ! in_array($this->deactivated_by, [self::DEACTIVATED_BY_MANAGEMENT, self::DEACTIVATED_BY_REJECTION], true);
    }

    /**
     * As alterações pedidas, juntas às pendentes que já existam — o circuito
     * de aprovação de Gestão de Imóveis (LF-100348) e do processo (LF-100650).
     *
     * O formulário mostra os valores publicados, por isso um campo igual ao
     * publicado não desfaz uma alteração pendente anterior. O «old» é sempre
     * o valor que está no site: as pendentes não lhe tocam, por isso uma
     * segunda edição mantém o «old» original (nunca o «new» anterior); só uma
     * edição directa da gestão pelo meio o muda, e aí o «old» passa a ser o
     * que o site mostra agora (como antes, em Admin\HouseController::update).
     * LF-100576: a diferença só em quebras de linha ("\r\n" do browser) ou em
     * espaços nas pontas não é alteração.
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function mergePendingChanges(array $data): array
    {
        $pendingChanges = $this->pending_changes ?: [];
        foreach ($data as $key => $value) {
            $stored = $this->$key;
            if (is_string($stored) && is_string($value)) {
                $normalise = fn (string $text) => trim(str_replace(["\r\n", "\r"], "\n", $text));
                if ($normalise($stored) === $normalise($value)) {
                    continue;
                }
            }
            if ($stored != $value) {
                $pendingChanges[$key] = [
                    'old' => $stored,
                    'new' => $value,
                ];
            }
        }

        return $pendingChanges;
    }

    /**
     * Uma edição a esta casa precisa de aprovação? Sim se já foi revista, se
     * está no ar ou se já tem alterações à espera. O site público só olha
     * para `is_active`, não para `status`: depois da primeira edição a casa
     * fica `pending` e continua no ar. Direto só numa casa nunca revista e
     * fora do site (rascunho ou rejeitada).
     */
    public function editsNeedApproval(): bool
    {
        return $this->status === 'approved' || (bool) $this->is_active || $this->hasPendingChanges();
    }

    /** As casas no ar de antes da regra: a gestão vê-as listadas. */
    public function lacksEnergyCertificateWhilePublished(): bool
    {
        return (bool) $this->is_active && ! $this->mayBePublished();
    }

    /** Regista a exceção da gestão (uma vez: a primeira autorização fica). */
    public function recordEnergyCertificateOverride(User $by): void
    {
        if ($this->energyCertificateOverridden()) {
            return;
        }

        $this->forceFill([
            'energy_certificate_override_by' => $by->id,
            'energy_certificate_override_at' => now(),
        ])->save();
    }

    /** Marca um documento DESTA casa como o certificado; false se não for dela. */
    public function markEnergyCertificate(int $documentId): bool
    {
        if (! Document::whereKey($documentId)->where('house_id', $this->id)->exists()) {
            return false;
        }

        $this->forceFill(['energy_certificate_document_id' => $documentId])->save();

        return true;
    }

    // Accessors
    //
    // Os três seguem a MESMA regra, e seguem-na porque a tabela não lhes deixa
    // outra: `price` e `area` são NOT NULL e a validação de um imóvel aceita
    // `min:0` (RealEstateProcessController), por isso **0 é a única forma que a
    // ausência tem de ser guardada** — um terreno por orçamentar é gravado
    // exactamente assim. Não há zero genuíno de que o distinguir: um imóvel à
    // venda por zero euros, ou com zero metros quadrados, não é um caso de
    // negócio.
    //
    // Devolvem `null`, não uma frase: o modelo diz que **não há valor**, e é a
    // página que decide o que escrever no lugar dele (as públicas escrevem
    // «Sob consulta» no preço e escondem a estatística da área — ver
    // resources/js/lib/propertyDisplay.js). Quem consome tem de tratar o null:
    // cair para a coluna crua (`formatted_price || price`) traz o 0 de volta,
    // agora sem o € (LF-100295).
    //
    // O `lot_size` já tinha guarda, mas só contra o null: `lot_size` é lançado
    // para `decimal:2`, ou seja a string "0.00", e "0.00" é **verdadeira** em
    // PHP (só "" e "0" são falsas). Com 0 no lote saía «0 m²» na ficha pública
    // como os outros dois. Daí o `> 0` explícito nos três.

    /**
     * O preço pedido como número, ou `null` quando o imóvel não tem preço —
     * a mesma regra `> 0` dos accessors abaixo, para os ecrãs de propostas
     * (LF-100244) não mostrarem «Preço pedido: 0,00 €» de uma casa que o site
     * anuncia como «Sob consulta». Quem consome recebe null e esconde a linha.
     */
    public function askingPrice(): ?float
    {
        return (float) $this->price > 0 ? (float) $this->price : null;
    }

    public function getFormattedPriceAttribute()
    {
        return (float) $this->price > 0
            ? number_format($this->price, 0, ',', '.') . '€'
            : null;
    }
    
    public function getFormattedAreaAttribute()
    {
        return (float) $this->area > 0
            ? number_format($this->area, 0, ',', '.') . ' m²'
            : null;
    }
    
    public function getFormattedLotSizeAttribute()
    {
        return (float) $this->lot_size > 0
            ? number_format($this->lot_size, 0, ',', '.') . ' m²'
            : null;
    }
    
    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
    
    public function scopeHighlighted($query)
    {
        return $query->where('is_highlighted', true);
    }
    
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }
    
    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }
    
    public function hasPendingChanges()
    {
        return !empty($this->pending_changes);
    }

    // ------------------------------------------------- publicação (LF-100243)

    /**
     * O imóvel está anunciado ao público? — a ÚNICA definição.
     *
     * Duas condições, e são as duas necessárias:
     *
     *  1. `is_active` — o interruptor da Gestão de Imóveis. Continua a poder
     *     tirar um imóvel do ar (motivo legal, pedido do proprietário) mesmo
     *     com o processo na etapa de anúncio; é um **veto**, não a regra.
     *  2. **Se o imóvel tem processo de imobiliário**, esse processo manda:
     *     está anunciado enquanto estiver numa etapa de anúncio
     *     (RealEstateProcess::ADVERTISED_STAGES) e sai quando fica vendido,
     *     reservado ou cancelado. Um imóvel SEM processo mantém a regra antiga
     *     de sempre — só o `is_active` — porque a Gestão de Imóveis é anterior
     *     ao módulo e continua a ser dona desses.
     *
     * Isto é **derivado**, não guardado. Não há campo «publicado» para
     * sincronizar: entrar na etapa publica, sair despublica, e não há estado
     * intermédio que possa mentir sobre o outro.
     *
     * É esta função que fecha a LF-1421: as fotografias do imóvel deixaram o
     * disco público e passam por uma rota que faz **exactamente esta
     * pergunta** antes de servir os bytes. Anunciado, qualquer um vê; não
     * anunciado, só quem tem o processo.
     */
    public function isPubliclyAdvertised(): bool
    {
        return $this->publicationState()['published'];
    }

    /**
     * A decisão E a razão, calculadas **de uma vez**.
     *
     * Estavam separadas, e a razão consultava outro processo que não o que
     * tinha decidido: um imóvel com o processo #1 em «Anúncio do Imóvel», o #2
     * em «Novo» e `is_active = false` ficava fora do site pelo veto da Gestão
     * de Imóveis e dizia «o processo ainda não chegou à etapa de anúncio» —
     * verdade sobre o #2, e não a causa de coisa nenhuma. Era a família de
     * defeitos desta fatia a reaparecer dentro do método que diz evitá-la.
     *
     * Agora há uma travessia só. `advertising_process` é o processo que MANDA
     * anunciar (quando existe); `reason` nomeia **todas** as causas que se
     * aplicam, e quando são duas di-lo, em vez de escolher uma.
     *
     * @return array{published: bool, reason: ?string, advertising_process: ?RealEstateProcess, latest_process: ?RealEstateProcess}
     */
    public function publicationState(): array
    {
        $processes = $this->relationLoaded('realEstateProcesses')
            ? $this->realEstateProcesses
            : $this->realEstateProcesses()->get(['id', 'number', 'stage', 'house_id']);

        $advertising = $processes->first(fn (RealEstateProcess $p) => $p->advertises());
        $latest = $processes->sortByDesc('id')->first();

        // Sem processo, a Gestão de Imóveis continua dona do imóvel: só o
        // `is_active` manda, como sempre mandou.
        $stageAllows = $processes->isEmpty() || $advertising !== null;
        $published = (bool) $this->is_active && $stageAllows;

        $causes = [];

        if (! $stageAllows) {
            $exit = $latest?->advertisingExitReason();
            $causes[] = $exit
                ? 'o processo ficou ' . $exit . ' («' . $latest->stage . '»)'
                : 'o processo ainda não chegou à etapa «' . RealEstateProcess::ADVERTISING_STAGE . '»';
        }

        if (! $this->is_active) {
            // Quando há um processo a mandar anunciar, nomeia-se: o veto é a
            // causa, e quem lê precisa de saber que o processo está do lado
            // certo e o interruptor é que não.
            $causes[] = $advertising
                ? 'o anúncio está suspenso: o imóvel está desativado na Gestão de Imóveis, apesar de o processo estar em «' . $advertising->stage . '»'
                : 'o imóvel está desativado na Gestão de Imóveis';
        }

        // A razão é só a CAUSA, sem moldura a repetir o sujeito: o ecrã já disse
        // «O imóvel não está no site público» por cima, e «O imóvel não aparece
        // no site público porque o imóvel está desativado…» dizia-o duas vezes
        // na mesma linha.
        $reason = $causes ? implode(' e ', $causes) . '.' : null;

        return [
            'published' => $published,
            'reason' => $reason === null
                ? null
                : mb_strtoupper(mb_substr($reason, 0, 1)) . mb_substr($reason, 1),
            'advertising_process' => $advertising,
            'latest_process' => $latest,
        ];
    }

    /**
     * A mesma regra em SQL, para as listagens do site público.
     *
     * Espelha `publicationState()` linha a linha. São duas expressões da mesma
     * regra (uma por linha, outra em conjunto) e podiam divergir — por isso há
     * um teste que percorre todos os estados possíveis e exige que as duas
     * concordem sobre cada imóvel, em vez de confiar na leitura.
     */
    public function scopePubliclyAdvertised($query)
    {
        return $query->where('is_active', true)
            ->where(function ($q) {
                $q->whereDoesntHave('realEstateProcesses')
                    ->orWhereHas('realEstateProcesses', function ($p) {
                        $p->whereIn('stage', RealEstateProcess::ADVERTISED_STAGES);
                    });
            });
    }

    /**
     * Entering an advertising stage publishes a house nobody has reviewed yet.
     *
     * A house created from a process is born `pending` + inactive, and until
     * this existed the rule «published as soon as the process enters «Anúncio
     * do Imóvel»» (Margarida, 09/09) was never true for it: someone had to go
     * to Gestão de Imóveis and switch it on by hand. Reaching the advertising
     * stage IS the approval — RGPD, contract and documents are all behind it.
     *
     * Only a never-reviewed house: `pending` WITHOUT `pending_changes`. A house
     * that was approved and then deactivated keeps the veto (that is what the
     * switch is for), and a pending edit by an agent still needs a manager.
     * LF-100650: so does a pending house that management switched off.
     *
     * @return bool whether it changed anything
     */
    public function approveForAdvertising(): bool
    {
        if (! $this->awaitsFirstApproval()) {
            return false;
        }
        // LF-1502 (revisão do #830): sem certificado nem exceção não se publica.
        // Quem chama decide o que diz (o processo recusa a etapa antes).
        if (! $this->mayBePublished()) {
            return false;
        }

        $this->update(['status' => 'approved', 'is_active' => true]);

        return true;
    }

    /**
     * Porque é que o imóvel NÃO está no site — a frase que o ecrã mostra.
     * Null quando está publicado. Sai da mesma travessia que a decisão.
     */
    public function notAdvertisedReason(): ?string
    {
        return $this->publicationState()['reason'];
    }

    /**
     * A localização que pode sair para fora (site público, flyer, redes): só a
     * localidade (`city`). Nunca `location`, que no processo imobiliário é a
     * «Morada» (RealEstateProcesses/Create.jsx, Detail.jsx): rua e número de
     * porta do proprietário. Nem `district`: no mesmo formulário é a
     * «Freguesia / Zona», texto livre que pode nomear um bairro ou uma
     * urbanização (decisão do André, 01/11: só a localidade).
     */
    public function publicLocality(): string
    {
        return trim((string) $this->city);
    }

    /**
     * O texto da localização que o site mostra, com o código postal só nos 4
     * primeiros algarismos: o processo grava «Código-postal: NNNN-NNN» aqui
     * (escrito à mão: com hífen, travessão, espaço ou nada entre os dois blocos)
     * (RealEstateProcessController), e o CP7 completo aponta para uma rua.
     */
    public function publicLocationDescription(): ?string
    {
        $text = $this->location_description;
        if ($text === null || trim((string) $text) === '') {
            return $text;
        }

        return preg_replace('/(?<!\d)(\d{4})\s*[-\x{2010}-\x{2015}\x{2212}]?\s*\d{3}(?!\d)/u', '$1', (string) $text);
    }
}

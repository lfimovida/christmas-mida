<?php

namespace App\Services\MarketingStudio;

use App\Models\House;
use App\Models\MarketingStudioGeneration;
use App\Models\User;
use App\Services\MarketingStudio\Contracts\ImageGenerator;
use App\Support\ExecutionTime;
use App\Support\HouseMediaAccess;
use App\Support\MarketingStudioAccess;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * LF-1558 — Marketing → Estúdio: pedir, gerar e mostrar imagens.
 *
 * O padrão é o dos resumos de email por IA (EmailAiSummarizer): request() cria
 * a linha `pending` com um `generation` novo e devolve logo; generate() corre
 * depois da resposta (ReleaseClientEarly — prod é mod_php) e reclama a linha
 * com `started_at` para nunca haver duas chamadas ao modelo pelo mesmo pedido.
 * A página pergunta pelo estado até deixar de estar pendente. Uma linha
 * pendente há mais de STALE_MINUTES dá-se como falhada (o PHP morreu a meio).
 *
 * Quotas: imagens por pessoa e por mês civil, e um teto de custo ESTIMADO da
 * empresa por mês, ambos em Configurações Gerais (MarketingStudioAccess). Os
 * pedidos pendentes contam o que pediram, os concluídos as imagens válidas
 * que ficaram guardadas (images_count); os falhados não contam (o Azure não
 * cobra uma imagem que não devolveu). Um pedido apagado no histórico continua a
 * contar (a linha fica, sem prompt nem ficheiros — ver
 * MarketingStudioGeneration::deleteWithFiles). A verificação e a criação da
 * linha correm sob um cadeado, para dois cliques ao mesmo tempo não passarem
 * os dois; se o cadeado não vier a tempo, 429 com uma mensagem pt-PT.
 */
class MarketingStudioService
{
    public const STALE_MINUTES = 15;

    /** Segundos à espera do cadeado da quota (os testes põem 0). */
    public static int $lockWaitSeconds = 10;

    public const BUSY_MESSAGE = 'O Estúdio está a registar outro pedido neste momento. Tente novamente dentro de instantes.';

    public const MAX_VARIATIONS = 4;

    /** O retrato da Mida que o widget já usa quando não há avatar 3D. */
    public const MIDA_REFERENCE = 'mida/avatar/mida-fallback.png';

    public const UNAVAILABLE_MESSAGE = 'O Estúdio está indisponível: a geração de imagens ainda não foi configurada neste ambiente.';

    public const HOUSE_REFUSED_MESSAGE = 'A casa escolhida não existe ou não tem acesso a ela.';

    public const BUDGET_MESSAGE = 'O Estúdio atingiu o teto de custo mensal definido pela empresa. Poderá voltar a gerar imagens no próximo mês, ou quando o teto for revisto em Configurações Gerais.';

    public const GENERIC_FAILURE = 'Não foi possível gerar as imagens. Tente novamente; se voltar a acontecer, avise a equipa técnica.';

    /**
     * O estilo base, sempre à frente do pedido de quem escreve: o visual da
     * Mida e da L&F. Em inglês porque é o que o modelo segue melhor; o texto
     * que apareça NA imagem é pedido em português de Portugal.
     */
    public const STYLE_PREAMBLE = <<<'TXT'
Brand style (always apply): Grupo L&F, a Portuguese insurance, credit and real-estate group.
Clean, modern, premium and warm look. Palette: charcoal #333333, white, light grey #F5F5F5 and a golden accent #EAB849 used sparingly.
Natural light, realistic photography or polished editorial illustration, generous negative space for copy, no clutter.
Any visible text must be short, correctly spelled European Portuguese (pt-PT). Do not draw logos, watermarks, phone numbers, prices or addresses unless the request below explicitly gives them.
Never depict real, identifiable people other than the brand character described below.
TXT;

    public const MIDA_STYLE = <<<'TXT'
Include Mida, the L&F AI assistant, as the presenter: a friendly woman in her early thirties with a straight auburn-brown bob, light skin, a calm confident smile, wearing a light-blue tailored blazer over a white shirt with a small golden L&F pin, with subtle elegant android details (fine seams on the face and a stylised mechanical neck). Keep her appearance consistent with the reference portrait when one is provided.
TXT;

    public function __construct(private readonly ImageGenerator $generator) {}

    public function available(): bool
    {
        return $this->generator->available();
    }

    /**
     * Valida, confere quota e teto, e cria a linha pendente.
     *
     * @param  array{format: string, prompt: string, house_id?: int|null, include_mida?: bool, variations: int}  $data
     *
     * @throws ValidationException com a mensagem que vai ao ecrã.
     */
    public function request(User $user, array $data): MarketingStudioGeneration
    {
        if (! $this->available()) {
            throw ValidationException::withMessages(['studio' => self::UNAVAILABLE_MESSAGE]);
        }

        $houseId = isset($data['house_id']) ? (int) $data['house_id'] : null;
        if ($houseId !== null) {
            $house = House::find($houseId);
            if (! $house || ! HouseMediaAccess::mayView($house, $user)) {
                throw ValidationException::withMessages(['house_id' => self::HOUSE_REFUSED_MESSAGE]);
            }
        }

        $format = $data['format'];
        $variations = max(1, min(self::MAX_VARIATIONS, (int) $data['variations']));
        $includeMida = (bool) ($data['include_mida'] ?? false);
        $cost = $this->reservedCost($format, $variations, ($houseId !== null ? 1 : 0) + ($includeMida ? 1 : 0));

        $this->failStale();

        try {
            return $this->createUnderLock($user, $data, $format, $variations, $includeMida, $houseId, $cost);
        } catch (LockTimeoutException) {
            throw new HttpResponseException(response()->json(['errors' => ['studio' => [self::BUSY_MESSAGE]]], 429));
        }
    }

    private function createUnderLock(User $user, array $data, string $format, int $variations, bool $includeMida, ?int $houseId, float $cost): MarketingStudioGeneration
    {
        return Cache::lock('marketing-studio:quota', 15)->block(self::$lockWaitSeconds, function () use ($user, $data, $format, $variations, $includeMida, $houseId, $cost) {
            $quota = MarketingStudioAccess::quotaFor($user);
            $used = $this->imagesUsedThisMonth($user);
            $left = max(0, $quota - $used);

            if ($left === 0) {
                throw ValidationException::withMessages(['studio' => "Atingiu a sua quota mensal do Estúdio ({$quota} imagens). A quota renova-se no dia 1 do próximo mês."]);
            }
            if ($variations > $left) {
                throw ValidationException::withMessages(['variations' => "Restam-lhe {$left} imagens este mês: escolha no máximo {$left} variações."]);
            }

            $budget = MarketingStudioAccess::monthlyBudgetEur();
            if ($this->costThisMonth() + $cost > $budget + 1e-9) {
                throw ValidationException::withMessages(['studio' => self::BUDGET_MESSAGE]);
            }

            return MarketingStudioGeneration::create([
                'user_id' => $user->id,
                'house_id' => $houseId,
                'format' => $format,
                'prompt' => trim($data['prompt']),
                'include_mida' => $includeMida,
                'variations' => $variations,
                'model' => $this->generator->model(),
                'status' => MarketingStudioGeneration::STATUS_PENDING,
                'generation' => (string) Str::uuid(),
                'estimated_cost_eur' => $cost,
            ]);
        });
    }

    /** Corre depois da resposta. Nunca lança: uma falha fica na linha. */
    public function generate(int $id, string $generation): void
    {
        $claimed = MarketingStudioGeneration::whereKey($id)->where('generation', $generation)
            ->where('status', MarketingStudioGeneration::STATUS_PENDING)->whereNull('started_at')
            ->update(['started_at' => now()]);
        if ($claimed !== 1) {
            return;
        }

        // Só alarga um limite que já existe (pedido web). Sem limite (CLI, testes, worker)
        // não se impõe um: 300 s depois o processo inteiro morreria a meio de outra coisa.
        // LF-101136: com a segunda via, o pior caso é a primeira esgotar o tempo e a segunda também.
        $timeout = (int) config('services.marketing_studio.image.timeout')
            + ($this->generator instanceof FallbackImageGenerator ? (int) config('services.marketing_studio.image_fallback.timeout') : 0);
        ExecutionTime::extendExisting(max(300, $timeout + 60));

        $row = MarketingStudioGeneration::with('house.images')->find($id);
        if (! $row) {
            return;
        }

        $written = [];
        $disk = Storage::disk(MarketingStudioGeneration::DISK);

        try {
            $format = MarketingStudioGeneration::FORMATS[$row->format];
            $references = $this->references($row);
            $images = $this->generator->generate($this->prompt($row), $row->variations, $format['size'], $references);
            // LF-101136: desenhado pela segunda via = o histórico e a marca «gerado
            // por IA» no PNG nomeiam o modelo que de facto desenhou.
            if ($this->generator instanceof FallbackImageGenerator && filled($this->generator->lastModel())
                && $this->generator->lastModel() !== $row->model) {
                $row->model = $this->generator->lastModel();
                MarketingStudioGeneration::whereKey($id)->where('generation', $generation)->update(['model' => $row->model]);
            }

            // Só imagens a sério e no máximo as pedidas: um modelo que devolva
            // lixo ou a mais não enche o disco nem a quota (revisão do #795).
            $images = array_slice(array_values(array_filter(
                $images,
                fn ($bytes) => is_string($bytes) && StudioPng::isImage($bytes),
            )), 0, $row->variations);
            if ($images === []) {
                throw new RuntimeException(AzureOpenAIImageGenerator::FAILED_MESSAGE);
            }

            // Manifesto primeiro (2.ª revisão do #795): os caminhos ficam na
            // linha ANTES de se escrever, para um apagar a meio os conhecer.
            // Se a linha já foi apagada (ou dada como falhada), nada se escreve.
            $paths = array_map(
                fn (int $i) => $row->directory().'/lf-estudio-'.$row->id.'-'.($i + 1).'-gerado-por-ia.png',
                array_keys($images),
            );
            $planned = MarketingStudioGeneration::whereKey($id)->where('generation', $generation)
                ->where('status', MarketingStudioGeneration::STATUS_PENDING)
                ->update(['files' => json_encode($paths)]);
            if ($planned !== 1) {
                return;
            }

            foreach ($images as $i => $bytes) {
                // Conta como escrito antes do put: um put que devolve false pode
                // ter deixado meio ficheiro, e esse também tem de sair.
                $written[] = $paths[$i];
                if (! $disk->put($paths[$i], StudioPng::finish($bytes, $format['ratio'], (string) $row->model))) {
                    throw new RuntimeException('Não foi possível guardar as imagens geradas. Tente novamente.');
                }
            }

            $done = MarketingStudioGeneration::whereKey($id)->where('generation', $generation)
                ->where('status', MarketingStudioGeneration::STATUS_PENDING)
                ->update([
                    'status' => MarketingStudioGeneration::STATUS_COMPLETED,
                    'files' => json_encode($written),
                    // A quota e o teto contam o que ficou guardado, não o pedido.
                    'images_count' => count($written),
                    // LF-101156: o custo da via que de facto desenhou.
                    'estimated_cost_eur' => $this->estimateCost($row->format, count($written), count($references),
                        $this->generator instanceof FallbackImageGenerator && $this->generator->usedFallback()),
                    'completed_at' => now(),
                    'error_message' => null,
                ]);

            // Apagado (ou dado como falhado) enquanto o modelo desenhava: os
            // ficheiros saem. Se o disco recusar, a pasta é de uma linha apagada
            // ou falhada, e o marketing-studio:purge varre-a.
            if ($done !== 1) {
                $this->forget($written, $row->directory());
            }
        } catch (Throwable $e) {
            $forgotten = $this->forget($written, $row->directory());
            if (! $e instanceof RuntimeException) {
                Log::error('Marketing studio generation failed', ['id' => $id, 'exception' => $e::class]);
            }
            MarketingStudioGeneration::whereKey($id)->where('generation', $generation)
                ->where('status', MarketingStudioGeneration::STATUS_PENDING)
                ->update([
                    'status' => MarketingStudioGeneration::STATUS_FAILED,
                    // O que o disco não apagou fica nomeado para o purge.
                    'files' => $forgotten ? null : json_encode($written),
                    'error_message' => Str::limit($e instanceof RuntimeException ? $e->getMessage() : self::GENERIC_FAILURE, 480),
                    'completed_at' => now(),
                ]);
        }
    }

    /** O texto inteiro que vai ao modelo: estilo base, Mida, casa, pedido. */
    public function prompt(MarketingStudioGeneration $row): string
    {
        $format = MarketingStudioGeneration::FORMATS[$row->format];
        $parts = [self::STYLE_PREAMBLE];
        $parts[] = 'Format: '.match ($row->format) {
            'post' => 'square 1:1 social media post (Instagram/Facebook feed).',
            'story' => 'vertical 9:16 social media story; keep important content inside the central area, away from the top and bottom edges.',
            'flyer' => 'A4 portrait printed flyer; leave a clear area for a headline and a short paragraph.',
            default => $format['label'],
        };

        if ($row->include_mida) {
            $parts[] = self::MIDA_STYLE;
        }

        if ($row->house) {
            $parts[] = $this->houseBrief($row->house);
        }

        $parts[] = "Request from the L&F team (in Portuguese):\n".$row->prompt;

        return implode("\n\n", $parts);
    }

    /**
     * Os dados da casa que entram no pedido: os do anúncio, sem morada exata,
     * sem preço, sem proprietário e sem as notas do consultor (podem ter tudo
     * isso). Como no texto do anúncio (RealEstateListingTextWriter).
     */
    public function houseBrief(House $house): string
    {
        $lines = ['Featured property (use only these facts; do not invent others):'];
        $add = function (string $label, $value) use (&$lines) {
            if ($value !== null && $value !== '' && $value !== 0) {
                $lines[] = '- '.$label.': '.$value;
            }
        };
        $add('Title', $house->title);
        $add('For', $house->listing_type === 'rent' ? 'rent' : 'sale');
        $add('Type', $house->property_type);
        $add('Area (m2)', $house->area !== null ? rtrim(rtrim(number_format((float) $house->area, 2, '.', ''), '0'), '.') : null);
        $add('Bedrooms', $house->bedrooms ?: null);
        $add('Bathrooms', $house->bathrooms ?: null);
        $add('Location (region only)', trim(implode(', ', array_filter([$house->city, $house->district]))));

        if ($this->coverPhoto($house)) {
            $lines[] = 'A photo of the property is attached as a reference: keep the property recognisable and do not add rooms, views or features that are not in it.';
        }

        return implode("\n", $lines);
    }

    /** @return array<int, string> caminhos absolutos das referências */
    public function references(MarketingStudioGeneration $row): array
    {
        $references = [];

        if ($row->house && ($cover = $this->coverPhoto($row->house))) {
            $references[] = $cover;
        }

        if ($row->include_mida && is_file($mida = public_path(self::MIDA_REFERENCE))) {
            $references[] = $mida;
        }

        return $references;
    }

    /** A primeira fotografia da casa que existe em disco e o modelo aceita. */
    public function coverPhoto(House $house): ?string
    {
        foreach ($house->images as $image) {
            $path = $image->absolutePath();
            if ($path && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'webp'], true)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * LF-101156 — o que o teto mensal reserva ao criar o pedido. Ainda não se
     * sabe que via vai desenhar: com segunda via, o maior dos dois custos; só a
     * segunda via disponível (primário por configurar), o dela. Sem segunda
     * via, o de sempre.
     */
    public function reservedCost(string $format, int $variations, int $references = 0): float
    {
        $primary = $this->estimateCost($format, $variations, $references);
        if (! $this->generator instanceof FallbackImageGenerator || ! $this->generator->fallbackAvailable()) {
            return $primary;
        }
        $fallback = $this->estimateCost($format, $variations, $references, true);

        return $this->generator->primaryAvailable() ? max($primary, $fallback) : $fallback;
    }

    /** @param  bool  $fallback  desenhado pela segunda via (LF-101156): o custo por imagem dela. */
    public function estimateCost(string $format, int $variations, int $references = 0, bool $fallback = false): float
    {
        $quality = (string) config('services.marketing_studio.image.quality', 'medium');
        $sizeClass = MarketingStudioGeneration::FORMATS[$format]['size'] === '1024x1024' ? 'square' : 'portrait';
        $table = (array) config('services.marketing_studio.cost_per_image_eur', []);
        $perImage = (float) ($table[$quality][$sizeClass] ?? $table['high']['portrait'] ?? 0.25);
        if ($fallback) {
            // Sem preço da segunda via configurado: o mais caro da tabela.
            $configured = (float) config('services.marketing_studio.image_fallback.cost_per_image_eur', 0);
            $prices = array_merge([], ...array_map(fn ($row) => array_map('floatval', array_values((array) $row)), array_values($table)));
            $perImage = $configured > 0 ? $configured : ($prices !== [] ? max($prices) : 0.25);
        }

        return round($variations * $perImage + $references * (float) config('services.marketing_studio.cost_per_reference_eur', 0.01), 4);
    }

    public function imagesUsedThisMonth(User $user): int
    {
        // withTrashed: um pedido apagado no histórico continua a contar. Um
        // pendente conta o que pediu; um concluído, as imagens que guardou.
        return (int) MarketingStudioGeneration::withTrashed()->where('user_id', $user->id)
            ->whereIn('status', [MarketingStudioGeneration::STATUS_PENDING, MarketingStudioGeneration::STATUS_COMPLETED])
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum(DB::raw('COALESCE(images_count, variations)'));
    }

    public function costThisMonth(): float
    {
        return (float) MarketingStudioGeneration::withTrashed()->whereIn('status', [MarketingStudioGeneration::STATUS_PENDING, MarketingStudioGeneration::STATUS_COMPLETED])
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('estimated_cost_eur');
    }

    /** Pendentes há demasiado tempo: o pedido morreu, dão-se como falhados. */
    public function failStale(): void
    {
        MarketingStudioGeneration::where('status', MarketingStudioGeneration::STATUS_PENDING)
            ->where('created_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update([
                'status' => MarketingStudioGeneration::STATUS_FAILED,
                'error_message' => 'A geração demorou demasiado e foi interrompida. Tente novamente.',
                'completed_at' => now(),
            ]);
    }

    /** O que a página mostra de uma linha. Só o dono chega aqui (controlador). */
    public function payload(MarketingStudioGeneration $row): array
    {
        $files = $row->status === MarketingStudioGeneration::STATUS_COMPLETED ? (array) $row->files : [];

        return [
            'id' => $row->id,
            'format' => $row->format,
            'format_label' => MarketingStudioGeneration::FORMATS[$row->format]['label'] ?? $row->format,
            'prompt' => $row->prompt,
            'include_mida' => $row->include_mida,
            'variations' => $row->variations,
            'house' => $row->house ? ['id' => $row->house->id, 'title' => $row->house->title] : null,
            'house_id' => $row->house_id,
            'status' => $row->status,
            'error' => $row->status === MarketingStudioGeneration::STATUS_FAILED ? ($row->error_message ?: self::GENERIC_FAILURE) : null,
            'author' => $row->user?->name,
            'created_at' => $row->created_at?->toIso8601String(),
            'model' => $row->model,
            'ai_mark' => StudioPng::AI_MARK,
            'images' => array_map(fn (int $i) => [
                'index' => $i,
                'url' => route('marketing-studio.file', ['generation' => $row->id, 'index' => $i]),
                'download_url' => route('marketing-studio.file', ['generation' => $row->id, 'index' => $i, 'download' => 1]),
                'filename' => basename((string) $files[$i]),
            ], array_keys($files)),
        ];
    }

    /** @param  array<int, string>  $paths */
    private function forget(array $paths, string $directory): bool
    {
        $disk = Storage::disk(MarketingStudioGeneration::DISK);
        $ok = true;
        foreach ($paths as $path) {
            if ($disk->exists($path) && ! $disk->delete($path)) {
                $ok = false;
                Log::warning('Marketing studio: could not delete an orphan file', ['path' => $path]);
            }
        }

        if ($disk->exists($directory) && $disk->allFiles($directory) === [] && ! $disk->deleteDirectory($directory)) {
            $ok = false;
            Log::warning('Marketing studio: could not delete an orphan folder', ['path' => $directory]);
        }

        return $ok;
    }
}

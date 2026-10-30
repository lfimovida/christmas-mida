<?php

namespace App\Http\Controllers;

use App\Models\MarketingStudioGeneration;
use App\Services\MarketingStudio\MarketingStudioService;
use App\Support\HouseMediaAccess;
use App\Support\MarketingStudioAccess;
use App\Support\ReleaseClientEarly;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * LF-1558 — Marketing → Estúdio (imagens; o vídeo é uma fatia seguinte).
 *
 * Quem entra: MarketingStudioAccess (flag MARKETING_STUDIO_ENABLED + a lista
 * de cargos de Configurações Gerais). Quem não entra recebe 404, como as
 * outras páginas com definição de acesso.
 *
 * O histórico é de cada pessoa: cada um vê, descarrega, repete e apaga só o
 * que pediu. Um id de outra pessoa é 404 (nem confirma que existe).
 */
class MarketingStudioController extends Controller
{
    private function authorizeStudio(Request $request): void
    {
        abort_unless(MarketingStudioAccess::allows($request->user()), 404);
    }

    /** O pedido desta pessoa, ou 404. */
    private function own(Request $request, int $generation): MarketingStudioGeneration
    {
        $row = MarketingStudioGeneration::with(['house', 'user'])->find($generation);
        abort_unless($row && (int) $row->user_id === (int) $request->user()->id, 404);

        return $row;
    }

    public function index(Request $request, MarketingStudioService $studio)
    {
        $this->authorizeStudio($request);
        $user = $request->user();
        $studio->failStale();

        $history = MarketingStudioGeneration::with(['house', 'user'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(60)
            ->get()
            ->map(fn ($row) => $studio->payload($row))
            ->values();

        $quota = MarketingStudioAccess::quotaFor($user);

        return Inertia::render('Marketing/Estudio', [
            'available' => $studio->available(),
            'unavailableMessage' => MarketingStudioService::UNAVAILABLE_MESSAGE,
            'formats' => collect(MarketingStudioGeneration::FORMATS)
                ->map(fn ($f, $key) => ['value' => $key, 'label' => $f['label']])
                ->values(),
            'maxVariations' => MarketingStudioService::MAX_VARIATIONS,
            'houses' => HouseMediaAccess::visibleHouses($user)
                ->orderByDesc('id')
                ->limit(300)
                ->get(['id', 'title', 'city'])
                ->map(fn ($h) => ['id' => $h->id, 'label' => trim($h->title.($h->city ? ' — '.$h->city : ''))])
                ->values(),
            'quota' => [
                'monthly' => $quota,
                'used' => $studio->imagesUsedThisMonth($user),
            ],
            'history' => $history,
        ]);
    }

    public function store(Request $request, MarketingStudioService $studio): JsonResponse
    {
        $this->authorizeStudio($request);

        $data = $request->validate([
            'format' => ['required', Rule::in(array_keys(MarketingStudioGeneration::FORMATS))],
            'prompt' => 'required|string|min:3|max:2000',
            'house_id' => 'nullable|integer|min:1',
            'include_mida' => 'sometimes|boolean',
            'variations' => 'required|integer|min:1|max:'.MarketingStudioService::MAX_VARIATIONS,
        ], [
            'prompt.required' => 'Descreva a imagem que pretende.',
            'prompt.min' => 'Descreva a imagem que pretende com um pouco mais de detalhe.',
            'prompt.max' => 'O texto do pedido não pode ter mais de 2000 caracteres.',
        ]);

        return $this->dispatch($studio, $studio->request($request->user(), $data));
    }

    /** Voltar a gerar com os mesmos parâmetros (conta para a quota como um pedido novo). */
    public function regenerate(Request $request, MarketingStudioService $studio, int $generation): JsonResponse
    {
        $this->authorizeStudio($request);
        $row = $this->own($request, $generation);

        return $this->dispatch($studio, $studio->request($request->user(), [
            'format' => $row->format,
            'prompt' => $row->prompt,
            'house_id' => $row->house_id,
            'include_mida' => $row->include_mida,
            'variations' => $row->variations,
        ]));
    }

    public function show(Request $request, MarketingStudioService $studio, int $generation): JsonResponse
    {
        $this->authorizeStudio($request);
        $studio->failStale();

        return response()->json($studio->payload($this->own($request, $generation)));
    }

    public function file(Request $request, int $generation, int $index)
    {
        $this->authorizeStudio($request);
        $row = $this->own($request, $generation);
        $path = $row->status === MarketingStudioGeneration::STATUS_COMPLETED ? (((array) $row->files)[$index] ?? null) : null;
        $disk = Storage::disk(MarketingStudioGeneration::DISK);
        abort_unless($path && $disk->exists($path), 404);

        $response = response()->file($disk->path($path), [
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.basename($path).'"',
        ]);
        $response->headers->set('Cache-Control', 'private, max-age=300', true);

        return $response;
    }

    public function destroy(Request $request, int $generation): JsonResponse
    {
        $this->authorizeStudio($request);
        $row = $this->own($request, $generation);

        if (! $row->deleteWithFiles()) {
            return response()->json(['errors' => ['studio' => ['Não foi possível apagar as imagens deste pedido. Tente novamente.']]], 500);
        }

        return response()->json(['deleted' => true]);
    }

    private function dispatch(MarketingStudioService $studio, MarketingStudioGeneration $row): JsonResponse
    {
        $id = $row->id;
        $generation = $row->generation;
        ReleaseClientEarly::afterResponse(static fn () => app(MarketingStudioService::class)->generate($id, $generation));

        return response()->json($studio->payload($row->load(['house', 'user'])), 202);
    }
}

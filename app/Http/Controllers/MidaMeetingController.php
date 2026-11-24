<?php

namespace App\Http\Controllers;

use App\Jobs\CreateMidaMeetingBot;
use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;
use App\Policies\MidaMeetingFinancePolicy;
use App\Policies\MidaMeetingPolicy;
use App\Services\MidaMeet\Finance\FinancialReconciliation;
use App\Services\MidaMeet\Finance\FinancialSummary;
use App\Services\MidaMeet\Finance\MonthlyLimitSettings;
use App\Services\MidaMeet\MeetingArtifacts;
use App\Services\MidaMeet\MeetingAuthority;
use App\Services\MidaMeet\MeetingCapture;
use App\Services\MidaMeet\MeetingInformation;
use App\Services\MidaMeet\MeetingLock;
use App\Services\MidaMeet\MeetingPdf;
use App\Services\MidaMeet\WorkerClient;
use App\Services\MidaMeet\WorkerUnavailable;
use App\Support\ReleaseClientEarly;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * LF-100512 (P1) — «Reuniões da Mida»: enviar a Mida a uma reunião, ver e
 * comandar cada reunião, ler a ata e descarregar os artefactos.
 *
 * Toda a rota operacional passa por authorizeMeeting(), que pergunta à MidaMeetingPolicy
 * diretamente (não ao Gate — ver a policy). O tempo real vive no worker
 * (WorkerClient); aqui só há o que a plataforma guarda.
 */
class MidaMeetingController extends Controller
{
    /**
     * Eventos por página: o primeiro render traz os 300 mais antigos; o
     * polling (reunião em curso) e o «Mostrar mais» (reunião terminada) pedem
     * os seguintes com ?after=<id>. `has_more` diz se ficou algo para trás.
     */
    public const EVENTS_PER_PAGE = 300;

    /** O worker corta o Dizer/Simular aos 600 caracteres. */
    public const SAY_MAX = 600;

    public function __construct(private WorkerClient $worker) {}

    public function finance(Request $request): Response
    {
        return Inertia::render('Mida/Financeiro/Index', ['finance' => $this->financialMonth($request)]);
    }

    public function financeState(Request $request): JsonResponse
    {
        return response()->json(['finance' => $this->financialMonth($request)]);
    }

    private function financialMonth(Request $request): array
    {
        // Consulta financeira não concede acesso operacional, mesmo ao SuperAdmin.
        app(MidaMeetingFinancePolicy::class)->viewAny($request->user())->authorize();
        $month = $request->validate(['month' => 'nullable|date_format:Y-m'])['month'] ?? now('UTC')->format('Y-m');
        $summary = app(FinancialSummary::class);

        $finance = $summary->aggregate($summary->month(MidaMeeting::query(), $month));
        $finance['reconciliation'] = app(FinancialReconciliation::class)->preview($finance)['result'];
        $finance['history'] = app(FinancialReconciliation::class)->history($finance['from'], $finance['until']);
        $finance['limit_settings'] = app(MonthlyLimitSettings::class)->state();

        return $finance;
    }

    /** LF-1922: set the monthly limit (valid from this month until changed) and the alert recipient roles. */
    public function financeLimit(Request $request): RedirectResponse
    {
        app(MidaMeetingFinancePolicy::class)->update($request->user())->authorize();
        $data = $request->validate([
            'threshold' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'basis' => ['required', 'in:estimated,invoiced'],
            'roles' => ['present', 'array'],
            'roles.*' => ['distinct', 'in:'.implode(',', MonthlyLimitSettings::ROLES)],
        ], [], ['threshold' => 'limite mensal', 'basis' => 'base de comparação', 'roles' => 'destinatários']);

        app(MonthlyLimitSettings::class)->save($request->user(), number_format((float) $data['threshold'], 2, '.', ''), $data['basis'], $data['roles']);

        return back()->with('success', 'Limite guardado.');
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $this->authorizeMeeting('viewAny');

        $query = MidaMeeting::query()->with('requester:id,name')->latest('id');
        if ($user->getRoleNames()->intersect(MidaMeetingPolicy::SEES_ALL_ROLES)->isEmpty()) {
            $query->where('requested_by', $user->id);
        }
        $meetings = $query->limit(200)->get();
        $finance = null;
        if (app(MidaMeetingFinancePolicy::class)->viewAny($user)->allowed()) {
            $month = $request->validate(['month' => 'nullable|date_format:Y-m'])['month'] ?? now('UTC')->format('Y-m');
            $finance = app(FinancialSummary::class)->month((clone $query)->limit(null), $month);
        }

        $group = fn (array $statuses) => $meetings->whereIn('status', $statuses)->values()->map(fn ($m) => $this->row($m));

        return Inertia::render('Mida/Reunioes/Index', [
            'live' => $group([MidaMeeting::STATUS_JOINING, MidaMeeting::STATUS_LIVE]),
            'scheduled' => $group([MidaMeeting::STATUS_SCHEDULED]),
            'finished' => $group([MidaMeeting::STATUS_ENDED, MidaMeeting::STATUS_FAILED]),
            'workerConfigured' => $this->worker->configured(),
            'platforms' => collect(MidaMeeting::PLATFORMS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'variants' => collect(MidaMeeting::VARIANTS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'finance' => $finance,
            'informationNotice' => ['version' => MeetingInformation::VERSION, 'text' => MeetingInformation::TEXT],
            'authorityNotice' => ['version' => MeetingAuthority::VERSION, 'text' => MeetingAuthority::TEXT],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeMeeting('create');

        if (! $this->worker->configured()) {
            throw ValidationException::withMessages([
                'join_url' => 'Worker não configurado: não é possível enviar a Mida a uma reunião neste ambiente.',
            ]);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:200',
            'platform' => ['required', Rule::in(array_keys(MidaMeeting::PLATFORMS))],
            'join_url' => 'required|string|max:2000|url:https',
            'variant' => ['required', Rule::in(array_keys(MidaMeeting::VARIANTS))],
            'suggestions_enabled' => 'boolean',
            'information_confirmed' => ['accepted'],
            'information_version' => ['required', 'string', 'in:'.MeetingInformation::VERSION],
            // André 29/10: a autoridade para a Mida entrar e captar é esta declaração do organizador.
            'authority_confirmed' => ['accepted'],
            'authority_version' => ['required', 'string', 'in:'.MeetingAuthority::VERSION],
            'invitee_emails' => ['nullable', 'array', 'max:50'],
            'invitee_emails.*' => ['email:rfc', 'max:254'],
        ], [], [
            'title' => 'título',
            'platform' => 'plataforma',
            'join_url' => 'link da reunião',
            'variant' => 'variante',
            'authority_confirmed' => 'declaração do organizador',
        ]);

        if (! self::hostMatchesPlatform($validated['join_url'], $validated['platform'])) {
            throw ValidationException::withMessages([
                'join_url' => 'O link não é de uma reunião '.MidaMeeting::PLATFORMS[$validated['platform']].'.',
            ]);
        }

        $meeting = new MidaMeeting([
            'uuid' => (string) Str::uuid(),
            'generation' => (string) Str::uuid(),
            'title' => $validated['title'],
            'platform' => $validated['platform'],
            'join_url' => $validated['join_url'],
            'variant' => $validated['variant'],
            'requested_by' => $request->user()->id,
            // Sem `join_at` no formulário: a Mida entra já. `scheduled` fica para
            // as reuniões com hora marcada (convites, P3).
            'status' => MidaMeeting::STATUS_JOINING,
            'muted' => false,
            'suggestions_enabled' => (bool) ($validated['suggestions_enabled'] ?? true),
        ]);
        $meeting->issueCallbackToken();
        MeetingAuthority::record($meeting, $request->user());
        $meeting->save();

        try {
            $information = MeetingInformation::prepare($meeting, $request->user(), $validated['invitee_emails'] ?? [], true);
        } catch (\Throwable) {
            $information = ['ready' => false];
        }
        if (! $information['ready']) {
            $meeting->forceFill(['status' => MidaMeeting::STATUS_FAILED])->save();

            return redirect()->route('mida-meetings.show', $meeting->uuid)
                ->with('error', 'Os avisos dos participantes ainda não estão verificados. A MIDA não foi enviada à reunião.');
        }

        // O POST ao worker pode demorar minutos (Recall sem capacidade): corre
        // depois de a resposta sair (ReleaseClientEarly — o Apache mod_php não
        // liberta o cliente com defer()), num job que repete com o mesmo uuid.
        $id = $meeting->id;
        ReleaseClientEarly::afterResponse(function () use ($id) {
            try {
                CreateMidaMeetingBot::dispatch($id);
            } catch (\Throwable $e) {
                Log::error("Reunião da Mida #{$id}: criação no worker não agendada — {$e->getMessage()}");
            }
        });

        return redirect()->route('mida-meetings.show', $meeting->uuid)
            ->with('success', 'A Mida está a entrar na reunião.');
    }

    public function show(Request $request, string $uuid): Response
    {
        $meeting = $this->find($uuid);
        $this->authorizeMeeting('view', $meeting);

        return Inertia::render('Mida/Reunioes/Show', [
            'meeting' => $this->detail($meeting),
            ...$this->eventsPage($meeting, 0),
            'workerConfigured' => $this->worker->configured(),
            'sayMax' => self::SAY_MAX,
            'finance' => $this->financialDetail($request, $meeting),
        ]);
    }

    /** GET …/estado?after=<id> — o que o ecrã pede de 3 em 3 s. */
    public function state(Request $request, string $uuid): JsonResponse
    {
        $meeting = $this->find($uuid);
        $this->authorizeMeeting('view', $meeting);

        $after = max(0, (int) $request->query('after', 0));

        return response()->json([
            'meeting' => $this->detail($meeting),
            'finance' => $this->financialDetail($request, $meeting),
            ...$this->eventsPage($meeting, $after),
        ]);
    }

    private function financialDetail(Request $request, MidaMeeting $meeting): ?array
    {
        return app(MidaMeetingFinancePolicy::class)->view($request->user(), $meeting)->allowed()
            ? app(FinancialSummary::class)->meeting($meeting) : null;
    }

    /** POST …/acoes — Silenciar, Sugestões, Tirar da reunião, Dizer, Simular. */
    public function action(Request $request, string $uuid): RedirectResponse
    {
        $meeting = $this->find($uuid);
        $this->authorizeMeeting('control', $meeting);

        $validated = $request->validate([
            'action' => ['required', Rule::in(WorkerClient::ACTIONS)],
            'text' => 'nullable|string|max:'.self::SAY_MAX.'|required_if:action,say,simulate',
            'retry_key' => 'nullable|string|max:100|alpha_dash',
        ], [
            'text.required_if' => 'Escreva o texto.',
        ]);

        $action = $validated['action'];
        if ($action === 'retry_minutes' && (! $meeting->isFinished() || $meeting->data_purged_at || $meeting->worker_released_at)) {
            return back()->with('error', 'A recuperação da ata não está disponível nesta reunião.');
        }
        if ($meeting->isFinished() && ! in_array($action, ['retry_minutes', 'stop_capture'], true)) {
            return back()->with('error', 'Esta reunião já terminou.');
        }
        // LF-100740: libertada, o worker já apagou a reunião (DELETE só depois de o
        // bot sair da chamada); não se lhe pergunta. Com os dados apagados mas sem
        // libertação, a paragem segue: o worker pode ainda ter a reunião e os
        // callbacks dela dão 410, por isso nada volta a ser gravado.
        if ($action === 'stop_capture' && $meeting->worker_released_at) {
            return back()->with('error', 'Não é possível interromper a captação nesta página porque a reunião já foi libertada pelo serviço. Se suspeitar que a gravação continua ativa, contacte o administrador.');
        }

        $text = in_array($action, ['say', 'simulate'], true) ? trim((string) $validated['text']) : null;

        if ($action === 'retry_minutes' && $meeting->minutes !== null) {
            return back()->with('error', 'A ata desta reunião já está finalizada.');
        }
        $retryEvent = null;
        $retryKey = null;
        if ($action === 'retry_minutes') {
            [$retryKey, $retryEvent] = $this->minutesRetryRequest($meeting, $validated['retry_key'] ?? null);
        }
        $requestId = in_array($action, ['start_capture', 'stop_capture'], true)
            ? ($validated['retry_key'] ?? Str::uuid()->toString()) : $retryKey;

        if ($action === 'leave') {
            // Antes do pedido ao worker: mesmo que ele não responda, a próxima
            // verificação periódica (lease) já é recusada e a captação pára.
            MeetingAuthority::revoke($meeting);
        }

        try {
            $workerResult = $this->worker->action($meeting, $action, $text, $requestId);
        } catch (WorkerUnavailable $e) {
            if ($retryEvent && $e->httpStatus >= 400 && $e->httpStatus < 500) {
                $this->finishMinutesRetryEvent($retryEvent, 'failed');
            }

            return back()->with('error', $e->getMessage());
        }
        if ($retryEvent && (($workerResult['retry']['status'] ?? null) === 'failed')) {
            $this->finishMinutesRetryEvent($retryEvent, 'failed');
        }
        // Keep the marker pending until a minutes callback (or a definitive
        // worker error) arrives; an HTTP 2xx only means the worker accepted
        // the request, not that report generation finished.

        $flags = [
            'mute' => ['muted' => true],
            'unmute' => ['muted' => false],
            'suggestions_on' => ['suggestions_enabled' => true],
            'suggestions_off' => ['suggestions_enabled' => false],
        ];
        if (isset($flags[$action])) {
            $meeting->forceFill($flags[$action])->save();
        }

        $messages = [
            'mute' => 'Mida silenciada.',
            'unmute' => 'A Mida voltou a ter som.',
            'suggestions_on' => 'Sugestões ligadas.',
            'suggestions_off' => 'Sugestões desligadas.',
            'leave' => 'A Mida vai sair da reunião.',
            'say' => 'A Mida vai dizer o texto.',
            'simulate' => 'Pergunta simulada enviada.',
            'start_capture' => 'Foi pedida a verificação da autorização de captação.',
            'stop_capture' => 'Foi pedida a paragem da captação.',
            'retry_minutes' => 'Foi pedida uma nova tentativa de geração da ata.',
        ];

        return back()->with('success', $messages[$action]);
    }

    /** GET …/artefactos/{kind} — a cópia da plataforma, senão o worker. */
    public function artifact(Request $request, string $uuid, string $kind, MeetingArtifacts $artifacts, MeetingPdf $pdf): StreamedResponse|\Symfony\Component\HttpFoundation\Response
    {
        $meeting = $this->find($uuid);
        $this->authorizeMeeting('artifacts', $meeting);

        abort_unless(in_array($kind, MidaMeeting::ARTIFACTS, true), 404);

        if ($kind !== 'minutes') {
            $days = (int) config('services.mida_meet.retention.'.($kind === 'recording' ? 'recording_days' : 'transcript_days'), $kind === 'recording' ? 30 : 90);
            abort_if($meeting->data_purged_at || ($meeting->isFinished() && ($meeting->ended_at ?? $meeting->created_at)->lt(now()->subDays($days))), 404);
        }

        $base = Str::slug($meeting->title) ?: 'reuniao';

        if ($kind === 'minutes' && $meeting->minutes !== null) {
            if ($request->boolean('pdf')) {
                return \App\Support\NoStore::apply(response($pdf->render($meeting, 'minutes', $meeting->minutes), 200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="'.$base.'-ata.pdf"',
                ]));
            }

            return \App\Support\NoStore::apply(response()->streamDownload(fn () => print ($meeting->minutes), "{$base}-ata.txt", [
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]));
        }

        $column = $kind === 'recording' ? 'recording_path' : ($kind === 'transcript' ? 'transcript_path' : null);
        $disk = Storage::disk(MeetingArtifacts::DISK);
        if ($column && $meeting->{$column} && $disk->exists($meeting->{$column})) {
            if ($request->boolean('pdf') && $kind === 'transcript') {
                return \App\Support\NoStore::apply(response($pdf->render($meeting, 'transcript', $disk->get($meeting->{$column})), 200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="'.$base.'-transcricao.pdf"',
                ]));
            }
            $ext = pathinfo($meeting->{$column}, PATHINFO_EXTENSION);

            return \App\Support\NoStore::apply($disk->download($meeting->{$column}, "{$base}-{$kind}.{$ext}"));
        }

        if (! $this->worker->configured()) {
            abort(404);
        }

        try {
            $upstream = $this->worker->artifact($meeting, $kind);
        } catch (WorkerUnavailable $e) {
            Log::warning("Reunião da Mida {$meeting->uuid}: artefacto {$kind} indisponível — {$e->getMessage()}");
            abort(502, 'O worker das reuniões não respondeu.');
        }
        abort_if($upstream === null, 404);

        $type = (string) ($upstream->header('Content-Type') ?: 'application/octet-stream');
        $ext = $kind === 'recording' ? (str_contains($type, 'audio/mpeg') ? 'mp3' : (str_contains($type, 'webm') ? 'webm' : 'mp4')) : (str_contains($type, 'json') ? 'json' : 'txt');
        $body = $upstream->toPsrResponse()->getBody();

        if ($request->boolean('pdf') && in_array($kind, ['minutes', 'transcript'], true)) {
            $suffix = $kind === 'minutes' ? 'ata' : 'transcricao';

            return \App\Support\NoStore::apply(response($pdf->render($meeting, $kind, $body->getContents()), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$base.'-'.$suffix.'.pdf"',
            ]));
        }

        return \App\Support\NoStore::apply(response()->streamDownload(function () use ($body) {
            while (! $body->eof()) {
                echo $body->read(1024 * 256);
                flush();
            }
        }, "{$base}-{$kind}.{$ext}", ['Content-Type' => $type]));
    }

    /**
     * A guarda das rotas operacionais (WriteRouteAuthorizationTest procura esta
     * chamada): a MidaMeetingPolicy, perguntada diretamente — o Gate::before
     * daria tudo ao SuperAdmin.
     */
    private function authorizeMeeting(string $ability, ?MidaMeeting $meeting = null): void
    {
        $policy = app(MidaMeetingPolicy::class);
        $user = request()->user();

        $response = $meeting ? $policy->{$ability}($user, $meeting) : $policy->{$ability}($user);
        $response->authorize();
    }

    private function find(string $uuid): MidaMeeting
    {
        abort_unless(Str::isUuid($uuid), 404);

        return MidaMeeting::with('requester:id,name')->where('uuid', $uuid)->firstOrFail();
    }

    public static function hostMatchesPlatform(string $url, string $platform): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            return false;
        }

        foreach (MidaMeeting::PLATFORM_HOSTS[$platform] ?? [] as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0:string,1:?MidaMeetingEvent} */
    private function minutesRetryRequest(MidaMeeting $meeting, ?string $requestedKey): array
    {
        return MeetingLock::run($meeting->id, function () use ($meeting, $requestedKey): array {
            $meeting->refresh();
            abort_if(! $meeting->isFinished() || $meeting->minutes !== null || $meeting->data_purged_at || $meeting->worker_released_at, 409);
            $latest = $this->pendingMinutesRetry($meeting);
            if ($latest) {
                $data = json_decode((string) $latest->text, true);

                return [(string) $data['request_id'], $latest];
            }

            $key = 'minutes-'.substr(hash('sha256', $meeting->generation.':'.($requestedKey ?? Str::uuid()->toString())), 0, 40);
            $event = $meeting->events()->create([
                'at' => now(),
                'kind' => 'error',
                'text' => json_encode(['type' => 'minutes_retry', 'generation' => $meeting->generation, 'request_id' => $key, 'status' => 'pending'], JSON_UNESCAPED_SLASHES),
            ]);

            return [$key, $event];
        });
    }

    private function pendingMinutesRetry(MidaMeeting $meeting): ?MidaMeetingEvent
    {
        return $meeting->events()->where('kind', 'error')->where('text', 'like', '%"type":"minutes_retry"%')->latest('id')->get()->first(function (MidaMeetingEvent $event) use ($meeting) {
            $data = json_decode((string) $event->text, true);

            return is_array($data) && ($data['type'] ?? null) === 'minutes_retry'
                && ($data['generation'] ?? null) === $meeting->generation && ($data['status'] ?? null) === 'pending';
        });
    }

    private function finishMinutesRetryEvent(MidaMeetingEvent $event, string $status): void
    {
        MeetingLock::run($event->meeting_id, function () use ($event, $status): void {
            $event->refresh();
            $meeting = MidaMeeting::find($event->meeting_id);
            $data = json_decode((string) $event->text, true);
            if (! $meeting || ! is_array($data) || ($data['status'] ?? null) !== 'pending' || ($data['generation'] ?? null) !== $meeting->generation || $meeting->minutes !== null) {
                return;
            }
            $data['status'] = $status;
            $data['resolved_at'] = now()->toIso8601String();
            $event->forceFill(['text' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)])->save();
        });
    }

    private function row(MidaMeeting $m): array
    {
        return [
            'uuid' => $m->uuid,
            'title' => $m->title,
            'platform' => $m->platform,
            'platform_label' => MidaMeeting::PLATFORMS[$m->platform] ?? $m->platform,
            'status' => $m->status,
            'status_label' => MidaMeeting::STATUSES[$m->status] ?? $m->status,
            'variant_label' => MidaMeeting::VARIANTS[$m->variant] ?? $m->variant,
            'requested_by' => $m->requester?->name,
            'created_at' => $m->created_at?->toIso8601String(),
            'started_at' => $m->started_at?->toIso8601String(),
            'ended_at' => $m->ended_at?->toIso8601String(),
            'has_minutes' => $m->minutes !== null,
        ];
    }

    private function detail(MidaMeeting $m): array
    {
        return $this->row($m) + [
            'muted' => (bool) $m->muted,
            'suggestions_enabled' => (bool) $m->suggestions_enabled,
            'participants' => array_values((array) ($m->participants ?? [])),
            'capture' => MeetingCapture::current($m),
            'information' => MeetingInformation::summary($m),
            'usage' => $m->usage,
            'minutes' => $m->minutes,
            // Demo 11/11 (LF-100505): depois do prazo, o separador diz que a
            // transcrição foi apagada, não «ainda sem transcrição».
            'transcript_purged_at' => $m->data_purged_at?->toIso8601String(),
            'transcript_days' => (int) config('services.mida_meet.retention.transcript_days', 90),
            // O motivo de uma reunião que falhou, numa frase simples; o erro
            // técnico continua só no Diagnóstico técnico.
            'failure_reason' => \App\Services\MidaMeet\MeetingFailure::reason($m),
            'is_finished' => $m->isFinished(),
            'previous_minutes' => $m->previous_minutes,
            'minutes_retry_pending' => $this->pendingMinutesRetry($m) !== null,
            'minutes_retry_available' => $m->isFinished() && $m->minutes === null && ! $m->data_purged_at && ! $m->worker_released_at,
            'worker_released' => $m->worker_released_at !== null,
            'artifacts' => [
                'recording' => (bool) $m->recording_path,
                'transcript' => (bool) $m->transcript_path,
                'minutes' => $m->minutes !== null,
            ],
        ];
    }

    /** @return array{events: array, has_more: bool} */
    private function eventsPage(MidaMeeting $m, int $afterId): array
    {
        $events = $this->eventsAfter($m, $afterId, self::EVENTS_PER_PAGE + 1);
        $hasMore = count($events) > self::EVENTS_PER_PAGE;

        return ['events' => array_slice($events, 0, self::EVENTS_PER_PAGE), 'has_more' => $hasMore];
    }

    private function eventsAfter(MidaMeeting $m, int $afterId, int $limit): array
    {
        return MidaMeetingEvent::where('meeting_id', $m->id)
            ->where('id', '>', $afterId)
            // The organizer audit is presented separately, without exposing raw recipient data.
            ->where('text', 'not like', '{"type":"meeting_information",%')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'at', 'kind', 'speaker', 'text', 'confidence'])
            ->map(function (MidaMeetingEvent $e): array {
                $receipt = json_decode((string) $e->text, true);
                $retry = is_array($receipt) && ($receipt['type'] ?? null) === 'minutes_retry';
                $captureEvent = is_array($receipt) && ($receipt['type'] ?? null) === 'capture_control';
                $informationEvent = is_array($receipt) && ($receipt['type'] ?? null) === 'meeting_information';

                return [
                    'id' => $e->id,
                    'at' => $e->at?->toIso8601String(),
                    'kind' => $e->kind,
                    'speaker' => $e->speaker,
                    'text' => $retry ? match ($receipt['status'] ?? 'pending') {
                        'completed' => 'Ata recuperada.',
                        'failed' => 'Não foi possível recuperar a ata nesta tentativa.',
                        default => 'Foi pedida uma nova tentativa de geração da ata.',
                    } : ($captureEvent ? 'Estado da captação atualizado.' : ($informationEvent ? 'Informação prévia dos participantes registada.' : $e->text)),
                    'confidence' => $e->confidence,
                ];
            })->all();
    }
}

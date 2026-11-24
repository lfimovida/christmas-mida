<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademyCandidate;
use App\Models\Lead;
use App\Models\MarketingConsent;
use App\Models\ProposalRgpdConsent;
use App\Models\Simulation;
use App\Models\User;
use App\Support\CsvValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Support\NoStore;

/**
 * Admin view over marketing_consents — the "alguém tem de conseguir ver e honrar
 * o estado" the #195 review called for. Lists every recorded consent with its
 * real status (active / pending confirmation / declined / withdrawn) and lets an
 * authorised user withdraw one by hand.
 */
class MarketingConsentController extends Controller
{
    /** LF-1141: quem leva o registo num ficheiro (ver export()). */
    public const EXPORT_ROLES = ['CEO', 'SuperAdmin'];

    private const SOURCE_LABELS = [
        MarketingConsent::SOURCE_CONTACT => 'Contacto',
        MarketingConsent::SOURCE_RECRUITMENT => 'Recrutamento',
        MarketingConsent::SOURCE_FINANCING => 'Financiamento',
        MarketingConsent::SOURCE_SIMULATOR => 'Simulador',
        MarketingConsent::SOURCE_CREDIT_PROCESS => 'Processo de crédito',
    ];

    /** Os rótulos da página (STATUS_META em Admin/MarketingConsents.jsx). */
    private const STATUS_LABELS = [
        'active' => 'Ativo',
        'pending' => 'Por confirmar',
        'declined' => 'Recusado',
        'withdrawn' => 'Retirado',
    ];

    private function checkAccess(): void
    {
        $user = auth()->user();
        if (!$user || !$user->hasAnyRole(['CEO', 'SuperAdmin', 'MarketingDirector'])) {
            abort(403, 'Não tem permissão para aceder a esta página.');
        }
    }

    public function index(Request $request): Response
    {
        $this->checkAccess();

        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');

        $query = $this->filteredQuery($search, $status);

        $consents = $query->paginate(25)->withQueryString();

        // LF-1648 — o pedido pendente de um endereço já confirmado lê-se «Ativo».
        $deciding = MarketingConsent::decidingForEmails($consents->getCollection()->pluck('email'));
        $consents->getCollection()->transform(function (MarketingConsent $c) use ($deciding) {
            $heir = $this->inheritedFrom($c, $deciding);

            return [
                'id' => $c->id,
                'email' => $c->email,
                'name' => $c->name,
                'source' => $c->source,
                'status' => $this->statusFor($c, $deciding),
                'consented_at' => optional($c->consented_at)->format('d/m/Y H:i'),
                'confirmed_at' => optional($c->confirmed_at ?? $heir?->confirmed_at)->format('d/m/Y H:i'),
                'confirmed_earlier' => $heir !== null,
                'withdrawn_at' => optional($c->withdrawn_at)->format('d/m/Y H:i'),
                'created_at' => optional($c->created_at)->format('d/m/Y H:i'),
                'can_withdraw' => $c->withdrawn_at === null && $c->consented,
            ];
        });

        return Inertia::render('Admin/MarketingConsents', [
            'consents' => $consents,
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
            'stats' => [
                // LF-1648 (review 09/11) — o mesmo conjunto que o filtro «Ativo»:
                // o pedido novo de um endereço já confirmado conta, como na lista.
                'active' => MarketingConsent::query()->activeOrInherited()->count(),
                'pending' => MarketingConsent::query()->pendingAwaitingConfirmation()->count(),
                'withdrawn' => MarketingConsent::whereNotNull('withdrawn_at')->count(),
                // Declines are kept on purpose (PR #195) as the evidence that
                // this address said no. Counted here so the «Recusados» filter
                // returning nothing reads as "there are none" rather than as a
                // broken filter.
                'declined' => MarketingConsent::where('consented', false)
                    ->whereNull('withdrawn_at')->count(),
                'total' => MarketingConsent::count(),
            ],
            // When the confirmation email type is off/missing, no double opt-in
            // mail goes out and every new consent sticks on "Por confirmar"
            // forever. Surface that instead of letting them pile up silently.
            'confirmationEmailEnabled' => \App\Services\EmailNotificationService::isEnabled('marketing_consent_confirmation'),
            'can' => [
                'export' => self::canExport(auth()->user()),
            ],
        ]);
    }

    /**
     * LF-1141 — exportação CSV do registo, com os filtros ativos da página
     * (pesquisa e estado; «Ativos» leva só os consentimentos ativos).
     *
     * Quem exporta: CEO e SuperAdmin (EXPORT_ROLES). O Diretor de Marketing vê
     * a página mas não leva o ficheiro: o cartão condiciona-o à decisão em
     * aberto do LF-1131 (que papéis veem as leads), e o LF-1402 deixou a mesma
     * pergunta em aberto para o Centro de Leads. Por omissão, não.
     *
     * Colunas: nome, email, telefone, origem, data, estado, data em que foi
     * retirado e a evidência do double opt-in (hora e IP da confirmação). O
     * user-agent e os tokens nunca saem. O telefone não existe na tabela: vem
     * do registo que originou o consentimento (lead, simulação, candidatura,
     * RGPD do processo) ou, sem ele, da lead mais recente com esse email.
     *
     * TODAS as células passam pelo CsvValue::row() (injeção de fórmulas,
     * LF-1131): nome e email vêm de formulários públicos.
     *
     * Cada exportação fica no log (quem, filtro, quantas linhas), como a das
     * leads (LF-1137) e a do Centro de Leads (LF-1402); o termo pesquisado pode
     * ser um email, por isso fica só o tamanho.
     */
    public function export(Request $request): StreamedResponse
    {
        $this->checkAccess();
        $user = auth()->user();
        if (! self::canExport($user)) {
            abort(403, 'Não tem permissão para exportar os consentimentos de marketing.');
        }

        $search = $request->query('search', '');
        $search = is_string($search) ? trim($search) : '';
        $status = $request->query('status', '');
        $status = is_string($status) ? $status : '';

        $query = $this->filteredQuery($search, $status);

        Log::info('LF-1141: exportação CSV do registo de consentimentos de marketing', [
            'user_id' => $user->id,
            'status' => $status !== '' ? $status : null,
            'search_length' => mb_strlen($search),
            'rows' => (clone $query)->count(),
        ]);

        $filename = 'registo-consentimentos-marketing-' . now()->format('Y-m-d-His') . '.csv';

        return NoStore::apply(response()->streamDownload(function () use ($query, $user) {
            $handle = fopen('php://output', 'w');
            // BOM: o Excel em PT abre o ficheiro em UTF-8 e não parte os acentos.
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, CsvValue::row([
                'Nome', 'Email', 'Telefone', 'Origem', 'Data', 'Estado', 'Retirado em',
                'Confirmado em (double opt-in)', 'IP da confirmação', 'Nota',
            ]), ';');

            $query->chunk(500, function ($consents) use ($handle, $user) {
                $originPhones = $this->originPhones($consents);
                $leadPhones = $this->leadPhonesByEmail($user, $consents->pluck('email'));
                $deciding = MarketingConsent::decidingForEmails($consents->pluck('email'));
                // LF-100723 — o pedido pendente de um endereço já confirmado herda o
                // ESTADO do endereço, não a identidade: o nome e o telefone que vão
                // para a lista de marketing são os da linha que o dono do email
                // confirmou. Os do pedido (qualquer pessoa que saiba o email pode
                // submeter um formulário público) nunca foram confirmados.
                $deciderPhones = $this->originPhones($deciding->values());
                foreach ($consents as $c) {
                    $heir = $this->inheritedFrom($c, $deciding);
                    $identity = $heir ?? $c;
                    fputcsv($handle, CsvValue::row([
                        $identity->name,
                        $c->email,
                        $heir
                            ? $this->phoneFor($heir, $deciderPhones, $leadPhones)
                            : $this->phoneFor($c, $originPhones, $leadPhones),
                        self::SOURCE_LABELS[$c->source] ?? (string) $c->source,
                        ($c->consented_at ?? $c->created_at)?->format('Y-m-d H:i:s'),
                        self::STATUS_LABELS[$this->statusFor($c, $deciding)],
                        $c->withdrawn_at?->format('Y-m-d H:i:s'),
                        ($c->confirmed_at ?? $heir?->confirmed_at)?->format('Y-m-d H:i:s'),
                        $c->confirmed_at ? $c->confirmed_ip : null,
                        // LF-1819 — a mesma nota do ecrã (pedido novo de um endereço já confirmado).
                        $heir ? 'Confirmado anteriormente' : null,
                    ]), ';');
                }
            });

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']));
    }

    public static function canExport(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::EXPORT_ROLES);
    }

    /** A pesquisa e o filtro de estado da página, partilhados pela lista e pela exportação. */
    private function filteredQuery(string $search, string $status): Builder
    {
        $query = MarketingConsent::query()->latest('id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('email', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        // Status is a computed condition over consented/confirmed_at/withdrawn_at.
        switch ($status) {
            case 'active':
                $query->activeOrInherited();
                break;
            case 'pending':
                $query->pendingAwaitingConfirmation();
                break;
            case 'withdrawn':
                $query->whereNotNull('withdrawn_at');
                break;
            case 'declined':
                $query->where('consented', false)
                    ->whereNull('withdrawn_at');
                break;
        }

        return $query;
    }

    /**
     * O telefone guardado em cada tipo de registo que pode originar um
     * consentimento (MarketingConsent::record()). Outros tipos (o processo, um
     * tipo antigo) não têm telefone: ficam de fora, sem carregar a classe.
     */
    private const ORIGIN_PHONE_COLUMNS = [
        Lead::class => 'phone',
        Simulation::class => 'phone',
        AcademyCandidate::class => 'telemovel',
        ProposalRgpdConsent::class => 'client_phone',
    ];

    /**
     * "tipo#id" => telefone dos registos de origem de um bloco de linhas: uma
     * query por tipo, não uma por linha.
     */
    private function originPhones($consents): array
    {
        $phones = [];
        foreach ($consents->whereNotNull('consentable_id')->groupBy('consentable_type') as $type => $rows) {
            $class = collect(array_keys(self::ORIGIN_PHONE_COLUMNS))
                ->first(fn ($c) => (new $c)->getMorphClass() === $type);
            if ($class === null) {
                continue;
            }
            $column = self::ORIGIN_PHONE_COLUMNS[$class];
            $model = new $class;
            $class::query()
                ->whereIn($model->getKeyName(), $rows->pluck('consentable_id')->unique()->all())
                ->get([$model->getKeyName(), $column])
                ->each(function ($origin) use (&$phones, $type, $column) {
                    $phones[$type . '#' . $origin->getKey()] = $origin->{$column};
                });
        }

        return $phones;
    }

    /** O telefone do registo que originou o consentimento, ou o da lead com esse email. */
    private function phoneFor(MarketingConsent $c, array $originPhones, array $leadPhones): ?string
    {
        $phone = $originPhones[$c->consentable_type . '#' . $c->consentable_id] ?? null;
        $phone = is_string($phone) ? trim($phone) : '';

        if ($phone !== '') {
            return $phone;
        }

        // LF-100723 — só uma lead que já existia quando este consentimento foi
        // confirmado (ou dado). Uma lead criada depois com o mesmo email pode
        // ser um formulário público submetido por quem sabe o email, com o
        // telefone dele: esse número nunca foi dado pelo dono do endereço.
        $cutoff = $c->confirmed_at ?? $c->consented_at ?? $c->created_at;
        $chosen = null;
        foreach ($leadPhones[$c->email] ?? [] as [$createdAt, $leadPhone]) {
            if ($cutoff === null || ($createdAt !== null && $createdAt->lte($cutoff))) {
                $chosen = $leadPhone;
            }
        }

        return $chosen;
    }

    /** email => [[created_at, telefone], ...] das leads visíveis com esse email e telefone, por id. */
    private function leadPhonesByEmail(User $user, $emails): array
    {
        $emails = collect($emails)->filter()->unique()->values();
        if ($emails->isEmpty()) {
            return [];
        }

        return Lead::query()
            ->visibleTo($user)
            ->whereIn('email', $emails->all())
            ->whereNotNull('phone')
            ->where('phone', '<>', '')
            ->orderBy('id')
            ->get(['id', 'email', 'phone', 'created_at'])
            ->groupBy(fn (Lead $l) => mb_strtolower(trim((string) $l->email)))
            ->map(fn ($leads) => $leads->map(fn (Lead $l) => [$l->created_at, $l->phone])->all())
            ->all();
    }

    /**
     * The withdrawal path from the admin side. Withdraws every consent for the
     * address, matching what the public unsubscribe link does.
     */
    public function withdraw(Request $request, int $id)
    {
        $this->checkAccess();

        $consent = MarketingConsent::findOrFail($id);
        MarketingConsent::withdrawAll($consent->email);

        return back()->with('success', 'Consentimento retirado com sucesso.');
    }

    /**
     * LF-1648 — a linha ativa do endereço que dá a uma linha pendente o estado
     * «Ativo» (o pedido novo de quem já confirmou), ou null.
     *
     * @param  \Illuminate\Support\Collection<string, MarketingConsent>  $deciding
     */
    private function inheritedFrom(MarketingConsent $c, $deciding): ?MarketingConsent
    {
        if (! $c->isPending()) {
            return null;
        }

        $decider = $deciding->get(MarketingConsent::emailKey($c->email));

        return $decider?->isActive() ? $decider : null;
    }

    private function statusFor(MarketingConsent $c, $deciding): string
    {
        if ($c->withdrawn_at !== null) {
            return 'withdrawn';
        }
        if (!$c->consented) {
            return 'declined';
        }
        if ($c->confirmed_at === null) {
            return $this->inheritedFrom($c, $deciding) ? 'active' : 'pending';
        }

        return 'active';
    }
}

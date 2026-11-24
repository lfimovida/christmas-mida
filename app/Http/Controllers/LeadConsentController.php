<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\MarketingConsent;
use App\Models\User;
use App\Support\CsvValue;
use App\Support\HomepageNavigationAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Support\NoStore;

/**
 * LF-1402 — separador «Consentimentos» do Centro de Leads: o registo de
 * consentimentos de marketing (marketing_consents) lido a partir das leads.
 *
 * QUEM ENTRA
 * ----------
 * Quem a plataforma leva ao Centro de Leads (HomepageNavigationAccess::
 * leadCentre, a decisão do LF-100250) e os três papéis que já têm a página de
 * administração do registo. A rota /leads só exige sessão, mas este separador
 * não fica aberto a formação, academia ou imobiliário só porque as leads sem
 * dono são visíveis a toda a gente.
 *
 * O QUE CADA UM VÊ — dois modos, de propósito
 * -------------------------------------------
 *   - CEO / SuperAdmin / Diretor de Marketing (o registo inteiro): uma linha
 *     por consentimento, com origem e datas — o que já veem em
 *     Admin → Consentimentos de Marketing, agora com a ligação à lead.
 *   - Os restantes: UMA LINHA POR LEAD VISÍVEL com email (Lead::visibleTo,
 *     logo Lead::visibleScopeIds), com o estado e a data lidos SÓ das linhas
 *     ligadas a essa lead (MarketingConsent::decidingLinkedToLeads: a lead, as
 *     suas simulações, o RGPD do seu processo); sem nenhuma, «Sem registo»
 *     sem data. Nunca por email: qualquer consultor pode criar uma lead com
 *     um email qualquer, e uma linha de outro formulário diria que essa
 *     pessoa se candidatou à L&F (recrutamento) ou que outro consultor lhe
 *     abriu um processo — até ao segundo. A lista inclui as leads sem linha,
 *     para que nem a presença da lead no separador denuncie o registo. É a
 *     mesma regra da coluna «Marketing» da lista (marketingStates()).
 *     A pesquisa é só sobre o email e o nome da lead.
 *
 * IP, user-agent e tokens nunca saem. A exportação CSV é para quem abre o
 * separador E exporta leads (LeadController::LEAD_ADMIN_ROLES) — hoje, na
 * prática, só o CEO — e leva exatamente as linhas do separador.
 */
class LeadConsentController extends Controller
{
    /** Os papéis da página de administração do registo (Admin\MarketingConsentController). */
    private const REGISTER_ROLES = ['CEO', 'SuperAdmin', 'MarketingDirector'];

    private const SOURCE_LABELS = [
        MarketingConsent::SOURCE_CONTACT => 'Contacto',
        MarketingConsent::SOURCE_RECRUITMENT => 'Recrutamento',
        MarketingConsent::SOURCE_FINANCING => 'Financiamento',
        MarketingConsent::SOURCE_SIMULATOR => 'Simulador',
        MarketingConsent::SOURCE_META_LEAD_ADS => 'Anúncio Meta',
        MarketingConsent::SOURCE_CREDIT_PROCESS => 'Processo de crédito',
    ];

    /**
     * Estados do filtro: os de Lead::marketingState(), menos «Sem registo» (aqui
     * há sempre linha). Texto próprio porque aqui se lê um consentimento, não
     * uma lead: «Não» como estado de um consentimento não se percebe.
     */
    private const STATE_LABELS = [
        'confirmed' => 'Confirmado',
        'pending' => 'Pendente de confirmação',
        'withdrawn' => 'Retirado',
        'declined' => 'Recusado',
    ];

    /** Só no modo por lead: uma lead sem linha ligada. */
    private const UNKNOWN_LABEL = 'Sem registo';

    private const PER_PAGE = 25;

    /**
     * O estado de marketing de cada lead, por id — a coluna e o filtro da lista
     * do Centro de Leads. O registo inteiro lê por email (Lead::marketingState);
     * os restantes só as linhas ligadas à própria lead (ver o docblock da classe).
     *
     * @return array<int, string>
     */
    public static function marketingStates(User $user, Collection $leads): array
    {
        if (self::seesWholeRegister($user)) {
            $byEmail = MarketingConsent::decidingForEmails($leads->pluck('email'));

            return $leads->mapWithKeys(fn (Lead $l) => [$l->id => $l->marketingStateUsing($byEmail)])->all();
        }

        $linked = MarketingConsent::decidingLinkedToLeads($leads);

        return $leads->mapWithKeys(fn (Lead $l) => [$l->id => $l->marketingStateLinked($linked)])->all();
    }

    /** Quem pode abrir o separador (e a quem o Centro de Leads mostra a ligação). */
    public static function allows(?User $user): bool
    {
        return $user !== null
            && (HomepageNavigationAccess::leadCentre($user) || $user->hasAnyRole(self::REGISTER_ROLES));
    }

    public function index(Request $request): Response
    {
        $user = Auth::user();
        $this->authorizeTab($user);
        $filters = $this->filters($request);
        $wholeRegister = self::seesWholeRegister($user);

        if ($wholeRegister) {
            $consents = $this->registerQuery($filters)->paginate(self::PER_PAGE)->withQueryString();
            $leads = $this->visibleLeadsByEmail($user, $consents->getCollection()->pluck('email'));
            $deciding = MarketingConsent::decidingForEmails($consents->getCollection()->pluck('email'));
            $consents->getCollection()->transform(fn (MarketingConsent $c) => $this->registerRow($c, $leads, $deciding));
        } else {
            $rows = $this->leadRows($user, $filters);
            $page = LengthAwarePaginator::resolveCurrentPage();
            $consents = (new LengthAwarePaginator(
                $rows->forPage($page, self::PER_PAGE)->values(),
                $rows->count(),
                self::PER_PAGE,
                $page,
                ['path' => $request->url()]
            ))->withQueryString();
        }

        return Inertia::render('Leads/Consents', [
            'consents' => $consents,
            'filters' => $filters,
            'states' => collect(self::STATE_LABELS + ($wholeRegister ? [] : ['unknown' => self::UNKNOWN_LABEL]))
                ->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values(),
            'can' => [
                'export' => $this->canExport($user),
                'seeAllConsents' => $wholeRegister,
            ],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $user = Auth::user();
        $this->authorizeTab($user);
        if (! $this->canExport($user)) {
            abort(403, 'Não tem permissão para exportar consentimentos.');
        }

        $filters = $this->filters($request);
        $wholeRegister = self::seesWholeRegister($user);

        // O termo pesquisado pode ser um email: no log fica só o tamanho.
        Log::info('LF-1402: exportação CSV de consentimentos de marketing', [
            'user_id' => $user->id,
            'search_length' => mb_strlen($filters['search']),
            'state' => $filters['state'] ?: null,
            'whole_register' => $wholeRegister,
        ]);

        $filename = 'consentimentos-marketing-' . now()->format('Y-m-d-His') . '.csv';

        return NoStore::apply(response()->streamDownload(function () use ($user, $filters, $wholeRegister) {
            $handle = fopen('php://output', 'w');
            // BOM: o Excel em PT abre o ficheiro em UTF-8 e não parte os acentos.
            fwrite($handle, "\xEF\xBB\xBF");

            if ($wholeRegister) {
                fputcsv($handle, CsvValue::row(['Email', 'Nome', 'Canal', 'Origem', 'Estado', 'Consentido em', 'Confirmado em', 'Retirado em', 'Lead', 'Nota']), ';');
                $this->registerQuery($filters)->chunk(500, function ($consents) use ($handle, $user) {
                    $leads = $this->visibleLeadsByEmail($user, $consents->pluck('email'));
                    $deciding = MarketingConsent::decidingForEmails($consents->pluck('email'));
                    foreach ($consents as $consent) {
                        $row = $this->registerRow($consent, $leads, $deciding);
                        // LF-100723 — a linha que herda «Confirmado» exporta o nome
                        // que o dono do email confirmou, não o do pedido por confirmar.
                        $heir = $this->inheritedFrom($consent, $deciding);
                        fputcsv($handle, CsvValue::row([
                            $row['email'],
                            $heir ? $heir->name : $row['name'],
                            $row['channel'],
                            $row['source_label'],
                            $row['state_label'],
                            $consent->consented_at?->format('Y-m-d H:i:s'),
                            // LF-1648 (review 09/11): a data de outra linha só para
                            // a linha que herda o estado dela (pendente de um endereço
                            // já confirmado), nunca numa recusa ou numa retirada.
                            ($consent->confirmed_at ?? $this->inheritedFrom($consent, $deciding)?->confirmed_at)?->format('Y-m-d H:i:s'),
                            $consent->withdrawn_at?->format('Y-m-d H:i:s'),
                            $row['lead_reference'],
                            // LF-1819 — «Confirmado anteriormente, a dd/mm/aaaa», como no ecrã.
                            $row['state_hint'],
                        ]), ';');
                    }
                });
            } else {
                fputcsv($handle, CsvValue::row(['Email', 'Nome', 'Canal', 'Estado', 'Desde', 'Lead']), ';');
                foreach ($this->leadRows($user, $filters) as $row) {
                    fputcsv($handle, CsvValue::row([
                        $row['email'],
                        $row['name'],
                        $row['channel'],
                        $row['state_label'],
                        $row['state_since'] ? \Illuminate\Support\Carbon::parse($row['state_since'])->format('Y-m-d H:i:s') : null,
                        $row['lead_reference'],
                    ]), ';');
                }
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']));
    }

    private function authorizeTab(?User $user): void
    {
        if (! self::allows($user)) {
            abort(403, 'Não tem permissão para ver os consentimentos de marketing.');
        }
    }

    private function filters(Request $request): array
    {
        $search = $request->get('search');
        $state = $request->get('state');

        return [
            // Texto: um array (?search[]=x) é ignorado, não um 500 no trim().
            'search' => is_string($search) ? trim($search) : '',
            // «unknown» só filtra no modo por lead (no registo há sempre linha).
            'state' => is_string($state) && (array_key_exists($state, self::STATE_LABELS) || $state === 'unknown') ? $state : '',
        ];
    }

    // --- Registo inteiro (CEO / SuperAdmin / Diretor de Marketing) ---------

    private function registerQuery(array $filters): Builder
    {
        $query = MarketingConsent::query()->latest('id');

        if ($filters['search'] !== '') {
            $term = $filters['search'];
            $query->where(function ($q) use ($term) {
                $q->where('email', 'like', "%{$term}%")
                    ->orWhere('name', 'like', "%{$term}%");
            });
        }

        // A mesma ordem de MarketingConsent::leadCentreState(): uma recusa
        // nunca conta como «Retirado».
        // LF-1648 — uma linha pendente cujo endereço já tem um consentimento
        // confirmado e em vigor lê-se «Confirmado» (registerRow), por isso o
        // filtro faz o mesmo em SQL: «Confirmado» inclui-a, «Pendente» exclui-a.
        match ($filters['state']) {
            'confirmed' => $query->activeOrInherited(),
            'pending' => $query->pendingAwaitingConfirmation(),
            'withdrawn' => $query->where('consented', true)->whereNotNull('withdrawn_at'),
            'declined' => $query->where('consented', false),
            default => null,
        };

        return $query;
    }

    /**
     * LF-1648 — a linha ativa do endereço cujo estado uma linha pendente herda
     * (o pedido novo de quem já confirmou), ou null. Uma recusa ou uma retirada
     * nunca herda nada: nem o estado, nem a data de confirmação de outra linha.
     *
     * @param  \Illuminate\Support\Collection<string, MarketingConsent>  $deciding
     */
    private function inheritedFrom(MarketingConsent $c, Collection $deciding): ?MarketingConsent
    {
        if ($c->leadCentreState() !== 'pending') {
            return null;
        }

        $decider = $deciding->get(MarketingConsent::emailKey($c->email));

        return $decider?->isActive() ? $decider : null;
    }

    /**
     * @param  \Illuminate\Support\Collection<string, MarketingConsent>  $deciding  MarketingConsent::decidingForEmails() dos emails da página
     */
    private function registerRow(MarketingConsent $c, array $leadsByEmail, Collection $deciding): array
    {
        $state = $c->leadCentreState();
        $lead = $leadsByEmail[$c->email] ?? null;
        $stateSince = $this->stateSince($c);
        $stateHint = null;

        // LF-1648 — pedido novo de um endereço que já confirmou: lê-se o estado
        // do endereço, não o da linha (que continua por confirmar, como prova do pedido).
        if ($state === 'pending' && ($decider = $this->inheritedFrom($c, $deciding))) {
            $state = 'confirmed';
            $stateSince = $decider->confirmed_at;
            $stateHint = 'Confirmado anteriormente, a ' . $decider->confirmed_at->format('d/m/Y');
        }

        return [
            'id' => 'c' . $c->id,
            'email' => $c->email,
            'name' => $c->name,
            // O consentimento é sempre para comunicações por email
            // (MarketingConsent::CONSENT_TEXT).
            'channel' => 'Email',
            'source' => $c->source,
            'source_label' => self::SOURCE_LABELS[$c->source] ?? (string) $c->source,
            'state' => $state,
            'state_label' => self::STATE_LABELS[$state],
            'state_hint' => $stateHint,
            'state_since' => $stateSince?->toIso8601String(),
            'consented_at' => $c->consented_at?->toIso8601String(),
            'confirmed_at' => $c->confirmed_at?->toIso8601String(),
            'withdrawn_at' => $c->withdrawn_at?->toIso8601String(),
            'lead_id' => $lead?->id,
            'lead_reference' => $lead?->reference(),
        ];
    }

    /** email => a lead visível mais recente com esse email (para a ligação «Ver lead»). */
    private function visibleLeadsByEmail(User $user, $emails): array
    {
        $emails = collect($emails)->filter()->unique()->values();
        if ($emails->isEmpty()) {
            return [];
        }

        return Lead::query()
            ->visibleTo($user)
            ->whereIn('email', $emails->all())
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (Lead $l) => [mb_strtolower(trim((string) $l->email)) => $l])
            ->all();
    }

    // --- Uma linha por lead (todos os outros) ------------------------------

    /**
     * As leads visíveis com email, com o estado e a data lidos só das linhas
     * ligadas a cada uma. Pesquisa só no email e no nome DA LEAD.
     */
    private function leadRows(User $user, array $filters): Collection
    {
        $query = Lead::query()
            ->visibleTo($user)
            ->with('creditSimulation')
            ->whereNotNull('email')
            ->where('email', '<>', '')
            ->latest('id');

        if ($filters['search'] !== '') {
            $term = $filters['search'];
            $query->where(function ($q) use ($term) {
                $q->where('email', 'like', "%{$term}%")
                    ->orWhere('name', 'like', "%{$term}%");
            });
        }

        $leads = $query->get();
        $linked = MarketingConsent::decidingLinkedToLeads($leads);

        return $leads
            ->map(function (Lead $lead) use ($linked) {
                $consent = $linked->get($lead->id);
                // O mesmo valor da coluna «Marketing» da lista (marketingStates()).
                $state = $lead->marketingStateLinked($linked);

                return [
                    'id' => 'l' . $lead->id,
                    'email' => $lead->email,
                    'name' => $lead->displayName(),
                    'channel' => 'Email',
                    'state' => $state,
                    'state_label' => self::STATE_LABELS[$state] ?? self::UNKNOWN_LABEL,
                    'state_since' => $consent ? $this->stateSince($consent)?->toIso8601String() : null,
                    'lead_id' => $lead->id,
                    'lead_reference' => $lead->reference(),
                ];
            })
            ->when($filters['state'], fn ($rows, $state) => $rows->where('state', $state))
            ->values();
    }

    /** A data em que a linha ficou no estado que tem hoje. */
    private function stateSince(MarketingConsent $c): ?\Illuminate\Support\Carbon
    {
        return match ($c->leadCentreState()) {
            'withdrawn' => $c->withdrawn_at,
            'confirmed' => $c->confirmed_at,
            'pending' => $c->consented_at ?? $c->created_at,
            default => $c->created_at,
        };
    }

    public static function seesWholeRegister(User $user): bool
    {
        return $user->hasAnyRole(self::REGISTER_ROLES);
    }

    /**
     * Abre o separador E exporta leads (LeadController::LEAD_ADMIN_ROLES). Com
     * os papéis de hoje é só o CEO: o CreditManager não está no público do
     * Centro de Leads, e SuperAdmin / Diretor de Marketing não exportam leads
     * (decisão de produto em aberto no LF-1402).
     */
    private function canExport(User $user): bool
    {
        return self::allows($user) && $user->hasAnyRole(LeadController::LEAD_ADMIN_ROLES);
    }
}

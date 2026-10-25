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
 *   - Os restantes: UMA LINHA POR LEAD VISÍVEL (Lead::visibleTo, logo
 *     Lead::visibleScopeIds) cujo email está no registo, com o estado agregado
 *     (o mesmo valor da coluna «Marketing» da lista) e a data em que esse
 *     estado foi fixado. Nunca as linhas, origens ou datas de outros
 *     formulários: qualquer consultor pode criar uma lead com um email
 *     qualquer, e as linhas do registo diriam que essa pessoa se candidatou à
 *     L&F (recrutamento) ou que outro consultor lhe abriu um processo.
 *     A pesquisa é só sobre o email e o nome da lead, nunca sobre o nome
 *     escrito num formulário.
 *
 * IP, user-agent e tokens nunca saem. A exportação CSV segue a regra da
 * exportação das leads (LeadController::LEAD_ADMIN_ROLES) e leva exatamente as
 * linhas do separador.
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

    private const PER_PAGE = 25;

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
        $wholeRegister = $this->seesWholeRegister($user);

        if ($wholeRegister) {
            $consents = $this->registerQuery($filters)->paginate(self::PER_PAGE)->withQueryString();
            $leads = $this->visibleLeadsByEmail($user, $consents->getCollection()->pluck('email'));
            $consents->getCollection()->transform(fn (MarketingConsent $c) => $this->registerRow($c, $leads));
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
            'states' => collect(self::STATE_LABELS)->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values(),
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
        $wholeRegister = $this->seesWholeRegister($user);

        // O termo pesquisado pode ser um email: no log fica só o tamanho.
        Log::info('LF-1402: exportação CSV de consentimentos de marketing', [
            'user_id' => $user->id,
            'search_length' => mb_strlen($filters['search']),
            'state' => $filters['state'] ?: null,
            'whole_register' => $wholeRegister,
        ]);

        $filename = 'consentimentos-marketing-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($user, $filters, $wholeRegister) {
            $handle = fopen('php://output', 'w');
            // BOM: o Excel em PT abre o ficheiro em UTF-8 e não parte os acentos.
            fwrite($handle, "\xEF\xBB\xBF");

            if ($wholeRegister) {
                fputcsv($handle, CsvValue::row(['Email', 'Nome', 'Canal', 'Origem', 'Estado', 'Consentido em', 'Confirmado em', 'Retirado em', 'Lead']), ';');
                $this->registerQuery($filters)->chunk(500, function ($consents) use ($handle, $user) {
                    $leads = $this->visibleLeadsByEmail($user, $consents->pluck('email'));
                    foreach ($consents as $consent) {
                        $row = $this->registerRow($consent, $leads);
                        fputcsv($handle, CsvValue::row([
                            $row['email'],
                            $row['name'],
                            $row['channel'],
                            $row['source_label'],
                            $row['state_label'],
                            $consent->consented_at?->format('Y-m-d H:i:s'),
                            $consent->confirmed_at?->format('Y-m-d H:i:s'),
                            $consent->withdrawn_at?->format('Y-m-d H:i:s'),
                            $row['lead_reference'],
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
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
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
            'state' => is_string($state) && array_key_exists($state, self::STATE_LABELS) ? $state : '',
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
        match ($filters['state']) {
            'confirmed' => $query->active(),
            'pending' => $query->where('consented', true)->whereNull('confirmed_at')->whereNull('withdrawn_at'),
            'withdrawn' => $query->where('consented', true)->whereNotNull('withdrawn_at'),
            'declined' => $query->where('consented', false),
            default => null,
        };

        return $query;
    }

    private function registerRow(MarketingConsent $c, array $leadsByEmail): array
    {
        $state = $c->leadCentreState();
        $lead = $leadsByEmail[$c->email] ?? null;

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
            'state_since' => $this->stateSince($c)?->toIso8601String(),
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
     * As leads visíveis com linha no registo, com o estado agregado e a data
     * em que ficou assim. Pesquisa só no email e no nome DA LEAD.
     */
    private function leadRows(User $user, array $filters): Collection
    {
        $query = Lead::query()
            ->visibleTo($user)
            ->with('creditSimulation')
            ->whereNotNull('email')
            ->where('email', '<>', '')
            ->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(email))'), MarketingConsent::query()->select('email'))
            ->latest('id');

        if ($filters['search'] !== '') {
            $term = $filters['search'];
            $query->where(function ($q) use ($term) {
                $q->where('email', 'like', "%{$term}%")
                    ->orWhere('name', 'like', "%{$term}%");
            });
        }

        $leads = $query->get();
        $latest = MarketingConsent::latestForEmails($leads->pluck('email'));

        return $leads
            ->map(function (Lead $lead) use ($latest) {
                $consent = $latest->get(mb_strtolower(trim((string) $lead->email)));
                // Sempre há linha (o whereIn acima); o estado é o da coluna da lista.
                $state = $lead->marketingStateUsing($latest);

                return [
                    'id' => 'l' . $lead->id,
                    'email' => $lead->email,
                    'name' => $lead->displayName(),
                    'channel' => 'Email',
                    'state' => $state,
                    'state_label' => self::STATE_LABELS[$state] ?? Lead::marketingStateLabel($state),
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

    private function seesWholeRegister(User $user): bool
    {
        return $user->hasAnyRole(self::REGISTER_ROLES);
    }

    private function canExport(User $user): bool
    {
        return $user->hasAnyRole(LeadController::LEAD_ADMIN_ROLES);
    }
}

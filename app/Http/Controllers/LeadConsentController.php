<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\MarketingConsent;
use App\Models\User;
use App\Support\CsvValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * LF-1402 — separador «Consentimentos» do Centro de Leads: o registo de
 * consentimentos de marketing (marketing_consents) lido a partir das leads.
 *
 * QUEM VÊ O QUÊ
 * -------------
 * O separador não abre o registo a ninguém que ainda não o visse:
 *   - toda a gente vê os consentimentos dos emails das leads que já vê na
 *     lista — o escopo é o de Lead::visibleTo() (Lead::visibleScopeIds), o
 *     mesmo da listagem, nunca uma cópia dele;
 *   - só quem já tem a página de administração dos consentimentos
 *     (Admin\MarketingConsentController: CEO / SuperAdmin / Diretor de
 *     Marketing) vê também os de quem ainda não é lead (candidaturas de
 *     recrutamento, simulações sem lead, processos de crédito).
 * Um papel de toda a empresa (Lead::COMPANY_WIDE_ROLES) vê todas as leads, mas
 * não por isso os nomes e emails de candidatos de recrutamento: isso seria
 * PII que hoje não vê em lado nenhum.
 *
 * O ecrã mostra o que a lista de leads já mostra (nome, email) mais o
 * estado e as datas do consentimento; IP, user-agent e tokens ficam de fora.
 *
 * A exportação CSV segue a regra da exportação das leads
 * (LeadController::LEAD_ADMIN_ROLES) e leva exatamente as linhas do separador.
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
     * há sempre linha). Texto próprio porque aqui se lê uma linha do registo,
     * não uma lead: «Não» como estado de um consentimento não se percebe.
     */
    private const STATE_LABELS = [
        'confirmed' => 'Confirmado',
        'pending' => 'Pendente de confirmação',
        'withdrawn' => 'Retirado',
        'declined' => 'Recusado',
    ];

    public function index(Request $request): Response
    {
        $user = Auth::user();
        $filters = $this->filters($request);

        $consents = $this->query($user, $filters)->paginate(25)->withQueryString();
        $leadIds = $this->visibleLeadIdsByEmail($user, $consents->getCollection()->pluck('email'));

        $wholeRegister = $this->seesWholeRegister($user);
        $consents->getCollection()->transform(fn (MarketingConsent $c) => $this->transform($c, $leadIds, $wholeRegister));

        return Inertia::render('Leads/Consents', [
            'consents' => $consents,
            'filters' => $filters,
            'states' => collect(self::STATE_LABELS)->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values(),
            'can' => [
                'export' => $this->canExport($user),
                'seeAllConsents' => $this->seesWholeRegister($user),
            ],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $user = Auth::user();
        if (! $this->canExport($user)) {
            abort(403, 'Não tem permissão para exportar consentimentos.');
        }

        $filters = $this->filters($request);
        $query = $this->query($user, $filters);

        Log::info('LF-1402: exportação CSV de consentimentos de marketing', [
            'user_id' => $user->id,
            'search' => $filters['search'] !== '' ? $filters['search'] : null,
            'state' => $filters['state'] ?: null,
        ]);

        $columns = ['Email', 'Nome', 'Canal', 'Origem', 'Estado', 'Consentido em', 'Confirmado em', 'Retirado em', 'Lead'];
        $filename = 'consentimentos-marketing-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($query, $columns, $user) {
            $handle = fopen('php://output', 'w');
            // BOM: o Excel em PT abre o ficheiro em UTF-8 e não parte os acentos.
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, CsvValue::row($columns), ';');

            $wholeRegister = $this->seesWholeRegister($user);
            $query->chunk(500, function ($consents) use ($handle, $user, $wholeRegister) {
                $leadIds = $this->visibleLeadIdsByEmail($user, $consents->pluck('email'));
                foreach ($consents as $consent) {
                    $row = $this->transform($consent, $leadIds, $wholeRegister);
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

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filters(Request $request): array
    {
        $search = $request->get('search');
        $state = $request->get('state');

        return [
            // Texto: um array (?search[]=x) é ignorado, não um 500 no trim().
            'search' => is_string($search) ? trim($search) : '',
            'state' => array_key_exists((string) (is_string($state) ? $state : ''), self::STATE_LABELS) ? $state : '',
        ];
    }

    /** Os consentimentos que este utilizador pode ver, com a pesquisa e o estado aplicados. */
    private function query(User $user, array $filters): Builder
    {
        $query = MarketingConsent::query()->latest('id');

        if (! $this->seesWholeRegister($user)) {
            $query->whereIn('email', $this->visibleLeadEmails($user));
        }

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

    /** Subconsulta: os emails (em minúsculas) das leads que o utilizador vê na lista. */
    private function visibleLeadEmails(User $user)
    {
        return Lead::query()
            ->visibleTo($user)
            ->whereNotNull('email')
            ->where('email', '<>', '')
            ->selectRaw('LOWER(TRIM(email))');
    }

    /** email => a lead visível mais recente com esse email (ligação «Ver lead» e o nome a mostrar). */
    private function visibleLeadIdsByEmail(User $user, $emails): array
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

    private function transform(MarketingConsent $c, array $leadsByEmail, bool $wholeRegister): array
    {
        $state = $c->leadCentreState();
        $lead = $leadsByEmail[$c->email] ?? null;

        return [
            'id' => $c->id,
            'email' => $c->email,
            // Quem não tem o registo inteiro vê o nome da lead, como na lista,
            // e não o nome escrito noutro formulário (ex.: uma candidatura de
            // recrutamento com o mesmo email).
            'name' => $wholeRegister ? $c->name : $lead?->displayName(),
            // O consentimento é sempre para comunicações por email
            // (MarketingConsent::CONSENT_TEXT); a coluna diz isso em vez de
            // deixar quem lê adivinhar.
            'channel' => 'Email',
            'source' => $c->source,
            'source_label' => self::SOURCE_LABELS[$c->source] ?? (string) $c->source,
            'state' => $state,
            'state_label' => self::STATE_LABELS[$state],
            'consented_at' => $c->consented_at?->toIso8601String(),
            'confirmed_at' => $c->confirmed_at?->toIso8601String(),
            'withdrawn_at' => $c->withdrawn_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String(),
            'lead_id' => $lead?->id,
            'lead_reference' => $lead?->reference(),
        ];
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

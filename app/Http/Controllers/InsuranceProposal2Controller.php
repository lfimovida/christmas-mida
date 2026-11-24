<?php

namespace App\Http\Controllers;

use App\Http\Requests\PersonRequest;
use App\Models\Gender;
use App\Models\InsuranceType;
use App\Models\Simulation;
use App\Models\User;
use App\Support\EmissionCitizenCard;
use App\Support\Features;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * LF-1694 — proposta de seguro 2.0 (Figma «Seguros · Emitir proposta», 5 passos),
 * atrás de INSURANCE_PROPOSAL_2_ENABLED. Com a flag desligada todas as rotas
 * daqui são 404 e nada muda para ninguém.
 *
 * Regra do desenho: estas páginas escrevem AS MESMAS chaves da sessão
 * `proposal.steps`, com as mesmas formas, que o assistente clássico
 * (ProposalEmissionController / InsuranceProposalEmissionController). A
 * submissão (`proposal.insurance-submit`), os rascunhos, o CC primeiro e a
 * ligação à lead continuam os de hoje, sem tocar.
 *
 * PR-1: entrada (S0), passo 1 «Tipo de seguro» e passo 2 «Tomador». Os passos
 * 3-5 chegam nos PRs seguintes; até lá o passo 2 segue para a 1.ª pessoa
 * segura do assistente clássico.
 */
class InsuranceProposal2Controller extends Controller
{
    public const COORDINATOR_ROLES = ['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'];

    public const SIMULATION_UNUSABLE = 'Não foi possível usar esta simulação. Preenche os dados do produto.';

    private const SECTOR = 'proposal.business-sector';
    private const TYPE = 'proposal.insurance-type';
    private const QUESTION = 'proposal.policyholder-question';
    private const HOLDER = 'proposal.policyholder';

    /** Simulation::simulation_type → InsuranceType::slug (o mesmo mapa da conversão de leads). */
    private const SIMULATION_TYPE_SLUGS = [
        'health' => 'health-hospitalization',
        'vh' => 'home-life',
        'personal-accidents' => 'personal-accidents',
        'vp' => 'full-life',
    ];

    private function ensureEnabled(): void
    {
        abort_unless(Features::insuranceProposal2(), 404);
    }

    /**
     * S0 — entrada: semeia a sessão (setor Seguros, autor, e o que a
     * simulação do próprio consultor traz) e segue para o primeiro passo
     * que falta. Uma conta sem acesso a seguros recebe 404, como o
     * CanAccessInsurance.
     */
    public function start(Request $request): RedirectResponse
    {
        $this->ensureEnabled();

        $user = Auth::user();
        abort_if($user->can_access_insurance === false, 404);

        $proposal = [
            'steps' => [self::SECTOR => ['business_sector' => 1]],
            'current_route' => self::SECTOR,
            'previous_route' => null,
            'creator_id' => $user->id,
            'skipped_sector' => true,
        ];

        $redirect = redirect()->route('proposal.insurance.type');

        if ($request->filled('simulacao')) {
            $seed = $this->simulationSeed($request->query('simulacao'), $user);
            if ($seed === null) {
                $redirect->with('warning', self::SIMULATION_UNUSABLE);
            } else {
                $proposal['simulation'] = $seed['session'];
                if ($seed['type_id'] !== null) {
                    $proposal['steps'][self::TYPE] = ['insurance' => $seed['type_id']];
                    $proposal['current_route'] = self::TYPE;
                    $redirect = redirect()->route('proposal.insurance.holder');
                }
            }
        }

        session()->put('proposal', $proposal);

        return $redirect;
    }

    /**
     * Só uma simulação de equipa do próprio consultor (J23 a). Na sessão fica
     * apenas o resumo mapeado, nunca o `form_data` inteiro.
     *
     * @return array{session: array, type_id: ?int}|null
     */
    private function simulationSeed(mixed $id, User $user): ?array
    {
        if (! is_scalar($id) || ! ctype_digit((string) $id)) {
            return null;
        }

        $simulation = Simulation::query()
            ->whereKey((int) $id)
            ->where('user_id', $user->id)
            ->where('is_public', false)
            ->first();

        if ($simulation === null) {
            return null;
        }

        $slug = self::SIMULATION_TYPE_SLUGS[$simulation->simulation_type] ?? null;
        $typeId = $slug ? InsuranceType::where('slug', $slug)->value('id') : null;

        return [
            'type_id' => $typeId !== null ? (int) $typeId : null,
            'session' => [
                'id' => $simulation->id,
                'type' => $simulation->simulation_type,
                'seeded' => array_filter([
                    'capital' => $simulation->capital,
                    'deadline' => $simulation->deadline,
                    'premium_total' => $simulation->premium_total,
                    'premium_fractioned' => $simulation->premium_fractioned,
                ], fn ($value) => $value !== null && $value !== ''),
            ],
        ];
    }

    /** Passo 1 — tipo de seguro (e, para a coordenação, «Emitir em nome de»). */
    public function type(): Response
    {
        $this->ensureEnabled();

        $proposal = session()->get('proposal');
        $proposal['current_route'] = self::TYPE;
        $proposal['previous_route'] = null;
        session()->put('proposal', $proposal);

        $user = Auth::user();
        $isCoordinator = $user->hasAnyRole(self::COORDINATOR_ROLES);
        $creatorId = (int) ($proposal['creator_id'] ?? $user->id);

        return Inertia::render('Proposal/Insurances2/Type', [
            'insurances' => InsuranceType::all(['id', 'name', 'slug']),
            'stepData' => $proposal['steps'][self::TYPE] ?? null,
            'simulation' => $this->simulationSummary($proposal),
            'issuers' => $isCoordinator
                ? User::role(['Consultant', 'TeamDirector', 'JuniorDistrictDirector', ...self::COORDINATOR_ROLES])
                    ->where('id', '!=', $user->id)
                    ->orderBy('name')
                    ->get(['id', 'name'])
                : null,
            'selectedCreatorId' => $creatorId !== (int) $user->id ? $creatorId : null,
        ]);
    }

    public function typePost(Request $request): RedirectResponse
    {
        $this->ensureEnabled();

        $user = Auth::user();
        $isCoordinator = $user->hasAnyRole(self::COORDINATOR_ROLES);

        $validated = $request->validate([
            'insurance' => 'required|integer|exists:insurance_types,id',
            'creator_id' => $isCoordinator ? 'nullable|integer|exists:users,id' : 'prohibited',
        ], [
            'insurance.required' => 'Escolhe um tipo de seguro.',
            'creator_id.prohibited' => 'Não tens permissão para emitir uma proposta em nome de outra pessoa.',
        ]);

        $proposal = session()->get('proposal');

        if (array_key_exists('creator_id', $validated)) {
            $creatorId = (int) ($validated['creator_id'] ?: $user->id);
            ProposalEmissionController::assertCanIssueAs($creatorId);
            $proposal['creator_id'] = $creatorId;
        }

        // Como insuranceTypePost: o tipo pode ter mudado, os passos seguintes saem.
        $proposal['current_route'] = self::TYPE;
        $proposal['steps'] = array_intersect_key($proposal['steps'] ?? [], array_flip([self::SECTOR]));
        $proposal['steps'][self::TYPE] = ['insurance' => (int) $validated['insurance']];

        session()->put('proposal', $proposal);

        return redirect()->route('proposal.insurance.holder');
    }

    /** Passo 2 — «O tomador é a pessoa segura?» e, quando não é, o formulário do tomador na mesma página. */
    public function holder(): Response
    {
        $this->ensureEnabled();

        $proposal = session()->get('proposal');
        // O CC primeiro e PersonRequest::after() leem o passo em `current_route`.
        $proposal['current_route'] = self::HOLDER;
        $proposal['previous_route'] = self::TYPE;
        session()->put('proposal', $proposal);

        $leadPrefill = is_array($proposal['lead_prefill'] ?? null) && $proposal['lead_prefill'] !== [] ? $proposal['lead_prefill'] : null;

        return Inertia::render('Proposal/Insurances2/Holder', [
            'question' => $proposal['steps'][self::QUESTION] ?? null,
            'stepData' => $proposal['steps'][self::HOLDER] ?? $leadPrefill,
            'ccFirst' => EmissionCitizenCard::props(self::HOLDER, $proposal),
            // LF-1773 — as the classic «Dados do tomador»: the WhatsApp question (PersonRequest requires it on this post).
            'asksContactConsent' => \App\Models\ClientContactConsent::insuranceEnabled(),
            'genders' => Gender::all(),
            'insuranceTypeId' => (int) $proposal['steps'][self::TYPE]['insurance'],
            'insuranceTypeName' => InsuranceType::whereKey($proposal['steps'][self::TYPE]['insurance'])->value('name'),
            'simulation' => $this->simulationSummary($proposal),
        ]);
    }

    public function holderPost(Request $request): RedirectResponse
    {
        $this->ensureEnabled();

        $request->validate(['is_first_insured' => 'required|boolean'], [
            'is_first_insured.required' => 'Escolhe uma das opções.',
        ]);
        $isFirstInsured = $request->boolean('is_first_insured');

        // O formulário do tomador valida-se com as regras de hoje
        // (PersonRequest, ramo do tomador), só quando há tomador.
        $holder = $isFirstInsured ? null : app(PersonRequest::class)->validated();

        $proposal = session()->get('proposal');
        $proposal['current_route'] = self::HOLDER;
        unset($proposal['steps'][self::QUESTION], $proposal['steps'][self::HOLDER]);
        // Mesma forma que policyholderQuestionPost() grava.
        $proposal['steps'][self::QUESTION] = ['is_first_insured' => $isFirstInsured];
        if ($holder !== null) {
            $proposal['steps'][self::HOLDER] = $holder;
            $proposal = EmissionCitizenCard::bindToStep($proposal, self::HOLDER);
        } else {
            $proposal = EmissionCitizenCard::discard($proposal, self::HOLDER);
        }
        session()->put('proposal', $proposal);

        // PR-2 traz o passo 3 «Pessoa segura» do 2.0; até lá, o clássico.
        return redirect()->route('proposal.first-insured-person');
    }

    /** O que o resumo lateral mostra da simulação (nada de dados pessoais). */
    private function simulationSummary(?array $proposal): ?array
    {
        $simulation = $proposal['simulation'] ?? null;
        if (! is_array($simulation)) {
            return null;
        }

        return [
            'type' => $simulation['type'] ?? null,
            'capital' => $simulation['seeded']['capital'] ?? null,
            'premium_total' => $simulation['seeded']['premium_total'] ?? null,
        ];
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-100707 — each step of the insurance emission wizard reads the answers of
 * the steps before it straight from the `proposal` session
 * (InsuranceProposalEmissionController: `$proposal['steps'][<earlier step>][…]`).
 * A session that exists but lacks one of them (a link or bookmark to a later
 * step, a funding session that opens an insurance URL, a step left open in
 * another tab after «Tipo de seguro» changed) gave «Undefined array key» →
 * HTTP 500.
 *
 * EnsureProposalSessionExists already covers «no session at all». This one
 * covers «session, but not this far»: it sends the user to the first step that
 * is missing, with a pt-PT warning, and nothing already filled in is lost.
 * POSTs go through the same check, so an answer is not written into a session
 * that does not reach that step. (They still write under `current_route`, as
 * before: a stale tab on another step can still misfile; out of scope here.)
 *
 * A session of another sector (a funding proposal that opens an insurance
 * link) goes to the sector chooser with its own message: entering the
 * insurance wizard would wipe its answers at «Tipo de seguro».
 *
 * Carregar CC and Submeter are left out on purpose: they read every step
 * with `?? []`, already have their own «no session» handling (the success
 * popup after a submit lives there) and never gave a 500 in the DEV log.
 */
class EnsureInsuranceStepPrerequisites
{
    public const MESSAGE = 'A proposta foi retomada no último passo guardado.';

    public const MESSAGE_OTHER_SECTOR = 'A proposta em curso não é de seguros. Escolha o setor para continuar.';

    public const RESUME_FUNDING_AT_SECTOR_CHOOSER = 'resume_funding_at_sector_chooser';

    private const INSURANCE_SECTOR = 1;

    private const SECTOR = 'proposal.business-sector';
    private const TYPE = 'proposal.insurance-type';
    private const QUESTION = 'proposal.policyholder-question';
    private const HOLDER = 'proposal.policyholder';
    private const PEOPLE = [
        'proposal.first-insured-person',
        'proposal.second-insured-person',
        'proposal.third-insured-person',
        'proposal.fourth-insured-person',
    ];

    private const PRODUCT_STEP_1 = [
        'proposal.health-hospitalization-insurance-step-1',
        'proposal.home-life-insurance-step-1',
        'proposal.personal-accidents-insurance-step-1',
        'proposal.full-life-insurance-step-1',
    ];

    /**
     * LF-1694 — the 2.0 wizard (INSURANCE_PROPOSAL_2_ENABLED) writes the same
     * session keys on its own pages. A 2.0 page whose earlier key is missing
     * goes to the 2.0 page that owns that key; keys whose 2.0 page is not
     * built yet keep the classic page. The classic pages are unchanged.
     */
    private const V2_PAGE_FOR = [
        self::SECTOR => 'proposal.insurance.start',
        self::TYPE => 'proposal.insurance.type',
        self::QUESTION => 'proposal.insurance.holder',
        self::HOLDER => 'proposal.insurance.holder',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = (string) $request->route()?->getName();

        // LF-1694 — flag off: the 2.0 pages are 404 (controller), never a redirect.
        if (str_starts_with($route, 'proposal.insurance.') && ! \App\Support\Features::insuranceProposal2()) {
            return $next($request);
        }

        $proposal = $request->session()->get('proposal');

        if (! is_array($proposal)) {
            // EnsureProposalSessionExists runs first and handles this.
            return $next($request);
        }

        $steps = is_array($proposal['steps'] ?? null) ? $proposal['steps'] : [];

        $sector = $steps[self::SECTOR]['business_sector'] ?? null;
        if ($sector !== null && (int) $sector !== self::INSURANCE_SECTOR) {
            return redirect()->route(self::SECTOR)->with([
                'warning' => self::MESSAGE_OTHER_SECTOR,
                self::RESUME_FUNDING_AT_SECTOR_CHOOSER => (int) $sector === 2,
            ]);
        }

        $missing = $this->firstMissingStep($route, $steps);
        if ($missing === null) {
            return $next($request);
        }

        if (str_starts_with($route, 'proposal.insurance.')) {
            $missing = self::V2_PAGE_FOR[$missing] ?? $missing;
        }

        return redirect()->route($missing)->with('warning', self::MESSAGE);
    }

    /** The GET route of the first earlier step this route needs and the session lacks, or null. */
    public function firstMissingStep(string $route, array $steps): ?string
    {
        foreach ($this->prerequisites($this->stepFor($route), $steps) as $required) {
            if (! isset($steps[$required]) || ! is_array($steps[$required])) {
                return $required;
            }
            if ($required === self::QUESTION
                && blank($steps[$required]['is_first_insured'] ?? null)) {
                return $required;
            }
            // Health step 2 reads the plan chosen in step 1 (a draft can hold
            // an unsubmitted step-1 form without it).
            if ($required === 'proposal.health-hospitalization-insurance-step-1'
                && empty($steps[$required]['coverages_plan'])) {
                return $required;
            }
        }

        return null;
    }

    /** A POST is checked as its page: «…-post» → «…». */
    private function stepFor(string $route): string
    {
        return str_ends_with($route, '-post') ? substr($route, 0, -strlen('-post')) : $route;
    }

    /** The earlier steps a step reads, in wizard order (the first missing one is where the user goes). */
    private function prerequisites(string $step, array $steps): array
    {
        $holderChain = [self::SECTOR, self::TYPE, self::QUESTION];
        // Same truthiness as the controller (firstInsuredPerson / policyholderQuestionPost).
        $policyholderIsFirstInsured = isset($steps[self::QUESTION]) && is_array($steps[self::QUESTION])
            && ! empty($steps[self::QUESTION]['is_first_insured']);
        if (isset($steps[self::QUESTION]) && ! $policyholderIsFirstInsured) {
            $holderChain[] = self::HOLDER;
        }

        if ($step === self::TYPE || $step === 'proposal.insurance.type') {
            return [self::SECTOR];
        }
        // LF-1694 — 2.0 step 2 (question + holder on one page) reads the type.
        if ($step === 'proposal.insurance.holder') {
            return [self::SECTOR, self::TYPE];
        }
        if ($step === self::QUESTION) {
            return [self::SECTOR, self::TYPE];
        }
        if ($step === self::HOLDER) {
            return [self::SECTOR, self::TYPE, self::QUESTION];
        }

        $personIndex = array_search($step, self::PEOPLE, true);
        if ($personIndex !== false) {
            return array_merge($holderChain, array_slice(self::PEOPLE, 0, $personIndex));
        }

        $withFirstPerson = array_merge($holderChain, [self::PEOPLE[0]]);

        if (in_array($step, self::PRODUCT_STEP_1, true)) {
            return $withFirstPerson;
        }
        if ($step === 'proposal.health-hospitalization-insurance-step-2') {
            return array_merge($withFirstPerson, ['proposal.health-hospitalization-insurance-step-1']);
        }

        // Any other route of the group (Carregar CC, Submeter, …): no check.
        return [];
    }
}

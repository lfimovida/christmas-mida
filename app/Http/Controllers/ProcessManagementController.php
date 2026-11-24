<?php

namespace App\Http\Controllers;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\Funding;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\FundingSimulationMap;
use App\Models\FineExtraction;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\Role;
use App\Models\User;
use App\Console\Commands\SendCreditProcessReminders;
use App\Services\DocumentStorageService;
use App\Services\EmailNotificationService;
use App\Services\FundingDocumentRequestService;
use App\Services\MockModeService;
use App\Services\PdfCompressionService;
use App\Services\ProcessAssignmentService;
use App\Support\ExecutionTime;
use App\Support\BankEligibility;
use App\Support\BankNameMatcher;
use App\Support\ProcessManagementAccess;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProcessManagementController extends Controller
{
    use Concerns\ExtractsCitizenCard;

    /** LF-101113 — the wizard's wording (FundingProposalEmissionController::secondHolderPost). */
    public const SAME_HOLDER_EMAIL_MESSAGE = 'O email do 2º titular deve ser diferente do 1º titular.';

    /**
     * Stages that mark a credit process as terminated. Active views (priority,
     * issuer, dashboard counts) exclude these — completed processes are reached
     * via the dedicated "Concluídos" cards / showCompleted route.
     *
     * "Recusado RGPD" is stamped by `CheckExpiredRgpdConsents` (see PR #51) when
     * the 7-day RGPD window lapses unsigned. Listing it here ahead of that PR
     * is a no-op until proposals start being stamped with that stage.
     */
    private const COMPLETED_STAGES = \App\Models\Proposal::COMPLETED_STAGES;

    /**
     * Roles whose credit scope is the whole company, in getFilteredProposalsQuery().
     *
     * Named because two places ask the same question: the scope itself, and
     * whether a network-wide narrowing can possibly be honoured in full
     * (networkNarrowingOutrunsScope). It also decides a sentence on screen —
     * see the chip in activeListFilters().
     *
     * ── ADDING NationalCoordinator HERE IS NOT A ONE-LINE CHANGE ──
     *
     * That is LF-100236 / branch `task15`, and on that branch the very same
     * commit that puts the role in this branch ALSO adds a `return false` for
     * it to canViewProposalDocuments(), which is what keeps the client's
     * documentation out of a coordinator's reach. Without that second half, a
     * coordinator flagged `is_interno` picks up, through the generic rule, the
     * COMPLETE dossier of ANY process in the company — identity documents,
     * payslips, bank statements. The read and the guard that makes it safe are
     * one change; shipping the read alone is shipping the leak.
     *
     * So: widening this list means bringing canViewProposalDocuments() with it,
     * and re-checking the chip and the LF-100236 pin in
     * CreditDrilldownScopeTest, which both read this constant through
     * networkNarrowingOutrunsScope().
     */
    private const SEES_EVERY_PROCESS_ROLES = ProcessManagementAccess::SEES_EVERY_PROCESS_ROLES;


    /**
     * Stages whose value is owned exclusively by the system (set by the RGPD
     * accept flow and the docs upload flow respectively). Manual transitions
     * into these stages bypass the side-effects (email, token, document rows)
     * and corrupt the audit trail, so we block them at both the kanban and
     * the detail page entry points.
     */
    private const AUTO_MANAGED_STAGES = [
        'Documentos requisitados'  => 'Este estado é definido automaticamente quando todos os titulares aceitam o RGPD. Para o atingir, garante que o pedido RGPD foi enviado e aceite por todos os titulares.',
        'Documentos em validação'  => 'Este estado é definido automaticamente quando o cliente termina a submissão dos documentos. Move-se quando o gestor de crédito aprova ou rejeita.',
        'Documentos Aprovados'     => 'Este estado é definido automaticamente quando o gestor de crédito aprova a documentação submetida pelo cliente.',
        // LF-100479: só o BankChoiceController a escreve, quando o cliente confirma
        // o banco na página pública. À mão ficava «Banco Selecionado» com
        // selected_bank_name a null — uma escolha do cliente simulada.
        'Banco Selecionado'        => 'Este estado é definido automaticamente quando o cliente confirma o banco escolhido na página que lhe enviaste.',
    ];

    private function rejectIfAutoManagedTarget(Proposal $proposal, string $newStage): void
    {
        // Re-saving the same stage is a no-op and should never block.
        if ($proposal->stage === $newStage) {
            return;
        }
        // Legacy processes (never entered the online RGPD/docs flow) have no
        // automation to bypass — staff manage these stages manually, so the
        // lock doesn't apply to them.
        if (!$proposal->isManagedByOnlineDocsFlow()) {
            return;
        }
        // LF-100479: «Banco Selecionado» só se recusa enquanto não há escolha real
        // do cliente (selected_bank_name nulo). Com o banco gravado — a escolha
        // chegou com o processo ainda em Documentos Aprovados, ou o CEO corrige
        // «Crédito Aprovado» — a gestão de crédito pode pôr a etapa à mão.
        if ($newStage === 'Banco Selecionado' && !empty($proposal->selected_bank_name)) {
            return;
        }
        // LF-1494: jumping to «Simulação banco» before the documentation was
        // approved skips the documents phase. Only a financing type whose
        // documents are paused (no list from the bank yet) may do it; the RGPD
        // of every holder is still required (ensureRgpdConsentAllowsStage).
        if ($newStage === 'Simulação banco'
            && in_array($proposal->stage, ['Novo', 'RGPD enviado', 'RGPD Submetido', 'Documentos requisitados', 'Documentos em validação'], true)) {
            $proposal->loadProposalDetails();
            if (!\App\Support\FundingDocumentsMode::paused($proposal->proposalDetails?->financing_type)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'stage' => 'A «Simulação banco» só chega depois de a documentação do cliente ser aprovada.',
                ]);
            }
        }
        if (array_key_exists($newStage, self::AUTO_MANAGED_STAGES)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'stage' => self::AUTO_MANAGED_STAGES[$newStage],
            ]);
        }
    }

    /**
     * Block escrituration of a proposal that hasn't reached the
     * documentation-submitted milestone. Going to "Escriturado" before that
     * would skip the docs flow entirely (no audit, no actual documents on
     * file). The check is stage-based so it works for both new-flow proposals
     * (which transition through "Documentos em validação" and "Documentos
     * Aprovados" automatically) and legacy proposals (which typically rest at
     * later stages by the time the gestor tries to escriturate them).
     */
    private const STAGES_BEFORE_DOCS_SUBMITTED = [
        'Novo',
        'RGPD enviado',
        'RGPD Submetido',
        'Documentos requisitados',
    ];

    private function rejectIfEscrituradoWithoutDocs(Proposal $proposal, string $newStage): void
    {
        if ($newStage !== 'Escriturado') {
            return;
        }
        if ($proposal->stage === 'Escriturado') {
            return; // no-op
        }
        if (in_array($proposal->stage, self::STAGES_BEFORE_DOCS_SUBMITTED, true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'stage' => 'Não é possível escriturar enquanto o cliente não submeter a documentação. '
                    . 'Avança o processo até "Documentos Aprovados" e tenta novamente.',
            ]);
        }
    }

    /**
     * Does the current user actually get to OPEN this credit process?
     *
     * LF-100244. The Imobiliário module renders an "Aceder aqui" link into the
     * credit analysis, and a link that 404s is the F3 defect family («Ver» with
     * no destination). Role access is not enough: a Consultant may open
     * /processos and still 404 on a process that is not his, because the
     * per-process gate is the visibility query.
     *
     * So the question is answered HERE, with the same query the detail page
     * uses, instead of being re-derived on the other side — one source, no
     * second list to drift.
     *
     * **The role test has to be the one checkAccess() makes** — both ask
     * ProcessManagementAccess (LF-100338), which reads `getRoleNames()->first()`,
     * not `hasAnyRole()`. Users in this code
     * base hold more than one role by design (see canEditProposal), so a
     * MarketingDirector + CEO passes `hasAnyRole` and is still turned away by
     * checkAccess: the link rendered and then 404ed. Asking a different question
     * from the door is how the «Ver» with no destination comes back.
     */
    public static function userSeesProposal(?int $proposalId): bool
    {
        $user = Auth::user();

        if (! $proposalId || ! $user) {
            return false;
        }

        if (! ProcessManagementAccess::allows($user)) {
            return false;
        }

        return (new self)->getFilteredProposalsQuery()->whereKey($proposalId)->exists();
    }

    /**
     * Check if user has access to processos management
     */
    private function checkAccess(): void
    {
        // LF-100338 — a lista vive em ProcessManagementAccess, que também
        // decide se o cartão «Processos de Crédito» é desenhado.
        if (! ProcessManagementAccess::allows(Auth::user())) {
            abort(404);
        }
    }

    /**
     * Get proposals query filtered by user role and team visibility
     */
    private function getFilteredProposalsQuery()
    {
        return ProcessManagementAccess::proposalsQuery(Auth::user());
    }

    /**
     * Check if user can edit a specific proposal
     */
    /**
     * How a staff member's role reads on the page (pt-PT) — used by the process
     * notes and by the "Carregado por X (cargo)" provenance badge on documents.
     */
    public static function roleDisplayLabel($user): string
    {
        $role = $user?->getRoleNames()->first();

        return match ($role) {
            'CEO' => 'CEO',
            'CreditManager' => 'Super Gestora de Crédito',
            'CreditTeamManager' => 'Gestora de Crédito',
            'Consultant' => 'Consultor',
            default => $role ?: 'Utilizador',
        };
    }

    /**
     * LF-1459 — quem pode «Enviar email ao cliente» a partir do processo: quem
     * o abre (o mesmo âmbito do detalhe) e pode pôr nele uma nota — escrever
     * ao cliente já era isso (a nota ao Cliente por email sai pelo mesmo
     * remetente). Anexar documentos do processo é outra pergunta, com a regra
     * dos documentos (ProcessClientEmailService::attachableDocuments).
     */
    public function canWriteToClient(Proposal $proposal): bool
    {
        return ProcessManagementAccess::allows(Auth::user())
            && $this->getFilteredProposalsQuery()->whereKey($proposal->id)->exists()
            && $this->canEditProposal($proposal, 'add_note');
    }

    /**
     * LF-1469 (ronda 4) — quem pode escrever aos BANCOS deste processo a partir
     * do «Enviar email»: exatamente quem pode «enviar aos bancos» hoje
     * (sendDocumentsToBanks): Gestora de Crédito / Super Gestora / CEO pelo
     * mesmo cargo, a Gestora só nos processos dela (assertBankManagerProcessScope).
     */
    public function canEmailBanks(Proposal $proposal): bool
    {
        if (MockModeService::isMockModeEnabled()) {
            return false;
        }
        $userRole = Auth::user()?->getRoleNames()->first();
        if (! in_array($userRole, ['CreditTeamManager', 'CreditManager', 'CEO'], true)) {
            return false;
        }
        try {
            $this->assertBankManagerProcessScope($proposal);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            return false;
        }

        return true;
    }

    /**
     * LF-1469 (ronda 4) — os bancos DESTE processo a quem o «Enviar email» pode
     * escrever: os que já receberam o processo (documents_sent_to_bank), os que
     * têm contacto próprio no processo (proposal_bank_managers, #526) e os que
     * já responderam — com o email resolvido como na grelha de envio aos bancos
     * (bankContactsResolvedFor: o do processo por cima do cadastro, e só os
     * bancos que o produto permite). Sem email válido, não entra.
     *
     * @return array<int, array{id: int, bank_name: string, email: string, gestor_nome: ?string}>
     */
    public function processBankRecipients(Proposal $proposal): array
    {
        // LF-100133: pelo nome ATUAL do banco — um banco renomeado no cadastro
        // continua a ser o banco a quem este processo já escreveu.
        $identity = \App\Support\BankIdentity::forProposal($proposal->id);
        $names = \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')->get()
            // LF-1570: base collection — an empty Eloquent one would merge() the
            // plain bank names below through getKey() and throw.
            ->toBase()
            ->map(fn ($l) => $identity->currentName($l->recipient_name, $l->bank_contact_id))
            ->merge(\App\Models\ProposalBankManager::where('proposal_id', $proposal->id)->pluck('bank_name'))
            ->merge(\App\Models\ProposalBankResponse::where('proposal_id', $proposal->id)->pluck('bank_name')
                ->map(fn ($n) => $identity->currentName($n)))
            ->filter()->map(fn ($n) => mb_strtolower(trim((string) $n)))->unique()->flip();

        if ($names->isEmpty()) {
            return [];
        }

        return $this->bankContactsResolvedFor($proposal)
            ->filter(fn ($bc) => $names->has(mb_strtolower(trim((string) $bc->bank_name)))
                && filter_var((string) $bc->email, FILTER_VALIDATE_EMAIL) !== false)
            ->map(fn ($bc) => [
                'id'          => (int) $bc->id,
                'bank_name'   => (string) $bc->bank_name,
                'email'       => mb_strtolower(trim((string) $bc->email)),
                'gestor_nome' => $bc->gestor_nome ?: null,
            ])->values()->all();
    }

    private function canEditProposal($proposal, $action = null): bool
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // "Recusado RGPD" is a terminal automatic state driven by the consent
        // record. Locking down edits keeps the funnel coherent with the audit
        // trail. Notes stay editable so the consultant can record follow-up
        // (e.g. "client wants to retry in 6 months").
        if ($proposal && $proposal->rgpdRefusedWriteRefusal() && $action !== 'add_note') {
            return false;
        }

        // Simulation map + FINE auto-analysis (Mapa de Simulações / "Analisar
        // FINE"): CreditManager and CEO globally; the Gestor(a) de Crédito
        // (CreditTeamManager) only on processes within her scope — the SAME
        // per-process assignment check used for her other edits (see the
        // CreditTeamManager branch below and canViewProposalDocuments). Never
        // globally and never on another team's process.
        //
        // hasAnyRole()/hasRole(), not $user_role: a user may hold more than one
        // role, and getRoleNames()->first() collapses that to whichever one the
        // relation happens to return first — measured to be CreditTeamManager in
        // every combination. Keying off it meant that GRANTING the GC role to a
        // CEO *removed* his access to the map, because he stopped being read as
        // a CEO. Same reasoning, and same CreditManager/CEO exemption, as
        // assertBankManagerProcessScope — the two guards must agree about the
        // same user.
        if ($action === 'simulation_map') {
            if ($user->hasAnyRole(['CreditManager', 'CEO'])) {
                return true;
            }
            if ($user->hasRole('CreditTeamManager')) {
                return $proposal && $this->proposalAssignedToGc($proposal, $user);
            }
            return false;
        }

        // Only CreditManager and CEO can edit everything
        if (in_array($user_role, ['CreditManager', 'CEO'])) {
            return true;
        }

        // Gestor(a) de Crédito manages her assigned processes end-to-end —
        // uploading/removing client documents included (mirrors the view and
        // validation branches in canViewProposalDocuments/canManageDocsValidation).
        // Scoped strictly to processes assigned to her (or her own); outside
        // that she falls through to the generic rules below.
        if (in_array($action, ['upload_document', 'delete_document'])
            && $user_role === 'CreditTeamManager'
            && $proposal
            && $this->proposalAssignedToGc($proposal, $user)) {
            return true;
        }

        // LF-253: o Consultor pode SUBMETER documentos no seu próprio processo,
        // mesmo sendo rede comercial — submeter é o que o
        // cartão exige, ao contrário de ver (canViewProposalDocuments continua a
        // recusá-lo) ou apagar. Fica ANTES do bloqueio geral aos externos para
        // que a submissão do consultor não caia nele. Só upload, só o próprio
        // processo (criador ou atribuído).
        if ($action === 'upload_document'
            && $user_role === 'Consultant'
            && $proposal
            && ($proposal->creator_id === $user->id || $proposal->assigned_id === $user->id)) {
            return true;
        }

        // LF-100446: carregar e apagar documentos do cliente é da equipa de
        // crédito — CreditManager/CEO e a GC atribuída (acima) — e, só
        // carregar, do Consultor no seu. Ninguém mais, com ou sem a caixa
        // is_interno («Interno (pagamento de salário)»), que deixou de decidir.
        if (in_array($action, ['upload_document', 'delete_document'], true)) {
            return false;
        }

        // Consultant and AdministrativeCoordinator can only view their own processos (no edit)
        if (in_array($user_role, ['Consultant', 'AdministrativeCoordinator'])) {
            // AdministrativeCoordinator has no edit permissions
            if ($user_role === 'AdministrativeCoordinator') {
                return false;
            }

            // Consultant can only edit their own processos (with restrictions)
            if ($proposal->creator_id !== $user->id && $proposal->assigned_id !== $user->id) {
                return false;
            }

            // Consultants have limited edit permissions
            $restrictedActions = ['stage', 'priority', 'pending_side'];
            if (in_array($action, $restrictedActions)) {
                return false;
            }

            return true;
        }

        // Gestor(a) de Crédito (assignment model): edit rights over processes
        // assigned to her + her own — never over a supervisor-chain subtree.
        if ($user_role === 'CreditTeamManager') {
            return $this->proposalAssignedToGc($proposal, $user);
        }

        // Team roles can edit their own + team's processos
        $teamMemberIds = \App\Support\RegionalCoordinators::teamMembers($user)->pluck('id')->toArray();
        $teamMemberIds[] = $user->id;

        if (!in_array($proposal->creator_id, $teamMemberIds) && !in_array($proposal->assigned_id, $teamMemberIds)) {
            return false;
        }

        // Team roles have some restrictions
        if (in_array($user_role, ['TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'])) {
            // Can't mark as final states (only CreditManager/CEO can)
            if ($action === 'stage') {
                // This will be checked in the update method itself
            }
            return true;
        }

        return false;
    }

    /**
     * Block stage advancement while any titular is without a signed, live RGPD
     * consent. Stages that withdraw the proposal (Cancelado/Descontinuado) and
     * the consent-related stages themselves are exempt.
     *
     * What counts as pending — and why proposals predating the consent flow
     * pass straight through — lives in Proposal::pendingRgpdHolderNames(),
     * which the public documents page shares so the two cannot disagree.
     */
    private function ensureRgpdConsentAllowsStage($proposal, string $newStage): void
    {
        $consentBypassStages = ['Novo', 'RGPD enviado', 'Cancelado', 'Descontinuado'];
        if (in_array($newStage, $consentBypassStages, true)) {
            return;
        }

        $pendingNames = $proposal->pendingRgpdHolderNames();

        if ($pendingNames !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'stage' => 'Não é possível avançar com esta proposta enquanto o RGPD não for aceite por todos os titulares. Em falta: '
                    . implode(', ', $pendingNames) . '.',
            ]);
        }
    }

    /**
     * Triggered when the user manually sets stage to "RGPD enviado". Handles
     * legacy proposals (no consent yet) and consent resends. The frontend
     * sends `confirm_resend_rgpd=true` when the user has already confirmed
     * the resend prompt — without it we fail with a clear message so the
     * confirmation dialog can be shown.
     *
     * - No consent → create + send.
     * - Pending (sent, unsigned, not rejected) without confirm flag → 422.
     * - Pending with confirm flag → bump sent_at and resend email.
     * - Signed BY EVERY TITULAR → 422 (no need to resend).
     * - Rejected → 422 (terminal; new proposal required).
     *
     * LF-100147: the request goes to EVERY titular, not just the 1st. Creating
     * a single consent here while Proposal::pendingRgpdHolderNames() requires
     * one per titular would leave every two-titular process moved by hand
     * permanently stuck at «RGPD enviado», so the two changes are one fix.
     * The per-holder work is delegated to ProposalRgpdConsent::dispatchForHolder(),
     * the same routine the creation flow and the "adicionar 2.º titular" flow
     * use — it reuses a live consent, replaces a superseded one, leaves a
     * decided one alone, and nulls sent_at when the email does not leave.
     */
    private function handleRgpdResendOnStageChange(Proposal $proposal, Request $request): void
    {
        $latestConsent = \App\Models\ProposalRgpdConsent::where('proposal_id', $proposal->id)
            ->latest('id')
            ->first();

        // "Already accepted" is a property of the PROCESS, not of the newest
        // row. Keyed on the newest row, a process whose 1.º titular had signed
        // rejected this send — which is precisely the send that would have
        // created the missing 2.º titular's consent (LF-100147).
        if ($latestConsent && $proposal->pendingRgpdHolderNames() === []) {
            $signedAt = \App\Models\ProposalRgpdConsent::where('proposal_id', $proposal->id)
                ->whereNotNull('signed_at')
                ->latest('signed_at')
                ->value('signed_at');

            throw \Illuminate\Validation\ValidationException::withMessages([
                'stage' => 'O cliente já aceitou o RGPD em '
                    . ($signedAt ? $signedAt->format('d/m/Y H:i') : 'data desconhecida')
                    . '. Não é necessário reenviar.',
            ]);
        }

        // A refusal is also a property of the TITULARES, not of the newest
        // row (LF-100156): with titular B refused and titular A signing after,
        // the newest row was A's, this guard stayed quiet and the send died
        // further down on the generic "não foi possível enviar". Each titular
        // is judged by his own newest row, so the refusal that blocks is named.
        $refusals = \App\Models\ProposalRgpdConsent::where('proposal_id', $proposal->id)
            ->orderByDesc('id')
            ->get()
            ->unique('account_holder_id')
            ->filter(fn ($consent) => $consent->rejected_at !== null)
            ->values();
        // With two refusals, the original titular's is the one that blocks for
        // good («nova proposta»); removing the late-added one would not clear
        // it, so naming that one first would send the GC the wrong way.
        $refused = $refusals->first(fn ($consent) => !$consent->isLateAddition()) ?? $refusals->first();

        if ($refused) {
            // A withdrawn consent is anonymised (client_name «Removido»): «pelo
            // titular Removido» reads as a name, so it says «por um titular».
            $who = match (true) {
                !$refused->client_name => '',
                $refused->client_name === \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER => ' por um titular',
                default => ' pelo titular ' . $refused->client_name,
            };

            throw \Illuminate\Validation\ValidationException::withMessages([
                'stage' => 'O RGPD foi recusado/expirado' . $who . ' em '
                    . $refused->rejected_at->format('d/m/Y H:i')
                    . ($refused->isLateAddition()
                        ? '. Remova esse titular do processo antes de reenviar.'
                        : '. Crie uma nova proposta para reiniciar o processo.'),
            ]);
        }

        if ($latestConsent && $latestConsent->sent_at && !$request->boolean('confirm_resend_rgpd')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'stage' => 'O pedido de RGPD já foi enviado em '
                    . $latestConsent->sent_at->format('d/m/Y H:i')
                    . '. Confirme se pretende reenviar ao cliente.',
                'requires_rgpd_resend_confirmation' => '1',
            ]);
        }

        $proposal->loadProposalDetails();
        $holders = $proposal->proposalDetails?->accountHolders ?? collect();
        $firstHolder = $holders->firstWhere('first_holder', true) ?? $holders->first();

        if (!$firstHolder || !filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'stage' => 'Não foi possível enviar o pedido de RGPD: o titular não tem um email válido.',
            ]);
        }

        // Um pedido por titular. Um titular com email inválido (ou cujo envio
        // falha) fica com sent_at a null e aparece na ficha do processo como
        // "Enviar novo pedido" — mesma convenção do resto do fluxo; não trava
        // o envio aos restantes.
        $anyEmailSent = false;

        foreach ($holders as $holder) {
            try {
                $consent = \App\Models\ProposalRgpdConsent::dispatchForHolder(
                    $proposal,
                    $holder,
                    Auth::id() ?? $proposal->creator_id
                );

                // Um consentimento já assinado/recusado é devolvido intacto e
                // sem email — o sent_at antigo não conta como envio desta vez.
                if ($consent->sent_at !== null
                    && $consent->signed_at === null
                    && $consent->rejected_at === null) {
                    $anyEmailSent = true;
                }
            } catch (\Throwable $e) {
                Log::warning('Manual RGPD resend failed for holder', [
                    'proposal_id' => $proposal->id,
                    'holder_id'   => $holder->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        // The moment a consent exists the process is inside the online flow,
        // so the pre-flow exemption must not survive: leaving it set would
        // short-circuit documentsBlockedByPendingRgpd() forever — the public
        // docs page would never enforce this (or any later) consent, signed,
        // pending or withdrawn. The per-holder loop above creates the rows,
        // so this fires even when every email failed (sent_at stays null).
        if ($proposal->rgpd_consent_flow_exempt
            && $proposal->proposalRgpdConsents()->exists()) {
            $proposal->forceFill(['rgpd_consent_flow_exempt' => false])->save();
        }

        if (!$anyEmailSent) {
            Log::warning('Manual RGPD resend failed', [
                'proposal_id' => $proposal->id,
            ]);
            throw \Illuminate\Validation\ValidationException::withMessages([
                'stage' => 'Não foi possível enviar o pedido de RGPD ao cliente. Verifique a configuração de email ou tente novamente.',
            ]);
        }
    }

    /**
     * Resend (or first-send) the RGPD consent request for ONE specific holder.
     * Driven by the per-holder "Reenviar pedido" button on the proposal detail.
     *
     * Unlike the legacy kanban path, this:
     *   - Targets a specific holder by id (not "the first holder").
     *   - Does NOT require a confirm flag (it's already an explicit click).
     *   - If the previous consent is superseded (email was edited), creates a
     *     fresh one with the holder's current email; the superseded row stays
     *     for audit.
     */
    public function resendRgpdForHolder(Request $request, $proposalId, $holderId)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canEditProposal($proposal, 'edit_holder')) {
            abort(403, 'Não tens permissão para esta acção nesta proposta.');
        }

        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails?->accountHolders()->where('id', $holderId)->first();

        if (!$holder) {
            return back()->withErrors(['rgpd_resend' => 'Titular não encontrado.']);
        }
        // A bad email only blocks the action when WhatsApp cannot carry it
        // either. dispatchForHolder deliberately sends the WhatsApp BEFORE it
        // looks at the address, so refusing up here threw away the one channel
        // still open — and the titular whose email is wrong is exactly the one
        // for whom WhatsApp is worth having.
        $rgpdDelivery = \App\Services\WhatsAppService::deliveryPreviewFor('rgpd_consent_request', $holder, $proposal);
        $emailUsable = (bool) filter_var($holder->email, FILTER_VALIDATE_EMAIL);
        if (! $emailUsable && ! $rgpdDelivery['whatsapp']) {
            return back()->withErrors(['rgpd_resend' => 'O titular não tem um email válido e o WhatsApp não está disponível para ele. Edita os dados e tenta novamente.']);
        }

        // Look at the active (non-superseded) consent for this holder.
        $activeConsent = \App\Models\ProposalRgpdConsent::where('proposal_id', $proposal->id)
            ->where('account_holder_id', $holder->id)
            ->whereNull('superseded_at')
            ->latest('id')
            ->first();

        if ($activeConsent && $activeConsent->signed_at) {
            return back()->withErrors(['rgpd_resend' => 'Este titular já aceitou o RGPD.']);
        }
        if ($activeConsent && $activeConsent->rejected_at) {
            return back()->withErrors(['rgpd_resend' => $activeConsent->isLateAddition()
                ? 'Este titular recusou o RGPD. Remove-o do processo — não é possível reenviar o pedido a quem já recusou.'
                : 'Este titular recusou o RGPD. Crie uma nova proposta.']);
        }

        // Refreshes the active consent (or creates a fresh one when the previous
        // was superseded by an email edit) and puts the request in the holder's
        // inbox. sent_at stays null when the send failed.
        // $rgpdWhatsApp comes back as the ledger row when the WhatsApp half was
        // actually attempted, so the confirmation can name the channels the
        // client was really written to instead of the vague "reenviado ao
        // cliente" that left the gestor guessing whether one message went out or
        // two. Reported AFTER the fact on purpose: the line under the button is
        // a prediction and a send can still be refused by Meta.
        $rgpdWhatsApp = null;
        $consent = \App\Models\ProposalRgpdConsent::dispatchForHolder(
            $proposal,
            $holder,
            Auth::id() ?? $proposal->creator_id,
            $rgpdWhatsApp
        );

        // Three outcomes, not two. The middle one — email failed, WhatsApp
        // delivered — used to be reported as an outright failure, which had the
        // gestor pressing the button again and sending the client a SECOND
        // WhatsApp for a request he had already received.
        if ($consent->sent_at === null) {
            if ($rgpdWhatsApp?->status === 'sent') {
                if ($proposal->stage === 'Novo') {
                    $proposal->stage = 'RGPD enviado';
                    $proposal->save();
                }

                return back()->with('warning', 'O email para ' . $holder->name . ' não saiu, mas o pedido de RGPD chegou-lhe por WhatsApp.'
                    . ' Corrige o email antes de reenviar — se reenviares agora, ele recebe um segundo WhatsApp.');
            }

            // LF-1133: o motivo real (relay / endereço) quando o houver.
            $why = \App\Models\ProposalEmailLog::failureWarning(
                \App\Models\ProposalEmailLog::takeRecordedFailures($proposal->id)
            );

            return back()->withErrors(['rgpd_resend' => $why ?: 'Falha ao enviar o email. Verifica a configuração.']);
        }

        // If the proposal was still in "Novo", advance to RGPD enviado now that
        // at least one consent email has gone out.
        if ($proposal->stage === 'Novo') {
            $proposal->stage = 'RGPD enviado';
            $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal) {
            $proposal->save();
        });
        }

        // 'sent' and not merely "a row came back": sendToHolder returns the
        // ledger row on any ATTEMPT, so a template Meta rejected comes back as a
        // row with status 'failed'. Claiming WhatsApp on that would be the page
        // telling the gestor a client was written to when he was not.
        return back()->with('success', 'Pedido de RGPD reenviado a ' . $holder->name
            . ($rgpdWhatsApp?->status === 'sent' ? ' por email e WhatsApp.' : ' por email.'));
    }

    /**
     * Resend the docs-request email for a proposal that is already at (or past)
     * "Documentos requisitados". Used by the "Reenviar pedido de docs" button on
     * the proposal detail when the previous send failed.
     */
    public function resendDocsRequest(Request $request, $proposalId)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canEditProposal($proposal, 'edit_holder')) {
            abort(403, 'Não tens permissão para esta acção nesta proposta.');
        }

        // LF-1494: said plainly, instead of the generic «verifica o email» that
        // a refused dispatch() would otherwise surface.
        $proposal->loadProposalDetails();
        if (\App\Support\FundingDocumentsMode::paused($proposal->proposalDetails?->financing_type)) {
            return back()->withErrors(['docs_resend' => 'O pedido de documentos do «' . \App\Support\FinancingType::label($proposal->proposalDetails?->financing_type) . '» está em pausa (Administração → Documentos Exigidos): nada é pedido ao cliente até a lista ser publicada.']);
        }

        // LF-100475 — reparação: documentos ligados à lista de OUTRO tipo (o
        // tipo mudou sem o reenvio, antes do LF-100475). Aí a submissão é de
        // uma lista que já não é a do processo, por isso «Reenviar e devolver»
        // é permitido mesmo com docs_submitted_at: re-liga, reabre e reenvia.
        $mismatchedType = \App\Services\FundingDocumentRequestService::mismatchedSlotType($proposal);
        $validated = $request->validate(['return_to_docs_requested' => 'nullable|boolean']);
        $returnToDocsRequested = (bool) ($validated['return_to_docs_requested'] ?? false);
        $repairSlots = $mismatchedType !== null && $returnToDocsRequested;

        // Devolver muda a etapa: exige o mesmo direito que mudar a etapa à mão
        // (o Consultor tem 'stage' restrito e não a pode mexer por aqui).
        if ($returnToDocsRequested && !$this->canEditProposal($proposal, 'stage')) {
            abort(403, 'Não tens permissão para alterar a etapa deste processo.');
        }

        // LF-100493: devolver a etapa a partir da fase do banco desfaz a aprovação
        // do crédito: só a gestão de crédito, antes de qualquer escrita. Reenviar
        // sem devolver continua a ser de quem já podia.
        if ($returnToDocsRequested && !$repairSlots && ($refusal = $this->bankPhaseCreditRefusal($proposal, self::RESEND_RETURN_BANK_STAGE_REFUSAL))) {
            return back()->withErrors(['docs_resend' => $refusal]);
        }

        if ($proposal->docs_submitted_at && !$repairSlots) {
            return back()->withErrors(['docs_resend' => $mismatchedType !== null
                ? 'Os documentos submetidos estão ligados à lista de «' . $mismatchedType . '», que já não é o tipo do processo. Usa «Reenviar e devolver» para os ligar à lista atual e pedir o que falta.'
                : 'A documentação já foi submetida pelo cliente. Se faltam documentos, usa «Lembrar cliente» (envia só o que falta e o link do cliente volta a aceitar esses documentos).']);
        }

        // Never (re)send a documents request unless RGPD is currently accepted by
        // all holders. Guards against re-sending on a proposal whose consent was
        // withdrawn/rejected after the docs request had already gone out.
        if (!$proposal->rgpdFullyAccepted()) {
            return back()->withErrors(['docs_resend' => 'O RGPD não está aceite por todos os titulares — não é possível enviar o pedido de documentos.']);
        }

        // LF-100450: um reenvio não muda a etapa. Só devolve o processo a
        // «Documentos requisitados» (e reinicia a janela do cliente) quando a
        // gestora o pede de forma explícita e o processo está para lá dessa etapa.
        // ($returnToDocsRequested vem validado acima.)

        // A reparação reabre e devolve a etapa: na fase do banco desfaz a aprovação
        // do crédito, como a mudança de tipo — só a gestão de crédito (LF-100475).
        if ($repairSlots && ($refusal = $this->bankPhaseCreditRefusal($proposal))) {
            return back()->withErrors(['docs_resend' => $refusal]);
        }

        // Um processo encerrado não volta a receber o pedido de documentos.
        if (in_array($proposal->stage, Proposal::CLOSED_STAGES, true)) {
            return back()->withErrors(['docs_resend' => 'O processo está encerrado — não é possível reenviar o pedido de documentos.']);
        }

        // LF-1460 (revisão A, ronda 3): para lá da fase documental a página por
        // token tem a análise fechada — um «Reenviar apenas» mandava ao cliente
        // um link que lhe diz que a fase terminou. Só «Reenviar e devolver».
        if (!$returnToDocsRequested && $proposal->analysisDocsClosedByStage()) {
            return back()->withErrors(['docs_resend' => Proposal::ANALYSIS_CLOSED_RESEND_REFUSAL]);
        }

        // LF-100475 — a reparação, numa só escrita: re-liga os documentos à
        // lista do tipo atual (os exclusivos do outro tipo ficam como anexos
        // sem slot — nada se apaga aqui), reabre como a invalidação (sem
        // submissão nem aprovação) e regista-o. dispatch() devolve a etapa.
        if ($mismatchedType !== null) {
            $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $mismatchedType) {
                $reopened = (bool) ($proposal->docs_submitted_at || $proposal->docs_approved_at);
                \App\Services\FundingDocumentRequestService::relinkSlotDocumentsToCurrentType($proposal, deleteExclusive: false);
                if ($reopened) {
                    $proposal->docs_submitted_at = null;
                    $proposal->docs_approved_at = null;
                    $proposal->save();
                }
                ProposalStatusHistory::create([
                    'proposal_id'        => $proposal->id,
                    'proposal_status_id' => $proposal->proposal_status_id,
                    'user_id'            => Auth::id(),
                    'description'        => 'Documentos ligados de novo à lista de «' . ($proposal->proposalDetails?->financing_type ?: '—')
                        . '» (estavam na de «' . $mismatchedType . '», de uma mudança de tipo sem reenvio)'
                        . ($reopened ? '; documentação reaberta e pedido reenviado ao cliente.' : '; pedido reenviado ao cliente.'),
                ]);
            });
        }

        $docsWhatsApp = null;
        // A first send (the type was published after the signatures) is said as such.
        $firstSend = empty($proposal->docs_request_token);
        $ok = \App\Services\FundingDocumentRequestService::dispatch(
            $proposal,
            $docsWhatsApp,
            $returnToDocsRequested,
            Auth::user()
        );

        // dispatch() returns the EMAIL result, and the WhatsApp half is sent
        // outside that guard — so "email failed" never meant "the client got
        // nothing". Reporting it as a flat failure was how a client ended up
        // with two identical WhatsApp messages: the gestor saw an error and
        // clicked again.
        if (!$ok) {
            if ($docsWhatsApp?->status === 'sent') {
                return back()->with('warning', 'O email do pedido de documentos não saiu, mas o cliente recebeu-o por WhatsApp.'
                    . ' Corrige o email antes de reenviar — se reenviares agora, ele recebe um segundo WhatsApp.');
            }

            // LF-1133: quando a falha foi do lado do cliente (endereço
            // inválido, relay a recusar), diz-se qual — já está no histórico.
            $why = \App\Models\ProposalEmailLog::failureWarning(
                \App\Models\ProposalEmailLog::takeRecordedFailures($proposal->id)
            );

            return back()->withErrors(['docs_resend' => $why
                ?: 'Não foi possível enviar o pedido de documentos. Verifica a configuração de email.']);
        }

        // See resendRgpdForHolder: only a row that actually reached Meta counts.
        return back()->with('success', ($firstSend ? 'Pedido de documentos enviado ao cliente' : 'Pedido de documentos reenviado ao cliente')
            . ($docsWhatsApp?->status === 'sent' ? ' por email e WhatsApp.' : ' por email.'));
    }

    /**
     * LF-100475: mudar o tipo com documentação submetida (ou aprovada) reabre-a
     * e devolve o processo a «Documentos requisitados» — é mudar a etapa. Quem
     * não tem o direito de etapa (o Consultor dono tem 'funding_details' mas não
     * 'stage') não pode mudar o tipo nesse caso: recusa-se a mudança em si, antes
     * de gravar, em vez de a deixar a meio (tipo novo, documentos no tipo antigo).
     * Só quando a etapa de facto se moveria.
     */
    public const TYPE_CHANGE_STAGE_LOCKED_REFUSAL = 'Só a gestão de crédito pode mudar o tipo depois da documentação submetida: '
        . 'mudar o tipo reabre a documentação e devolve o processo a «Documentos requisitados».';

    /**
     * LF-100475 (André, 06/10): a partir de uma etapa do banco (as de
     * rejectBankStageForNonCreditRole, #524) reabrir por mudança de tipo desfaz a
     * aprovação da equipa de crédito — só CreditManager, CEO e a Gestora de
     * Crédito atribuída o podem, mesmo com o direito de etapa (Coordenador,
     * Diretor de Equipa).
     */
    public const TYPE_CHANGE_BANK_STAGE_REFUSAL = 'Só a gestão de crédito pode mudar o tipo depois do envio aos bancos';

    /**
     * LF-100475: the bank-phase stages for THIS guard — BANK_STAGES (#524) plus
     * «Banco Selecionado». #524 leaves it out because it is auto-managed (nobody
     * sets it by hand), but here it sits between «Simulação de Bancos Enviada» and
     * «Crédito Aprovado»: reopening from it also undoes the credit approval.
     */
    private const BANK_PHASE_STAGES = [
        'Simulação banco',
        'Simulação de Bancos Enviada',
        'Banco Selecionado',
        'Crédito Aprovado',
        'Escrituras Agendada',
    ];

    /** LF-100493: o mesmo para «Reenviar e devolver» (sem mudança de tipo) a partir da fase do banco. */
    public const RESEND_RETURN_BANK_STAGE_REFUSAL = 'Só a gestão de crédito pode devolver a etapa depois do envio aos bancos';

    /** Refusal when the process is in the bank phase and the user is not credit management (null = fine). */
    private function bankPhaseCreditRefusal(Proposal $proposal, string $message = self::TYPE_CHANGE_BANK_STAGE_REFUSAL): ?string
    {
        return in_array($proposal->stage, self::BANK_PHASE_STAGES, true) && !$this->canManageDocsValidation($proposal)
            ? $message
            : null;
    }

    private function typeChangeLockedByStage(Proposal $proposal): bool
    {
        return $this->typeChangeLockedReason($proposal) !== null;
    }

    private function typeChangeLockedReason(Proposal $proposal): ?string
    {
        if (!($proposal->docs_submitted_at || $proposal->docs_approved_at)
            || !Proposal::stageIsPastDocsRequested($proposal->stage)) {
            return null;
        }
        if ($reason = $this->bankPhaseCreditRefusal($proposal)) {
            return $reason;
        }
        return $this->canEditProposal($proposal, 'stage') ? null : self::TYPE_CHANGE_STAGE_LOCKED_REFUSAL;
    }

    /**
     * Resend the docs-request email after the financing_type changed, so the
     * client gets the document list matching the corrected type. Triggered from
     * the proposal detail when staff edit the type and confirm the resend.
     *
     * If the client had already submitted (or the docs were already approved),
     * the upload is reopened — mirroring the reject() flow — so the client can
     * complete the updated list.
     */
    public function resendDocsForTypeChange(Request $request, $proposalId)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'old_financing_type' => 'nullable|string|max:255',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canEditProposal($proposal, 'funding_details')) {
            abort(403, 'Não tens permissão para esta acção nesta proposta.');
        }

        if (in_array($proposal->stage, Proposal::CLOSED_STAGES, true)) {
            return back()->withErrors(['docs_resend' => 'O processo está encerrado — não é possível reenviar o pedido de documentos.']);
        }

        // Defensive: nothing to resend if the docs request never went out. In
        // that case the correct list is sent automatically once RGPD is accepted.
        if (empty($proposal->docs_request_token)) {
            return back();
        }

        // Critical: never resend / re-advance to "Documentos requisitados" if RGPD
        // is not currently accepted by all holders. The token can linger from an
        // earlier acceptance (e.g. consent later withdrawn → stage "Recusado RGPD"),
        // and resending would both resurrect the process and email a non-consented
        // client. If RGPD is re-accepted later, dispatch() runs then with the
        // already-corrected type.
        if (!$proposal->rgpdFullyAccepted()) {
            return back()->withErrors(['docs_resend' => 'O RGPD não está aceite por todos os titulares — o tipo foi guardado, mas o pedido de documentos não foi reenviado.']);
        }

        $proposal->loadProposalDetails();
        $newType = $proposal->proposalDetails?->financing_type;

        // Reopen the upload if the client had already submitted / it was approved.
        // Reopening is the one case where the process goes back to "Documentos
        // requisitados" (as reject() does): the documents have to be sent again.
        $reopened = (bool) ($proposal->docs_submitted_at || $proposal->docs_approved_at);

        // LF-100475: the type change itself is refused in updateFundingDetails
        // for a user without the stage right, so the UI never gets here. This
        // is the guard for a direct POST: refuse before writing anything.
        if ($this->typeChangeLockedByStage($proposal)) {
            return back()->withErrors(['docs_resend' => $this->typeChangeLockedReason($proposal)]);
        }

        $oldTypeLabel = ($validated['old_financing_type'] ?? null) ?: '—';
        $closedWithoutReopen = !$reopened && $proposal->analysisDocsClosedByStage();

        // LF-100475: reopen, re-link and the history line are one write — a
        // failure half-way leaves none of them (the old code saved the reopen
        // first and could stop with the documents still on the old type's
        // slots). Files of deleted rows go only after the commit.
        $pathsToDelete = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $reopened, $validated, $newType, $oldTypeLabel, $closedWithoutReopen) {
            if ($reopened) {
                $proposal->docs_submitted_at = null;
                $proposal->docs_approved_at = null;
                $proposal->save();
            }

            // The type changed. LF-298: a document the client already submitted
            // that is ALSO required by the new type is kept and RE-LINKED to the
            // new type's slot; only documents exclusive to the old type go.
            $paths = ($validated['old_financing_type'] ?? null) !== $newType
                ? \App\Services\FundingDocumentRequestService::relinkSlotDocumentsToCurrentType($proposal, deleteExclusive: true)
                : [];

            ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => Auth::id(),
                'description'        => 'Tipo de financiamento alterado de «' . $oldTypeLabel . '» para «' . ($newType ?: '—') . '»; '
                    . ($closedWithoutReopen
                        ? 'pedido de documentos não reenviado (a fase de documentos já terminou).'
                        : 'pedido de documentos reenviado ao cliente com a lista atualizada.'),
            ]);

            return $paths;
        });
        foreach ($pathsToDelete as $path) {
            DocumentStorageService::deleteFile($path);
        }

        // LF-1460 (revisão A, ronda 3): para lá da fase documental, sem nada
        // para reabrir, o link levaria o cliente a uma secção fechada. O tipo
        // e a limpeza da lista ficam; o pedido só sai com «Reenviar e devolver».
        if ($closedWithoutReopen) {
            return back()->with('warning', 'Tipo de financiamento guardado. O processo já passou da fase de documentos, por isso o pedido não foi reenviado: '
                . 'para pedir a nova lista, usa «Reenviar pedido» e devolve o processo a Documentos requisitados.');
        }

        $ok = \App\Services\FundingDocumentRequestService::dispatch(
            $proposal,
            returnToDocsRequested: $reopened,
            by: Auth::user(),
            restartWindow: true
        );

        if (!$ok) {
            return back()->withErrors(['docs_resend' => 'Não foi possível reenviar o pedido de documentos. Verifica a configuração de email.']);
        }

        return back()->with('success', 'Pedido de documentos reenviado ao cliente com a lista atualizada.');
    }

    /**
     * Whether the current user has the role gate to act on docs validation
     * (approve / reject). Kept separate from canEditProposal because these
     * actions have a stricter audience than the rest of the detail page.
     */
    private function canManageDocsValidation($proposal = null): bool
    {
        $user = Auth::user();
        if (!$user) return false;
        $role = $user->getRoleNames()->first();
        if (in_array($role, ['CreditManager', 'CEO'], true)) {
            return true;
        }
        // Gestor(a) de Crédito approves/returns documentation for the
        // processes assigned to her — the Super Gestor(a) keeps global authority.
        if ($role === 'CreditTeamManager' && $proposal) {
            return $this->proposalAssignedToGc($proposal, $user);
        }
        return false;
    }

    /**
     * Close the validation cycle and notify the client — the single moment an
     * email about the documentation goes out. Which verdict applies is decided
     * from the stored per-document state, never from the request: everything
     * validated with a rejection means the documentation goes back to the
     * client; everything validated and complete means it is approved.
     */
    public function finalizeDocsValidation(Request $request, $proposalId)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canManageDocsValidation($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode validar a documentação.');
        }

        // Escreve o `docs_last_rejection_note` (coluna expurgada) e notifica o
        // cliente. A guarda fica aqui, pré-bloqueio: a escrita do serviço é
        // seguida do email, e não se prende a linha do processo durante uma
        // conversa SMTP — o mesmo limite que o corpo do PR já assume.
        $this->assertNotRgpdWithdrawn($proposal);

        $proposal->loadProposalDetails();
        $summary = $proposal->fundingValidationSummary();

        if ($summary['ready'] === 'reject') {
            $ok = \App\Services\FundingDocumentRequestService::reject(
                $proposal,
                Auth::user(),
                $this->buildRejectionNote($summary['rejected_items']),
                $clientNotified
            );

            if (!$ok) {
                return back()->withErrors(['docs_validate' => 'Não foi possível devolver a documentação.']);
            }

            // The documentation went back either way — but doing so restarted
            // the 30-day window and re-armed the automatic cancellation, and the
            // note is the only thing telling the client what to correct. If the
            // email did not go out, say so instead of claiming otherwise.
            // LF-100476: devolver ao cliente também pára o dossier agendado.
            \App\Services\FundingDocumentRequestService::cancelPendingBankSends($proposal, Auth::user(), 'Cancelado: documentação devolvida ao cliente.', true);

            return $clientNotified
                ? back()->with('success', 'Documentação devolvida ao cliente. Cliente foi notificado.')
                : back()->with('warning', 'Documentação devolvida ao cliente, mas NÃO foi possível enviar o email — verifica o email do 1.º titular. O prazo de 30 dias recomeçou: contacta o cliente e usa "Reenviar email de devolução".');
        }

        if ($summary['ready'] === 'approve') {
            // LF-100480: o Cartão de Cidadão (frente e verso de CADA titular) é o
            // único documento de identificação obrigatório — sem ele não se
            // aprova nem se avisa o cliente de que a documentação está validada.
            if (! $proposal->ccRequirementMet()) {
                return back()->withErrors([
                    'docs_validate' => 'Falta o documento de identificação (Cartão de Cidadão: frente e verso) de pelo menos um titular — a documentação só pode ser aprovada quando estiver completo.',
                ]);
            }

            $ok = \App\Services\FundingDocumentRequestService::approve($proposal, Auth::user(), $clientNotified);

            if (!$ok) {
                return back()->withErrors(['docs_validate' => 'Não foi possível aprovar a documentação.']);
            }

            return $clientNotified
                ? back()->with('success', 'Documentação aprovada. Cliente foi notificado.')
                : back()->with('warning', 'Documentação aprovada, mas NÃO foi possível enviar o email ao cliente — verifica o email do 1.º titular.');
        }

        if (!$proposal->docs_submitted_at) {
            return back()->withErrors(['docs_validate' => 'O cliente ainda não submeteu a documentação.']);
        }
        if ($summary['pending'] > 0) {
            return back()->withErrors([
                'docs_validate' => 'Ainda há ' . $summary['pending'] . ' documento(s) por validar.',
            ]);
        }

        return back()->withErrors([
            'docs_validate' => 'Ainda faltam documentos por submeter — a documentação só pode ser aprovada quando estiver completa.',
        ]);
    }

    /**
     * LF-100442 — the team filed every required document itself, so the credit
     * manager closes the documentation phase without waiting for the client's
     * "Submeter". Every rule lives in the service (staffAdvanceState); this
     * only authorises and reports the outcome.
     */
    public function advanceStaffCompletedDocs(Request $request, $proposalId)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canManageDocsValidation($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode validar a documentação.');
        }
        $this->assertNotRgpdWithdrawn($proposal);

        $refusal = \App\Services\FundingDocumentRequestService::advanceWithoutClientSubmission(
            $proposal,
            Auth::user(),
            $clientNotified
        );
        if ($refusal !== null) {
            return back()->withErrors(['docs_validate' => $refusal]);
        }

        return $clientNotified
            ? back()->with('success', 'Documentação aprovada. Cliente foi notificado.')
            : back()->with('warning', 'Documentação aprovada, mas NÃO foi possível enviar o email ao cliente — verifica o email do 1.º titular.');
    }

    /**
     * Put the last "documentação devolvida" email back in the client's inbox.
     * Clients lose emails and that message carries the only explanation of what
     * has to be corrected; re-sending it does not touch the deadline or the
     * history. The one write: the note is rebuilt from what is rejected NOW
     * (LF-1097), under the process lock (LF-100200), and the email goes out
     * after the commit.
     */
    public function resendDocsRejection(Request $request, $proposalId)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canManageDocsValidation($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode reenviar a devolução.');
        }

        // Sem isto, reenviava-se ao titular a nota de devolução DEPOIS de ele
        // ter pedido o apagamento — e num processo já expurgado o que seguia
        // era o «Removido» que o LF-1158 lá deixa, que passa o teste do campo
        // preenchido. Pré-bloqueio, pela mesma razão do finalizeDocsValidation.
        $this->assertNotRgpdWithdrawn($proposal);

        if (!$proposal->docs_last_rejection_at || !trim((string) $proposal->docs_last_rejection_note)) {
            return back()->withErrors(['docs_validate' => 'Não há nenhuma devolução registada para reenviar.']);
        }
        if ($proposal->docs_approved_at) {
            return back()->withErrors(['docs_validate' => 'A documentação já foi aprovada.']);
        }

        // Documents can be rejected after the devolution went out — e.g. a
        // second outdated file found after a post-approval invalidation
        // (LF-1097). "Rejeitar Seleção" only records the verdict and, with no
        // submission on file, there is nothing to devolve again, so this resend
        // is the only way the client hears about them. Rebuild the note from
        // what is rejected now instead of replaying the stored one.
        $note = $this->currentRejectionNote($proposal);
        if ($note !== '' && $note !== $proposal->docs_last_rejection_note) {
            $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $note) {
                $proposal->docs_last_rejection_note = $note;
                $proposal->save();
            });
        }

        $ok = \App\Services\FundingDocumentRequestService::notifyRejection(
            $proposal,
            $proposal->docs_last_rejection_note
        );

        if ($ok) {
            return back()->with('success', 'Email de devolução reenviado ao cliente.');
        }

        // LF-1133: o motivo real (relay / endereço) quando o houver.
        $why = \App\Models\ProposalEmailLog::failureWarning(
            \App\Models\ProposalEmailLog::takeRecordedFailures($proposal->id)
        );

        return back()->withErrors(['docs_validate' => $why ?: 'Não foi possível reenviar — verifica o email do 1º titular.']);
    }

    /**
     * LF-1460 — «Pedir documentos do imóvel» / «Reenviar»: o mesmo pedido que
     * sai sozinho na escolha do banco, pela mão da gestora (o caminho quando
     * Administração o pôs manual, ou quando o email não chegou). Não muda a
     * etapa nem o ciclo dos documentos da análise.
     */
    public function sendPropertyDocsRequest(Request $request, $proposalId)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canManageDocsValidation($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode pedir os documentos do imóvel.');
        }

        if ($refusal = \App\Services\PropertyDocumentRequestService::requestRefusal($proposal)) {
            return back()->withErrors(['property_docs' => $refusal]);
        }

        $whatsapp = null;
        $wasSent = $proposal->property_docs_requested_at !== null;
        $ok = \App\Services\PropertyDocumentRequestService::dispatch($proposal, Auth::user(), $whatsapp);

        if (!$ok) {
            if ($whatsapp?->status === 'sent') {
                return back()->with('warning', 'O email do pedido dos documentos do imóvel não saiu, mas o cliente recebeu-o por WhatsApp.');
            }
            $why = \App\Models\ProposalEmailLog::failureWarning(
                \App\Models\ProposalEmailLog::takeRecordedFailures($proposal->id)
            );

            return back()->withErrors(['property_docs' => $why
                ?: 'Não foi possível enviar o pedido dos documentos do imóvel. Verifica o email do 1.º titular e as Definições de Email.']);
        }

        return back()->with('success', ($wasSent ? 'Pedido dos documentos do imóvel reenviado' : 'Pedido dos documentos do imóvel enviado')
            . ($whatsapp?->status === 'sent' ? ' por email e WhatsApp.' : ' por email.'));
    }

    /**
     * LF-1460 — «Lembrar cliente (N em falta)» dos documentos do imóvel: a
     * mecânica do LF-1461 (só o que falta, email + WhatsApp, um por dia).
     */
    public function sendPropertyDocsReminder(Request $request, $proposalId)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canManageDocsValidation($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode enviar lembretes ao cliente.');
        }

        if ($refusal = \App\Services\PropertyDocumentRequestService::remindRefusal($proposal)) {
            return back()->withErrors(['property_docs' => $refusal]);
        }

        // Uma chave por processo e por dia, partilhada com o cron do dia 30, e
        // a reivindicação atómica do LF-1461 — vivem no serviço.
        try {
            $result = \App\Services\PropertyDocumentRequestService::sendReminder($proposal, Auth::user());
        } catch (\Throwable $e) {
            Log::error('Lembrete manual dos documentos do imóvel falhou', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);

            return back()->withErrors(['property_docs' => 'Não foi possível enviar o lembrete. Tenta novamente.']);
        }

        if ($result === \App\Services\PropertyDocumentRequestService::REMINDER_ALREADY) {
            return back()->withErrors(['property_docs' => 'Já foi enviado um lembrete dos documentos do imóvel a este cliente hoje.']);
        }
        if ($result !== \App\Services\PropertyDocumentRequestService::REMINDER_SENT) {
            return back()->withErrors(['property_docs' => 'O lembrete não saiu. Verifica o email do 1.º titular e as Definições de Email.']);
        }

        return back()->with('success', 'Lembrete dos documentos do imóvel enviado ao cliente.');
    }

    /**
     * LF-1460 — «Avaliação pedida em <data>»: o estado que a gestora marca
     * dentro de «Banco Selecionado» (sem etapa nova — Q2 do cartão). Não muda
     * a etapa.
     */
    public function markPropertyValuation(Request $request, $proposalId)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canManageDocsValidation($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode marcar a avaliação.');
        }

        // Revisão B do #535: a data é a do pedido ao banco (por omissão hoje),
        // nunca no futuro — no calendário de Lisboa.
        $validated = $request->validate([
            'requested' => 'required|boolean',
            'requested_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:' . now(Proposal::DOCS_WINDOW_TIMEZONE)->toDateString()],
        ], [
            'requested_on.before_or_equal' => 'A data do pedido de avaliação não pode ser no futuro.',
        ]);
        $requestedAt = !empty($validated['requested_on'])
            ? \Illuminate\Support\Carbon::parse($validated['requested_on'] . ' 12:00', Proposal::DOCS_WINDOW_TIMEZONE)
            : null;

        if ($refusal = \App\Services\PropertyDocumentRequestService::valuationRefusal($proposal)) {
            return back()->withErrors(['property_valuation' => $refusal]);
        }

        // Relido debaixo do bloqueio: a retirada pode ter fechado o processo
        // entre a guarda acima e esta escrita.
        $this->writeUnlessRgpdWithdrawn($proposal, fn () => \App\Services\PropertyDocumentRequestService::markValuationRequested(
            $proposal, Auth::user(), (bool) $validated['requested'], $requestedAt
        ));

        return back()->with('success', $validated['requested'] ? 'Avaliação marcada como pedida.' : 'Marcação da avaliação retirada.');
    }

    /**
     * LF-1460 (revisão B do #535) — a gestora arquiva um documento do imóvel
     * que o cliente lhe mandou por outra via. Conta como recebido (a linha sai
     * de «Em falta», o cliente deixa de ser lembrado). Mesmo acesso do pedido.
     */
    public function uploadPropertyDocument(Request $request, $proposalId)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canManageDocsValidation($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode carregar documentos do imóvel.');
        }

        $validated = $request->validate([
            'required_document_id' => 'required|integer',
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:16384',
        ], [
            'file.max' => 'O ficheiro não pode exceder 16MB.',
        ]);

        $slot = FundingRequiredDocument::query()->propertySlots()->whereKey((int) $validated['required_document_id'])->first();
        if (!$slot) {
            return back()->withErrors(['property_docs' => 'Esse documento não pertence à lista do imóvel.']);
        }
        if ($refusal = \App\Services\PropertyDocumentRequestService::staffUploadRefusal($proposal)) {
            return back()->withErrors(['property_docs' => $refusal]);
        }

        $this->writeUnlessRgpdWithdrawn($proposal, fn () => \App\Services\PropertyDocumentRequestService::staffUpload(
            $request->file('file'), $proposal, $slot, Auth::user()
        ));

        return back()->with('success', "«{$slot->title}» carregado no processo.");
    }

    /**
     * Staff-triggered "documentos em falta" reminder — the same email the daily
     * cron sends, on demand. It exists because a partial submission can sit for
     * weeks: the client sent some documents, the process moved to validation and
     * he simply forgot the rest.
     *
     * Throttled to one manual reminder per process per day through the same
     * dedupe_key ledger the cron uses, so a double click never mails the client
     * twice. It deliberately does NOT touch the automatic schedule: the two
     * channels are independent.
     */
    public function sendDocsReminder(Request $request, $proposalId)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canManageDocsValidation($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode enviar lembretes ao cliente.');
        }

        if (empty($proposal->docs_request_token)) {
            return back()->withErrors(['docs_reminder' => 'Este processo ainda não tem pedido de documentos enviado.']);
        }
        // LF-100470: um processo fechado não recebe lembretes de documentos.
        if (in_array($proposal->stage, Proposal::COMPLETED_STAGES, true)) {
            return back()->withErrors(['docs_reminder' => 'O processo está fechado (' . $proposal->stage . '): não se enviam lembretes ao cliente.']);
        }
        if ($proposal->docs_approved_at) {
            return back()->withErrors(['docs_reminder' => 'A documentação já foi aprovada.']);
        }
        // Returned to the client: what he has to do is correct what was
        // rejected, and that message has its own email with the notes.
        if (!$proposal->docs_submitted_at && $proposal->docs_last_rejection_at) {
            return back()->withErrors(['docs_reminder' => 'A documentação está devolvida ao cliente — usa «Reenviar email de devolução».']);
        }
        if (!$proposal->rgpdFullyAccepted()) {
            return back()->withErrors(['docs_reminder' => 'O RGPD não está aceite por todos os titulares — não é possível contactar o cliente.']);
        }

        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        $missing = $proposal->fundingMissingDocumentSlots(true);

        if (empty($missing)) {
            return back()->withErrors(['docs_reminder' => 'Não há documentos em falta neste processo.']);
        }

        $firstHolder = $details?->accountHolders()->where('first_holder', true)->first()
            ?? $details?->accountHolders()->first();
        if (!$firstHolder || !filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
            return back()->withErrors(['docs_reminder' => 'O 1º titular não tem um email válido.']);
        }

        // Two layers on purpose. The log row is the durable ledger, but it is
        // written by the NotificationSent listener — inside the queue worker
        // when the mailer is queued, so it can lag behind a second click. The
        // cache claim is an atomic same-day lock that closes that window.
        $dedupeKey = 'docs_manual_reminder:proposal:' . $proposal->id . ':date:' . today()->format('Ymd');
        $claimKey = 'docs_manual_reminder_claim:' . $proposal->id . ':' . today()->toDateString();
        if (\App\Models\ProposalEmailLog::where('dedupe_key', $dedupeKey)->exists()
            || !\Illuminate\Support\Facades\Cache::add($claimKey, true, now()->endOfDay())) {
            return back()->withErrors(['docs_reminder' => 'Já foi enviado um lembrete a este cliente hoje.']);
        }

        $day = $proposal->docsWindowDay() ?? 0;

        // The claim is already held at this point, so anything that goes wrong
        // from here has to release it — otherwise the process stays blocked for
        // the rest of the day behind "Já foi enviado um lembrete", which is a
        // lie when nothing was sent.
        try {
            $ok = EmailNotificationService::send(
                'funding_documents_reminder',
                SendCreditProcessReminders::documentsReminderPayload(
                    $proposal,
                    $firstHolder,
                    $details,
                    $day,
                    $proposal->docs_submitted_at !== null,
                    $missing
                ) + ['is_manual' => true, '_dedupe_key' => $dedupeKey],
                $proposal,
                $firstHolder->email
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Cache::forget($claimKey);
            Log::error('Manual docs reminder failed', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
            return back()->withErrors(['docs_reminder' => 'Não foi possível enviar o lembrete. Tenta novamente.']);
        }

        if (!$ok) {
            // Nothing went out — release the claim so it can be retried today.
            \Illuminate\Support\Facades\Cache::forget($claimKey);
            // LF-1133: quando foi o CLIENTE que não foi alcançado (relay a
            // recusar, endereço inválido) diz-se o motivo — já está no
            // histórico; «verifica a configuração» só vale quando não houve
            // falha registada (tipo desligado).
            $why = \App\Models\ProposalEmailLog::failureWarning(
                \App\Models\ProposalEmailLog::takeRecordedFailures($proposal->id)
            );

            return back()->withErrors(['docs_reminder' => $why
                ?: 'Não foi possível enviar o lembrete. Verifica em Definições › Emails se o tipo «Lembrete de Documentos em Falta» está ativo.']);
        }

        // Same reminder on WhatsApp (LF-152), through the sender the cron shares,
        // so a lembrete sent by hand and one sent automatically never say
        // different things.
        SendCreditProcessReminders::sendDocumentsReminderWhatsApp($proposal, $firstHolder, $details);

        // Unlike the devolution resend, this one gets a history row: an email to
        // the client fired by a person should carry that person's name.
        try {
            ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => Auth::id(),
                'description'        => 'Lembrete de documentos em falta enviado ao cliente ('
                    . count($missing) . ' ' . (count($missing) === 1 ? 'documento' : 'documentos') . ').',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to write docs reminder history', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        return back()->with('success', 'Lembrete enviado a ' . $firstHolder->name . '.');
    }

    /**
     * The email the client receives carries a single note, so the per-document
     * rejection notes are folded into one list. A rejected document with no note
     * still has to be named — otherwise the client cannot tell what to fix.
     */
    private function buildRejectionNote(array $rejectedItems): string
    {
        // Documents sharing a justification are listed together — repeating the
        // same sentence once per document reads like a broken template.
        //
        // Grouped by holder as well, and the holder comes first on the line.
        // With two holders the same category exists twice ("Recibos de
        // vencimento" for each), so a note that only lists categories is both
        // ambiguous and wrong: array_unique used to collapse the two holders'
        // identical labels into one, and the client read it as a single set.
        // With a single holder there is nothing to disambiguate and the prefix
        // is left out.
        $groups = [];
        foreach ($rejectedItems as $item) {
            $note = trim((string) ($item['note'] ?? ''));
            if ($note === '') {
                $note = 'documento rejeitado — é necessário voltar a submeter.';
            }
            $holder = trim((string) ($item['holder'] ?? ''));
            $key = $note . "\0" . $holder;

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'note'   => $note,
                    'holder' => $holder,
                    'order'  => $item['holder_order'] ?? PHP_INT_MAX,
                    'labels' => [],
                ];
            }
            $groups[$key]['labels'][] = $item['label'];
        }

        // 1st holder first; usort is stable in PHP 8, so documents keep the
        // order the panel showed them in within each group.
        $groups = array_values($groups);
        usort($groups, fn ($a, $b) => $a['order'] <=> $b['order']);

        $lines = [];
        foreach ($groups as $group) {
            $lines[] = '• '
                . ($group['holder'] !== '' ? $group['holder'] . ' — ' : '')
                . implode(', ', array_unique($group['labels']))
                . ': ' . $group['note'];
        }

        $note = implode("\n", $lines);

        return mb_strlen($note) > 1000 ? mb_substr($note, 0, 997) . '...' : $note;
    }

    /**
     * Aprovar documentos selecionados (novo painel "Documentos Submetidos pelo
     * Cliente"). Estado POR documento — não altera o estado global do processo.
     */
    public function approveSelectedDocs(Request $request, $proposalId)
    {
        $this->checkAccess();
        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canManageDocsValidation($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode validar a documentação.');
        }
        $data = $request->validate([
            'document_ids' => 'required|array|min:1',
            'document_ids.*' => 'integer',
        ]);

        $this->writeUnlessRgpdWithdrawn($proposal, function () use ($data, $proposal) {
            Document::where('proposal_id', $proposal->id)
                ->whereIn('id', $data['document_ids'])
                ->update([
                    'review_status' => 'approved',
                    'reviewed_at' => now(),
                    'reviewed_by' => Auth::id(),
                    'review_note' => null,
                ]);
        });

        return back()->with('success', 'Documentos aprovados.');
    }

    /**
     * Rejeitar documentos selecionados (estado por documento).
     */
    public function rejectSelectedDocs(Request $request, $proposalId)
    {
        $this->checkAccess();
        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canManageDocsValidation($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode validar a documentação.');
        }
        // One justification PER document: it is what the client reads to know
        // what to fix, and two documents rejected together rarely fail for the
        // same reason. The panel may fill them all from a common note, but what
        // arrives here is always per document.
        $data = $request->validate([
            'document_ids' => 'required|array|min:1',
            'document_ids.*' => 'integer',
            'notes' => 'required|array',
            'notes.*' => 'required|string|min:5|max:1000',
        ], [
            'notes.required' => 'A justificação é obrigatória — é o que o cliente recebe para saber o que corrigir.',
            'notes.*.required' => 'Falta a justificação de um dos documentos.',
            'notes.*.min'      => 'Há uma justificação demasiado curta (mínimo 5 caracteres).',
            'notes.*.max'      => 'Uma justificação não pode exceder 1000 caracteres.',
        ]);

        $missing = array_diff($data['document_ids'], array_keys($data['notes']));
        if (!empty($missing)) {
            return back()->withErrors(['notes' => 'Todos os documentos selecionados precisam de justificação.']);
        }

        // O `review_note` é uma das colunas que a retirada expurga: escrever
        // «CC da Joana caducado» num processo erradicado repõe exatamente o
        // texto que o LF-1158 apaga. Debaixo do bloqueio da linha do processo.
        $this->writeUnlessRgpdWithdrawn($proposal, function () use ($data, $proposal) {
            foreach ($data['document_ids'] as $documentId) {
                Document::where('proposal_id', $proposal->id)
                    ->where('id', $documentId)
                    ->update([
                        'review_status' => 'rejected',
                        'reviewed_at' => now(),
                        'reviewed_by' => Auth::id(),
                        'review_note' => trim($data['notes'][$documentId]),
                    ]);
            }
        });

        return back()->with('success', 'Documentos marcados como rejeitados.');
    }

    /**
     * LF-1097 — invalidar um documento JÁ VALIDADO com a documentação aprovada
     * e o processo em etapa avançada (ex.: Simulação de Bancos Enviada).
     * Reutiliza o caminho reject() através de
     * FundingDocumentRequestService::invalidateApproved(): limpa
     * docs_approved_at (desbloqueia os uploads do cliente), reabre a janela de
     * 30 dias, devolve o processo a "Documentos requisitados" e envia o mesmo
     * email agregado de devolução (gated por funding_documents_rejected). As
     * etapas de docs são AUTO_MANAGED — este é o caminho sancionado interno.
     * Disponível até às etapas terminais, exclusive.
     *
     * A etapa descartada é guardada (docs_stage_before_invalidation): tira o
     * processo da pista do cancelamento automático — sem isso o cron
     * docs:check-expired cancelava ao dia 31 um crédito que o banco já tinha
     * aprovado — e é reposta por approve() quando a documentação corrigida
     * voltar a ser validada.
     */
    public function invalidateValidatedDoc(Request $request, $proposalId)
    {
        $this->checkAccess();
        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (!$this->canManageDocsValidation($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode invalidar documentos validados.');
        }

        $data = $request->validate([
            'document_id' => 'required|integer',
            'note'        => 'required|string|min:5|max:1000',
        ], [
            'note.required' => 'A justificação é obrigatória — é o que o cliente recebe para saber o que corrigir.',
            'note.min'      => 'A justificação é demasiado curta (mínimo 5 caracteres).',
            'note.max'      => 'A justificação não pode exceder 1000 caracteres.',
        ]);

        $note = trim($data['note']);
        $actor = Auth::user();

        // Tudo o que decide E muda estado corre sob o mesmo lock de linha: dois
        // POSTs concorrentes (duplo clique, dois separadores) liam ambos
        // docs_approved_at preenchido e mandavam DOIS emails de devolução ao
        // cliente. Com o lockForUpdate o segundo só entra depois do commit do
        // primeiro, já com docs_approved_at a null, e sai pela recusa.
        //
        // O email de devolução sai de dentro da transação (reject() envia-o).
        // Nada falível corre depois dele — o registo de histórico está em
        // try/catch —, por isso não há caminho em que o cliente receba o email
        // de um estado que acabe por reverter.
        $outcome = DB::transaction(function () use ($proposal, $data, $note, $actor) {
            // Retirada de consentimento (LF-100200): relida debaixo do bloqueio,
            // como todas as escritas de dados do cliente. Reabrir o ciclo
            // reescreveria o review_note e mandaria a nota ao titular de um
            // processo já expurgado.
            if (Proposal::whereKey($proposal->id)->lockForUpdate()->value('stage') === 'Recusado RGPD') {
                abort(403, Proposal::rgpdClosedRefusalFor((int) $proposal->id), self::REFUSAL_REASON_HEADER);
            }

            $locked = Proposal::where('business_sector_id', 2)
                ->lockForUpdate()
                ->find($proposal->id);

            if (!$locked) {
                return ['error' => 'Documento não encontrado neste processo.'];
            }
            // A devolution is already with the client (after an invalidation, or
            // a normal return) and another approved document turns out wrong: it
            // joins the correction list and the devolution email goes out again.
            // Without this path nothing on the page let the GC tell the client
            // about a second document before the next round.
            $devolutionOpen = !$locked->docs_approved_at
                && !$locked->docs_submitted_at
                && $locked->docs_last_rejection_at !== null;
            // Antes da aprovação, com uma submissão por validar, o caminho normal
            // é "Rejeitar Seleção" + finalizar.
            if (!$locked->docs_approved_at && !$devolutionOpen) {
                return ['error' => 'A documentação ainda não está aprovada — usa «Rejeitar Seleção» e «Devolver ao cliente».'];
            }
            // Num processo terminado já não há ciclo documental para reabrir.
            if (in_array($locked->stage, self::COMPLETED_STAGES, true)) {
                return ['error' => 'O processo está concluído — já não é possível invalidar documentos.'];
            }

            $document = Document::where('proposal_id', $locked->id)
                ->where('id', $data['document_id'])
                ->whereNull('purged_at')
                ->lockForUpdate()
                ->first();
            if (!$document) {
                return ['error' => 'Documento não encontrado neste processo.'];
            }
            if ($document->review_status !== 'approved') {
                return ['error' => 'Só um documento validado pode ser invalidado.'];
            }

            // A etapa que a reabertura vai descartar — é isto que o histórico
            // tem de nomear e que approve() vai repor.
            $stageBefore = $locked->stage;

            // Veredicto por documento, com autor e nota — o mesmo rasto que a
            // rejeição normal deixa.
            $document->forceFill([
                'review_status' => 'rejected',
                'reviewed_at'   => now(),
                'reviewed_by'   => $actor->id,
                'review_note'   => $note,
            ])->save();

            if ($devolutionOpen) {
                // The note now lists every rejected document, so the client
                // receives one complete list instead of a second partial email.
                // Stage, 30-day window and the stored stage stay as they are:
                // the cycle is already reopened.
                $aggregatedNote = $this->currentRejectionNote($locked);
                $locked->forceFill([
                    'docs_last_rejection_note'       => $aggregatedNote,
                    'docs_last_rejection_at'         => now(),
                    'docs_last_rejection_by_user_id' => $actor->id,
                ])->save();

                $clientNotified = \App\Services\FundingDocumentRequestService::notifyRejection($locked, $aggregatedNote);
                $cancelledSends = \App\Services\FundingDocumentRequestService::cancelPendingBankSends($locked, $actor, 'Cancelado: documento invalidado com a devolução em curso.');

                $label = \App\Models\FundingRequiredDocument::find($document->funding_required_document_id)?->title
                    ?? $document->name;
                try {
                    // Same row reject() writes: the panel's devolution history
                    // (and its "por <GC>" line) is built from it, so the resent
                    // devolution must appear there too.
                    ProposalStatusHistory::create([
                        'proposal_id'        => $locked->id,
                        'proposal_status_id' => $locked->proposal_status_id,
                        'user_id'            => $actor->id,
                        'description'        => 'Documentação rejeitada. Nota: ' . $aggregatedNote,
                    ]);
                    ProposalStatusHistory::create([
                        'proposal_id'        => $locked->id,
                        'proposal_status_id' => $locked->proposal_status_id,
                        'user_id'            => $actor->id,
                        'description'        => 'Documento validado invalidado com a devolução em curso: ' . $label
                            . ($cancelledSends > 0 ? '. Envios agendados aos bancos cancelados: ' . $cancelledSends : '')
                            . '. Nota: ' . $note,
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('Failed to write doc invalidation history', [
                        'proposal_id' => $locked->id,
                        'error'       => $e->getMessage(),
                    ]);
                }

                return [
                    'devolution_open' => true,
                    'stage_before'    => $stageBefore,
                    'restored_stage'  => null,
                    'client_notified' => $clientNotified,
                    'cancelled_sends' => $cancelledSends,
                ];
            }

            // O documento agora rejeitado é o único item rejeitado do processo
            // (a aprovação exigiu zero rejeições), por isso a nota agregada sai
            // exatamente como na devolução normal.
            $locked->loadProposalDetails();
            $summary = $locked->fundingValidationSummary();
            $aggregatedNote = count($summary['rejected_items']) > 0
                ? $this->buildRejectionNote($summary['rejected_items'])
                : $note;
            $invalidatedLabels = count($summary['rejected_items']) > 0
                ? implode(', ', array_unique(array_column($summary['rejected_items'], 'label')))
                : $document->name;

            $clientNotified = false;
            $ok = \App\Services\FundingDocumentRequestService::invalidateApproved(
                $locked,
                $actor,
                $aggregatedNote,
                $clientNotified
            );

            if (!$ok) {
                // Repor o veredicto: nada mudou no processo.
                $document->forceFill([
                    'review_status' => 'approved',
                    'review_note'   => null,
                ])->save();

                return ['error' => 'Não foi possível invalidar o documento.'];
            }

            $cancelledSends = \App\Services\FundingDocumentRequestService::cancelPendingBankSends($locked, $actor, 'Cancelado: um documento do processo foi invalidado.');

            $restoredStage = $locked->docs_stage_before_invalidation;

            // Auditoria dedicada: quem invalidou, quando, que documento — e de
            // que etapa o processo caiu. Sem a etapa, depois da reaprovação
            // ninguém consegue provar que o processo estava em «Crédito
            // Aprovado». A linha de reject() ("Documentação rejeitada…")
            // alimenta o histórico de devoluções; esta identifica o ato de
            // invalidação pós-aprovação.
            try {
                ProposalStatusHistory::create([
                    'proposal_id'        => $locked->id,
                    'proposal_status_id' => $locked->proposal_status_id,
                    'user_id'            => $actor->id,
                    'description'        => 'Documento validado invalidado após aprovação: ' . $invalidatedLabels
                        . '. Etapa no momento da invalidação: «' . $stageBefore . '»'
                        . ($restoredStage ? ' — será reposta quando a documentação voltar a ser aprovada' : '')
                        . ($cancelledSends > 0 ? '. Envios agendados aos bancos cancelados: ' . $cancelledSends : '')
                        . '. Nota: ' . $note,
                ]);
            } catch (\Throwable $e) {
                Log::warning('Failed to write doc invalidation history', [
                    'proposal_id' => $locked->id,
                    'error'       => $e->getMessage(),
                ]);
            }

            return [
                'stage_before'    => $stageBefore,
                'restored_stage'  => $restoredStage,
                'client_notified' => $clientNotified,
                'cancelled_sends' => $cancelledSends,
            ];
        });

        if (isset($outcome['error'])) {
            return back()->withErrors(['docs_invalidate' => $outcome['error']]);
        }

        // Mensagem honesta: o email pode não ter saído (titular sem email, ou
        // com um endereço inválido — a coluna é NOT NULL, lixo lá dentro é
        // realista), e prometer "o cliente foi notificado" nesse caso faria a
        // GC deixar o processo à espera de uma resposta que nunca vem.
        if (!empty($outcome['devolution_open'])) {
            $message = $outcome['client_notified']
                ? 'Documento invalidado. O cliente recebeu de novo o email de devolução, agora com todas as correções pedidas.'
                : 'Documento invalidado e junto às correções pedidas. ATENÇÃO: não foi possível notificar o cliente por email — confirma o endereço do titular e avisa-o por outra via.';
        } else {
            $message = 'Documento invalidado. O processo regressou a «Documentos requisitados»';
            if ($outcome['restored_stage']) {
                $message .= ' — a etapa «' . $outcome['restored_stage'] . '» será reposta quando a documentação voltar a ser aprovada';
            }
            $message .= $outcome['client_notified']
                ? ' e o cliente foi notificado por email.'
                : '. ATENÇÃO: não foi possível notificar o cliente por email — confirma o endereço do titular e avisa-o por outra via.';
        }
        if ($outcome['cancelled_sends'] > 0) {
            $message .= ' '
                . ($outcome['cancelled_sends'] === 1
                    ? 'O envio agendado aos bancos foi cancelado'
                    : 'Os ' . $outcome['cancelled_sends'] . ' envios agendados aos bancos foram cancelados')
                . ' — levariam o documento invalidado. Volta a agendar depois de aprovares a documentação corrigida.';
        }

        return back()->with('success', $message);
    }

    /**
     * The devolution note as it stands now: every document currently rejected,
     * folded the same way finalizeDocsValidation() folds them. Falls back to the
     * stored note when nothing is rejected (e.g. the client already replaced the
     * files).
     */
    private function currentRejectionNote(Proposal $proposal): string
    {
        $proposal->loadProposalDetails();
        $rejectedItems = $proposal->fundingValidationSummary()['rejected_items'];

        return count($rejectedItems) > 0
            ? $this->buildRejectionNote($rejectedItems)
            : (string) $proposal->docs_last_rejection_note;
    }

    /**
     * Descarregar os documentos selecionados no painel de documentos.
     *
     * One file comes down as itself; several are grouped into a ZIP with one
     * folder per holder, because the entry names alone cannot tell two holders
     * apart — presentationFilename() is built from the category, which repeats
     * per holder, so a flat archive of a 2-holder process is a pile of
     * "Cartao de Cidadao (2).pdf".
     */
    public function downloadSelectedDocs(Request $request, $proposalId)
    {
        $this->checkAccess();
        MockModeService::ensureNotMockMode();
        ExecutionTime::extend(300);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);

        // Same gate as the panel itself: if the user can open these documents
        // one by one, they can take them together.
        if (!$this->canViewProposalDocuments($proposal)) {
            abort(403);
        }

        $ids = array_filter(array_map('intval', explode(',', (string) $request->query('ids', ''))));
        if (empty($ids)) {
            abort(400, 'Nenhum documento selecionado.');
        }

        // Scoped to this proposal, so an id from another process is dropped
        // rather than served. The slot relation is eager-loaded because
        // presentationFilename() reads its title for every entry, and lazy
        // loading is off app-wide — without this it is one query per document.
        $documents = Document::where('proposal_id', $proposal->id)
            ->whereIn('id', $ids)
            ->with('fundingRequiredDocument')
            ->get()
            // LF-100415: o Cartão de Cidadão do cliente tem UMA regra, a de
            // IdentityDocumentAccess, em todas as portas que o servem — também
            // neste ZIP. Sem isto um interno que vê o processo (o Diretor de
            // Operações, uma GC da estrutura) levava aqui o CC que
            // /documentos/cc/{id} e /documentos/{id}/ver lhe recusam.
            ->reject(fn (Document $doc) => \App\Support\IdentityDocumentAccess::isIdentityDocument($doc)
                && !\App\Support\IdentityDocumentAccess::allows(Auth::user(), $proposal));
        if ($documents->isEmpty()) {
            abort(404, 'Documentos não encontrados.');
        }

        if ($documents->count() === 1) {
            return $this->downloadSingleDocument($proposal, $documents->first());
        }

        return $this->downloadDocumentsAsZip($proposal, $documents);
    }

    /**
     * A single selected document, under the name the panel shows for it. No
     * archive: asking someone to unzip one file is a step for nothing.
     */
    private function downloadSingleDocument(Proposal $proposal, Document $document)
    {
        $name = $document->presentationFilename();

        // Encrypted documents have to be decrypted in memory; everything else is
        // streamed straight off whichever disk holds it (private since
        // LF-100089, public for rows not yet moved).
        if ($document->encrypted) {
            try {
                $contents = DocumentStorageService::getDecryptedContents($document);
                $this->logDocumentsDownloaded($proposal, 1);

                return \App\Support\NoStore::apply(response()->streamDownload(function () use ($contents) {
                    echo $contents;
                }, $name));
            } catch (\Throwable $e) {
                \Log::warning('Download documento: falha ao desencriptar', [
                    'document_id' => $document->id,
                    'error'       => $e->getMessage(),
                ]);
                // Never fall through to the raw-file path below: the bytes on
                // disk are ciphertext, and serving them under the document's own
                // name hands over a corrupt file that looks legitimate.
                abort(404, 'O documento selecionado não está disponível para download.');
            }
        }

        $disk = DocumentStorageService::diskFor($document->path);
        if ($disk) {
            $this->logDocumentsDownloaded($proposal, 1);

            return \App\Support\NoStore::apply(Storage::disk($disk)->download($document->path, $name));
        }

        \Log::warning('Download documento: ficheiro não encontrado', [
            'document_id' => $document->id,
            'path'        => $document->path,
            'url'         => $document->url,
        ]);

        abort(404, 'O documento selecionado não está disponível para download.');
    }

    /**
     * Several documents, one folder per holder inside the archive.
     */
    private function downloadDocumentsAsZip(Proposal $proposal, $documents)
    {
        $folders = $this->documentFolderLabels($proposal);

        $zipTempPath = tempnam(sys_get_temp_dir(), 'lf_seldocs_');
        if (!$zipTempPath) {
            abort(500, 'Não foi possível criar o ZIP.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipTempPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($zipTempPath);
            abort(500, 'Não foi possível criar o ZIP.');
        }

        try {
            // Names collide within a folder, not across the archive: two holders
            // may each own a "Recibos de vencimento.pdf" and both keep the name.
            $addedByFolder = [];
            $added = 0;

            foreach ($documents as $document) {
                $folder = $folders[$document->account_holder_id] ?? $folders[null];
                $addedByFolder[$folder] ??= [];

                $name = $this->uniqueEntryName($document->presentationFilename(), $addedByFolder[$folder]);
                $entry = $folder . '/' . $name;

                if ($document->encrypted) {
                    try {
                        $zip->addFromString($entry, DocumentStorageService::getDecryptedContents($document));
                        $addedByFolder[$folder][] = $name;
                        $added++;
                        continue;
                    } catch (\Throwable $e) {
                        \Log::warning('Download ZIP: falha ao desencriptar', [
                            'document_id' => $document->id,
                            'error'       => $e->getMessage(),
                        ]);
                        // Skip it. Falling through would add the ciphertext to
                        // the archive under the document's own name.
                        continue;
                    }
                }

                // Unencrypted files go in by path, so they never sit in memory.
                $absolutePath = DocumentStorageService::absolutePath($document);
                if ($absolutePath) {
                    $zip->addFile($absolutePath, $entry);
                    $addedByFolder[$folder][] = $name;
                    $added++;
                    continue;
                }

                \Log::warning('Download ZIP: ficheiro não encontrado', [
                    'document_id' => $document->id,
                    'path'        => $document->path,
                    'url'         => $document->url,
                ]);
            }

            // Closing an empty archive makes ZipArchive delete the temp file, so
            // the cleanup has to be guarded.
            if ($added === 0) {
                $zip->close();
                if (file_exists($zipTempPath)) { @unlink($zipTempPath); }
                abort(404, 'Os documentos selecionados não estão disponíveis para download.');
            }

            $zip->close();

            $this->logDocumentsDownloaded($proposal, $added);

            $downloadName = 'documentos_' . ($proposal->number ?: $proposal->id) . '.zip';

            return \App\Support\NoStore::apply(response()->download($zipTempPath, $downloadName, [
                'Content-Type' => 'application/zip',
            ])->deleteFileAfterSend(true));
        } catch (\Throwable $e) {
            if (file_exists($zipTempPath)) { @unlink($zipTempPath); }
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpException) {
                throw $e;
            }
            \Log::error('Download ZIP da seleção falhou', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Folder name per account holder id, plus a null key for the documents that
     * belong to the process rather than to a holder. Ordered exactly like the
     * panel (first holder first), so "1º Titular" means the same on both sides.
     */
    private function documentFolderLabels(Proposal $proposal): array
    {
        $proposal->loadProposalDetails();

        $holders = $proposal->proposalDetails?->accountHolders()
            ->orderByDesc('first_holder')
            ->orderBy('id')
            ->get() ?? collect();

        $labels = [null => 'Documentos Comuns'];
        // «Sócio-gerente N» on a company process (LF-1494), «Nº Titular» otherwise.
        $ordinals = \App\Support\HolderLabel::forHolders(
            $holders,
            \App\Support\FinancingType::isCompany($proposal->proposalDetails?->financing_type),
            'title'
        );

        foreach ($holders->values() as $idx => $holder) {
            $name = trim((string) $holder->name);
            $label = ($ordinals[$holder->id] ?? (($idx + 1) . 'º Titular')) . ($name !== '' ? ' - ' . $name : '');
            $labels[$holder->id] = $this->sanitizeZipFolderName($label);
        }

        return $labels;
    }

    /**
     * Strip the characters that would either split the entry into extra folders
     * or make the archive unextractable on Windows. Accents are fine.
     */
    private function sanitizeZipFolderName(string $name): string
    {
        $clean = trim(preg_replace('#[/\\\\:*?"<>|]+#u', '-', $name));

        return $clean !== '' ? $clean : 'Documentos';
    }

    /**
     * "Recibos de vencimento.pdf" → "Recibos de vencimento (2).pdf" → " (3)".
     * The base is computed once, from the original name: recomputing it from the
     * already-suffixed one produces "X (2) (3).pdf" on a third collision.
     */
    private function uniqueEntryName(string $name, array $taken): string
    {
        if (!in_array($name, $taken, true)) {
            return $name;
        }

        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $base = pathinfo($name, PATHINFO_FILENAME);
        $i = 2;
        do {
            $candidate = $base . ' (' . $i . ')' . ($ext ? '.' . $ext : '');
            $i++;
        } while (in_array($candidate, $taken, true));

        return $candidate;
    }

    /**
     * Audit trail. Client documentation is personal data, and until now nothing
     * recorded who took a copy of it. Best-effort: a failure here must never
     * cost the user the download they asked for.
     */
    private function logDocumentsDownloaded(Proposal $proposal, int $count): void
    {
        try {
            $actor = Auth::user();
            ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $actor?->id,
                'description'        => $count . ' ' . ($count === 1 ? 'documento descarregado' : 'documentos descarregados')
                    . ' por ' . ($actor?->name ?: 'utilizador desconhecido') . '.',
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Failed to write document download history', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * Check if user can change stage to final states
     */
    /**
     * Who may close a credit process — Escriturado, Cancelado, Descontinuado.
     *
     * The Gestor(a) de Crédito was missing here purely because this list
     * predates her: it was last edited on 2026-04-30 and the CreditTeamManager
     * role was created on 2026-06-18. She manages her assigned processes
     * end-to-end (see canEditProposal), could drive one all the way to
     * "Escrituras Agendada" and then had to ask someone else to close it — the
     * very step that triggers her own per-process fee.
     */
    private function canSetFinalStage(): bool
    {
        $user_role = Auth::user()->getRoleNames()->first();
        return in_array($user_role, ['CreditManager', 'CEO', 'CreditTeamManager']);
    }

    /**
     * LF-100462 (decisão do André, 03/10, opção A) — as etapas do banco são da
     * gestão de crédito. «Crédito Aprovado» escreve ao cliente («Boas notícias:
     * o teu crédito foi aprovado») e a rede comercial (TeamDirector, JDD,
     * Coordenadores) conseguia pô-la à mão: quem dizia ao cliente que o crédito
     * estava aprovado era quem não falou com o banco.
     *
     * Só a mudança À MÃO (updateStage / updateStageFromDetail, e a Mida, que
     * passa por updateStage). As transições automáticas — primeiro envio aos
     * bancos, relatório ao cliente, escolha do banco pelo cliente — escrevem a
     * etapa noutro sítio e não passam por aqui.
     */
    private const BANK_STAGES = [
        'Simulação banco',
        'Simulação de Bancos Enviada',
        'Crédito Aprovado',
        'Escrituras Agendada',
    ];

    /** Same three roles that may close a process: CEO, Super Gestor(a), Gestor(a) de Crédito. */
    private function canSetBankStages(): bool
    {
        return $this->canSetFinalStage();
    }

    private function rejectBankStageForNonCreditRole(?string $oldStage, string $newStage): void
    {
        // Re-gravar a etapa que o processo já tem não muda nada (LF-100416) e
        // não envia nada — não há razão para o recusar.
        if ($oldStage === $newStage || !in_array($newStage, self::BANK_STAGES, true)) {
            return;
        }
        if (!$this->canSetBankStages()) {
            // X-Refusal-Reason: a frase chega ao ecrã em vez da genérica
            // «não tem permissão» (ver bootstrap/app.php).
            abort(403, 'Apenas o CEO, a Super Gestor(a) de Crédito e a Gestor(a) de Crédito podem pôr um processo em «' . $newStage . '».', ['X-Refusal-Reason' => '1']);
        }
    }

    /**
     * Check if user can use drag and drop (only CreditManager and CEO)
     */
    private function canUseDragAndDrop(): bool
    {
        $user_role = Auth::user()->getRoleNames()->first();
        return in_array($user_role, ['CreditManager', 'CEO']);
    }

    /**
     * Map of user-id => name for everyone who can hold a process as its
     * Gestor(a) de Crédito — every CreditTeamManager AND the Super Gestor(a).
     * Computed once per request. Powers the "GC: {nome}" badge.
     *
     * The Super Gestor(a) belongs here because she is a normal assignment
     * target (see ProcessAssignmentService::isValidCreditManagerTarget), and
     * after the rollout backfill she holds the bulk of the pipeline. Leaving her
     * out made her processes the only ones with no badge at all, which read as
     * "unassigned" rather than "assigned to her".
     */
    private ?array $gcTeamMapCache = null;

    private function gcTeamMap(): array
    {
        if ($this->gcTeamMapCache !== null) {
            return $this->gcTeamMapCache;
        }
        // A missing role (e.g. seeder not yet run on a fresh deploy) must not
        // take down the whole processos module — degrade to "no GCs".
        try {
            $map = User::role(['CreditTeamManager', 'CreditManager'])->pluck('name', 'id')->toArray();
        } catch (\Spatie\Permission\Exceptions\RoleDoesNotExist $e) {
            Log::warning('Credit roles missing — run RolesSeeder; GC badges/access disabled until then.');
            return $this->gcTeamMapCache = [];
        }
        return $this->gcTeamMapCache = $map;
    }

    /**
     * Whether the current user gets GC information on list cards — the
     * "GC: {nome}" badge and its "Sem gestora" counterpart.
     *
     * Same audience as the credit-manager sections, and deliberately delegated
     * rather than duplicated: whoever distributes processes needs to see, at a
     * glance, which ones are already handled. If the two ever need to diverge,
     * this is the single line to change.
     *
     * No structure filter needed — each of them only ever receives proposals
     * they already have access to, via getFilteredProposalsQuery().
     */
    private function canSeeGcOnCards(): bool
    {
        return $this->canViewCreditManagerGrouping();
    }

    /** Name of the GC assigned to this proposal, or null when unassigned. */
    private function gcTeamNameFor($proposal): ?string
    {
        if (!$this->canSeeGcOnCards() || !$proposal->credit_manager_id) {
            return null;
        }

        return $this->gcTeamMap()[$proposal->credit_manager_id] ?? null;
    }

    /**
     * Whether to mark this card as awaiting a Gestor(a) de Crédito.
     *
     * Distinct from "gcTeam is null", which also covers users who may not see
     * GC information at all — those must get no badge either way. Once nearly
     * every process carries a badge (the Super Gestor(a) holds the bulk of the
     * pipeline after the rollout backfill), a card with none reads as missing
     * data rather than as pending work, which is what this fixes.
     */
    private function gcUnassignedFor($proposal): bool
    {
        return $this->canSeeGcOnCards() && !$proposal->credit_manager_id;
    }

    /**
     * Whether the current user gets the credit-manager views: the "Sem
     * Gestor(a) de Crédito" queue and the "Por Gestor(a) de Crédito" grouping
     * (side menu sections, landing-page blocks and the listing pages).
     *
     * Whoever distributes processes gets both — the queue to see what is
     * waiting, the grouping to see how it ended up distributed. That is the CEO,
     * the Super Gestor(a) and, since the LF decision of 2026-07-28, the DDJ.
     *
     * No role check is needed for scoping: every one of these views is built on
     * getFilteredProposalsQuery(), which already limits the DDJ to his
     * supervisor subtree using the same creator/assigned criterion as
     * canAssignGc(). He therefore sees his own structure grouped by gestora,
     * never anyone else's, and what he can see always matches what he can
     * assign. The GC herself is left out: she already sees exactly her own list.
     */
    /** LF-1862: shared with Mida (the GC badge follows the same roles there). */
    public const CREDIT_MANAGER_GROUPING_ROLES = ['CEO', 'CreditManager', 'JuniorDistrictDirector'];

    private function canViewCreditManagerGrouping(): bool
    {
        // LF-1710: a lista vive em ProcessManagementAccess, partilhada com o
        // fornecedor «processos sem gestora» do motor «Precisa de ti»; os papéis
        // são os de CREDIT_MANAGER_GROUPING_ROLES (LF-1862, também da Mida).
        return ProcessManagementAccess::viewsCreditManagerGrouping(Auth::user());
    }

    /**
     * The Super Gestor(a) de Crédito, resolved by role so it keeps working if
     * the person changes. Returns null when the role is unseeded or held by
     * more than one user — we'd rather show the generic "por defeito" label
     * than name the wrong person.
     */
    private ?User $superCreditManagerCache = null;
    private bool $superCreditManagerResolved = false;

    private function superCreditManager(): ?User
    {
        if (!$this->superCreditManagerResolved) {
            $this->superCreditManagerResolved = true;
            $this->superCreditManagerCache = ProcessAssignmentService::superCreditManager();
        }

        return $this->superCreditManagerCache;
    }

    /**
     * Pending credit processes with no Gestor(a) de Crédito yet — the triage
     * queue. Since LF-148 only a credit manager keeps the process she creates,
     * so this covers both public-website submissions and everything created
     * in-app by anyone else. The cards themselves show the origin.
     */
    private function unassignedQuery()
    {
        // LF-1710: a consulta vive em ProcessManagementAccess (a mesma que o
        // motor «Precisa de ti» conta).
        return ProcessManagementAccess::unassignedQuery(Auth::user());
    }

    /**
     * Whether this proposal is the given GC's responsibility under the
     * assignment model (LF-148): assigned to her as case manager, or one of
     * her own (created by / responsible = her). Supervisor-chain membership
     * no longer grants anything.
     */
    private function proposalAssignedToGc($proposal, User $gc): bool
    {
        return ProcessManagementAccess::proposalAssignedToGc($proposal, $gc);
    }

    private function canViewProposalDocuments($proposal): bool
    {
        return ProcessManagementAccess::canViewDocuments(Auth::user(), $proposal);
    }

    /**
     * Main processos index page
     * Returns counts for stages, priorities, issuers, and completed statuses
     *
     * LF-1374 — o quadro passa a RECEBER a Request.
     *
     * Não é uma mudança de assinatura cosmética: este método não tinha por onde
     * ler um parâmetro, por isso o «Mais >>» do cartão «Pendentes» da
     * Intermediação não podia ser honrado nem que o link o levasse. Os outros
     * cinco contadores do mesmo bloco apontam a `process.stage` /
     * `process.completed`, que passam pelo `getProposalsWithSearch()` e
     * estreitam; este apontava para aqui e abria o quadro inteiro. Como Diretor
     * de Equipa, cartão a 4 sobre um quadro de 6 — os dois a mais são os
     * processos do próprio diretor, que o separador Equipa exclui.
     *
     * O narrowing é opt-in: sem parâmetros o quadro é exatamente o de antes.
     */
    public function index(Request $request): Response
    {
        $this->checkAccess();

        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // Get filtered query based on user role, narrowed to the people the
        // dashboard counter was built from when the link names them.
        $baseQuery = $this->applyConsultantNarrowing($this->getFilteredProposalsQuery(), $request);

        // Active stages.
        //
        // "Novo" and "RGPD Submetido" are listed here for legacy data (and as
        // a fallback signal when something goes wrong with email dispatch), but
        // under the post-multi-holder flow they're transient: a fresh proposal
        // moves out of "Novo" the moment any consent email leaves, and the
        // "RGPD Submetido" write was removed entirely. We therefore hide these
        // two columns from the side menu / kanban whenever their count is 0 —
        // they reappear automatically if the dataset ever drifts back into
        // either state (which becomes the alarm the consultor needs to see).
        $activeStages = [
            'Novo',
            'RGPD enviado',
            'RGPD Submetido',
            'Documentos requisitados',
            'Documentos em validação',
            'Documentos Aprovados',
            'Simulação banco',
            'Simulação de Bancos Enviada',
            'Banco Selecionado',
            'Crédito Aprovado',
            'Escrituras Agendada',
        ];
        $stagesHiddenWhenEmpty = ['Novo', 'RGPD Submetido'];

        $stages = collect($activeStages)
            ->map(function ($stage) use ($baseQuery) {
                return [
                    'label' => $stage,
                    'count' => (clone $baseQuery)->where('stage', $stage)->count(),
                ];
            })
            ->reject(function ($row) use ($stagesHiddenWhenEmpty) {
                return in_array($row['label'], $stagesHiddenWhenEmpty, true)
                    && (int) $row['count'] === 0;
            })
            ->values();

        // Priority counts — exclude terminal stages so completed work doesn't
        // inflate the alta/media/baixa cards.
        $priorities = [
            'alta' => (clone $baseQuery)->whereNotIn('stage', self::COMPLETED_STAGES)->where('priority', 'alta')->count(),
            'media' => (clone $baseQuery)->whereNotIn('stage', self::COMPLETED_STAGES)->where('priority', 'media')->count(),
            'baixa' => (clone $baseQuery)->whereNotIn('stage', self::COMPLETED_STAGES)->where('priority', 'baixa')->count(),
        ];

        // Consultants with pending processes, by Responsável (falling back to
        // whoever submitted). Hidden for Consultants: they only see their own.
        $issuers = [];
        if ($user_role !== 'Consultant') {
            $issuers = collect($this->consultantGrouping($baseQuery, true, $user))
                ->sortByDesc('count')
                ->take(10)
                ->values();
        }

        // Gestoras de Crédito with assigned pending processes (LF-148). Mirrors the
        // issuers block, but grouped by the assignment column. Audience and scoping
        // are both handled elsewhere — see canViewCreditManagerGrouping() and the
        // $baseQuery it builds on.
        $creditManagers = [];
        $superId = $this->superCreditManager()?->id;
        if ($this->canViewCreditManagerGrouping()) {
            $creditManagers = (clone $baseQuery)
                ->whereNotIn('stage', self::COMPLETED_STAGES)
                ->whereNotNull('credit_manager_id')
                ->with('creditManager')
                ->get()
                ->groupBy('credit_manager_id')
                ->map(function ($proposals) use ($superId, $user) {
                    $gc = $proposals->first()->creditManager;
                    if (!$gc) {
                        return null;
                    }
                    return [
                        'id' => $gc->id,
                        'name' => $gc->name,
                        'count' => $proposals->count(),
                        // After the rollout backfill the Super Gestor(a) holds the bulk of
                        // the pipeline — rendered apart (grey, last) so her much larger
                        // card never reads as just another delegation.
                        'isSuper' => (int) $gc->id === (int) $superId,
                        'isMe' => (int) $gc->id === (int) $user->id,
                    ];
                })
                ->filter()
                ->sortByDesc('count')
                ->sortBy(fn ($gc) => $gc['isSuper'] ? 1 : 0)
                ->values();
        }

        // Estreitado como todo o resto do quadro: o cartão e a fila que ele abre
        // (showUnassigned, que passa pelo getProposalsWithSearch) têm de contar
        // as mesmas pessoas, senão é o 4-contra-6 outra vez neste canto
        // (LF-1374).
        $unassignedCount = $this->canViewCreditManagerGrouping()
            ? $this->applyConsultantNarrowing($this->unassignedQuery(), $request)->count()
            : 0;

        // Completed status counts
        $completed = [
            'escriturados' => (clone $baseQuery)->where('stage', 'Escriturado')->count(),
            'descontinuados' => (clone $baseQuery)->where('stage', 'Descontinuado')->count(),
            'cancelados' => (clone $baseQuery)->where('stage', 'Cancelado')->count(),
            'recusados-rgpd' => (clone $baseQuery)->where('stage', 'Recusado RGPD')->count(),
        ];

        // Add mock processes for Trainee users in mock mode
        $mockProcesses = [];
        if ($user_role == 'Trainee' && MockModeService::isMockModeEnabled()) {
            $allMockProcesses = MockModeService::getMockProcesses();

            // Count mock processes by stage
            $mockStages = collect($activeStages)->map(function ($stage) use ($allMockProcesses) {
                $count = collect($allMockProcesses)->filter(function ($process) use ($stage) {
                    return ($process['stage'] ?? 'Novo') === $stage;
                })->count();
                return [
                    'label' => $stage,
                    'count' => $count,
                ];
            });

            // Merge mock stages with real stages (add counts)
            $stages = $stages->map(function ($stage, $index) use ($mockStages) {
                $mockStage = $mockStages->get($index);
                return [
                    'label' => $stage['label'],
                    'count' => $stage['count'] + ($mockStage ? $mockStage['count'] : 0),
                ];
            });

            // Count mock processes by priority
            $mockPriorities = [
                'alta' => collect($allMockProcesses)->filter(fn($p) => ($p['priority'] ?? 'media') === 'alta')->count(),
                'media' => collect($allMockProcesses)->filter(fn($p) => ($p['priority'] ?? 'media') === 'media')->count(),
                'baixa' => collect($allMockProcesses)->filter(fn($p) => ($p['priority'] ?? 'media') === 'baixa')->count(),
            ];

            $priorities = [
                'alta' => $priorities['alta'] + $mockPriorities['alta'],
                'media' => $priorities['media'] + $mockPriorities['media'],
                'baixa' => $priorities['baixa'] + $mockPriorities['baixa'],
            ];

            // Count completed mock processes
            $mockCompleted = [
                'escriturados' => collect($allMockProcesses)->filter(fn($p) => ($p['stage'] ?? '') === 'Escriturado')->count(),
                'descontinuados' => collect($allMockProcesses)->filter(fn($p) => ($p['stage'] ?? '') === 'Descontinuado')->count(),
                'cancelados' => collect($allMockProcesses)->filter(fn($p) => ($p['stage'] ?? '') === 'Cancelado')->count(),
            ];

            $completed = [
                'escriturados' => $completed['escriturados'] + $mockCompleted['escriturados'],
                'descontinuados' => $completed['descontinuados'] + $mockCompleted['descontinuados'],
                'cancelados' => $completed['cancelados'] + $mockCompleted['cancelados'],
            ];

            $mockProcesses = $allMockProcesses;
        }

        return Inertia::render('ProcessManagement/Index', [
            'stages' => $stages,
            'priorities' => $priorities,
            'issuers' => $issuers,
            'creditManagers' => $creditManagers,
            'showCreditManagers' => $this->canViewCreditManagerGrouping(),
            'unassignedCount' => $unassignedCount,
            'completed' => $completed,
            'userRole' => $user_role,
            'canCreateProcesso' => in_array($user_role, ['CreditManager', 'CEO', 'OperationsDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'JuniorDistrictDirector', 'TeamDirector', 'CreditTeamManager']),
            'mockModeEnabled' => MockModeService::isMockModeEnabled(),
            'mockProcesses' => $mockProcesses,
            // Um quadro estreitado em silêncio lê-se como o retrato completo —
            // a mesma armadilha que as páginas de etapa e de concluídos já
            // evitam com estes chips.
            'activeFilters' => $this->activeListFilters($request),
        ]);
    }

    /**
     * Transform proposal to frontend format
     */
    private function transformProposal($proposal): array
    {
        // Load proposal details if not already loaded
        if (!$proposal->relationLoaded('proposalDetails')) {
            $proposal->loadProposalDetails();
        }

        $firstHolder = null;
        if ($proposal->proposalDetails && $proposal->proposalDetails->accountHolders) {
            $firstHolder = $proposal->proposalDetails->accountHolders
                ->where('first_holder', true)
                ->first();
        }

        // LF-1494: a company process is known by its company, not by its
        // first managing partner.
        $companyName = \App\Support\FinancingType::isCompany($proposal->proposalDetails?->financing_type)
            ? $proposal->proposalDetails?->company_name
            : null;

        return [
            'id' => $proposal->id,
            'processId' => $proposal->number ?? (string)$proposal->id,
            'clientName' => $companyName ?: ($firstHolder ? $firstHolder->name : 'N/A'),
            'gcNumber' => $proposal->number ?? 'N/A',
            // null (not 'N/A') when there is no creator: the process came in through
            // the public website, and the cards say so explicitly.
            'submittedBy' => $proposal->creator?->name,
            'submittedById' => $proposal->creator_id,
            'responsibleBy' => $proposal->assignee ? $proposal->assignee->name : null,
            'stage' => $proposal->stage ?? 'Novo',
            'priority' => $proposal->priority ?? 'media',
            'requestedCapital' => $proposal->proposalDetails->requested_capital ?? null,
            'escrituradoDate' => $proposal->escriturado_at?->toIso8601String(),
            'createdAt' => $proposal->created_at?->toDateTimeString(),
            // "GC: {nome}" badge on the list/kanban cards (see gcTeamMap()).
            'gcTeam' => $this->gcTeamNameFor($proposal),
            // Its counterpart: mark the ones still waiting for a gestora.
            'gcUnassigned' => $this->gcUnassignedFor($proposal),
            // Assigned GC id — drives the "back to this GC's list" link from detail.
            'gcId' => $proposal->credit_manager_id,
        ];
    }

    /**
     * The "Por Consultor" side-menu grouping: a process is filed under its
     * Responsável, or under whoever submitted it when no Responsável is set.
     *
     * Was grouped by creator alone, which meant reassigning a process left it
     * listed under the person who submitted it and gave no way to see what
     * somebody currently has in hand. It also matches how production commission
     * is now attributed (Responsável first, submitter as fallback), so the menu
     * and the money point at the same person.
     *
     * The fallback is load-bearing: most processes have no Responsável set, and
     * without it the menu would list almost nobody.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $baseQuery  already scoped to the viewer
     * @return array<int, array{id:int,name:string,count?:int,isMe:bool}>
     */
    private function consultantGrouping($baseQuery, bool $withCount = false, ?User $viewer = null): array
    {
        $viewer = $viewer ?: Auth::user();

        return (clone $baseQuery)
            ->whereNotIn('stage', self::COMPLETED_STAGES)
            // Website submissions with nobody on them have no one to file under;
            // they surface through the "Por Atribuir" queue instead.
            ->where(fn ($q) => $q->whereNotNull('assigned_id')->orWhereNotNull('creator_id'))
            ->with(['assignee', 'creator'])
            ->get()
            ->groupBy(fn ($proposal) => $proposal->assigned_id ?? $proposal->creator_id)
            ->map(function ($proposals) use ($viewer, $withCount) {
                $first = $proposals->first();
                $person = $first->assignee ?? $first->creator;
                if (!$person) {
                    return null;
                }

                return array_filter([
                    'id'    => $person->id,
                    'name'  => $person->name,
                    'count' => $withCount ? $proposals->count() : null,
                    // Marks the viewer's own entry: seeing your own name in a list
                    // of other people otherwise reads as an oddity.
                    'isMe'  => (int) $person->id === (int) $viewer->id,
                ], fn ($v) => $v !== null);
            })
            ->filter()
            ->values()
            ->toArray();
    }

    /**
     * Get stages and issuers data for side menu
     */
    private function getSideMenuData()
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        $baseQuery = $this->getFilteredProposalsQuery();

        $activeStages = [
            'Novo',
            'RGPD enviado',
            'RGPD Submetido',
            'Documentos requisitados',
            'Documentos em validação',
            'Documentos Aprovados',
            'Simulação banco',
            'Simulação de Bancos Enviada',
            'Banco Selecionado',
            'Crédito Aprovado',
            'Escrituras Agendada',
        ];
        $stagesHiddenWhenEmpty = ['Novo', 'RGPD Submetido'];

        $stages = collect($activeStages)
            ->map(function ($stage) use ($baseQuery) {
                return [
                    'label' => $stage,
                    'count' => (clone $baseQuery)->where('stage', $stage)->count(),
                ];
            })
            ->reject(function ($row) use ($stagesHiddenWhenEmpty) {
                return in_array($row['label'], $stagesHiddenWhenEmpty, true)
                    && (int) $row['count'] === 0;
            })
            ->values();

        // Add mock processes for Trainee users in mock mode
        if ($user_role == 'Trainee' && MockModeService::isMockModeEnabled()) {
            $allMockProcesses = MockModeService::getMockProcesses();

            // Count mock processes by stage
            $mockStages = collect($activeStages)->map(function ($stage) use ($allMockProcesses) {
                $count = collect($allMockProcesses)->filter(function ($process) use ($stage) {
                    return ($process['stage'] ?? 'Novo') === $stage;
                })->count();
                return [
                    'label' => $stage,
                    'count' => $count,
                ];
            });

            // Merge mock stages with real stages (add counts)
            $stages = $stages->map(function ($stage, $index) use ($mockStages) {
                $mockStage = $mockStages->get($index);
                return [
                    'label' => $stage['label'],
                    'count' => $stage['count'] + ($mockStage ? $mockStage['count'] : 0),
                ];
            });
        }

        // Hide the consultant grouping for Consultants: they only ever see their
        // own processos, so a list of one name is noise.
        $issuers = [];
        if ($user_role !== 'Consultant') {
            $issuers = collect($this->consultantGrouping($baseQuery, false, $user))
                ->sortBy('name')
                ->values()
                ->toArray();
        }

        // Gestoras de Crédito with assigned pending processes (LF-148) — same
        // shape as $issuers, driven by the assignment column instead.
        $creditManagers = [];
        $superId = $this->superCreditManager()?->id;
        if ($this->canViewCreditManagerGrouping()) {
            $creditManagers = (clone $baseQuery)
                ->whereNotIn('stage', self::COMPLETED_STAGES)
                ->whereNotNull('credit_manager_id')
                ->with('creditManager')
                ->get()
                ->groupBy('credit_manager_id')
                ->map(function ($proposals) use ($superId, $user) {
                    $gc = $proposals->first()->creditManager;
                    if (!$gc) {
                        return null;
                    }
                    return [
                        'id' => $gc->id,
                        'name' => $gc->name,
                        'isSuper' => (int) $gc->id === (int) $superId,
                        'isMe' => (int) $gc->id === (int) $user->id,
                    ];
                })
                ->filter()
                ->sortBy('name')
                ->sortBy(fn ($gc) => $gc['isSuper'] ? 1 : 0)
                ->values()
                ->toArray();
        }

        $unassignedCount = $this->canViewCreditManagerGrouping()
            ? $this->unassignedQuery()->count()
            : 0;

        return [
            'stages' => $stages,
            'issuers' => $issuers,
            'showIssuers' => $user_role !== 'Consultant',
            'creditManagers' => $creditManagers,
            'showCreditManagers' => $this->canViewCreditManagerGrouping(),
            'unassignedCount' => $unassignedCount,
        ];
    }

    /**
     * Get proposals with search filter
     * Note: The query passed should already be filtered by getFilteredProposalsQuery()
     */
    private function getProposalsWithSearch($query, Request $request)
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        $isTraineeInMockMode = $user_role == 'Trainee' && MockModeService::isMockModeEnabled();

        if ($request->has('search') && $request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                // Search in account holders (only for funding proposals)
                $q->whereHas('proposalDetails', function ($detailsQuery) use ($search) {
                    $detailsQuery->whereHas('accountHolders', function ($holderQuery) use ($search) {
                        $holderQuery->where('name', 'like', '%' . $search . '%');
                    });
                })
                ->orWhere('number', 'like', '%' . $search . '%')
                ->orWhere('id', 'like', '%' . $search . '%');
            });
        }

        $this->applyConsultantNarrowing($query, $request);

        // No date filter here on purpose. This page groups the cards into folders
        // by the deed date, so filtering on created_at put a chip reading
        // "01 ago 2026 - 31 ago 2026" above a folder headed "Outubro 2026" — two
        // different dates on one screen. The dashboard's credit counters stay
        // month-bound; their links carry only the people.

        // Eager load relationships
        $proposals = $query->with(['creator', 'assignee'])->get();

        // Load proposal details for each proposal
        foreach ($proposals as $proposal) {
            $proposal->loadProposalDetails();
        }

        $realProposals = $proposals->map(function ($proposal) {
            return $this->transformProposal($proposal);
        })->toArray();

        // Add mock processes for Trainee users
        if ($isTraineeInMockMode) {
            $allMockProcesses = MockModeService::getMockProcesses();
            $mockProposals = collect($allMockProcesses)->map(function ($mockProcess) {
                $firstHolder = $mockProcess['proposal_details']['account_holders'][0] ?? null;
                return [
                    'id' => $mockProcess['id'],
                    'processId' => $mockProcess['id'],
                    'clientName' => $firstHolder ? $firstHolder['name'] : 'N/A',
                    'gcNumber' => 'N/A',
                    'submittedBy' => Auth::user()->name,
                    'stage' => $mockProcess['stage'] ?? 'Novo',
                    'priority' => $mockProcess['priority'] ?? 'media',
                    'requestedCapital' => $mockProcess['proposal_details']['requested_capital'] ?? null,
                    'createdAt' => $mockProcess['created_at'] ?? null,
                    'is_mock' => true,
                ];
            })->toArray();

            // Apply search filter to mock processes if needed
            if ($request->has('search') && $request->search) {
                $search = strtolower($request->search);
                $mockProposals = array_filter($mockProposals, function ($proposal) use ($search) {
                    return str_contains(strtolower($proposal['clientName']), $search) ||
                           str_contains(strtolower($proposal['processId']), $search);
                });
            }

            return array_merge($realProposals, $mockProposals);
        }

        return $realProposals;
    }

    /**
     * Show proposals by priority
     */
    public function showByPriority($priority, Request $request): Response
    {
        $this->checkAccess();

        $validPriorities = ['alta', 'media', 'baixa'];
        if (!in_array($priority, $validPriorities)) {
            abort(404);
        }

        $baseQuery = $this->getFilteredProposalsQuery()
            ->where('priority', $priority)
            ->whereNotIn('stage', self::COMPLETED_STAGES);
        $proposals = $this->getProposalsWithSearch($baseQuery, $request);

        $sideMenuData = $this->getSideMenuData();

        return Inertia::render('ProcessManagement/Priority', [
            'priority' => $priority,
            'proposals' => $proposals,
            'stages' => $sideMenuData['stages'],
            'issuers' => $sideMenuData['issuers'],
            'showIssuers' => $sideMenuData['showIssuers'] ?? true,
            'creditManagers' => $sideMenuData['creditManagers'] ?? [],
            'showCreditManagers' => $sideMenuData['showCreditManagers'] ?? false,
            'unassignedCount' => $sideMenuData['unassignedCount'] ?? 0,
            'canUseDragAndDrop' => $this->canUseDragAndDrop(),
        ]);
    }

    /**
     * Show proposals by stage
     */
    public function showByStage($stage, Request $request): Response
    {
        $this->checkAccess();

        $decodedStage = urldecode($stage);
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // For Trainee users, skip database query and only get mock processes
        if ($user_role == 'Trainee' && MockModeService::isMockModeEnabled()) {
            $proposals = [];
        } else {
            $baseQuery = $this->getFilteredProposalsQuery()->where('stage', $decodedStage);
            $proposals = $this->getProposalsWithSearch($baseQuery, $request);
        }

        // Filter mock processes by stage if in mock mode
        if ($user_role == 'Trainee' && MockModeService::isMockModeEnabled()) {
            $allMockProcesses = MockModeService::getMockProcesses();
            $mockProposals = collect($allMockProcesses)
                ->filter(function ($process) use ($decodedStage) {
                    return ($process['stage'] ?? 'Novo') === $decodedStage;
                })
                ->map(function ($mockProcess) {
                    $firstHolder = $mockProcess['proposal_details']['account_holders'][0] ?? null;
                    return [
                        'id' => $mockProcess['id'],
                        'processId' => $mockProcess['id'],
                        'clientName' => $firstHolder ? $firstHolder['name'] : 'N/A',
                        'gcNumber' => 'N/A',
                        'submittedBy' => Auth::user()->name,
                        'stage' => $mockProcess['stage'] ?? 'Novo',
                        'priority' => $mockProcess['priority'] ?? 'media',
                        'requestedCapital' => $mockProcess['proposal_details']['requested_capital'] ?? null,
                        'createdAt' => $mockProcess['created_at'] ?? null,
                        'is_mock' => true,
                    ];
                })->toArray();

            $proposals = array_merge($proposals, $mockProposals);
        }

        $sideMenuData = $this->getSideMenuData();

        return Inertia::render('ProcessManagement/Stage', [
            'stage' => $decodedStage,
            'proposals' => $proposals,
            'stages' => $sideMenuData['stages'],
            'issuers' => $sideMenuData['issuers'],
            'showIssuers' => $sideMenuData['showIssuers'] ?? true,
            'creditManagers' => $sideMenuData['creditManagers'] ?? [],
            'showCreditManagers' => $sideMenuData['showCreditManagers'] ?? false,
            'unassignedCount' => $sideMenuData['unassignedCount'] ?? 0,
            'canUseDragAndDrop' => $this->canUseDragAndDrop(),
            'mockModeEnabled' => MockModeService::isMockModeEnabled(),
            'activeFilters' => $this->activeListFilters($request),
        ]);
    }

    /**
     * Show proposals by issuer (creator)
     */
    public function showByIssuer($issuerId, Request $request): Response
    {
        $this->checkAccess();

        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // Consultants shouldn't access this route
        if ($user_role === 'Consultant') {
            abort(404);
        }

        // Look up by ID rather than name — two distinct users can legitimately share
        // a name (e.g. one account per role for the same person), and name-based
        // lookups silently return the wrong record in that case.
        $issuerUser = \App\Models\User::find($issuerId);

        if (!$issuerUser) {
            abort(404, 'Issuer not found');
        }

        // Verify the issuer is in the user's team (for team roles). The
        // Gestor(a) de Crédito is exempt: her visibility is assignment-based,
        // not team-based — the filtered base query below already restricts the
        // page to processes she can see, so an issuer outside that scope just
        // yields an empty list.
        if (!in_array($user_role, ['CreditManager', 'CEO', 'OperationsDirector', 'CreditTeamManager'])) {
            // LF-100264: abrir a lista de um emissor é VER — a equipa de ver.
            $teamMemberIds = \App\Support\RegionalCoordinators::teamViewScope($user)->pluck('id')->toArray();
            $teamMemberIds[] = $user->id;

            if (!in_array($issuerUser->id, $teamMemberIds)) {
                abort(403, 'Só pode ver processos da sua equipa.');
            }
        }

        // Same rule the side-menu grouping uses (consultantGrouping): the
        // processes this person is Responsável for, plus the ones they
        // submitted that nobody was made responsible for. Keep the two in step
        // — a name in the menu that opens an empty list is worse than no name.
        $baseQuery = $this->getFilteredProposalsQuery()
            ->where(function ($q) use ($issuerUser) {
                $q->where('assigned_id', $issuerUser->id)
                  ->orWhere(fn ($sub) => $sub->whereNull('assigned_id')->where('creator_id', $issuerUser->id));
            })
            ->whereNotIn('stage', self::COMPLETED_STAGES);
        $proposals = $this->getProposalsWithSearch($baseQuery, $request);

        $sideMenuData = $this->getSideMenuData();

        return Inertia::render('ProcessManagement/Issuer', [
            'issuer' => [
                'id' => $issuerUser->id,
                'name' => $issuerUser->name,
            ],
            'proposals' => $proposals,
            'stages' => $sideMenuData['stages'],
            'issuers' => $sideMenuData['issuers'],
            'showIssuers' => $sideMenuData['showIssuers'] ?? true,
            'creditManagers' => $sideMenuData['creditManagers'] ?? [],
            'showCreditManagers' => $sideMenuData['showCreditManagers'] ?? false,
            'unassignedCount' => $sideMenuData['unassignedCount'] ?? 0,
            'canUseDragAndDrop' => $this->canUseDragAndDrop(),
        ]);
    }

    /**
     * Show every pending process assigned to one Gestor(a) de Crédito (LF-148).
     * Mirrors showByIssuer(), but grouped by the assignment column instead of
     * the creator — same criterion as the "GC: {nome}" badge and the 0.25%
     * assignment fee, so the list matches what actually pays her.
     */
    public function showByCreditManager($gcId, Request $request): Response
    {
        $this->checkAccess();

        // Management view — CEO and Super Gestor(a) de Crédito only.
        if (!$this->canViewCreditManagerGrouping()) {
            abort(404);
        }

        // Look up by ID rather than name (see showByIssuer for the rationale).
        $gcUser = \App\Models\User::find($gcId);

        if (!$gcUser || !ProcessAssignmentService::isValidCreditManagerTarget($gcUser)) {
            abort(404, 'Gestor(a) de Crédito not found');
        }

        $baseQuery = $this->getFilteredProposalsQuery()
            ->where('credit_manager_id', $gcUser->id)
            ->whereNotIn('stage', self::COMPLETED_STAGES);
        $proposals = $this->getProposalsWithSearch($baseQuery, $request);

        $sideMenuData = $this->getSideMenuData();

        return Inertia::render('ProcessManagement/CreditManager', [
            'creditManager' => [
                'id' => $gcUser->id,
                'name' => $gcUser->name,
            ],
            'proposals' => $proposals,
            'stages' => $sideMenuData['stages'],
            'issuers' => $sideMenuData['issuers'],
            'showIssuers' => $sideMenuData['showIssuers'] ?? true,
            'creditManagers' => $sideMenuData['creditManagers'] ?? [],
            'showCreditManagers' => $sideMenuData['showCreditManagers'] ?? false,
            'unassignedCount' => $sideMenuData['unassignedCount'] ?? 0,
            'canUseDragAndDrop' => $this->canUseDragAndDrop(),
        ]);
    }

    /**
     * Triage queue: pending processes with no Gestor(a) de Crédito. The Super
     * Gestor(a) opens each one and decides whether she keeps it or delegates it.
     * Reuses the per-GC listing page — only the heading and the back-link
     * sentinel differ.
     */
    public function showUnassigned(Request $request): Response
    {
        $this->checkAccess();

        if (!$this->canViewCreditManagerGrouping()) {
            abort(404);
        }

        $proposals = $this->getProposalsWithSearch($this->unassignedQuery(), $request);
        $sideMenuData = $this->getSideMenuData();

        return Inertia::render('ProcessManagement/CreditManager', [
            'creditManager' => [
                'id' => null,
                // Names the missing thing rather than just "por atribuir": processes
                // also get a Responsável assigned, so an unqualified "atribuir" is
                // ambiguous about which of the two is outstanding.
                'name' => 'Sem Gestor(a) de Crédito',
            ],
            'unassignedMode' => true,
            'proposals' => $proposals,
            'stages' => $sideMenuData['stages'],
            'issuers' => $sideMenuData['issuers'],
            'showIssuers' => $sideMenuData['showIssuers'] ?? true,
            'creditManagers' => $sideMenuData['creditManagers'] ?? [],
            'showCreditManagers' => $sideMenuData['showCreditManagers'] ?? false,
            'unassignedCount' => $sideMenuData['unassignedCount'] ?? 0,
            'canUseDragAndDrop' => $this->canUseDragAndDrop(),
        ]);
    }

    /**
     * Show completed proposals
     */
    public function showCompleted($status, Request $request): Response
    {
        $this->checkAccess();

        $statusMap = [
            'escriturados' => 'Escriturado',
            'descontinuados' => 'Descontinuado',
            'cancelados' => 'Cancelado',
            'recusados-rgpd' => 'Recusado RGPD',
        ];

        if (!isset($statusMap[$status])) {
            abort(404);
        }

        $stageValue = $statusMap[$status];

        $baseQuery = $this->getFilteredProposalsQuery()->where('stage', $stageValue);
        $proposals = $this->getProposalsWithSearch($baseQuery, $request);

        $sideMenuData = $this->getSideMenuData();

        // Recusado RGPD is an automatic terminal state. Allowing drag-and-drop
        // to another priority/state would create an inconsistency with the
        // audit trail (consent record stays "rejected"). Force-disable the
        // drag UI on this specific page.
        $canDrag = $status === 'recusados-rgpd' ? false : $this->canUseDragAndDrop();

        return Inertia::render('ProcessManagement/Completed', [
            'status' => $status,
            'proposals' => $proposals,
            'stages' => $sideMenuData['stages'],
            'issuers' => $sideMenuData['issuers'],
            'showIssuers' => $sideMenuData['showIssuers'] ?? true,
            'creditManagers' => $sideMenuData['creditManagers'] ?? [],
            'showCreditManagers' => $sideMenuData['showCreditManagers'] ?? false,
            'unassignedCount' => $sideMenuData['unassignedCount'] ?? 0,
            'canUseDragAndDrop' => $canDrag,
            'activeFilters' => $this->activeListFilters($request),
        ]);
    }

    /**
     * The people a dashboard counter was built from, or null when the query
     * string names nobody.
     *
     * Same attribution as consultantGrouping() and showByIssuer(): the
     * processes this person is Responsável for, plus the ones they submitted
     * that nobody was made responsible for. The dashboard counters use it too,
     * so a count and this list cannot disagree about whose process it is.
     * `consultant_ids` is the same narrowing for a whole team: the Equipa tab
     * counts the viewer's subordinates, which no single `consultant_id` can
     * express, so "Todos" opened a list wider than the counter.
     *
     * Opt-in: with none of the parameters present the page behaves exactly as
     * before. And it is only ever a NARROWING, applied on top of
     * getFilteredProposalsQuery() — it can never show a process the viewer's
     * role does not already reach.
     *
     * LF-1374: this used to live inside getProposalsWithSearch(), which the
     * board at `/processos` does not call — so the board honoured none of it.
     * The five other counters of the Intermediação block link to
     * process.stage / process.completed and worked; "Pendentes" links to the
     * board and did not. Extracted so the three destinations answer the same
     * question.
     */
    private function narrowingIds(Request $request): ?array
    {
        if ($request->filled('consultant_ids')) {
            return array_values(array_unique(array_filter(
                array_map('intval', explode(',', (string) $request->input('consultant_ids'))),
                fn ($id) => $id > 0
            )));
        }

        if ($request->filled('consultant_id')) {
            return [(int) $request->consultant_id];
        }

        return $this->networkScopeIds($request);
    }

    /**
     * `scope=network&network_role=Consultant` — "every holder of that role in
     * the company", resolved here instead of enumerated in the URL.
     *
     * LF-1374. The Coordenador Nacional's C's / DE's / DDJ's tabs count the
     * whole network, and their "Mais >>" carries this marker rather than 378
     * ids (4 478 characters on a small staging, 55% of nginx's default request
     * line). ProposalsController::networkScopeIds() has implemented it since
     * #340, which is why the INSURANCE links of those tabs work; this
     * controller had no occurrence of either parameter and dropped both in
     * silence, falling back to getTeamMembers(). Same viewer, same parameters,
     * same page — one controller honoured them and the other did not.
     *
     * A marker is not a permission, exactly as on the insurance side: it is
     * honoured only for the roles whose dashboard reports on the whole network
     * (asked of DashboardController, the one place that decides) and only for
     * the three roles those tabs are about. For anyone else it resolves to
     * null, which means "no narrowing" and leaves the caller's own role scope
     * untouched.
     *
     * KNOWN GAP, deliberately not closed here (LF-100236 / branch task15): for
     * a Coordenador Nacional getFilteredProposalsQuery() is still the
     * supervisor subtree, not the company, so this narrowing intersects with a
     * set that is already smaller than the network. What changes today is that
     * the parameter is READ and applied instead of dropped, and that the
     * narrowing matches the counter's definition (consultants, not "everyone
     * below me").
     *
     * Closing that gap means widening SEES_EVERY_PROCESS_ROLES — read its
     * docblock first: on task15 the very same commit adds the
     * canViewProposalDocuments() guard that keeps the client's dossier out of a
     * coordinator's reach, and the read without that guard is a leak.
     */
    private function networkScopeIds(Request $request): ?array
    {
        $role = $this->networkMarkerRole($request);

        return $role === null ? null : User::role($role)->orderBy('name')->pluck('id')->all();
    }

    /**
     * The role a usable network marker names, or null when there is none.
     *
     * Split from networkScopeIds() so that asking "is this list on the network
     * path?" costs nothing. The chip needs the question, not the answer, and
     * resolving the answer means loading every consultant in the company —
     * twice per page load, in a page that may show no rows at all.
     */
    private function networkMarkerRole(Request $request): ?string
    {
        if ($request->input('scope') !== 'network') {
            return null;
        }

        // Not (string) on the raw input: `?network_role[]=x` arrives as an
        // array and the cast raises "Array to string conversion", turning a
        // hand-typed URL into a 500 for any logged-in user. Anything that is
        // not a plain string is simply not one of the three roles.
        $role = $request->input('network_role');

        if (!is_string($role) || !in_array($role, \App\Http\Controllers\DashboardController::NETWORK_MARKER_ROLES, true)) {
            return null;
        }

        return \App\Http\Controllers\DashboardController::readsWholeNetwork(Auth::user())
            ? $role
            : null;
    }

    /**
     * Whether the network marker names MORE people than this viewer's credit
     * role scope can ever return — the LF-100264 question, asked here.
     *
     * For a Coordenador Nacional getFilteredProposalsQuery() is still the
     * supervisor subtree (LF-100236 / branch task15), so a marker meaning "the
     * company's 378 consultants" opens a board holding a handful, or none.
     * Computed rather than written down: the day LF-100236 puts the role in
     * the "sees everything" branch this returns false by itself and the page
     * stops warning, exactly as $drilldownLimited does on the dashboard.
     */
    private function networkNarrowingOutrunsScope(): bool
    {
        $role = Auth::user()?->getRoleNames()->first();

        return !in_array($role, self::SEES_EVERY_PROCESS_ROLES, true);
    }

    /** Apply {@see narrowingIds()} to a query, if the request carries one. */
    private function applyConsultantNarrowing($query, Request $request)
    {
        $consultantIds = $this->narrowingIds($request);

        if ($consultantIds === null) {
            return $query;
        }

        return $query->where(function ($q) use ($consultantIds) {
            $q->whereIn('assigned_id', $consultantIds)
              ->orWhere(fn ($sub) => $sub->whereNull('assigned_id')->whereIn('creator_id', $consultantIds));
        });
    }

    /**
     * The narrowing currently applied by query string, so the page can SHOW it.
     *
     * A list silently reduced to a few people reads as the whole truth; these
     * props let the page display the narrowing as chips the user can clear, the
     * same way the dashboard flags a block it has filtered.
     */
    private function activeListFilters(Request $request): array
    {
        // Whoever can only ever see their own processes gets no consultant chip.
        // getFilteredProposalsQuery() already scopes them to creator/assigned =
        // themselves, so the consultant_id a dashboard counter sends narrows to
        // the set they were already going to get. Shown, the chip read "A
        // mostrar apenas Paulo Reis" over a list that could not have held anyone
        // else, and — worse — it carries an ✕: clearing it changed nothing,
        // which tells the consultant there is more behind it than there is.
        // Directors keep it: for them the page defaults to the whole team, so
        // the narrowing is real and has to be visible.
        $selfScopedRoles = ['Consultant', 'AdministrativeCoordinator', 'Trainee'];
        $seesOnlyOwn = in_array(Auth::user()?->getRoleNames()->first(), $selfScopedRoles, true);

        // LF-100290 — o nome só se resolve para quem o âmbito de quem vê
        // alcança (ProcessManagementAccess::peopleInScope). Um id de fora dá a
        // mesma resposta que um id que não existe: sem chip. Sem isto, um
        // Diretor de Equipa lia «A mostrar apenas <alguém de outra equipa>»
        // por cima de um quadro a 0 — os processos não vazavam, o nome sim.
        $consultant = ($request->filled('consultant_id') && !$seesOnlyOwn
                && ProcessManagementAccess::peopleInScope(Auth::user(), [$request->consultant_id]) !== [])
            ? User::select('id', 'name')->find((int) $request->consultant_id)
            : null;

        // A narrowing to several people has no single name to show. Saying "a
        // equipa" would be ambiguous — to a DDJ that means three Diretores de
        // Equipa — so the chip says what those people are: "3 diretores de equipa".
        // Built from the ids the query actually used, never from the raw string.
        $idList = fn ($raw) => $raw
            ? array_values(array_unique(array_filter(
                array_map('intval', explode(',', (string) $raw)),
                fn ($id) => $id > 0
            )))
            : [];

        // Same rule as the single chip: the label names people, so only the
        // ones this viewer's scope reaches (LF-100290).
        $requestedTeamIds = $idList($request->input('consultant_ids'));
        $teamIds = ProcessManagementAccess::peopleInScope(Auth::user(), $requestedTeamIds);

        // LF-1374 — o caminho do marcador de rede.
        //
        // Com `scope=network` não há `consultant_ids` escritos no URL, mas houve
        // estreitamento na mesma, e uma lista estreitada em silêncio lê-se como
        // a verdade toda. O chip tem de aparecer.
        //
        // O que ele NÃO pode fazer é enumerar o marcador. Chamar aqui o
        // networkScopeIds() dava uma etiqueta «378 consultores» por cima de um
        // quadro a 0, porque o âmbito de crédito de um Coordenador Nacional
        // continua a ser a sua subárvore (LF-100236): a lacuna passava de
        // invisível a afirmada em voz alta e errada — exatamente o defeito que
        // este componente existe para evitar, na funcionalidade que o vinha
        // evitar. Também carregava os 378 utilizadores e mandava os 378 nomes
        // no atributo `title`.
        //
        // Enquanto o marcador nomear mais gente do que o âmbito do papel
        // alcança, o chip diz o conjunto SEM contagem e diz o MECANISMO.
        //
        // Não a comparação. A primeira frase aqui escrita dizia «esta lista é
        // mais curta do que o contador do dashboard» — e é falsa exatamente no
        // caso que ela existe para cobrir. A comparação tem DUAS variáveis por
        // baixo, não uma: as pessoas (subárvore vs rede) E o período. O
        // contador passa pelo applyDateRange do mês corrente; este quadro não
        // tem filtro de data, por decisão de 5 de agosto. Com uma subárvore
        // povoada de processos com mais de um mês — o caso normal de um
        // processo de crédito — a segunda variável inverte a primeira: medido,
        // contador 1 contra lista 3. O próprio
        // CreditDrilldownScopeTest::test_the_equipa_pendentes_board_shows_more_than_the_card_counted
        // afirma quadro 5 sobre cartão 4 por este mecanismo exato.
        //
        // O mecanismo — «só os consultores da tua estrutura, não os da rede
        // toda» — é verdade em qualquer combinação de período e de subárvore,
        // porque descreve o que a query fez em vez de prever o número que sai.
        //
        // Quando o LF-100236 entrar, networkNarrowingOutrunsScope() passa a
        // false sozinho e o chip volta à etiqueta contada, sem nada para apagar
        // aqui — mas ver o pin do LF-100236, que afirma esta etiqueta para as
        // duas metades não poderem ser resolvidas em separado.
        $networkRole = $this->networkMarkerRole($request);
        $networkTeam = null;

        if ($networkRole !== null && empty($teamIds) && !$request->filled('consultant_id')) {
            if ($this->networkNarrowingOutrunsScope()) {
                $noun = \App\Services\TeamFilterLabel::noun($networkRole) ?? 'pessoas';

                $networkTeam = [
                    'label' => "{$noun} da rede L&F",
                    'names' => [],
                    'note' => 'A tua visibilidade de processos é a tua estrutura: '
                        . "esta lista mostra só os {$noun} da tua estrutura, não os da rede toda.",
                ];
            } else {
                $teamIds = ProcessManagementAccess::peopleInScope(Auth::user(), $this->networkScopeIds($request) ?? []);
            }
        }

        // LF-100264 — os ids que a consulta REALMENTE usou: os pedidos menos os
        // que o âmbito do papel corta. O âmbito vem de
        // ProcessManagementAccess::scopePersonIds(), a mesma lista com que
        // proposalsQuery() filtra — não se repete aqui a cascata por papel.
        // Antes passava os pedidos, e um Diretor de Equipa lia «Inclui as
        // respetivas equipas» sobre uma lista que as tinha excluído.
        $scopeIds = ProcessManagementAccess::scopePersonIds(Auth::user());
        $outOfScopeTeam = null;
        if ($scopeIds !== null && !empty($teamIds)) {
            $teamIds = array_values(array_intersect($teamIds, $scopeIds));
        }

        // Nenhum dos pedidos está no âmbito (link velho ou escrito à mão):
        // a lista vem vazia, mas o estreitamento continua aplicado — o chip
        // tem de aparecer, ou não há ✕ para o limpar. O peopleInScope() do
        // LF-100290 já pode ter cortado todos antes da interseção acima.
        if ($scopeIds !== null && $requestedTeamIds !== [] && empty($teamIds)) {
            $outOfScopeTeam = [
                'label' => '0 consultores',
                'names' => [],
                'note' => 'Nenhum dos consultores pedidos está na tua estrutura.',
            ];
        }

        return [
            'consultant' => $consultant ? ['id' => $consultant->id, 'name' => $consultant->name] : null,
            // The roots decide the wording: which people the set grew from, and
            // whether their teams came along.
            'team' => $networkTeam
                ?? $outOfScopeTeam
                ?? \App\Services\TeamFilterLabel::for($teamIds, $idList($request->input('team_roots'))),
        ];
    }

    /**
     * Assinatura do estado visível de um processo (LF-1087).
     *
     * O detalhe fica aberto durante muito tempo enquanto o mundo lá fora se
     * mexe: o cliente submete os documentos, a etapa avança sozinha, um envio
     * agendado sai. Sem nada que avise, a página só se atualiza com F5 — foi
     * assim que o menu lateral ficou a dizer "RGPD assinado" com o processo já
     * em "documentos submetidos".
     *
     * A página compara periodicamente esta assinatura com a que recebeu e só
     * recarrega quando ela muda. A regra que a governa: **disparar a mais é
     * inofensivo, disparar a menos é o bug**. Uma tabela a mais na conta custa
     * um recarregamento desnecessário de vez em quando; uma tabela a menos
     * deixa a página a mentir até alguém carregar em F5.
     *
     * Daí esta lista ter de acompanhar `LIVE_SYNC_PROPS` no frontend — tudo o
     * que é recarregado lá tem de ser vigiado aqui:
     *   • a etapa e o resto da proposta (updated_at cobre pendência, datas, ...);
     *   • os documentos (submissão do cliente, uploads, validações);
     *   • os titulares e o mapa de simulações, que viajam dentro de `proposal`;
     *   • os envios agendados aos bancos e o rascunho de envio (um agendamento
     *     que sai deixa de estar pendente — é o cartão "agendado para X às Y"
     *     que não se limpava);
     *   • as respostas dos bancos, que a caixa da comunicação mostra e que nada
     *     mais faria mexer: marcar uma resposta não toca na proposta;
     *   • o histórico de emails do processo;
     *   • e o universo de processos visível a este utilizador, porque as
     *     contagens do menu lateral (`stages`, `unassignedCount`) são
     *     transversais: mudam quando QUALQUER processo se mexe, não só este.
     *     É o único item que faz a assinatura reagir a coisas de fora deste
     *     processo — de propósito, para os números do menu não ficarem
     *     dessincronizados da etapa que ele marca. É também o que mais dispara,
     *     e a razão para a sentinela ser barata e o intervalo ser de 30s.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|null  $scopeQuery  a query já
     *         filtrada por visibilidade (a mesma que serve o menu lateral). Vem
     *         de fora quando quem chama já a construiu, para não repetir o custo
     *         de a montar (para alguns papéis implica resolver a equipa).
     */
    private function processStateRevision(Proposal $proposal, $scopeQuery = null): string
    {
        // "Quantos são" + "quando foi a última mexida" chega para apanhar
        // inserções, atualizações E remoções em qualquer uma destas tabelas.
        $agg = function ($query, string $timeColumn = 'updated_at'): string {
            $row = $query->selectRaw("COUNT(*) AS total, MAX({$timeColumn}) AS last_change")->first();

            return ((string) ($row->total ?? 0)) . '@' . ((string) ($row->last_change ?? ''));
        };

        $holders = AccountHolder::whereIn(
            'funding_proposal_id',
            FundingProposal::where('proposal_id', $proposal->id)->select('id')
        );

        // A parte transversal: as contagens que o menu lateral mostra, tal como
        // ele as mostra (por etapa, mais os processos sem Gestor(a) de Crédito).
        //
        // Contar linhas + MAX(updated_at) não servia aqui: os timestamps do
        // MySQL têm resolução de um segundo, portanto duas mexidas no mesmo
        // segundo passariam despercebidas. Assinar a própria distribuição não
        // tem esse ponto cego e ainda é mais preciso — só mexe quando os números
        // no ecrã mexem, não sempre que alguém edita um campo qualquer.
        $scope = $scopeQuery ? (clone $scopeQuery) : $this->getFilteredProposalsQuery();
        $sideMenuCounts = $scope
            ->selectRaw('stage, COUNT(*) AS total, SUM(CASE WHEN credit_manager_id IS NULL THEN 1 ELSE 0 END) AS unassigned')
            ->groupBy('stage')
            ->orderBy('stage')
            ->get()
            ->map(fn ($row) => $row->stage . ':' . $row->total . ':' . $row->unassigned)
            ->implode(',');

        return md5(implode('|', [
            $proposal->stage,
            (string) $proposal->updated_at,
            // `updated_at` tem resolução de um segundo, e o resto da proposta
            // viaja escondido atrás dele: uma mudança que caia no mesmo segundo
            // de outra (ou do próprio carregamento da página) ficava invisível.
            // A assinatura da distribuição do menu já tinha fugido a esse ponto
            // cego; estas são as colunas da proposta que as caixas sincronizadas
            // leem diretamente, e assiná-las não custa uma query — o modelo já
            // está carregado.
            (string) $proposal->selected_bank_name,
            (string) $proposal->bank_selected_at,
            (string) $proposal->bank_choice_sent_at,
            (string) $proposal->docs_submitted_at,
            (string) $proposal->docs_approved_at,
            (string) $proposal->banks_auto_reminders_enabled,
            (string) $proposal->banks_first_sent_at,
            (string) $proposal->banks_daily_reminder_time,
            (string) $proposal->banks_reminder_interval_business_days,
            (string) $proposal->pending_side,
            $agg(Document::where('proposal_id', $proposal->id)),
            $agg($holders),
            $agg(FundingSimulationMap::where('proposal_id', $proposal->id)),
            $agg(\App\Models\ScheduledBankSend::where('proposal_id', $proposal->id)),
            $agg(\App\Models\BankSendDraft::where('proposal_id', $proposal->id)),
            $agg(\App\Models\ProposalBankResponse::where('proposal_id', $proposal->id)),
            $agg(\App\Models\ProposalEmailLog::where('proposal_id', $proposal->id), 'sent_at'),
            // LF-100452: a timeline única mostra as notas e a conversa WhatsApp;
            // uma nota nova, uma mensagem do cliente ou um estado de entrega
            // (entregue/lido) mexem a assinatura e trazem-na sem F5.
            $agg(\App\Models\ProcessNote::where('proposal_id', $proposal->id)),
            $agg(\App\Models\WhatsAppMessage::where('proposal_id', $proposal->id)),
            // LF-1628: the portal robot's entry/exit rows reach the timeline without an F5
            $agg(ProposalStatusHistory::where('proposal_id', $proposal->id)),
            // LF-100372: an email read from a mailbox (or saved as a document)
            // reaches an open «Email do processo» card without an F5.
            $agg(\App\Models\ProcessEmail::where('proposal_id', $proposal->id)),
            $agg(\App\Models\ProcessEmailAttachment::where('proposal_id', $proposal->id)),
            // As FINEs e o relatório ao cliente também viajam para o ecrã e
            // também podem mexer sem ser por esta sessão.
            $agg(\App\Models\BankFine::where('proposal_id', $proposal->id), 'created_at'),
            $agg(\App\Models\ProposalClientReport::where('proposal_id', $proposal->id)),
            // O gestor de banco mostrado no processo é a fusão do que está
            // definido AQUI com o cadastro global, e desde o #189 esse cadastro é
            // partilhado: outra GC a corrigir um contacto em Bancos Mutuantes muda
            // o que se vê neste processo sem lhe tocar. É o único item, além das
            // contagens do menu, que faz a assinatura reagir a coisas de fora —
            // de propósito, e barato (a tabela tem meia dúzia de linhas).
            $agg(\App\Models\ProposalBankManager::where('proposal_id', $proposal->id)),
            $agg(\App\Models\BankContact::query()),
            // LF-1102: o padrão da gestora atribuída também entra no contacto
            // resolvido; editá-lo na página Bancos Mutuantes muda este processo.
            $agg(\App\Models\UserBankContact::where('user_id', (int) $proposal->credit_manager_id)),
            $sideMenuCounts,
        ]));
    }

    /**
     * Sentinela do detalhe: devolve a assinatura acima em JSON (LF-1087).
     *
     * Deliberadamente minúsculo. É pedido de poucos em poucos segundos por cada
     * detalhe aberto, por isso não pode ser o showDetail inteiro; a página só
     * paga o recarregamento verdadeiro quando há mesmo novidade. `stage` viaja
     * junto apenas para diagnóstico — quem decide é a assinatura.
     *
     * O acesso é o mesmo do detalhe: checkAccess() e a query já filtrada por
     * visibilidade, para isto não virar uma forma de espreitar processos alheios.
     */
    public function detailState($processId)
    {
        $this->checkAccess();

        // Processos mock vivem em sessão e não mudam por baixo de ninguém.
        if (str_starts_with((string) $processId, 'mock_process_')) {
            return response()->json(['revision' => 'mock', 'stage' => null]);
        }

        // Em modo formação só existem processos de exercício: um id real é 404,
        // como no detalhe (e não o 500 do fail-safe). LF-1583: acontece a um
        // separador antigo que continua a sondar depois de o browser entrar como
        // Formando ou de o cargo passar a Formando; a página aberta cala o erro
        // e tenta à próxima.
        if (MockModeService::isMockModeEnabled()) {
            abort(404);
        }

        MockModeService::ensureNotMockMode();

        $scopeQuery = $this->getFilteredProposalsQuery();

        $proposal = Proposal::findByDetailKey($scopeQuery, $processId) ?? abort(404);

        return response()->json([
            'revision' => $this->processStateRevision($proposal, $scopeQuery),
            'stage'    => $proposal->stage,
        ]);
    }

    /**
     * A timeline única do processo (LF-100452): notas, WhatsApp, emails do
     * processo e emails enviados pela plataforma, num só fio com filtros.
     * LF-1469: mais os emails que uma pessoa enviou ao cliente e as respostas
     * do cliente pelo link, juntos aos emails da caixa no filtro «Emails».
     *
     * O acesso ao PROCESSO é o do detalhe (checkAccess + a query filtrada por
     * visibilidade, como a sentinela); o acesso a cada FONTE é o de cada uma —
     * ver ProcessTimeline::allowedSources. Só leitura.
     */
    public function timeline($processId, Request $request)
    {
        $this->checkAccess();

        if (! config('process_timeline.enabled') || str_starts_with((string) $processId, 'mock_process_')) {
            abort(404);
        }
        // Em modo formação só existem processos de exercício: um id real é 404,
        // como no detalhe (e não o 500 do fail-safe).
        if (MockModeService::isMockModeEnabled()) {
            abort(404);
        }

        $user = Auth::user();
        $proposal = Proposal::findByDetailKey($this->getFilteredProposalsQuery(), $processId) ?? abort(404);

        $data = $request->validate([
            'sources'   => 'nullable|array|max:6',
            'sources.*' => 'string|in:note,whatsapp,email,client_email,client_reply,platform,portal_robot,whatsapp_consent',
            'direction' => 'nullable|string|in:' . implode(',', \App\Services\ProcessTimeline\TimelineQuery::DIRECTIONS),
            'person'    => 'nullable|integer|min:1',
            'from'      => 'nullable|date_format:Y-m-d',
            'to'        => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'q'         => 'nullable|string|max:100',
            'limit'     => 'nullable|integer|min:1|max:' . \App\Services\ProcessTimeline\ProcessTimeline::MAX_LIMIT,
            'cursor'    => 'nullable|string|max:200',
        ]);

        $cursor = \App\Services\ProcessTimeline\TimelineQuery::decodeCursor($data['cursor'] ?? null);
        if (($data['cursor'] ?? null) && $cursor === null) {
            abort(422, 'Cursor inválido.');
        }

        $context = new \App\Services\ProcessTimeline\TimelineContext(
            $user,
            $proposal,
            $this->canViewProposalDocuments($proposal),
            ProcessManagementAccess::hidesDocumentPanels($user),
            $this->canViewProposalDocuments($proposal)
                && $this->canEditProposal($proposal, 'upload_document')
                && $proposal->stage !== 'Recusado RGPD',
            $this->canWriteToClient($proposal),
        );

        $query = new \App\Services\ProcessTimeline\TimelineQuery(
            sources: array_values($data['sources'] ?? []),
            direction: $data['direction'] ?? null,
            person: isset($data['person']) ? (int) $data['person'] : null,
            from: $data['from'] ?? null,
            to: $data['to'] ?? null,
            search: isset($data['q']) && trim($data['q']) !== '' ? trim($data['q']) : null,
            limit: (int) ($data['limit'] ?? 25),
            cursor: $cursor,
        );

        $result = \App\Services\ProcessTimeline\ProcessTimeline::page($context, $query);
        $unread = \App\Services\ProcessTimeline\ProcessTimeline::markOwnEmailsRead($context, $result['items']);

        $response = [
            'items'       => $result['items'],
            'next_cursor' => $result['next_cursor'],
            'unread'      => $unread,
        ];

        // O que só a primeira página precisa: as contagens, as fontes visíveis,
        // as pessoas do filtro e o contexto do compositor de email.
        if ($cursor === null) {
            $response['counts'] = $result['counts'];
            $allowed = \App\Services\ProcessTimeline\ProcessTimeline::allowedSources($context);
            $response['sources'] = array_map(fn ($s) => ['key' => $s->key(), 'label' => $s->label()], $allowed);
            // LF-1469: os filtros do ecrã (Notas · WhatsApp · Emails · Automáticos), cada um com as suas fontes.
            $response['chips'] = \App\Services\ProcessTimeline\ProcessTimeline::chips($context);
            $response['people'] = \App\Services\ProcessTimeline\ProcessTimeline::people($context);
            $response['email'] = \App\Support\ProcessEmailAccess::allows($user, $proposal)
                ? ProcessEmailController::composerContext($user, $proposal)
                : null;
            // LF-100456: os emails DA CAIXA DELA que a triagem sugere para
            // este processo, à espera de confirmação (só ela os vê; vazio com
            // a triagem desligada ou sem acesso ao email do processo).
            $response['candidates'] = \App\Support\ProcessEmailAccess::allows($user, $proposal) && $proposal->stage !== 'Recusado RGPD'
                ? \App\Services\ProcessEmail\EmailTriage::timelineCandidates($user, $proposal)
                : [];
            $response['withdrawn'] = $proposal->stage === 'Recusado RGPD';
            // LF-100600: «retirou» só se assinou e depois saiu; senão expirou/não foi dado.
            $response['withdrawn_signed'] = $response['withdrawn'] && Proposal::rgpdClosedRefusalFor((int) $proposal->id) === Proposal::RGPD_CLOSED_REFUSAL_WITHDRAWN;
        }

        return response()->json($response);
    }

    /**
     * LF-100373. Entrada por id para quem só tem o id (notificações guardadas,
     * ferramentas): o id é lido AQUI como id, nunca como número, e o utilizador
     * é reencaminhado para o URL canónico (/processos/detalhe/{número}). O
     * âmbito de visibilidade é o do detalhe: fora dele é 404.
     */
    public function detailById(int $id, Request $request)
    {
        $this->checkAccess();
        MockModeService::ensureNotMockMode();

        $proposal = $this->getFilteredProposalsQuery()->whereKey($id)->firstOrFail();

        $query = $request->getQueryString();

        return redirect()->to(route('process.detail', ['processId' => $proposal->detailKey()]) . ($query ? '?' . $query : ''));
    }

    /**
     * Show proposal detail page
     */
    public function showDetail($processId, Request $request): Response
    {
        $this->checkAccess();

        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // Check if this is a mock process
        if (str_starts_with($processId, 'mock_process_')) {
            if (!MockModeService::isMockModeEnabled() || $user_role != 'Trainee') {
                abort(404);
            }

            $mockProcess = collect(MockModeService::getMockProcesses())->firstWhere('id', $processId);
            if (!$mockProcess || $mockProcess['creator_id'] != $user->id) {
                abort(404);
            }

            // Convert mock process to format expected by frontend
            $firstHolder = $mockProcess['proposal_details']['account_holders'][0] ?? null;
            $accountHolders = $mockProcess['proposal_details']['account_holders'] ?? [];
            $mockDocuments = $mockProcess['documents'] ?? [];

            // Attach documents to account holders
            $accountHoldersWithDocs = array_map(function($holder, $index) use ($mockDocuments) {
                // Use index as ID for mock holders if no ID exists
                $holderId = $holder['id'] ?? 'mock_holder_' . $index;
                $holderDocuments = array_filter($mockDocuments, function($doc) use ($holderId, $index) {
                    $docHolderId = $doc['account_holder_id'] ?? null;
                    return $docHolderId == $holderId ||
                           $docHolderId == $index ||
                           $docHolderId === (string)$index ||
                           $docHolderId == 'mock_holder_' . $index;
                });

                return array_merge($holder, [
                    'id' => $holderId,
                    'holderName' => $holder['name'] ?? $holder['holderName'] ?? 'N/A',
                    'email' => $holder['email'] ?? '',
                    'phone' => $holder['phone'] ?? $holder['phone_number'] ?? '',
                    'phone_number' => $holder['phone'] ?? $holder['phone_number'] ?? '',
                    'whatsapp_opt_in' => (bool) ($holder['whatsapp_opt_in'] ?? false),
                    // Evidence mirrored by updateAccountHolder's mock branch, so
                    // the trainee card reads like the real one.
                    'whatsapp_opt_in_at' => $holder['whatsapp_opt_in_at'] ?? null,
                    'whatsapp_opt_in_by' => $holder['whatsapp_opt_in_by'] ?? null,
                    'whatsapp_opt_in_source' => $holder['whatsapp_opt_in_source'] ?? null,
                    'whatsapp_phone_usable' => \App\Support\PhoneNumber::toE164(
                        $holder['phone'] ?? $holder['phone_number'] ?? null
                    ) !== null,
                    'first_holder' => $holder['first_holder'] ?? ($index === 0),
                    'documents' => array_map(function($doc) {
                        return [
                            'id' => $doc['id'],
                            'name' => $doc['name'],
                            'url' => $doc['url'],
                            'size' => $doc['size'] ?? 0,
                        ];
                    }, array_values($holderDocuments)),
                ]);
            }, $accountHolders, array_keys($accountHolders));

            // Get proposal-level documents (no holder_id)
            $proposalDocuments = array_filter($mockDocuments, function($doc) {
                return empty($doc['account_holder_id']);
            });

            $proposalData = [
                'id' => $mockProcess['id'],
                'number' => null,
                'stage' => $mockProcess['stage'] ?? 'Novo',
                'priority' => $mockProcess['priority'] ?? 'media',
                'pending_side' => $mockProcess['pending_side'] ?? 'Cliente',
                'creator_id' => $mockProcess['creator_id'],
                'created_at' => $mockProcess['created_at'] ?? now()->toDateTimeString(),
                'is_mock' => true,
                'creator' => ['name' => $user->name, 'id' => $user->id],
                'fundingProposal' => [
                    'requested_capital' => $mockProcess['proposal_details']['requested_capital'] ?? null,
                    'loan_capital' => $mockProcess['proposal_details']['loan_capital'] ?? $mockProcess['proposal_details']['requested_capital'] ?? null,
                    'financing_type' => $mockProcess['proposal_details']['financing_type'] ?? null,
                    'notes' => $mockProcess['proposal_details']['notes'] ?? null,
                    'down_payment' => $mockProcess['proposal_details']['down_payment'] ?? null,
                    'accountHolders' => $accountHoldersWithDocs,
                ],
                'documents' => array_map(function($doc) {
                    return [
                        'id' => $doc['id'],
                        'name' => $doc['name'],
                        'url' => $doc['url'],
                        'size' => $doc['size'] ?? 0,
                    ];
                }, array_values($proposalDocuments)),
            ];

            // Generate mock CC documents for account holders
            $ccDocuments = $this->getMockCCDocumentsForProcess($mockProcess['id'], $mockProcess['proposal_details']);

            $sideMenuData = $this->getSideMenuData();

            return Inertia::render('ProcessManagement/Detail', [
                'proposal' => $proposalData,
                'stagePendingSideMap' => Proposal::STAGE_TO_PENDING_SIDE,
                'stages' => $sideMenuData['stages'],
                'issuers' => $sideMenuData['issuers'],
                'showIssuers' => false,
                'canEdit' => false, // Formando users can't edit mock processes
                'canUseDragAndDrop' => false,
                'userRole' => $user_role,
                'isMock' => true,
                'ccDocuments' => $ccDocuments,
            ]);
        }

        // Em modo formação (Formando) só existem os processos de exercício
        // (mock_process_…), tratados acima. Um número ou id real é um processo
        // que ele não tem: 404, como o processo de exercício que não é dele — e
        // não o 500 do fail-safe logo abaixo, que continua lá como segunda
        // defesa. O mesmo que o apagar de documentos (PR #502).
        if (MockModeService::isMockModeEnabled()) {
            abort(404);
        }

        // Fail-safe: Ensure we're NOT in mock mode before database operations
        MockModeService::ensureNotMockMode();

        // LF-100373: by number first, the id only as a legacy fallback - use filtered query
        $baseQuery = $this->getFilteredProposalsQuery();
        $proposal = Proposal::findByDetailKey($baseQuery, $processId) ?? abort(404);
        // LF-100571: a link built from a stored number may carry the id it was
        // issued for; if that number now belongs to another process (the
        // original was deleted and its number reused), refuse rather than open
        // somebody else's process.
        if ($request->filled('id') && (string) $request->query('id') !== (string) $proposal->id) {
            abort(404);
        }
        $proposal->load(['creator', 'assignee']);

        // External users (rede comercial) cannot view client documents in credit processes
        $canViewDocuments = $this->canViewProposalDocuments($proposal);
        // LF-253: quem pode SUBMETER mas não VER (o Consultor no seu próprio
        // processo) recebe só o andaime de categorias/titulares — nenhum
        // ficheiro é carregado nem enviado ao frontend.
        $canUploadDocuments = $this->canEditProposal($proposal, 'upload_document');

        // Load documents for the proposal and account holders
        $proposalDocuments = collect();
        $holderDocuments = [];
        $ccDocuments = [];
        $requiredChecklist = [];
        $sharedChecklist = [];

        if ($canViewDocuments) {
            $proposalDocuments = Document::where('proposal_id', $proposal->id)
                ->whereNull('account_holder_id')
                ->whereNull('policyholder_id')
                ->whereNull('insured_person_id')
                ->get();

            // Required-documents checklist data. The financing type defines the
            // expected documents; we group the actual uploads by slot + holder so
            // each checklist row can show its files / "em falta" status.
            $financingType = $proposal->proposalDetails?->financing_type ?? '';
            // LF-1101: e os pedidos «Outros documentos» deste processo.
            $requiredDocs = \App\Support\FundingDocumentsMode::rowsForProposal($financingType, $proposal->id);
            $slotHolderIds = $proposal->proposalDetails?->accountHolders?->pluck('id') ?? collect();
            // Staging: the credit team only sees uploads the client has actually
            // submitted. Pending uploads (added after the last submission) stay
            // hidden until the client clicks "Submeter" again.
            $slotUploads = Document::where('proposal_id', $proposal->id)
                ->whereNotNull('funding_required_document_id')
                ->whereNotNull('submitted_at')
                // fieldLabel() falls back to a per-document query for the title
                // when the relation is not loaded (lazy loading is off), so
                // labelling the panel would cost one query per file.
                ->with('fundingRequiredDocument')
                ->get()
                ->groupBy(fn ($d) => $d->funding_required_document_id . ':' . ($d->account_holder_id ?? 'null'));
            // Identity documents given at creation. They ride on the CC checklist
            // row because that row is what renders the identification panel before
            // the client submits — so EVERY type has to be here, not just the CC.
            //
            // Passports and títulos de residência used to be filtered out, copying
            // the rule in Proposal::fundingDocumentSlotStates where the filter is
            // right (they do not satisfy the CC requirement). Here the purpose is
            // only to display, and the exclusion made them invisible on the whole
            // page: they carry no funding_required_document_id, so the slot list
            // misses them, and $holderDocuments skips document_type = 'cc', which
            // every identity document has. Nothing showed them anywhere.
            //
            // Legacy docs: null identity_document_type = cc.
            $identityDocsByHolder = Document::whereIn('account_holder_id', $slotHolderIds)
                ->where('document_type', 'cc')
                ->where('is_sensitive', true)
                ->get()
                ->groupBy('account_holder_id');
            // LF-1104: the identity document each holder was registered with.
            $slotHolderTypes = ($proposal->proposalDetails?->accountHolders ?? collect())
                ->mapWithKeys(fn ($h) => [$h->id => \App\Support\HolderIdentity::type($h->identity_document_type)]);

            // One lookup for every uploader the checklist may need (staff slot
            // uploads + identity documents) — feeds the "Carregado por X (cargo)"
            // provenance badge without an N+1.
            $uploaderInfo = User::with('roles')
                ->whereIn('id', $slotUploads->flatten()
                    ->merge($identityDocsByHolder->flatten())
                    ->pluck('created_by')->filter()->unique()->values())
                ->get()
                ->mapWithKeys(fn ($u) => [$u->id => [
                    'name' => $u->name,
                    'role' => self::roleDisplayLabel($u),
                ]]);
            // Documents the credit team filed from the WhatsApp conversation
            // (LF-100371): the provenance badge says they came from the client
            // through WhatsApp, not only who filed them.
            $whatsappDocIds = \App\Models\WhatsAppMessage::where('proposal_id', $proposal->id)
                ->whereIn('media_document_id', $slotUploads->flatten()->pluck('id'))
                ->pluck('media_document_id')
                ->flip();

            $buildChecklistRow = function ($req, $holderId) use ($slotUploads, $identityDocsByHolder, $slotHolderTypes, $proposal, $uploaderInfo, $whatsappDocIds) {
                $key = $req->id . ':' . ($holderId ?? 'null');
                $files = [];

                // CC slot: include the identification given at creation.
                if ($req->isCcSlot() && $holderId) {
                    foreach (($identityDocsByHolder->get($holderId) ?? collect()) as $idDoc) {
                        $idType = $idDoc->identity_document_type ?: 'cc';
                        $files[] = [
                            'id'     => $idDoc->id,
                            'name'   => $idDoc->name,
                            'label'  => $idDoc->identityLabel(),
                            'purged' => $idDoc->purged_at !== null,
                            'review_status' => $idDoc->review_status ?: 'pending',
                            'review_note'   => $idDoc->review_note,
                            // Identification: the side (front/back/single) and the
                            // type let the UI show what is missing and offer the
                            // upload in the right place. Legacy: no type = CC.
                            'document_side' => $idDoc->document_side ?: $idDoc->cc_side,
                            'identity_document_type' => $idType,
                            // A document of another type than the holder's (a
                            // passport of a holder registered with a CC) is shown
                            // here so it is not lost, but it does NOT satisfy the
                            // identity document the client is still asked for, and
                            // so it is not part of the validation cycle either —
                            // the category status below ignores it, and
                            // fundingValidationSummary never picks it up. LF-1104:
                            // the holder's own type (passport for a passport
                            // holder) is the requirement and is validated.
                            'identity_only' => $idType !== ($slotHolderTypes[$holderId] ?? 'cc'),
                            'uploaded_by'      => $uploaderInfo[$idDoc->created_by]['name'] ?? null,
                            'uploaded_by_role' => $uploaderInfo[$idDoc->created_by]['role'] ?? null,
                        ];
                    }
                }

                // Uploads into the slot (client or staff). Two files in the same
                // slot are numbered so they can be told apart — but only when
                // their labels really do collide: a Cartão de Cidadão already
                // names its side (LF-100077), and "Cartão de Cidadão (frente)
                // (1)" would bury the one word that identifies the file.
                $docs = ($slotUploads->get($key) ?? collect())->values();
                // One label per file, computed once: the collision count and the
                // label itself both need it, and it used to be built twice.
                $bases = $docs->map(fn ($d) => $d->fieldLabel() ?: $d->name);
                $labelCounts = $bases->countBy();
                $seen = [];
                foreach ($docs as $i => $d) {
                    $base = $bases[$i];
                    $seen[$base] = ($seen[$base] ?? 0) + 1;
                    $label = $labelCounts[$base] > 1 ? "{$base} ({$seen[$base]})" : $base;
                    $files[] = [
                        'id'         => $d->id,
                        'created_by' => $d->created_by, // não-null = carregado pela staff via "Outros Documentos"
                        'name'   => $label,
                        'label'  => $label,
                        'purged' => $d->purged_at !== null,
                        'review_status' => $d->review_status ?: 'pending',
                        'review_note'   => $d->review_note,
                        // A staff upload NEVER enters the validation cycle (client
                        // decision 19/08): whatever the GC files was emailed to her
                        // by the client, so it is implicitly validated. It shows a
                        // provenance badge ("Carregado por X (cargo)") instead of a
                        // verdict, counts as approved for the category status below,
                        // and never reopens a closed validation.
                        'outside_cycle' => $d->created_by !== null,
                        'uploaded_by'      => $uploaderInfo[$d->created_by]['name'] ?? null,
                        'uploaded_by_role' => $uploaderInfo[$d->created_by]['role'] ?? null,
                        'via_whatsapp'     => $whatsappDocIds->has($d->id),
                    ];
                }

                // Estado agregado da categoria. Documentos de identificação que
                // não são Cartão de Cidadão ficam de fora (identificação em
                // arquivo, não satisfazem o requisito nem entram na validação).
                // Ficheiros da staff (outside_cycle) contam como implicitamente
                // aprovados — o cliente enviou-os por email à GC, por isso nunca
                // ficam "por validar" nem arrastam a categoria (decisão do
                // cliente 19/08).
                $active = array_values(array_filter(
                    $files,
                    fn ($f) => empty($f['purged']) && empty($f['identity_only'])
                ));
                $catStatus = Document::checklistCategoryStatus($files);

                return [
                    'required_document_id' => $req->id,
                    // LF-1650: o pedido do CC (kind 'cc') é o do documento de
                    // identificação do titular; na lista de validação da equipa a
                    // categoria diz o tipo dele (um passaporte não está sob
                    // «Cartão de Cidadão»). Titular CC (ou sem tipo) mantém o título.
                    'title'        => ($req->isCcSlot() && $holderId && ! \App\Support\HolderIdentity::isCc($slotHolderTypes[$holderId] ?? null))
                        ? \App\Support\HolderIdentity::label($slotHolderTypes[$holderId])
                        : $req->title,
                    // O slot do CC reconhece-se pela chave, não pelo título
                    // (editável em admin): a UI desenha-o por lados.
                    'is_cc_slot'   => $req->isCcSlot(),
                    'subtitle'     => $req->subtitle,
                    'order'        => $req->order,
                    'is_per_holder' => (bool) $req->is_per_holder,
                    'is_required'  => (bool) $req->is_required,
                    'files'        => $files,
                    'satisfied'    => !empty($active),
                    'category_status' => $catStatus,
                ];
            };

            // Shared (non-per-holder) required documents — rendered once.
            foreach ($requiredDocs->where('is_per_holder', false) as $req) {
                $sharedChecklist[] = $buildChecklistRow($req, null);
            }

            if ($proposal->proposalDetails && $proposal->proposalDetails->accountHolders) {
                foreach ($proposal->proposalDetails->accountHolders as $holder) {
                    // "Outros documentos" — ad-hoc attachments + a safety net so no
                    // document ever vanishes:
                    //  - docs with no slot link (ad-hoc / legacy processes) always live here;
                    //  - slot docs that the checklist can't show (e.g. the financing
                    //    type changed after upload, so the slot no longer matches) fall
                    //    back here once submitted.
                    // Interim slot uploads on a not-yet-submitted process stay hidden
                    // (the client is still working on them).
                    $currentReqIds = $requiredDocs->pluck('id')->all();
                    $docsSubmittedFlag = $proposal->docs_submitted_at !== null;
                    $holderDocuments[$holder->id] = Document::where('account_holder_id', $holder->id)
                        ->where(function($q) {
                            $q->where('document_type', '!=', 'cc')
                              ->orWhereNull('document_type');
                        })
                        ->where(function ($q) use ($docsSubmittedFlag, $currentReqIds) {
                            $q->whereNull('funding_required_document_id');
                            if ($docsSubmittedFlag) {
                                // Orphaned slot docs (type changed after upload) only
                                // surface here once actually submitted.
                                $q->orWhere(function ($q2) use ($currentReqIds) {
                                    $q2->whereNotIn('funding_required_document_id', $currentReqIds ?: [0])
                                       ->whereNotNull('submitted_at');
                                });
                            }
                        })
                        ->get()
                        ->map(function ($doc) {
                            return [
                                'id' => $doc->id,
                                'name' => $doc->name,
                                'url' => $doc->viewUrl(),
                                'size' => $doc->size,
                                'purged' => $doc->purged_at !== null,
                            ];
                        })
                        ->toArray();

                    // CC documents — identity docs given at creation, PLUS any
                    // Cartão de Cidadão the client uploaded into the CC slot and
                    // already submitted (staging). This keeps the identity section
                    // in sync with the "Documentos pedidos" CC slot.
                    $ccReqId = optional($requiredDocs->first(fn ($r) => $r->isCcSlot()))->id;
                    $holderCCs = Document::where('account_holder_id', $holder->id)
                        ->where(function($q) use ($ccReqId) {
                            // LF-1104: um upload no pedido do CC (com tipo, se for
                            // um passaporte) só entra pelo ramo de baixo, já
                            // submetido — a equipa nunca vê o que o cliente ainda
                            // não submeteu.
                            $q->where(function($id) {
                                $id->whereNull('funding_required_document_id')
                                   ->where(function ($t) {
                                       $t->where('document_type', 'cc')
                                         ->orWhere(function($subQ) {
                                             $subQ->whereNotNull('identity_document_type')
                                                  ->whereIn('identity_document_type', ['cc', 'passport', 'titulo_residencia', 'other']);
                                         });
                                   });
                            });
                            if ($ccReqId) {
                                $q->orWhere(function($u) use ($ccReqId) {
                                    $u->where('funding_required_document_id', $ccReqId)
                                      ->whereNotNull('submitted_at');
                                });
                            }
                        })
                        ->where('is_sensitive', true)
                        ->get()
                        ->map(function ($doc) {
                            $isSlotUpload = $doc->funding_required_document_id !== null;
                            return [
                                'id' => $doc->id,
                                'name' => $doc->name,
                                'size' => $doc->size,
                                'cc_side' => $doc->cc_side,
                                'document_side' => $doc->document_side,
                                'identity_document_type' => $doc->identity_document_type,
                                'is_slot_upload' => $isSlotUpload,
                                // LF-1104: o rótulo diz o tipo (um passaporte não é «Cartão de Cidadão»).
                                'label' => $isSlotUpload
                                    ? \App\Support\HolderIdentity::label($doc->identity_document_type) . ' (enviado pelo cliente)'
                                    : $doc->identityLabel(),
                                'purged' => $doc->purged_at !== null,
                            ];
                        });

                    $ccDocuments[] = [
                        'titular_name' => $holder->name,
                        'titular_type' => 'account_holder',
                        'titular_id' => $holder->id,
                        // Set once identification is stored for this titular, and it
                        // survives deleting the files. Drives both whether the
                        // identification panel shows at all and how many upload slots
                        // it offers (CC = front/back, anything else = single).
                        'identity_document_type' => $holder->identity_document_type,
                        'documents' => $holderCCs,
                    ];

                    // "Documentos pedidos" checklist for this titular (per-holder
                    // required docs). Only meaningful after the client submits —
                    // the frontend gates display on docsSubmitted.
                    $requiredChecklist[$holder->id] = $requiredDocs
                        ->where('is_per_holder', true)
                        ->map(fn ($req) => $buildChecklistRow($req, $holder->id))
                        ->values()
                        ->all();
                }
            }
        } elseif ($canUploadDocuments) {
            // LF-253: o Consultor SUBMETE mas NÃO VÊ. Montamos apenas o andaime
            // das categorias/titulares (para o card "Outros Documentos" saber
            // onde arquivar um upload), com "files" SEMPRE vazio — nenhum
            // documento existente é exposto. O painel de validação e a lista de
            // "Documentos carregados" continuam vedados (canViewDocuments=false).
            $proposal->loadProposalDetails();
            $financingType = $proposal->proposalDetails?->financing_type ?? '';
            $requiredDocs = \App\Support\FundingDocumentsMode::rowsForProposal($financingType, $proposal->id);
            $scaffoldRow = fn ($req) => [
                'required_document_id' => $req->id,
                'title'         => $req->title,
                // Detail.jsx tira o CC das categorias de quem só submete (LF-253)
                // por esta marca — tem de vir também nas linhas-andaime.
                'is_cc_slot'    => $req->isCcSlot(),
                'subtitle'      => $req->subtitle,
                'order'         => $req->order,
                'is_per_holder' => (bool) $req->is_per_holder,
                'is_required'   => (bool) $req->is_required,
                'files'         => [],
                'satisfied'     => false,
                'category_status' => 'nao_submetido',
            ];
            foreach ($requiredDocs->where('is_per_holder', false) as $req) {
                $sharedChecklist[] = $scaffoldRow($req);
            }
            if ($proposal->proposalDetails && $proposal->proposalDetails->accountHolders) {
                foreach ($proposal->proposalDetails->accountHolders as $holder) {
                    $requiredChecklist[$holder->id] = $requiredDocs
                        ->where('is_per_holder', true)
                        ->map($scaffoldRow)
                        ->values()
                        ->all();
                }
            }
        }

        $proposal->loadProposalDetails();

        // Latest RGPD consent snapshot for the detail page so the frontend can
        // pre-warn the user before re-triggering the consent email via the
        // stage selector.
        $latestRgpdConsent = \App\Models\ProposalRgpdConsent::where('proposal_id', $proposal->id)
            ->latest('id')
            ->first();

        // Get supervisor info - don't anonymize.
        // The Gestor(a) de Crédito must never appear as "Superior Hierárquico":
        // she gets her own dedicated card instead. When the creator hangs
        // directly under the GC, the supervisor card climbs past her and shows
        // her own superior (client decision 2026-07-06, replacing the initial
        // N/A behaviour).
        //
        // Base = consultor RESPONSÁVEL (o atribuído; senão o criador). Assim,
        // quando o processo não tem consultor (ex.: veio do formulário do site)
        // mas foi atribuído a alguém, o Superior Hierárquico segue a cadeia do
        // responsável ATUAL, em vez de ficar vazio (cliente 2026-08-14: ao pôr o
        // Paulo Reis como responsável, o João Marques deve ficar superior).
        $creatorUser = $proposal->assignee ?? $proposal->creator;
        $directSupervisor = $creatorUser?->supervisor;

        // Assignment-driven (LF-148): the GC card shows the Gestor(a) de
        // Crédito explicitly assigned to this process. NULL = nobody assigned
        // yet, and the frontend renders "Por atribuir".
        $gcManagerUser = $proposal->credit_manager_id
            ? User::find($proposal->credit_manager_id)
            : null;

        // The Superior Hierárquico card never shows the GC (she has her own
        // card) — when the creator hangs directly under the GC, climb PAST her
        // and show her own superior (e.g. the CEO/Super Gestora) instead.
        $supervisor = $directSupervisor;
        $climbVisited = [];
        while ($supervisor
            && $supervisor->getRoleNames()->first() === 'CreditTeamManager'
            && !in_array($supervisor->id, $climbVisited, true)) {
            $climbVisited[] = $supervisor->id;
            $supervisor = $supervisor->supervisor_id ? User::find($supervisor->supervisor_id) : null;
        }
        $supervisorData = null;
        if ($supervisor) {
            $supervisorRole = Role::where('name', $supervisor->getRoleNames()->first())->first();

            $supervisorData = [
                'id' => $supervisor->id,
                'name' => $supervisor->name,
                'email' => $supervisor->email,
                'phone' => $supervisor->phone_number,
                'role' => $supervisorRole ? $supervisorRole->display_name : null,
            ];

            // LF-289: DE e DDJ da cadeia do responsável, para a Liliana nos
            // pagamentos. Só viajam com o cartão (mesmo público).
            $supervisorData += $this->resolveStructureHeads($creatorUser);
        }

        // Dedicated Gestor(a) de Crédito card (see chain walk above).
        $gcManagerData = null;
        if ($gcManagerUser) {
            $gcRole = Role::where('name', 'CreditTeamManager')->first();
            $gcManagerData = [
                'id'    => $gcManagerUser->id,
                'name'  => $gcManagerUser->name,
                'email' => $gcManagerUser->email,
                'phone' => $gcManagerUser->phone_number,
                'role'  => $gcRole?->display_name ?? 'Gestor(a) de Crédito',
            ];
        }

        // Dedicated Parceiro(a) de Negócio card. The partner is a reusable
        // CONTACT (business_partners), not a user — decisão da reunião de
        // 13/08. NULL = no partner associated yet (the frontend renders
        // "Sem parceiro associado").
        $businessPartnerContact = $proposal->businessPartner;
        $businessPartnerData = null;
        if ($businessPartnerContact) {
            $businessPartnerData = [
                'id'    => $businessPartnerContact->id,
                'name'  => $businessPartnerContact->name,
                'email' => $businessPartnerContact->email,
                'phone' => $businessPartnerContact->phone,
            ];
        }

        // Don't anonymize creator/supervisor - only anonymize account holders (titulares)
        $user_role = Auth::user()->getRoleNames()->first();
        $isCoordinator = ProcessManagementAccess::hidesDocumentPanels($user);

        // LF-100125: a credit process may have NO funding_proposals row (import,
        // failed creation, deleted detail). Resolve the detail ONCE, typed, and
        // build the fundingProposal payload from it — the page must open with
        // an empty list of titulares, never 500 on a null dereference.
        $fundingDetails = $proposal->proposalDetails instanceof FundingProposal
            ? $proposal->proposalDetails
            : null;
        $creatorName = $proposal->creator ? $proposal->creator->name : null;
        $creatorEmail = $proposal->creator ? $proposal->creator->email : null;
        $creatorPhone = $proposal->creator ? $proposal->creator->phone_number : null;

        // Build responsible person data from assignee (null if not yet assigned)
        $responsibleUser = $proposal->assignee;
        $responsibleData = $responsibleUser ? [
            'id' => $responsibleUser->id,
            'name' => $responsibleUser->name,
            'email' => $responsibleUser->email,
            'phone' => $responsibleUser->phone_number,
            'assigned_at' => $proposal->assigned_at
                ? $proposal->assigned_at->format('d-m-Y H:i')
                : null,
        ] : null;

        // Load process notes (comments)
        // Rótulo + código curto (para o avatar) do papel do autor da nota.
        $noteRoleInfo = function ($user) {
            // Cada autor aparece com o seu cargo real (label) e iniciais (code).
            return [
                'label' => self::roleDisplayLabel($user),
                'code' => match ($user?->getRoleNames()->first()) {
                    'CEO' => 'CEO',
                    'CreditManager' => 'SGC',
                    'CreditTeamManager' => 'GC',
                    'Consultant' => 'CO',
                    default => mb_strtoupper(mb_substr($user?->name ?? '?', 0, 2)),
                },
            ];
        };

        $noteRecipientHolders = \App\Services\WhatsAppService::holdersOf($proposal)->keyBy('id');
        // LF-1494: «Sócio-gerente N» on a company process, «1.º/2.º titular» otherwise.
        $holderLabelMap = \App\Support\HolderLabel::forHolders(
            $noteRecipientHolders,
            \App\Support\FinancingType::isCompany(\App\Models\FundingProposal::where('proposal_id', $proposal->id)->value('financing_type'))
        );
        $processNotes = \App\Models\ProcessNote::where('proposal_id', $proposal->id)
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($note) use ($noteRoleInfo, $noteRecipientHolders, $isCoordinator, $holderLabelMap) {
                $info = $noteRoleInfo($note->user);
                return [
                    'id' => $note->id,
                    'note' => $note->note,
                    'assigned_to' => $note->assigned_to,
                    'delivery_channels' => $note->delivery_channels ?? [],
                    // LF-100467: a quem do casal a nota ao cliente foi dirigida.
                    'recipient_label' => ($h = $noteRecipientHolders->get($note->recipient_holder_id))
                        // Coordenadores veem os titulares anonimizados: só o rótulo.
                        ? (($holderLabelMap[$h->id] ?? ($h->first_holder ? '1.º titular' : '2.º titular')) . ($isCoordinator ? '' : ' ' . $h->name))
                        : null,
                    'user' => [
                        'id' => $note->user->id,
                        'name' => $note->user->name,
                        'role_label' => $info['label'],
                        'role_code' => $info['code'],
                    ],
                    'created_at' => $note->created_at->toISOString(),
                    'created_at_formatted' => $note->created_at->format('d-m-Y H:i'),
                ];
            });

        // Mapa de Simulações: the concurrency token and the last-write time in a
        // single aggregate, so the auto-saving card can both guard against a
        // concurrent save and show when the map was last written.
        $simulationMapState = FundingSimulationMap::where('proposal_id', $proposal->id)
            ->selectRaw('MAX(id) as version, MAX(updated_at) as saved_at')
            ->first();

        // Transform proposal data for frontend
        $proposalData = [
            'id' => $proposal->id,
            'number' => $proposal->number,
            'stage' => $proposal->stage,
            'priority' => $proposal->priority,
            'pending_side' => $proposal->pending_side ?? 'Cliente',
            'pending_side_manual' => (bool) $proposal->pending_side_manual,
            'created_at' => $proposal->created_at ? $proposal->created_at->toISOString() : null,
            'created_at_formatted' => $proposal->created_at ? $proposal->created_at->format('d-m-Y H:i') : null,
            'process_notes' => $processNotes,
            'creator' => $proposal->creator ? [
                'id' => $proposal->creator->id,
                'name' => $creatorName,
                'email' => $creatorEmail,
                'phone' => $creatorPhone,
            ] : null,
            'responsible' => $responsibleData,
            'supervisor' => $supervisorData,
            // Gestor(a) de Crédito assigned to this process (dedicated card).
            // null = nobody assigned yet, rendered as "Por atribuir".
            'gcManager' => $gcManagerData,
            'credit_manager_id' => $proposal->credit_manager_id,
            // Parceiro(a) de Negócio associated with this process (dedicated
            // card). null = no partner associated, rendered as "Sem parceiro".
            'businessPartner' => $businessPartnerData,
            'business_partner_id' => $proposal->business_partner_id,
            // Audit trail of GC (re)assignments, newest first — written by
            // updateCreditManager() as ProposalStatusHistory entries. Shown to
            // whoever can assign: CEO, Super Gestor(a) and the DDJ, who needs to
            // see what happened before he reassigns. He only reaches processes in
            // his own structure anyway. The assigned GC herself gets an empty
            // trail, which hides the whole block in the card.
            'gcAssignmentHistory' => (function () use ($proposal) {
                $role = Auth::user()?->getRoleNames()->first();
                if (!in_array($role, ['CEO', 'CreditManager', 'JuniorDistrictDirector'], true)) {
                    return [];
                }

                return ProposalStatusHistory::where('proposal_id', $proposal->id)
                    ->where('description', 'like', 'Gestor(a) de Crédito alterada de %')
                    ->with('user')
                    ->orderByDesc('created_at')
                    ->get()
                    ->map(function ($h) {
                        $from = null;
                        $to = null;
                        if (preg_match('/de «(.*?)» para «(.*?)»/u', $h->description, $m)) {
                            // "Por atribuir" is written into the description as the
                            // placeholder for "no GC yet", and it is also the phrase the
                            // card prints for the process's *current* state. Seeing it
                            // inside a history entry read as a status rather than as
                            // where the process came from — client feedback 2026-07-29.
                            // Normalised to null here so the frontend's single fallback
                            // decides the wording, and rows already stored are covered
                            // too. The description itself is left alone: it is the audit
                            // trail, and rewriting history to fix a label would be wrong.
                            $from = $m[1] === 'Por atribuir' ? null : $m[1];
                            $to = $m[2] === 'Por atribuir' ? null : $m[2];
                        }
                        // Assignments nobody picked by hand — the creator's
                        // default-GC field, or a website submission landing on
                        // the Super Gestor(a). The card shows the distinction so
                        // the row never reads as a deliberate act by whoever
                        // appears on it. The reason itself is not sent: it names
                        // either the creator or the origin, both already visible
                        // on the adjacent cards, and repeating it made the entry
                        // wrap to five lines in a 240px column. It stays on the
                        // stored description if it is ever needed again.
                        $automatic = (bool) preg_match(
                            '/por atribuição automática(?: \(.*?\))?\.?$/u',
                            $h->description
                        );

                        return [
                            'at_formatted' => $h->created_at?->format('d-m-Y H:i'),
                            'by_name'      => $h->user?->name,
                            'from'         => $from,
                            'to'           => $to,
                            'automatic'    => $automatic,
                        ];
                    })->values()->all();
            })(),
            // "GC: {nome}" badge — lets the Super Gestor(a) spot partner-structure
            // processes at a glance (covers creator OR assignee membership).
            'gcTeamName' => $this->gcTeamNameFor($proposal),
            'fundingProposal' => [
                'id' => $fundingDetails?->id,
                'requested_capital' => $fundingDetails?->requested_capital,
                'financing_type' => $fundingDetails?->financing_type,
                // Documentos Exigidos: nothing is asked of the client for this type.
                'documents_paused' => \App\Support\FundingDocumentsMode::paused($fundingDetails?->financing_type),
                // LF-1494: the company of a company-type process (null fields otherwise).
                'company_name' => $fundingDetails?->company_name,
                'company_nif' => $isCoordinator && $fundingDetails?->company_nif ? 'N/A' : $fundingDetails?->company_nif,
                'company_email' => $isCoordinator && $fundingDetails?->company_email ? 'anonymized@example.com' : $fundingDetails?->company_email,
                'notes' => $fundingDetails?->notes,
                'down_payment' => $fundingDetails?->down_payment,
                'loan_capital' => $fundingDetails?->loan_capital ?? $fundingDetails?->requested_capital,
                'acquisition_value' => $fundingDetails?->acquisition_value,
                'acquisition_value_submitted' => $fundingDetails?->acquisition_value_submitted,
                // No detail row → no titulares. The frontend already treats a
                // missing/empty list as "sem titulares" (Detail.jsx `|| []`).
                // First holder first, then in registration order: a company
                // process numbers its managing partners by this order (LF-1494).
                'accountHolders' => ($fundingDetails?->accountHolders ?? collect())
                    ->sortBy([['first_holder', 'desc'], ['id', 'asc']])->values()
                    ->map(function ($holder) use ($holderDocuments, $requiredChecklist, $isCoordinator, $proposal) {
                    // Anonymize holder name for Coordinator
                    $holderName = $holder->name;
                    if ($isCoordinator) {
                        $firstName = explode(' ', $holderName)[0];
                        $holderName = $firstName . ' (Anónimo)';
                    }
                    return [
                        'id' => $holder->id,
                        'name' => $holderName,
                        'email' => $isCoordinator ? 'anonymized@example.com' : $holder->email,
                        'phone' => $isCoordinator ? 'N/A' : $holder->phone_number,
                        'phone_number' => $isCoordinator ? 'N/A' : $holder->phone_number,
                        'whatsapp_opt_in' => (bool) $holder->whatsapp_opt_in,
                        // Evidence for that consent, so the card can say when it
                        // was recorded and by whom instead of only that it is on.
                        'whatsapp_opt_in_at' => $holder->whatsapp_opt_in_at
                            ? \Carbon\Carbon::parse($holder->whatsapp_opt_in_at)->format('d-m-Y H:i')
                            : null,
                        'whatsapp_opt_in_by' => $holder->whatsapp_opt_in_by
                            ? \App\Models\User::find($holder->whatsapp_opt_in_by)?->name
                            : null,
                        // WHERE the consent was given. Needed because _by is null
                        // whenever the client consented himself, and "Registado a
                        // {data}" with no author reads as "registado por ninguém".
                        'whatsapp_opt_in_source' => $holder->whatsapp_opt_in_source,
                        // Would the channel actually be able to write to this
                        // number? Computed at render time and never stored: the
                        // RGPD page lets the client rewrite his phone, so a usable
                        // number can stop being one (and the other way round).
                        // Without this, a holder who authorised WhatsApp with an
                        // unusable number looks identical to one who is reachable.
                        'whatsapp_phone_usable' => \App\Support\PhoneNumber::toE164($holder->phone_number) !== null,
                        // What the two "Reenviar" buttons would ACTUALLY send.
                        // Both fire email + WhatsApp, and until now the page said
                        // neither before the click nor after it, so the gestor
                        // could not tell whether the client got one message or
                        // two. Computed by WhatsAppService from the same gates
                        // the send uses — see deliveryPreviewFor().
                        'rgpd_resend_delivery' => \App\Services\WhatsAppService::deliveryPreviewFor(
                            'rgpd_consent_request', $holder, $proposal
                        ),
                        'docs_resend_delivery' => \App\Services\WhatsAppService::deliveryPreviewFor(
                            'funding_documents_request', $holder, $proposal
                        ),
                        'nif' => $isCoordinator ? 'N/A' : $holder->nif,
                        // LF-100916/LF-100918: masked like nif/phone; the save keeps the
                        // stored value for these roles (updateAccountHolder).
                        'birth_date' => $isCoordinator ? null : $holder->birth_date,
                        'first_holder' => $holder->first_holder,
                        // Set only for a titular added to a process already
                        // running (LF-100084) — his RGPD and documents are dated
                        // from here, not from the start of the process.
                        'added_at_formatted' => $holder->added_at?->format('d-m-Y H:i'),
                        'added_by_name' => $holder->added_at ? $holder->addedBy()->first()?->name : null,
                        'documents' => $holderDocuments[$holder->id] ?? [],
                        'required_documents' => $requiredChecklist[$holder->id] ?? [],
                        // Any document belonging to this titular (identity + slot +
                        // ad-hoc) — drives the "Descarregar todos" button.
                        'has_documents' => Document::where('account_holder_id', $holder->id)->exists(),
                    ];
                })->toArray(),
            ],
            // Legacy singular snapshot for any callers still reading it.
            'rgpdConsent' => $latestRgpdConsent ? [
                'sent_at' => $latestRgpdConsent->sent_at?->toIso8601String(),
                'sent_at_formatted' => $latestRgpdConsent->sent_at?->format('d-m-Y H:i'),
                'signed_at' => $latestRgpdConsent->signed_at?->toIso8601String(),
                'signed_at_formatted' => $latestRgpdConsent->signed_at?->format('d-m-Y H:i'),
                'rejected_at' => $latestRgpdConsent->rejected_at?->toIso8601String(),
                'rejected_at_formatted' => $latestRgpdConsent->rejected_at?->format('d-m-Y H:i'),
                'rejected_explicit' => $latestRgpdConsent->rejected_at !== null
                    && $latestRgpdConsent->rejected_ip !== null,
                // Same ordering as the per-holder status above: a withdrawal
                // keeps signed_at, so it has to be asked about last.
                'status' => $latestRgpdConsent->rejected_at
                    ? 'rejected'
                    : ($latestRgpdConsent->signed_at ? 'signed' : 'pending'),
            ] : null,
            // Discriminates between the three ways a proposal can end in
            // 'Recusado RGPD'. Looks at every consent on the proposal — not
            // just the latest — because in a two-holder setup only the one
            // that withdrew has rejected_at set.
            'rgpdRejectionKind' => (function () use ($proposal) {
                if ($proposal->stage !== 'Recusado RGPD') {
                    return null;
                }
                $rejected = \App\Models\ProposalRgpdConsent::where('proposal_id', $proposal->id)
                    ->whereNotNull('rejected_at')
                    ->latest('rejected_at')
                    ->first();
                if (!$rejected) {
                    return null;
                }
                // Withdrew after signing → signed_at and rejected_at both set.
                if ($rejected->signed_at !== null) {
                    return 'withdrawn_post_acceptance';
                }
                // Explicit refusal before signing → rejected_ip is captured.
                if ($rejected->rejected_ip !== null) {
                    return 'rejected_pre_acceptance';
                }
                // Cron-driven timeout after 7 days.
                return 'expired_timeout';
            })(),
            // #691 F3: the EFFECTIVE «Extrair dados do CC» capability — the
            // feature flag and, per titular, the same consent rule the OCR
            // endpoints enforce (null = allowed, else the pt-PT reason).
            // Permissions stay on the page (effectivePermissions).
            'citizenCardOcr' => (function () use ($proposal) {
                $enabled = \App\Services\CitizenCard\CitizenCardExtractionService::enabled();
                $holders = [];
                // LF-1556 — per titular, whether «Extrair dados do CC» still has
                // something to do (a field to fill, or a CC not yet checked).
                $review = [];
                $details = $proposal->proposalDetails;
                if ($enabled && $details instanceof \App\Models\FundingProposal) {
                    foreach ($details->accountHolders ?? collect() as $holder) {
                        $holders[$holder->id] = $proposal->citizenCardOcrConsentRefusal((int) $holder->id);
                        if (\App\Support\CitizenCardHolderReview::enabled()) {
                            $review[$holder->id] = \App\Support\CitizenCardHolderReview::needed($proposal, $holder);
                        }
                    }
                }

                // Without the emission flag the prop is exactly what #691 sends
                // (no map: the page offers the button as before).
                return ['enabled' => $enabled, 'holders' => (object) $holders]
                    + (\App\Support\CitizenCardHolderReview::enabled() ? ['review' => (object) $review] : []);
            })(),
            // One entry per account holder. Frontend uses this to render the
            // per-holder status pill + resend button.
            'rgpdConsentsByHolder' =>(function () use ($proposal, $isCoordinator, $requiredChecklist, $sharedChecklist, $canViewDocuments) {
                $details = $proposal->proposalDetails;
                if (!$details) {
                    return [];
                }

                $holders = $details->accountHolders ?? collect();
                // Active consents (non-superseded) take priority over superseded ones,
                // so we can still surface a "superseded" state for holders whose only
                // consent got invalidated by an email edit.
                $allConsents = \App\Models\ProposalRgpdConsent::where('proposal_id', $proposal->id)
                    ->latest('id')
                    ->get()
                    ->groupBy('account_holder_id');

                // LF-1476: a prova vai para os bancos e identifica o
                // intermediário de crédito registado e a gestora de crédito
                // atribuída — nunca o consultor (não é intermediário de crédito).
                $creditManagerName = $proposal->credit_manager_id
                    ? \App\Models\User::whereKey($proposal->credit_manager_id)->value('name')
                    : null;

                // GC process number the XD stamps in the title ("Processo N° GC …").
                // The NUMBER, not the primary key: `number` is what the page
                // header, the bank subject token and the client's own
                // confirmation email all show. Printing the id here made the
                // legal proof say "GC 284" for a process everyone else — the
                // client included — calls 5048. Falls back to the id only for a
                // legacy row that never got numbered.
                $processGc = $proposal->number ?? $proposal->id;

                // The OPERATIONAL marketing state, for the consents on this
                // process (LF-100128). The column on the consent row is the Art. 7
                // evidence of what was answered at signing and is never rewritten;
                // this is what the person can act on afterwards — the register
                // that holds the unsubscribe token. Showing both side by side is
                // what stops the two stores from silently disagreeing.
                //
                // Keyed by the morph FK, not by email: a withdrawal anonymises
                // client_email, and an email lookup would go blind exactly when
                // the withdrawal is the thing worth showing. One query.
                $marketingRegistry = \App\Models\MarketingConsent::query()
                    ->where('consentable_type', (new \App\Models\ProposalRgpdConsent)->getMorphClass())
                    ->whereIn('consentable_id', $allConsents->flatten()->pluck('id'))
                    ->get()
                    ->keyBy('consentable_id');
                // Reuse the already-fetched $details rather than re-resolving the
                // proposalDetails relation.
                $financingType = $details->financing_type;

                // LF-1494: on a company process every holder is a managing
                // partner, numbered in the order they were registered.
                $isCompany = \App\Support\FinancingType::isCompany($financingType);
                $holders = $holders->sortBy([['first_holder', 'desc'], ['id', 'asc']])->values();

                return $holders->map(function ($holder, $index) use ($allConsents, $isCoordinator, $proposal, $requiredChecklist, $sharedChecklist, $canViewDocuments, $creditManagerName, $processGc, $financingType, $marketingRegistry, $isCompany) {
                    $holderLabel = $isCompany
                        ? 'Sócio-gerente ' . ($index + 1)
                        : ($holder->first_holder ? '1º Titular' : '2º Titular');
                    $holderConsents = $allConsents->get($holder->id) ?? collect();
                    $consent = $holderConsents->firstWhere('superseded_at', null)
                        ?? $holderConsents->first();

                    if (!$consent) {
                        return [
                            'account_holder_id' => $holder->id,
                            'holder_name'       => $holder->name,
                            'is_first_holder'   => (bool) $holder->first_holder,
                            'holder_label'      => $holderLabel,
                            'status'            => 'missing',
                            'sent_at_formatted' => null,
                            'signed_at_formatted' => null,
                            'rejected_at_formatted' => null,
                            'rejected_explicit' => false,
                            'proof'             => null,
                        ];
                    }

                    // rejected_at BEFORE signed_at: a post-acceptance
                    // withdrawal deliberately keeps signed_at as the legal
                    // proof that the acceptance happened, so a withdrawn
                    // consent carries both stamps. Asking about signed_at
                    // first made the rejected branch unreachable and the
                    // holder card read "RGPD aceite" on a process the banner
                    // above it reported as refused.
                    if ($consent->rejected_at) {
                        $status = 'rejected';
                    } elseif ($consent->signed_at) {
                        $status = 'signed';
                    } elseif ($consent->superseded_at) {
                        $status = 'superseded';
                    } elseif ($consent->sent_at === null) {
                        $status = 'email_invalid';
                    } else {
                        $status = 'pending';
                    }

                    // Proof-of-consent snapshot, only relevant once signed.
                    // Coordinator roles see PII anonymized — same rule applied to
                    // accountHolders above. signed_ip/signed_user_agent stay in
                    // the DB for audit but aren't surfaced to the UI.
                    $proof = $consent->signed_at ? [
                        'client_name'  => $isCoordinator ? 'Titular' : $consent->client_name,
                        'client_email' => $isCoordinator ? 'anonymized@example.com' : $consent->client_email,
                        'client_nif'   => $isCoordinator ? 'N/A' : $consent->client_nif,
                        'client_phone' => $isCoordinator ? 'N/A' : $consent->client_phone,
                        // LF-1494: the company this managing partner signed for,
                        // as frozen at signing. Null on a private-person process.
                        'company' => (function () use ($proposal, $consent, $isCoordinator) {
                            // companyFor() reuses the already loaded details.
                            $company = \App\Models\ProposalRgpdConsent::companyFor($proposal, $consent);
                            if ($company && $isCoordinator) {
                                $company['nif'] = 'N/A';
                                $company['email'] = 'anonymized@example.com';
                            }

                            return $company;
                        })(),
                        // Header fields for the branded proof document (LF-225 XD).
                        'process_gc'      => $processGc,
                        'credit_manager_name' => $creditManagerName,
                        'financing_type'  => $financingType,
                        'signed_at_formatted' => $consent->signed_at?->format('d-m-Y H:i:s'),
                        // Granular marketing consent — the REAL recorded value:
                        // true → "Autorizado", false → "Não Autorizado",
                        // null → "Não recolhido" (consent predates the feature).
                        // Not a fabricated static row; reads what the client
                        // actually answered at signing time.
                        'marketing_consent' => $consent->marketing_consent,
                        // O estado operacional do mesmo consentimento, do registo
                        // de marketing (LF-100128). A coluna acima diz o que foi
                        // respondido na assinatura e não se reescreve; isto diz o
                        // que vale hoje. Vence sempre o mais recente no tempo —
                        // uma retirada posterior não pode perder para um
                        // consentimento anterior — e é por isto que a prova nunca
                        // afirma o contrário do que o registo diz.
                        'marketing_registry' => (function () use ($consent, $marketingRegistry) {
                            $row = $marketingRegistry->get($consent->id);
                            if (!$row) {
                                return null;
                            }

                            return [
                                'consented_at_formatted' => $row->consented_at?->format('d-m-Y H:i'),
                                'confirmed_at_formatted' => $row->confirmed_at?->format('d-m-Y H:i'),
                                'withdrawn_at_formatted' => $row->withdrawn_at?->format('d-m-Y H:i'),
                            ];
                        })(),
                        // Documentos abrangidos por este consentimento: os documentos
                        // exigidos do tipo de financiamento (âmbito conhecido à partida,
                        // mesmo antes da submissão) + os partilhados. Vista ao vivo —
                        // mostra os ficheiros reais assim que o cliente os submete.
                        // LF-253: só para quem pode VER os documentos. Sem esta
                        // guarda, o Consultor (que só recebe o andaime de
                        // categorias com files vazio) veria a prova a marcar tudo
                        // como "em falta", mesmo com o cliente a ter submetido.
                        // LF-1494: a type whose documents are paused has no list
                        // of its own; the checklist above falls back to another
                        // type's, which must not reach a proof sent to banks.
                        'documents' => $canViewDocuments && !\App\Support\FundingDocumentsMode::paused($financingType)
                            ? collect($sharedChecklist)
                                ->merge($requiredChecklist[$holder->id] ?? [])
                                ->sortBy('order')
                                ->map(function ($row) use ($isCoordinator) {
                                    // Purgados (retirada RGPD) deixam de ser tratados → fora da prova.
                                    $liveFiles = array_values(array_filter(
                                        $row['files'] ?? [],
                                        fn ($f) => empty($f['purged'])
                                    ));
                                    return [
                                        'title'     => $row['title'],
                                        'satisfied' => !empty($liveFiles),
                                        // Nomes de ficheiro podem conter PII → ocultos para
                                        // coordenadores, que só veem se foi entregue.
                                        'files'     => $isCoordinator
                                            ? []
                                            : array_map(fn ($f) => $f['name'], $liveFiles),
                                    ];
                                })
                                ->values()
                                ->all()
                            : [],
                        'docs_submitted' => $proposal->docs_submitted_at !== null,
                        'docs_submitted_at_formatted' => $proposal->docs_submitted_at?->format('d-m-Y H:i'),
                        // LF-1494: section 5 says the list is still to come.
                        'documents_paused' => \App\Support\FundingDocumentsMode::paused($financingType),
                    ] : null;

                    return [
                        'account_holder_id'     => $holder->id,
                        'holder_name'           => $holder->name,
                        'is_first_holder'       => (bool) $holder->first_holder,
                        'holder_label'          => $holderLabel,
                        'status'                => $status,
                        'sent_at_formatted'     => $consent->sent_at?->format('d-m-Y H:i'),
                        'signed_at_formatted'   => $consent->signed_at?->format('d-m-Y H:i'),
                        'rejected_at_formatted' => $consent->rejected_at?->format('d-m-Y H:i'),
                        'rejected_explicit'     => $consent->rejected_at !== null
                            && $consent->rejected_ip !== null,
                        'proof'                 => $proof,
                    ];
                })->values()->toArray();
            })(),
            // The docs-request payload (including the public URL with the
            // upload token) carries client-side PII access — it shares the
            // visibility rule with the other proposal documents instead of
            // leaking into the Inertia payload of every staff role.
            // LF-1460 — o pedido dos documentos do imóvel (avaliação bancária)
            // e o estado «Avaliação pedida em <data>». As flags can_* vêm das
            // MESMAS funções que as rotas usam, para o botão e a recusa não
            // poderem divergir.
            'propertyDocsRequest' => (function () use ($proposal, $canViewDocuments) {
                if (!$canViewDocuments || (int) $proposal->business_sector_id !== 2) {
                    return null;
                }
                $service = \App\Services\PropertyDocumentRequestService::class;
                $canManage = $this->canManageDocsValidation($proposal);
                $requestRefusal = $service::requestRefusal($proposal);
                $remindRefusal = $service::remindRefusal($proposal);
                $valuationRefusal = $service::valuationRefusal($proposal);
                $valuationBy = $proposal->property_valuation_requested_by
                    ? User::find($proposal->property_valuation_requested_by)
                    : null;

                return [
                    // LF-1494: a paused type has a property but no document panel yet.
                    'applies'                => \App\Support\FinancingType::involvesProperty($proposal->proposalDetails?->financing_type)
                        && !\App\Support\FundingDocumentsMode::paused($proposal->proposalDetails?->financing_type),
                    'auto_enabled'           => $service::autoRequestEnabled(),
                    'requested_at_formatted' => $proposal->property_docs_requested_at?->format('d-m-Y H:i'),
                    'send_failed'            => (bool) $proposal->property_docs_request_send_failed,
                    'submitted_at_formatted' => $proposal->property_docs_submitted_at?->format('d-m-Y H:i'),
                    'valuation_requested_at_formatted' => $proposal->property_valuation_requested_at?->copy()->setTimezone(Proposal::DOCS_WINDOW_TIMEZONE)->format('d-m-Y'),
                    'valuation_requested_by_name'      => $valuationBy?->name,
                    'can_request'            => $canManage && $requestRefusal === null,
                    'request_refusal'        => $requestRefusal,
                    'can_remind'             => $canManage && $remindRefusal === null,
                    'remind_refusal'         => $remindRefusal,
                    'can_mark_valuation'     => $canManage && $valuationRefusal === null,
                    'can_upload'             => $canManage && $service::staffUploadRefusal($proposal) === null,
                    'valuation_requested_on' => $proposal->property_valuation_requested_at?->copy()->setTimezone(Proposal::DOCS_WINDOW_TIMEZONE)->format('Y-m-d'),
                    'today'                  => now(Proposal::DOCS_WINDOW_TIMEZONE)->toDateString(),
                    'missing_documents'      => $proposal->property_docs_requested_at ? $service::missingRequired($proposal) : [],
                    'slots'                  => collect($service::slotStates($proposal))->map(fn ($state) => [
                        'required_document_id' => $state['slot']->id,
                        'title'                => $state['slot']->title,
                        'subtitle'             => $state['slot']->subtitle,
                        'is_required'          => (bool) $state['slot']->is_required,
                        'files'                => $state['files']->map(fn ($doc) => [
                            'id'      => $doc->id,
                            'name'    => $doc->name,
                            'url'     => $doc->viewUrl(),
                            'size'    => $doc->size,
                            'purged'  => $doc->purged_at !== null,
                            'uploaded_at_formatted' => $doc->created_at?->format('d-m-Y H:i'),
                        ])->values()->all(),
                    ])->values()->all(),
                ];
            })(),
            'docsRequest' => (function () use ($proposal, $canViewDocuments) {
                if (!$canViewDocuments) {
                    return null;
                }
                $rejectedByUser = $proposal->docs_last_rejection_by_user_id
                    ? \App\Models\User::find($proposal->docs_last_rejection_by_user_id)
                    : null;
                // First holder — the single recipient of every client email on
                // a funding process (one token per proposal, sent to him).
                $docsFirstHolder = $proposal->proposalDetails instanceof FundingProposal
                    ? ($proposal->proposalDetails->accountHolders()->where('first_holder', true)->first()
                        ?? $proposal->proposalDetails->accountHolders()->first())
                    : null;
                // Full rejection history (each "devolver ao cliente"), newest first.
                // reject() records one ProposalStatusHistory row per rejection with
                // the note embedded in the description.
                $rejectionHistory = ProposalStatusHistory::where('proposal_id', $proposal->id)
                    ->where('description', 'like', 'Documentação rejeitada%')
                    ->with('user')
                    ->orderByDesc('created_at')
                    ->get()
                    ->map(fn ($h) => [
                        'at_formatted' => $h->created_at?->format('d-m-Y H:i'),
                        'by_name'      => $h->user?->name,
                        'note'         => \Illuminate\Support\Str::after($h->description, 'Nota: '),
                    ])->values()->all();
                // Every time the client pressed "Submeter documentos", newest first.
                // submitForReview() writes one row per submission (first one and
                // each re-submission), with the slot count in the description.
                $submissionHistory = ProposalStatusHistory::where('proposal_id', $proposal->id)
                    ->where(function ($q) {
                        $q->where('description', 'like', 'Cliente submeteu documenta%')
                          ->orWhere('description', 'like', 'Cliente adicionou mais documentos%');
                    })
                    ->orderByDesc('created_at')
                    ->get()
                    ->map(function ($h) {
                        preg_match('/\((\d+\/\d+)\)/', $h->description, $counts);
                        $isFirst = str_starts_with($h->description, 'Cliente submeteu');
                        return [
                            'date'  => $h->created_at?->format('d-m-Y H:i'),
                            'label' => ($isFirst ? 'Submissão inicial' : 'Nova submissão')
                                . (isset($counts[1]) ? " — {$counts[1]} documentos" : ''),
                        ];
                    })->values()->all();
                // Who took a copy of the client's documents, newest first.
                // History rows only ever reach the UI through these LIKE
                // filters, so without this the audit trail would be written and
                // never seen.
                $downloadHistory = ProposalStatusHistory::where('proposal_id', $proposal->id)
                    ->where(function ($q) {
                        $q->where('description', 'like', '%documentos descarregados%')
                          ->orWhere('description', 'like', '%documento descarregado%');
                    })
                    ->with('user')
                    ->orderByDesc('created_at')
                    ->get()
                    ->map(function ($h) {
                        preg_match('/^(\d+) /', $h->description, $m);
                        return [
                            'date'    => $h->created_at?->format('d-m-Y H:i'),
                            'by_name' => $h->user?->name,
                            'count'   => isset($m[1]) ? (int) $m[1] : null,
                        ];
                    })->values()->all();
                return [
                    'rejection_history'           => $rejectionHistory,
                    'submission_history'          => $submissionHistory,
                    'download_history'            => $downloadHistory,
                    // Boolean only — the actual token never leaves the backend
                    // (it's a sensitive credential that should only live in
                    // the client's inbox). The UI uses `has_token` to decide
                    // whether to show the resend button + status messages.
                    'has_token'                   => !empty($proposal->docs_request_token),
                    // Whether RGPD is currently accepted by all holders. The UI uses
                    // this to only offer a docs-request resend when consent is live.
                    'rgpd_accepted'               => $proposal->rgpdFullyAccepted(),
                    // LF-100450: past «Documentos requisitados» the resend asks
                    // the gestora whether to also send the process back.
                    'resend_asks_stage'           => Proposal::stageIsPastDocsRequested($proposal->stage)
                        && $this->canEditProposal($proposal, 'stage')
                        // LF-100493: o mesmo predicado do servidor — não se oferece o que ele recusa.
                        && $this->bankPhaseCreditRefusal($proposal) === null,
                    // LF-1460: para lá da fase documental só se reenvia devolvendo.
                    'analysis_closed'             => $proposal->analysisDocsClosedByStage(),
                    // LF-100475 — documentos ligados à lista de outro tipo (mudança de
                    // tipo sem reenvio): o tipo antigo, e se este utilizador pode
                    // reparar com «Reenviar e devolver».
                    'slots_type_mismatch'         => $slotsTypeMismatch = \App\Services\FundingDocumentRequestService::mismatchedSlotType($proposal),
                    'can_repair_slots'            => $slotsTypeMismatch !== null
                        && !empty($proposal->docs_request_token)
                        && !in_array($proposal->stage, Proposal::CLOSED_STAGES, true)
                        && $this->canEditProposal($proposal, 'edit_holder')
                        && $this->canEditProposal($proposal, 'stage')
                        && $this->bankPhaseCreditRefusal($proposal) === null
                        && $proposal->rgpdFullyAccepted(),
                    // O motivo verdadeiro quando não se pode reparar (null = pode, ou não há nada a reparar).
                    'repair_slots_blocked_reason' => $slotsTypeMismatch === null ? null : match (true) {
                        in_array($proposal->stage, Proposal::CLOSED_STAGES, true) => 'O processo está encerrado.',
                        empty($proposal->docs_request_token) => 'O pedido de documentos ainda não foi enviado.',
                        !$proposal->rgpdFullyAccepted() => 'O RGPD não está aceite por todos os titulares.',
                        $this->bankPhaseCreditRefusal($proposal) !== null => self::TYPE_CHANGE_BANK_STAGE_REFUSAL,
                        !$this->canEditProposal($proposal, 'edit_holder') || !$this->canEditProposal($proposal, 'stage') => 'Só a gestão de crédito o pode corrigir.',
                        default => null,
                    },
                    'sent_at_formatted'           => $proposal->docs_request_sent_at?->format('d-m-Y H:i'),
                    'send_failed'                 => (bool) $proposal->docs_request_send_failed,
                    'submitted_at_formatted'      => $proposal->docs_submitted_at?->format('d-m-Y H:i'),
                    'approved_at_formatted'       => $proposal->docs_approved_at?->format('d-m-Y H:i'),
                    'last_rejection_at_formatted' => $proposal->docs_last_rejection_at?->format('d-m-Y H:i'),
                    'last_rejection_note'         => $proposal->docs_last_rejection_note,
                    'last_rejection_by_name'      => $rejectedByUser?->name,
                    'can_validate'                => $this->canManageDocsValidation($proposal),
                    // LF-1101 — os pedidos «Outros documentos» e se a gestora os pode gerir.
                    'extra_requests'              => \App\Services\FundingExtraDocumentRequestService::panelPayload(
                        $proposal,
                        $this->canManageDocsValidation($proposal) && $this->canEditProposal($proposal, 'upload_document')
                    ),
                    // The stage the approval will leave the process in, so the
                    // confirmation dialog names it (LF-1097: a post-approval
                    // invalidation restores the stage it took the process from).
                    'stage_after_approval'        => \App\Services\FundingDocumentRequestService::stageAfterApproval($proposal),
                    // LF-100442 — null when the "advance without the client"
                    // action is not on offer (another stage, already submitted);
                    // otherwise its blocker (null = ready). LF-1516: a missing
                    // document is a blocker too, with the list in `missing`.
                    'advanced_by_team'            => \App\Services\FundingDocumentRequestService::advancedByTeam($proposal),
                    'staff_advance'               => $this->canManageDocsValidation($proposal)
                        ? \App\Services\FundingDocumentRequestService::staffAdvanceState($proposal)
                        : null,
                    // What the client still owes, in the exact words the
                    // reminder email uses — the panel shows the same list in
                    // the confirmation dialog so nobody sends blind.
                    'missing_documents'           => array_map(
                        fn ($slot) => $slot['label'],
                        $proposal->fundingMissingDocumentSlots(true)
                    ),
                    // LF-1461: the banner/panel «Lembrar cliente» is offered only
                    // when sendDocsReminder() would not refuse — same guards.
                    'can_remind'                  => $this->canManageDocsValidation($proposal)
                        && !empty($proposal->docs_request_token)
                        && !in_array($proposal->stage, Proposal::COMPLETED_STAGES, true)
                        && !$proposal->docs_approved_at
                        && !(!$proposal->docs_submitted_at && $proposal->docs_last_rejection_at)
                        && $proposal->rgpdFullyAccepted()
                        && $proposal->fundingMissingDocumentSlots(true) !== []
                        && $docsFirstHolder && filter_var($docsFirstHolder->email, FILTER_VALIDATE_EMAIL) !== false,
                    // Recipient of every client-facing email on this process.
                    'client_name'                 => $docsFirstHolder?->name,
                    'client_email'                => $docsFirstHolder?->email,
                    'reminder_sent_today'         => \App\Models\ProposalEmailLog::where('dedupe_key',
                        'docs_manual_reminder:proposal:' . $proposal->id . ':date:' . today()->format('Ymd'))->exists(),
                    'last_reminder_at_formatted'  => \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)
                        ->where('email_type_key', 'funding_documents_reminder')
                        ->latest('sent_at')->first()?->sent_at?->format('d-m-Y H:i'),
                ];
            })(),
            // Legacy processes (no RGPD consent records) aren't driven by the
            // online docs flow, so the auto-managed docs stages can be set manually.
            'isLegacyProcess' => !$proposal->isManagedByOnlineDocsFlow(),
            // History of funding-detail changes (financing type + Valor de Aquisição),
            // newest first, for the detail page. Each edit writes an entry starting
            // with "Tipo de financiamento alterado de «X» para «Y»" or
            // "Valor de Aquisição alterado de «X» para «Y»".
            'typeChangeHistory' => (function () use ($proposal) {
                return ProposalStatusHistory::where('proposal_id', $proposal->id)
                    ->where(function ($q) {
                        $q->where('description', 'like', 'Tipo de financiamento alterado de %')
                          ->orWhere('description', 'like', 'Valor de Aquisição alterado de %');
                    })
                    ->with('user')
                    ->orderByDesc('created_at')
                    ->get()
                    ->map(function ($h) {
                        $from = null;
                        $to = null;
                        if (preg_match('/de «(.*?)» para «(.*?)»/u', $h->description, $m)) {
                            $from = $m[1];
                            $to = $m[2];
                        }
                        return [
                            'at_formatted' => $h->created_at?->format('d-m-Y H:i'),
                            'by_name'      => $h->user?->name,
                            'label'        => str_starts_with($h->description, 'Valor de Aquisição') ? 'Valor de Aquisição' : 'Tipo de financiamento',
                            'from'         => $from,
                            'to'           => $to,
                            'resent'       => str_contains($h->description, 'reenviado'),
                        ];
                    })->values()->all();
            })(),
            'documents' => $proposalDocuments->map(function ($doc) {
                return [
                    'id' => $doc->id,
                    'name' => $doc->name,
                    'url' => $doc->viewUrl(),
                    'size' => $doc->size,
                ];
            })->toArray(),
            // Registry of every email sent for this process (written by the
            // NotificationSent listener). Type keys are resolved to their
            // human names via the email_notification_types table.
            'emailLogs' => (function () use ($proposal) {
                $logs = \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)
                    ->orderByDesc('sent_at')
                    ->limit(200)
                    ->get();
                // LF-1133: as linhas de falha guardam o tipo que TENTARAM ser
                // em context.attempted_type_key — resolve-se o nome desse.
                $attemptedKeys = $logs->map(fn ($l) => $l->context['attempted_type_key'] ?? null)->filter();
                $typeNames = \App\Models\EmailNotificationType::whereIn(
                    'key',
                    $logs->pluck('email_type_key')->merge($attemptedKeys)->unique()
                )->pluck('name', 'key')->all();
                // Alguns emails são registados diretamente (não via
                // email_notification_types), logo não têm nome nessa tabela.
                // Damos-lhes um rótulo legível; qualquer outra key desconhecida
                // é humanizada para nunca aparecer em snake_case cru.
                $fallbackNames = [
                    'documents_sent_to_bank' => 'Documentação enviada ao banco',
                    'client_report_sent'     => 'Relatório enviado ao cliente',
                    self::BANK_EMAIL_FAILED_TYPE => 'Envio ao banco falhou',
                    \App\Models\ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE => 'Envio ao cliente falhou',
                    // As chaves da LF-100230 continuam mapeadas: as linhas que
                    // ela já escreveu ficam na tabela e, sem rótulo, passariam
                    // a aparecer em snake_case humanizado. Envios NOVOS usam a
                    // maquinaria da LF-1133 (CLIENT_EMAIL_FAILED_TYPE).
                    self::PROCESS_NOTE_EMAIL_TYPE => 'Nota do processo enviada',
                    self::PROCESS_NOTE_EMAIL_FAILED_TYPE => 'Nota do processo NÃO enviada',
                ];
                $nameFor = fn (string $key) => $typeNames[$key]
                    ?? $fallbackNames[$key]
                    ?? \Illuminate\Support\Str::headline($key);
                return $logs->map(fn ($log) => [
                    'id'                => $log->id,
                    'type_key'          => $log->email_type_key,
                    // Um envio ao cliente que falhou lê-se pelo que devia ter
                    // sido: «Envio ao cliente falhou — Pedido de Documentos».
                    // LF-100438: o tipo desligado lê-se «Não enviado», não «falhou».
                    'type_name'         => $log->email_type_key === \App\Models\ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE
                        ? \App\Models\ProposalEmailLog::failedRowTitle($log, $typeNames)
                        : $nameFor($log->email_type_key),
                    // Porque não saiu (mensagem do relay / endereço inválido)
                    // e quantas vezes se tentou — só nas linhas de falha.
                    'error'             => $log->context['error']
                        ?? $log->context['failure_reason']
                        ?? null,
                    'attempts'          => (int) ($log->context['attempts'] ?? 0) ?: null,
                    'recipient_email'   => $log->recipient_email,
                    'recipient_name'    => $log->recipient_name,
                    'subject'           => $log->subject,
                    // The registry the Mida reads has to say WHICH email went
                    // out, not only its type (LF-1085). Only rows written since
                    // this shipped carry a preview.
                    'body_preview'      => $log->context['body_preview'] ?? null,
                    'reminder_day'      => $log->context['reminder_day'] ?? null,
                    'reminder_window'   => $log->context['reminder_window'] ?? null,
                    'days_left'         => $log->context['days_left'] ?? null,
                    'is_final_day'      => (bool) ($log->context['is_final_day'] ?? false),
                    'is_manual'         => (bool) ($log->context['is_manual'] ?? false),
                    // LF-1146 — qual simulação de seguro seguiu no relatório ao
                    // cliente: 'uploaded' (PDF da Real Vida carregado pela GC),
                    // 'generated' (o nosso, a partir do mapa) ou 'none'. Só as
                    // linhas escritas a partir daqui o trazem.
                    'insurance_attachment'      => $log->context['insurance_attachment'] ?? null,
                    'insurance_attachment_name' => $log->context['insurance_attachment_name'] ?? null,
                    // Um envio que NÃO saiu (LF-1118) tem de se distinguir no
                    // registo geral — sem isto a linha lia-se como mais um
                    // email enviado.
                    'failed'            => $log->email_type_key === self::BANK_EMAIL_FAILED_TYPE
                        || $log->email_type_key === \App\Models\ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE
                        || $log->email_type_key === self::PROCESS_NOTE_EMAIL_FAILED_TYPE
                        || (bool) ($log->context['failed'] ?? false),
                    'sent_at_formatted' => $log->sent_at?->format('d-m-Y H:i'),
                ])->values()->all();
            })(),
            // The two-way WhatsApp conversation of this process (LF-152 Phase 2):
            // outbound sends (with delivery/read status reconciled from Meta's
            // status webhooks) AND inbound client replies, oldest→newest so the
            // panel reads as a chat thread. Capped at the latest 200 messages.
            'whatsappLogs' => (function () use ($proposal, $isCoordinator, $canViewDocuments, $holderLabelMap) {
                // LF-1494: on a company process a shared phone belongs to managing partners.
                $isCompanyProcess = \App\Support\FinancingType::isCompany(\App\Models\FundingProposal::where('proposal_id', $proposal->id)->value('financing_type'));
                $messages = \App\Models\WhatsAppMessage::where('proposal_id', $proposal->id)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->limit(200)
                    ->get()
                    ->reverse();
                $typeNames = \App\Models\EmailNotificationType::whereIn('key', $messages->pluck('type_key')->filter()->unique())
                    ->pluck('name', 'key');

                // Which titular each message belongs to. "Cliente" alone is not
                // an answer on a two-holder process: both titulares can write to
                // the same number, and the team reads the thread to decide what
                // to do next. Saying who wrote it is also what makes the reply
                // rules legible — only the 1st titular has a WhatsApp channel.
                $holders = \App\Models\AccountHolder::whereIn(
                    'id',
                    $messages->pluck('account_holder_id')->filter()->unique()
                )->get()->keyBy('id');
                // LF-100467: num casal com o MESMO telefone o webhook só sabe
                // atribuir a mensagem a um dos dois (o mais recente), por isso
                // «titular 1/2 (número partilhado)» é a verdade que a plataforma
                // tem, em vez de um nome que pode ser o do outro.
                $processHolders = \App\Services\WhatsAppService::holdersOf($proposal);
                // «Guardar como documento» cria um documento do processo: pede
                // ver os documentos E poder carregá-los.
                $canSaveWhatsAppMedia = $canViewDocuments
                    && $this->canEditProposal($proposal, 'upload_document')
                    && $proposal->stage !== 'Recusado RGPD';
                // Uma cópia guardada que entretanto foi apagada (categoria
                // errada, titular removido) deixa de contar como guardada.
                // The live copy also says WHERE it went (category, and the
                // holder on a two-holder process), so the bubble can name it.
                $liveSavedDocs = Document::with('fundingRequiredDocument:id,title')
                    ->whereIn('id', $messages->pluck('media_document_id')->filter()->unique())
                    ->get(['id', 'funding_required_document_id', 'account_holder_id'])
                    ->keyBy('id');
                $savedDocHolderLabels = $liveSavedDocs->isNotEmpty() ? self::documentHolderLabels($proposal) : [];
                return $messages->map(fn ($m) => [
                    'id'                => $m->id,
                    'direction'         => $m->direction,
                    'type_key'          => $m->type_key,
                    'type_name'         => $m->type_key ? ($typeNames[$m->type_key] ?? $m->type_key) : null,
                    // Same anonymisation the holder cards get a few hundred lines
                    // above: the coordination roles see "N/A" instead of the
                    // client's phone, email and NIF. This panel is the only place
                    // on the page that would hand them the real number back, on a
                    // page that has already decided they may not have it.
                    'phone'             => $isCoordinator ? 'N/A' : $m->phone,
                    // Outbound bodies are OUR snapshot of a template, and the
                    // two templates both end in a tokenised URL — the RGPD
                    // signing link and the documents upload link. Rendering the
                    // body verbatim put those tokens on screen for every role
                    // that can open a process, and the RGPD one is enough to
                    // sign the consent in the client's name (the public form
                    // does not verify the name, email, NIF or phone it is given
                    // — it writes them onto the holder). Staff never need the
                    // link: the page already has "Reenviar pedido".
                    //
                    // Inbound bodies are left exactly as they arrived. That is
                    // what the client wrote, and editing it would falsify the
                    // record of the conversation.
                    'body'              => $m->direction === 'outbound'
                        ? self::withoutLinks($m->body)
                        : $m->body,
                    'status'            => $m->status,
                    'sent_at_formatted' => $m->created_at?->format('d-m-Y H:i'),
                    // Null when the phone matched nobody on this process — an
                    // unlabelled message is honest there, and the panel says so.
                    'holder_label'      => ($h = $holders->get($m->account_holder_id))
                        ? (($m->direction === 'inbound' && \App\Services\WhatsAppService::sharesPhoneWithAnotherHolder($processHolders, $h))
                            // LF-1494: on a company process the phone is shared by managing partners.
                            ? ($isCompanyProcess ? 'Sócios-gerentes (número partilhado)' : 'Titular 1/2 (número partilhado)')
                            : ($holderLabelMap[$h->id] ?? ($h->first_holder ? '1.º titular' : '2.º titular')))
                        : null,
                    'holder_name'       => ($isCoordinator || ($m->direction === 'inbound' && ($h = $holders->get($m->account_holder_id)) && \App\Services\WhatsAppService::sharesPhoneWithAnotherHolder($processHolders, $h)))
                        ? null
                        : $holders->get($m->account_holder_id)?->name,
                    // O ficheiro da mensagem (LF-100371), com a mesma regra dos
                    // documentos do processo: quem não os vê sabe que houve um
                    // ficheiro, mas não o nome nem o caminho para o abrir.
                    'media'             => $m->media_type
                        ? self::whatsappMediaPayload($m, $proposal, $canViewDocuments, $canSaveWhatsAppMedia, $liveSavedDocs->get($m->media_document_id), $savedDocHolderLabels)
                        : null,
                ])->values()->all();
            })(),
            // Reply-box state for the WhatsApp panel: whether free text may be
            // sent right now (Meta's 24h customer-service window anchored on the
            // client's last inbound message) and, when it may not, why — so the
            // UI can hint that only approved templates remain available.
            'whatsappMeta' => (function () use ($proposal, $canViewDocuments, $isCoordinator, $holderLabelMap) {
                // LF-100467: o mesmo estado por titular do compositor (o
                // predefinido, o 1.º), para o painel e o compositor concordarem.
                $state = \App\Services\WhatsAppService::replyStateFor($proposal, \App\Services\WhatsAppService::defaultRecipientFor($proposal));
                if ($state['state'] === 'no_conversation' && \App\Services\WhatsAppService::lastInboundFor($proposal)) {
                    // Só o 2.º titular escreveu, noutro número.
                    $state = ['state' => 'second_holder_only', 'window_expires_at' => null];
                }

                // The OTHER live processes reachable on the same number.
                //
                // A phone is not a process identifier: the same client back for
                // a second credit, or a couple sharing a handset, puts one
                // number on two open processes. An inbound message is attached
                // to one of them — by the message the client quoted, else by
                // the live process that last wrote to that number; with neither
                // it waits in «WhatsApp por associar» (LF-100656) — and until now
                // nothing on the screen said a choice had been made. Answering
                // about the wrong credit is a real way to lose a client's trust,
                // and the person reading the thread is the one who can tell.
                //
                // Only once the 1st titular has actually written in. The warning
                // is about WHICH process a client message belongs to; with no
                // message there is nothing to attribute and nothing to answer,
                // and a banner saying "confirm before replying" on a thread the
                // client never opened is noise the team learns to ignore.
                //
                // Only the 1st titular's number: the WhatsApp channel is his
                // (see WhatsAppService::lastReplyableInboundFor), so a 2nd
                // titular sharing a phone with some other process says nothing
                // about this conversation.
                //
                // Compared as E.164, the same way the webhook attributes an
                // inbound message (WhatsAppWebhookController::matchHolderByPhone):
                // "912 345 678" and "+351912345678" are one handset, and a
                // warning that misses the case the webhook catches is the
                // warning that is missing when it matters.
                $others = [];
                $firstHolderPhone = \App\Support\PhoneNumber::toE164(
                    $proposal->proposalDetails?->accountHolders
                        ?->firstWhere('first_holder', true)?->phone_number
                );

                if ($firstHolderPhone !== null && \App\Services\WhatsAppService::lastReplyableInboundFor($proposal)) {
                    $otherIds = collect();
                    \App\Models\AccountHolder::with('fundingProposal')
                        ->whereNotNull('phone_number')
                        ->where('phone_number', '!=', '')
                        ->chunk(500, function ($holders) use (&$otherIds, $firstHolderPhone) {
                            foreach ($holders as $holder) {
                                if (\App\Support\PhoneNumber::toE164($holder->phone_number) === $firstHolderPhone) {
                                    $otherIds->push($holder->fundingProposal?->proposal_id);
                                }
                            }
                        });
                    $otherIds = $otherIds->filter()
                        ->unique()
                        ->reject(fn ($id) => (int) $id === (int) $proposal->id)
                        ->values();

                    $others = $otherIds->isEmpty() ? [] : \App\Models\Proposal::whereIn('id', $otherIds)
                        ->where('business_sector_id', 2)
                        ->get(['id', 'number', 'stage'])
                        // array_key_exists, not ??: a terminal stage maps to NULL.
                        ->filter(fn ($p) => ! array_key_exists($p->stage, \App\Models\Proposal::STAGE_TO_PENDING_SIDE)
                            || \App\Models\Proposal::STAGE_TO_PENDING_SIDE[$p->stage] !== null)
                        ->map(fn ($p) => [
                            'id'     => $p->id,
                            // LF-100373: a chave do URL (número cru); 'number' é só a etiqueta.
                            'key'    => $p->detailKey(),
                            'number' => $p->number ? ('N° GC ' . $p->number) : ('#' . $p->id),
                            'stage'  => $p->stage,
                        ])->values()->all();
                }

                // LF-100467: os destinatários possíveis de uma nota ao cliente,
                // cada um com o seu estado de resposta. O 1.º titular é o
                // predefinido; o seletor do compositor mostra o telefone e o
                // email de cada um para o destino ser visível antes de enviar.
                $recipients = \App\Services\WhatsAppService::holdersOf($proposal)
                    ->map(fn ($h) => [
                        'id'          => $h->id,
                        'label'       => $holderLabelMap[$h->id] ?? ($h->first_holder ? '1.º titular' : '2.º titular'),
                        'name'        => $isCoordinator ? null : $h->name,
                        'phone'       => $isCoordinator ? null : $h->phone_number,
                        'email'       => $isCoordinator ? null : $h->email,
                        'reply_state' => \App\Services\WhatsAppService::replyStateFor($proposal, $h)['state'],
                    ])->values()->all();
                $defaultRecipient = \App\Services\WhatsAppService::defaultRecipientFor($proposal);

                return [
                    'recipients'                  => $recipients,
                    'default_recipient_id'        => $defaultRecipient?->id,
                    'reply_state'                 => $state['state'],
                    'window_expires_at_formatted' => $state['window_expires_at']?->format('d-m-Y H:i'),
                    'other_processes_same_phone'  => $others,
                    // Anexar um PDF ou uma imagem à resposta (LF-100371): quem
                    // vê os documentos do processo e pode escrever a nota. O
                    // servidor volta a verificar tudo em addProcessNote.
                    'can_attach'                  => $canViewDocuments && $this->canEditProposal($proposal, 'add_note'),
                ];
            })(),
            // LF-1133: emails ao CLIENTE ainda por entregar — falhas que nenhum
            // envio posterior do mesmo tipo para o mesmo endereço resolveu. É o
            // que alimenta o aviso vermelho no topo do processo, o equivalente
            // do lado do cliente ao chip «bank_email_failed» (LF-1118).
            'clientEmailFailures' => \App\Models\ProposalEmailLog::pendingFor($proposal)
                ->map(fn ($log) => [
                    'id'                => $log->id,
                    'type_key'          => $log->context['attempted_type_key'] ?? null,
                    'type_name'         => \App\Models\ProposalEmailLog::attemptedTypeName(
                        (string) ($log->context['attempted_type_key'] ?? '')
                    ),
                    'recipient_email'   => $log->recipient_email,
                    'recipient_name'    => $log->recipient_name,
                    'error'             => $log->context['error'] ?? null,
                    'attempts'          => (int) ($log->context['attempts'] ?? 1),
                    'sent_at_formatted' => $log->sent_at?->format('d-m-Y H:i'),
                ])->values()->all(),
            // Grouped by scenario ("multiopções") — shared with the public
            // bank-choice page via SimulationMapService so both render the
            // exact same data.
            // LF-100522: each scenario carries its fingerprint so the map can
            // compare it with bankChoice.selected_scenario_fingerprint without
            // re-implementing the hash in the browser.
            'simulationScenarios' => array_map(
                fn (array $scenario) => $scenario + ['fingerprint' => \App\Services\SimulationMapService::scenarioFingerprint($scenario)],
                \App\Services\SimulationMapService::scenariosFor($proposal)
            ),
            // Optimistic-concurrency token for the auto-saving Mapa de Simulações:
            // the max row id (strictly monotonic across delete+recreate saves).
            'simulationMapVersion' => (int) ($simulationMapState?->version ?? 0),
            // When the map was last written. The auto-save stamp must survive a
            // reload: without a "Guardar" button, a blank spot where the button
            // used to be is the GC's only cue, and it must not read as "nothing
            // has ever been saved here".
            'simulationMapSavedAt' => $simulationMapState?->saved_at
                ? Carbon::parse($simulationMapState->saved_at)->toIso8601String()
                : null,
        ];

        $sideMenuData = $this->getSideMenuData();

        $canReassign = ProcessAssignmentService::canReassign($user, ProcessAssignmentService::SECTOR_CREDIT);
        $assignableUsers = ProcessAssignmentService::getAssignableUsers($user, ProcessAssignmentService::SECTOR_CREDIT);

        // Calculate permissions
        $permissions = [
            'canEditStage' => $this->canEditProposal($proposal, 'stage'),
            'canEditPriority' => $this->canEditProposal($proposal, 'priority'),
            'canEditPendingSide' => $this->canEditProposal($proposal, 'pending_side'),
            'canEditSimulationMap' => $this->canEditProposal($proposal, 'simulation_map'),
            'canSetFinalStage' => $this->canSetFinalStage(),
            // LF-100462 — Simulação banco … Escrituras Agendada só para a gestão de crédito.
            'canSetBankStages' => $this->canSetBankStages(),
            'canDeleteDocuments' => $this->canEditProposal($proposal, 'delete_document'),
            'canEditFundingDetails' => $this->canEditProposal($proposal, 'funding_details'),
            // LF-100475 — o tipo fica bloqueado (com a razão) para quem não pode devolver a etapa.
            'financingTypeLockedReason' => $this->typeChangeLockedReason($proposal),
            // Valor de Aquisição — restricted to the credit-management roles only.
            'canEditAcquisition' => in_array(
                Auth::user()?->getRoleNames()->first(),
                ['CreditTeamManager', 'CreditManager', 'CEO'],
                true
            ),
            'canEditAccountHolder' => $this->canEditProposal($proposal, 'account_holder'),
            'canAddAccountHolder' => $this->canAddAccountHolder($proposal)
                && !in_array($proposal->stage, \App\Services\SecondHolderService::BLOCKED_STAGES, true),
            'canAddProcessNote' => $this->canEditProposal($proposal, 'add_note'),
            // LF-1164 — o canal das notificações automáticas ao cliente.
            'canChooseNotificationChannel' => $this->canChooseNotificationChannel($proposal),
            // LF-1459 — «Enviar email ao cliente» no cartão das notas.
            'canSendClientEmail' => $this->canWriteToClient($proposal),
            'canUploadDocuments' => $this->canEditProposal($proposal, 'upload_document'),
            'canViewDocuments' => $canViewDocuments,
            'canReassign' => $canReassign,
            // Enviar documentos aos bancos — Gestora de Crédito, Super Gestora e CEO.
            'canSendToBanks' => in_array(
                Auth::user()?->getRoleNames()->first(),
                ['CreditTeamManager', 'CreditManager', 'CEO'],
                true
            ),
            // LF-100372 — o separador de email do processo (fio, responder,
            // anexos): a regra dos Bancos Mutuantes, em ProcessEmailAccess.
            'canUseProcessEmail' => \App\Support\ProcessEmailAccess::allows(Auth::user(), $proposal),
            // Atribuir Gestor(a) de Crédito (LF-148) — CEO/CreditManager
            // anywhere, DDJ inside his own structure.
            'canAssignGc' => $this->canAssignGc($proposal),
            // Associar Parceiro(a) de Negócio — the credit team decides which
            // partner a process is tied to.
            'canAssignPartner' => $this->canAssignBusinessPartner($proposal),
        ];

        // Assignable GCs for the "Atribuir Gestor(a) de Crédito" select. Only
        // loaded for users who can actually assign.
        $gcOptions = [];
        if ($permissions['canAssignGc']) {
            $super = $this->superCreditManager();

            $gcOptions = collect($this->gcTeamMap())
                // Skip her here — she is prepended below with her role suffix, and
                // gcTeamMap() now includes her (it backs the badge, which needs her).
                ->reject(fn ($name, $gcId) => $super && (int) $gcId === (int) $super->id)
                ->map(fn ($name, $gcId) => ['id' => (int) $gcId, 'name' => $name])
                ->sortBy('name')
                ->values()
                ->all();

            // The Super Gestor(a) heads the list: keeping a process (or taking it
            // back from a GC) is an assignment like any other, not an "unassign".
            if ($super) {
                array_unshift($gcOptions, [
                    'id'   => $super->id,
                    'name' => $super->name . ' (Super Gestor(a) de Crédito)',
                ]);
            }
        }

        // Options for the "Associar Parceiro(a) de Negócio" select — the
        // reusable contacts memory (business_partners, como os bank_contacts).
        // Only loaded for users who can associate one. LF-1106: only the
        // contacts this user has (all of them for the SGC and the CEO), plus
        // the one already on this process, so the select always holds it.
        $partnerOptions = [];
        if ($permissions['canAssignPartner']) {
            $partnerOptions = \App\Models\BusinessPartner::query()
                ->when(!\App\Models\BusinessPartner::seesAll(Auth::user()), fn ($query) => $query->where(fn ($q) => $q
                    ->visibleTo(Auth::user())
                    ->when($proposal->business_partner_id, fn ($q, $currentId) => $q->orWhere('id', $currentId))))
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'phone'])
                ->map(fn (\App\Models\BusinessPartner $p) => [
                    'id'    => $p->id,
                    'name'  => $p->name,
                    'email' => $p->email,
                    'phone' => $p->phone,
                ])
                ->all();
        }

        // Required-document slot counts (submitted only — staging) — drives the
        // "X/Y submetidos" badge and the partial-approval confirmation.
        $docsSlotSummary = $proposal->fundingDocumentSlotSummary(true);

        // Validation cycle: how much of the submitted documentation already has a
        // verdict, and whether the panel may offer to close it (notifying the
        // client). See Proposal::fundingValidationSummary.
        $docsValidation = $proposal->fundingValidationSummary();

        // Window for the "Outros Documentos" card (free-form attachments): opens once
        // RGPD is accepted — the process moves to "Documentos requisitados" — and
        // never closes again, terminal stages included (client decision 19/08: the
        // team files documents "sempre", e.g. the final deed on an Escriturado
        // process). Only the pre-consent stages hide it. The order comes from the
        // model's map, the single source of the stage sequence; terminal stages are
        // the ones mapping to null there (Escriturado, Cancelado, Descontinuado,
        // Recusado RGPD) — still computed for the flags below.
        $stageOrder = array_keys(Proposal::STAGE_TO_PENDING_SIDE);
        $stageIndex = array_search($proposal->stage, $stageOrder, true);
        $stageIsTerminal = $stageIndex === false
            || Proposal::STAGE_TO_PENDING_SIDE[$proposal->stage] === null;
        $showOtherDocuments = $proposal->showsOtherDocuments();

        // "The process is inside the bank-negotiation phase": the documentation
        // is approved and the process is still open. Shared by the simulation
        // map card and by the "Enviar para os bancos" button (LF-1151), so the
        // two windows cannot drift apart again.
        $stageIsInBankPhase = !$stageIsTerminal
            && $stageIndex >= array_search('Documentos Aprovados', $stageOrder, true);

        // Simulation map + Bancos Mutuantes: asking banks for simulations only
        // starts once the documentation is approved, so the card has no place
        // before that. On a closed process the stage no longer tells how far it
        // got (a Descontinuado may have been negotiated, a Recusado RGPD never
        // was), so there we go by whether a map was actually filled in — it is a
        // record worth keeping visible, unlike an action.
        $showSimulationMap = $proposal->showsSimulationMap();

        // LF-100133: o histórico e as respostas dos bancos lidos pelo banco,
        // não pelo nome que tinha no dia — ver BankIdentity.
        $bankIdentity = \App\Support\BankIdentity::forProposal($proposal->id);

        return Inertia::render('ProcessManagement/Detail', [
            'processId' => $processId,
            'proposal' => $proposalData,
            // Stage -> pending side mapping (single source of truth on the model).
            // The frontend uses it to keep the "De que lado estão as pendências?"
            // card in lockstep with the (optimistic) stage selection, so the side
            // updates immediately on save instead of lagging behind the slow
            // stage-change round-trip (notification emails delay the redirect-back
            // on sync-queue instances). Terminal stages map to null (side frozen).
            'stagePendingSideMap' => Proposal::STAGE_TO_PENDING_SIDE,
            // Assinatura do estado com que esta página foi construída. A página
            // compara-a com a do endpoint-sentinela e recarrega quando diferem
            // — ver processStateRevision() (LF-1087). $baseQuery é a query já
            // filtrada por visibilidade construída no topo do método: reaproveitá-la
            // poupa montar outra igual só para a parte transversal da assinatura.
            'stateRevision' => $this->processStateRevision($proposal, $baseQuery),
            // LF-100452: a timeline única substitui os cartões da comunicação.
            'timelineEnabled' => (bool) config('process_timeline.enabled'),
            'from' => $request->query('from'),
            'filter' => $request->query('filter'),
            'stages' => $sideMenuData['stages'],
            'issuers' => $sideMenuData['issuers'],
            'showIssuers' => $sideMenuData['showIssuers'] ?? true,
            'creditManagers' => $sideMenuData['creditManagers'] ?? [],
            'showCreditManagers' => $sideMenuData['showCreditManagers'] ?? false,
            'unassignedCount' => $sideMenuData['unassignedCount'] ?? 0,
            'permissions' => $permissions,
            // LF-1164 — «canais do processo»: o que a GC escolheu para as
            // notificações automáticas e se o WhatsApp está disponível (e porquê não).
            'notificationChannel' => \App\Support\ProcessNotificationChannels::stateFor(
                $proposal,
                $permissions['canChooseNotificationChannel']
            ),
            // Global bank registry. The columns cover both consumers: the
            // "Comunicação com os Bancos" box (horário/canal preferencial) and the
            // "Bancos Mutuantes" card (id/logo).
            //
            // Narrowed for a product sold through a single lender (LF-267,
            // produto corrigido pelo LF-1142): a Crédito Pessoal process offers
            // only Novo Banco. Filtered HERE
            // rather than inside SendToBanksModal so the rule lives in one place
            // and the components stay unaware of it — the server refuses a
            // disallowed recipient anyway (assertRecipientsAllowedForFinancingType),
            // this is what stops the GC being offered the choice at all.
            'bankContacts' => $this->bankContactsResolvedFor($proposal),
            'bankSendDraft' => \App\Models\BankSendDraft::where('proposal_id', $proposal->id)->first(),
            // scheduled_at is formatted here on purpose: Eloquent's JSON
            // serialization converts datetimes to UTC ISO strings, so a reminder
            // scheduled for 09:00 Lisbon rendered as 08:00 in the box.
            // Failed rows travel too (LF-1119): a scheduled send that was
            // blocked — dossier incompleto, processo sem documentos — fires
            // with nobody looking, and its only trace was the `error` column
            // nothing rendered. The box shows them; pending rows keep exactly
            // the shape and behaviour they had.
            'scheduledBankSends' => \App\Models\ScheduledBankSend::where('proposal_id', $proposal->id)
                ->whereIn('status', ['pending', 'failed'])
                ->orderBy('scheduled_at')
                ->get()
                ->map(fn ($s) => [
                    'id' => $s->id,
                    'status' => $s->status,
                    'error' => $s->status === 'failed' ? $s->error : null,
                    'created_at' => $s->created_at?->format('Y-m-d H:i:s'),
                    'scheduled_at' => $s->scheduled_at?->format('Y-m-d H:i:s'),
                    // Which of the two schedulers made this. Both the documents
                    // modal ("Agendar Envio") and the box's "Personalizar Email"
                    // tab post to the same endpoint, and the box announced every
                    // pending row as an "envio personalizado" — so a scheduled
                    // dossier was described to the GC as a free-text email.
                    // The list of documents is what tells them apart.
                    'has_documents' => !empty($s->document_ids),
                    'bank_names' => array_values(array_filter(array_column($s->recipients ?? [], 'bank_name'))),
                ])->values(),
            // Histórico de emails enviados aos bancos (para a box "Comunicação com
            // os Bancos"). Newest first.
            'bankEmailLogs' => \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)
                // Failed attempts ride along under their own key (LF-1118) so
                // the GC sees a scheduled send or reminder that never left —
                // the frontend must NOT count those rows as contacted banks.
                ->whereIn('email_type_key', ['documents_sent_to_bank', self::BANK_EMAIL_FAILED_TYPE])
                ->orderByDesc('sent_at')
                ->get()
                ->map(function ($l) use ($bankIdentity) {
                    // context is cast to array on the model — handle both shapes.
                    $context = is_array($l->context)
                        ? $l->context
                        : (json_decode((string) $l->context, true) ?: []);

                    return [
                        'bank_name' => $l->recipient_name,
                        // LF-100133: o banco como o cadastro o chama HOJE — é por
                        // este que a grelha conta quem já foi contactado; o
                        // bank_name acima é o que o envio escreveu e o que o
                        // histórico mostra.
                        'current_bank_name' => $bankIdentity->currentName($l->recipient_name, $l->bank_contact_id),
                        'recipient_email' => $l->recipient_email,
                        'subject' => $l->subject,
                        // What the email actually said (LF-1085). Rows written
                        // before this shipped carry no preview; the UI simply
                        // shows the subject on those.
                        'body_preview' => $context['body_preview'] ?? null,
                        'attachment_names' => $context['attachment_names'] ?? [],
                        'has_documents' => (bool) ($context['has_documents'] ?? false),
                        // Which documents this bank received. Absent on rows
                        // written before this shipped (and on purged ones, for
                        // `document_labels`) — the UI falls back to the plain
                        // "documentos em anexo" it showed before.
                        'document_labels' => $context['document_labels'] ?? [],
                        'document_categories' => $context['document_categories'] ?? [],
                        'is_reminder' => (bool) ($context['daily_reminder'] ?? false),
                        // Attempt that never left + why (LF-1118).
                        'failed' => $l->email_type_key === self::BANK_EMAIL_FAILED_TYPE,
                        'failure_reason' => $context['failure_reason'] ?? null,
                        // LF-1100: the CC that went with it (absent on older rows).
                        'cc' => array_values(array_filter((array) ($context['cc'] ?? []), 'is_string')),
                        'sent_at_formatted' => $l->sent_at?->format('d-m-Y H:i'),
                    ];
                })->values(),
            // Respostas por banco (LF-118): quem já respondeu sai dos lembretes
            // diários. Marcar um banco marca esse banco e mais nenhum — fechar
            // a cadência é sempre o botão explícito (LF-358).
            // LF-100133: chaveadas pelo nome ATUAL do banco — uma resposta
            // marcada antes de o banco ser renomeado continua a contar.
            'bankResponses' => \App\Models\ProposalBankResponse::where('proposal_id', $proposal->id)
                ->orderBy('id')
                ->get()
                ->mapWithKeys(fn ($r) => [($bankIdentity->currentName($r->bank_name) ?? $r->bank_name) => [
                    // Two different facts, deliberately not conflated: the bank
                    // answered, versus the GC took it out of the cadence
                    // (LF-355's "retirar da seleção"). Either silences the
                    // reminders; only the first is a reply.
                    'responded' => $r->responded_at !== null,
                    'responded_at' => $r->responded_at?->format('d-m-Y H:i'),
                    'reminders_muted' => $r->reminders_muted_at !== null,
                    'reminders_muted_at' => $r->reminders_muted_at?->format('d-m-Y H:i'),
                ]]),
            'banksDailyReminderTime' => $proposal->banks_daily_reminder_time,
            // LF-1098: de quantos em quantos dias úteis (1/2/3/5).
            'banksReminderInterval' => \App\Console\Commands\SendDailyBankReminders::intervalFor($proposal),
            // Per-process opt-in for automatic mail towards the banks — OFF
            // unless the GC armed it (André, 23/08 — LF-355/LF-357).
            'banksAutoRemindersEnabled' => (bool) $proposal->banks_auto_reminders_enabled,
            'banksFirstSentAt' => $proposal->banks_first_sent_at?->format('d-m-Y H:i'),
            // The date the next automatic reminder actually leaves on, computed
            // by the command that sends it. The box used to state the first-send
            // anchor instead and let the GC derive the rest — which read as two
            // clashing times in one sentence and went stale the moment the
            // cadence was armed days after that first send.
            'banksNextReminderOn' => \App\Console\Commands\SendDailyBankReminders::nextReminderDateFor($proposal)
                ?->format('d-m-Y'),
            // Estado "Todos os bancos responderam" — desliga os lembretes
            // automáticos; a caixa de escrita mantém-se (LF-357).
            'banksRespondedAt' => $proposal->banks_responded_at?->format('d-m-Y H:i'),
            'banksRespondedByName' => $proposal->banks_responded_by
                ? \App\Models\User::find($proposal->banks_responded_by)?->name
                : null,
            // Dados do Gestor Responsável por banco. As colunas/ordem vêm da
            // lista de bancos.
            //
            // PRECEDÊNCIA (decisão do produto, 24/08): manda o override DESTE
            // processo; o cadastro global (bank_contacts) é só o fallback — a
            // regra vive em BankManagerPrecedence. O #190 tinha-a invertido
            // porque a matriz por processo deixou de ter editor; a matriz voltou
            // (BanksProcessCard) e cada célula sobreposta é marcada como
            // "definido neste processo", com um botão para repor o global.
            // Os dados do gestor são DESTE processo, por banco. Passa pelo mesmo
            // bankContactsFor() que a lista de envio: num produto vendido através
            // de um único banco não faz sentido editar o gestor dos outros seis,
            // que este processo nunca pode alcançar (LF-267). Ler outra vez de
            // BankContact aqui era o que fazia esta matriz mostrar todos os
            // bancos enquanto a caixa de envio já só mostrava um.
            // LF-1102: três camadas (processo > padrão da gestora atribuída >
            // empresa), contacto inteiro — BankContactLayers/BankManagerPrecedence.
            'processBankManagers' => (function () use ($proposal) {
                $layers = \App\Support\BankContactLayers::forProposal($proposal);
                // LF-1755: resolve() returns only the contact fields, so L&F's own
                // number at the bank is carried over from the registry row.
                return $this->bankContactsFor($proposal, ['id', 'bank_name', 'gestor_nome', 'email', 'gestor_contacto', 'horario', 'lf_internal_number'])
                    ->map(fn ($bc) => $layers->resolve($bc) + ['lf_internal_number' => $bc->lf_internal_number])
                    ->values();
            })(),
            // LF-100232 — each bank's DPA parts, shown under its DPA cell.
            'dpaCompositions' => (object) \App\Services\CreditSimulatorSettings::dpaCompositionsByBank(),
            // LF-1100: emails em CC por banco, deste processo ({bank_name: [..]}).
            'processBankCc' => (object) \App\Models\ProposalBankManager::where('proposal_id', $proposal->id)
                ->whereNotNull('cc_emails')
                ->get(['bank_name', 'cc_emails'])
                ->filter(fn ($row) => is_array($row->cc_emails) && $row->cc_emails !== [])
                ->mapWithKeys(fn ($row) => [$row->bank_name => array_values($row->cc_emails)])
                ->all(),
            'bankFines' => (function () use ($proposal) {
                // LF-1467: nome de cada cenário extra do mapa, pela chave.
                $extraScenarioNames = \App\Models\FundingSimulationMap::where('proposal_id', $proposal->id)
                    ->whereNotNull('scenario_key')->orderBy('id')
                    ->pluck('scenario_name', 'scenario_key')->all();

                return \App\Models\BankFine::where('proposal_id', $proposal->id)
                // Uma FINE expurgada (LF-100183) já não tem ficheiro nem nome:
                // listá-la seria uma linha "Removido" com um link para bytes
                // que já não existem. A linha fica na base de dados para a
                // auditoria, fora da lista de trabalho.
                ->whereNull('purged_at')
                ->orderBy('created_at')
                ->get(['id', 'bank_contact_id', 'bank_name', 'scenario_type', 'scenario_key', 'offer_label', 'original_name', 'path', 'created_at'])
                ->map(fn ($f) => [
                    'id' => $f->id,
                    'bank_contact_id' => $f->bank_contact_id,
                    'bank_name' => $f->bank_name,
                    // LF-100181: uma FINE por banco POR CENÁRIO; a lista tem de
                    // dizer qual, senão duas FINEs do mesmo banco são iguais.
                    'scenario_type' => $f->scenario_type,
                    // LF-1467: o cenário EXTRA (NULL = o de sempre do tipo).
                    'scenario_key' => $f->scenario_key,
                    // LF-1467: o nome do cenário extra, para a lista dizer em qual está.
                    'scenario_name' => $f->scenario_key ? ($extraScenarioNames[$f->scenario_key] ?? null) : null,
                    'scenario_label' => \App\Support\SimulationScenarioType::label($f->scenario_type),
                    // LF-100380: a oferta, quando o banco tem mais do que uma
                    // neste cenário — é também o cabeçalho da coluna no mapa.
                    'offer_label' => $f->offer_label,
                    'original_name' => $f->original_name,
                    // Authenticated stream, not a public /storage URL (LF-100074).
                    'url' => route('process.fines.view', ['id' => $proposal->id, 'fineId' => $f->id]),
                    'created_at' => $f->created_at,
                ])->values();
            })(),
            'clientReport' => (function () use ($proposal) {
                $r = \App\Models\ProposalClientReport::where('proposal_id', $proposal->id)->first();
                // LF-1146 — a simulação de seguro que a GC carregou (se
                // carregou). Só metadados: os bytes só saem pela rota
                // autenticada, nunca por um URL público.
                $insurance = self::storedClientReportInsurance($r);
                $insurancePdf = $insurance ? [
                    'name'        => $insurance->insurance_pdf_name,
                    'size'        => $insurance->insurance_pdf_size,
                    'uploaded_at' => $insurance->insurance_pdf_uploaded_at?->format('d-m-Y H:i'),
                ] : null;
                return $r
                    ? ['body' => $r->body, 'status' => $r->status, 'sent_at' => $r->sent_at, 'ai_draft' => $r->ai_draft, 'ai_draft_generated_at' => $r->ai_draft_generated_at, 'insurance_pdf' => $insurancePdf]
                    : ['body' => '', 'status' => null, 'sent_at' => null, 'ai_draft' => null, 'ai_draft_generated_at' => null, 'insurance_pdf' => null];
            })(),
            // Public bank choice (LF-100065): what the client picked on the
            // "Simulações e Comparações" page, plus the link the report email
            // carried (for the GC to copy while the choice is pending).
            // LF-1109: plus WHICH map tab holds the chosen offer, resolved by
            // fingerprint, so the map highlights only that tab (and none when
            // the tabs were renumbered after the choice).
            'bankChoice' => (function () use ($proposal) {
                $chosenScenario = \App\Services\SimulationMapService::chosenScenario($proposal);

                return [
                    'sent_at' => $proposal->bank_choice_sent_at?->format('d-m-Y H:i'),
                    'url' => $proposal->bank_choice_token
                        ? route('public.bank-choice.show', ['token' => $proposal->bank_choice_token])
                        : null,
                    'selected_bank_name' => $proposal->selected_bank_name,
                    'selected_at' => $proposal->bank_selected_at?->format('d-m-Y H:i'),
                    'selected_scenario_index' => $chosenScenario['index'],
                    // Also shipped so the map can tell, before the next live-sync
                    // reload, that the GC's own tab deletion moved another
                    // scenario into that position.
                    'selected_scenario_fingerprint' => $chosenScenario['index'] !== null
                        ? $proposal->bank_selected_scenario_fingerprint
                        : null,
                    'scenario_unresolved' => $chosenScenario['unresolved'],
                ];
            })(),
            'ccDocuments' => $ccDocuments,
            'sharedRequiredDocuments' => $sharedChecklist,
            'docsSubmitted' => $proposal->docs_submitted_at !== null,
            'docsApproved' => $proposal->docs_approved_at !== null,
            'showOtherDocuments' => $showOtherDocuments,
            // LF-249 — documento(s) importante(s) anexado(s) na emissão. Têm
            // secção própria no detalhe (independente da janela "Outros
            // Documentos"), só visível a quem pode ver documentos — o Consultor
            // não vê (LF-253). Servidos por documents.view/documents.download.
            'importantDocuments' => $canViewDocuments
                ? Document::where('proposal_id', $proposal->id)
                    ->where('document_type', 'important')
                    ->orderByDesc('created_at')
                    ->get(['id', 'name', 'size'])
                    ->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'size' => $d->size])
                    ->all()
                : [],
            'showSimulationMap' => $showSimulationMap,
            // O banco único deste produto, já como a coluna do Mapa de
            // Simulações se escreve (NOVOBANCO, a par de CGD/BPI/…), ou null
            // quando o produto pode ir a qualquer banco.
            //
            // Vem do servidor de propósito: a regra vive em App\Support\
            // BankEligibility, e repeti-la em JavaScript criava uma segunda
            // fonte de verdade que divergiria da primeira.
            'exclusiveBankColumn' => (function () use ($proposal) {
                $exclusive = BankEligibility::exclusiveBankFor($proposal->proposalDetails?->financing_type);

                return $exclusive ? BankNameMatcher::canonical($exclusive) : null;
            })(),
            // The "Comunicação com os Bancos" box only exists once the GC has
            // reached out to the banks on this process (sent, scheduled, or
            // closed the channel). Until then the entry point is the "Enviar
            // para os bancos" button in the documents panel — which in turn only
            // shows in "Documentos Aprovados" and disappears the moment the box
            // takes over (client flow decision 18/08).
            // A saved DRAFT deliberately does NOT count: nothing was said to any
            // bank yet, so every control in the box (daily reminder, "Marcar
            // resposta", email history) would be about a conversation that never
            // happened — the same line the stage automation draws, where only a
            // real send moves the process. It also keeps the draft reachable:
            // the modal is the only place that restores it, and the box does not
            // render it, so counting the draft here buried it for good.
            // Hidden whenever the process sits in the pre-approval phases (a
            // devolution regressed it): nothing on the page should invite the
            // bank flow outside its stage (user decision 18/08).
            'showBanksCommunication' => !in_array($proposal->stage, [
                    'Novo', 'RGPD enviado', 'RGPD Submetido',
                    'Documentos requisitados', 'Documentos em validação',
                ], true)
                && ($proposal->banks_responded_at !== null
                    || \App\Models\ScheduledBankSend::where('proposal_id', $proposal->id)->exists()
                    // A FAILED attempt counts too (LF-1118): if the only trace
                    // of the conversation is a send that never left, hiding the
                    // box would hide the very history row that explains why.
                    || \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)
                        ->whereIn('email_type_key', ['documents_sent_to_bank', self::BANK_EMAIL_FAILED_TYPE])->exists()),
            // "Enviar para os bancos", in the documents panel, is not a one-shot
            // any more (L&F, 19/08 — LF-353): documentation arrives in dribs and
            // drabs, so the GC sends four papers to the BPI today and two to the
            // CGD tomorrow, choosing documents and banks each time.
            //
            // It used to end at "Simulação banco", which put the button one
            // stage short of the normal flow: saveClientReport() — sending the
            // report to the client — moves the process to "Simulação de Bancos
            // Enviada", so the window closed by itself and the GC could no
            // longer forward documents that arrived late (L&F, 04/09, processo
            // 5009 — LF-1151). The window is now the same one the simulation
            // map uses: from "Documentos Aprovados" until the process closes.
            // The chosen bank keeps asking for papers right up to the deed, and
            // the server never gated this by stage anyway — sendDocumentsToBanks
            // only advances the stage from "Documentos Aprovados", so a late
            // re-send delivers the email and leaves the stage where it is.
            'canSendDocumentsToBanks' => $stageIsInBankPhase,
            'stageIsTerminal' => $stageIsTerminal,
            'docsComplete' => $docsSlotSummary['total'] > 0 && $docsSlotSummary['filled'] === $docsSlotSummary['total'],
            'docsTotalCount' => $docsSlotSummary['total'],
            'docsValidation' => $docsValidation,
            // LF-299: documentação submetida tem de ser atualizada de 3 em 3
            // meses. Quando a submissão/aprovação atual já passou os 3 meses, a
            // GC vê um aviso no cartão para pedir a atualização.
            'docsRefreshDue' => $proposal->fundingDocsNeedRefresh(),
            'docsRefreshDueAt' => $proposal->fundingDocsRefreshDueAt()?->format('d-m-Y'),
            'isCoordinator' => $isCoordinator, // Pass flag to frontend
            'assignableUsers' => $assignableUsers,
            'gcOptions' => $gcOptions,
            'partnerOptions' => $partnerOptions,
            // DEV-only reminder-day simulator card. The backend route is
            // independently gated (404 in production) — this flag only
            // controls frontend visibility, and follows the route's own rule
            // (roles + her-own-process for the GC) so the button is not drawn
            // for someone the route refuses (LF-100382).
            'devDebug' => [
                'remindersEnabled' => !app()->environment('production')
                    && \App\Http\Controllers\DevReminderDebugController::canSimulateFor(Auth::user(), $proposal),
            ],
            // FINE auto-analysis (Phase 1) — the "Analisar FINE" control on the
            // Mapa de Simulações is inert unless the flag is on. The backend
            // route is independently gated (404 when disabled).
            'fineExtractionEnabled' => (bool) config('services.fine.enabled'),
            // LF-1145 — what the map's life-insurance quote covers (badge
            // tooltip + note on the PDF sent to the client).
            'lifeQuoteCoverages' => \App\Services\Insurance\RealVidaHabitacaoSimulator::coveragesLabel(
                \App\Models\GeneralSetting::lifeQuoteOptions()
            ),
        ]);
    }

    /** @deprecated Numbering lives on the model now — Proposal::generateNumber(). */
    private function generateProposalNumber(): string
    {
        return Proposal::generateNumber();
    }

    /**
     * Update proposal priority (drag-and-drop)
     */
    public function updatePriority(Request $request, $id)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'priority' => 'required|in:alta,media,baixa',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        // Check if user can edit priority
        if (!$this->canEditProposal($proposal, 'priority')) {
            abort(403, 'Não tem permissão para alterar a prioridade.');
        }

        $proposal->priority = $validated['priority'];
        $proposal->save();

        // If this is an Inertia request, redirect back to reload the page
        if ($request->header('X-Inertia')) {
            return redirect()->back();
        }

        // Otherwise return JSON (for API calls)
        return response()->json([
            'success' => true,
            'message' => 'Priority updated successfully',
        ]);
    }

    /**
     * Update proposal stage (drag-and-drop)
     */
    /**
     * LF-100476: a manual move back to a stage before the bank phase cancels the
     * pending scheduled sends (same helper as every other return path).
     */
    private function cancelBankSendsOnStageRollback(Proposal $proposal, string $newStage): void
    {
        if (in_array($newStage, array_merge(Proposal::BEFORE_DOCS_REQUEST_STAGES, Proposal::DOCS_WINDOW_STAGES), true)) {
            \App\Services\FundingDocumentRequestService::cancelPendingBankSends(
                $proposal, Auth::user(), 'Cancelado: etapa recuada para «' . $newStage . '».', true
            );
        }
    }

    /**
     * The two client-facing stage messages on WhatsApp: "crédito aprovado" and
     * "escriturado" (LF-152).
     *
     * Both guards mirror the email blocks above them exactly — fire only on the
     * transition INTO the stage, never on a re-save of a process already there.
     * They carry the same known limitation the email comments already record: a
     * process that goes back a stage and forward again messages the client twice,
     * because nothing persists "already told". Fixing that is one column applied
     * to all three client stage messages at once, not to this one.
     *
     * The number is written the way the rest of the platform writes it —
     * "N° GC 5002" — and not as the bare column value. What is stored is just
     * "5002"; every screen, PDF and page title puts the prefix in front. A
     * client who reads "o crédito do processo 5002" has to work out what that
     * is, when the page he was sent to says "N° GC 5002" at the top.
     *
     * The `?: $id` inside is belt-and-braces, not a case we have seen:
     * Proposal::saving() numbers every credit process, so the column is
     * effectively never empty. It stays because the failure mode if that ever
     * changes is silent — WhatsAppService refuses a template with an empty
     * variable and only logs — and one expression is cheaper than that silence.
     */
    private function sendClientStageWhatsApp(
        Proposal $proposal,
        $firstHolder,
        ?string $oldStage,
        ?string $newStage,
        array $skippedTypes = []
    ): void {
        if (! $firstHolder) {
            return;
        }

        $clientName = $firstHolder->name;
        $processNumber = 'N° GC ' . ($proposal->number ?: $proposal->id);

        if ($newStage === 'Crédito Aprovado' && $oldStage !== 'Crédito Aprovado' && ! in_array('funding_approved_client', $skippedTypes, true)) {
            \App\Services\WhatsAppService::sendToHolder(
                $firstHolder,
                $proposal,
                'funding_approved_client',
                [$clientName, $processNumber],
                "Olá {$clientName}, boas notícias: o crédito do processo {$processNumber} foi aprovado pelo banco. A equipa de crédito do Grupo L&F entra em contacto para os próximos passos.",
            );
        }

        if ($newStage === 'Escriturado' && $oldStage !== 'Escriturado' && ! in_array('funding_deeded_client', $skippedTypes, true)) {
            \App\Services\WhatsAppService::sendToHolder(
                $firstHolder,
                $proposal,
                'funding_deeded_client',
                [$clientName, $processNumber],
                "Olá {$clientName}, o processo {$processNumber} foi escriturado com sucesso. Obrigado pela confiança no Grupo L&F.",
            );
        }
    }

    /**
     * LF-1112 (André, 21/10) — o processo entrou em «Escrituras Agendada»: o
     * cliente e o consultor recebem os contactos do gestor do banco escolhido
     * (nome, telefone, email), porque no dia da escritura tudo o que é do banco
     * passa por ele e a GC deixa de ser a telefonista do meio.
     *
     *  - dois tipos, cada um com o seu interruptor em Definições de Email
     *    (funding_deed_scheduled_client / _consultant); com os dois desligados
     *    não acontece nada, nem o aviso;
     *  - o gestor é o contacto que o PROCESSO resolve para o banco escolhido
     *    (bankContactsResolvedFor: o do processo por cima do cadastro), o mesmo
     *    que a caixa de envio aos bancos mostra;
     *  - sem banco escolhido, ou sem nome do gestor, ou sem telefone nem email,
     *    nada sai: fica uma linha no histórico e o aviso volta a quem mudou a
     *    etapa (só a gestão de crédito chega a esta etapa — LF-100462);
     *  - o email ao cliente segue as regras dos outros emails de etapa
     *    (sendClientStageEmail): não se repete ao recuar e voltar a avançar, e
     *    a retirada RGPD trava-o (BaseNotification). WhatsApp fica de fora
     *    (LF-100045).
     *
     * @return string|null o aviso para quem mudou a etapa
     */
    private function sendDeedScheduledContacts(Proposal $proposal, ?string $oldStage, string $newStage, $firstHolder, array &$clientEmailTypes, array &$skippedClientTypes, bool $resend = false): ?string
    {
        if ($newStage !== 'Escrituras Agendada' || $oldStage === 'Escrituras Agendada') {
            return null;
        }

        $clientOn = \App\Services\EmailNotificationService::isEnabled('funding_deed_scheduled_client');
        $consultantOn = \App\Services\EmailNotificationService::isEnabled('funding_deed_scheduled_consultant');
        if (!$clientOn && !$consultantOn) {
            // LF-1112: os dois tipos saem desligados; enquanto ninguém os
            // ligar, a etapa não manda nada nem avisa (decisão do LF-1112, que
            // o DeedScheduledBankManagerEmailTest guarda). Com pelo menos um
            // ligado, o cliente segue as regras das outras etapas (abaixo).
            return null;
        }

        try {
            $manager = $this->deedBankManager($proposal);
            $missing = [];
            if ($manager === null) {
                $missing[] = $proposal->selected_bank_name
                    ? 'o banco escolhido («' . $proposal->selected_bank_name . '») não está nos Bancos Mutuantes deste processo'
                    : 'o processo não tem banco escolhido';
            } else {
                if (trim((string) $manager['gestor_nome']) === '') {
                    $missing[] = 'o nome do gestor';
                }
                if (trim((string) $manager['gestor_contacto']) === '' && !filter_var($manager['email'], FILTER_VALIDATE_EMAIL)) {
                    $missing[] = 'o telefone ou o email do gestor';
                }
            }

            if ($missing !== []) {
                $what = implode(' e ', $missing);
                $this->writeStageHistory(
                    $proposal,
                    'Escritura agendada: os contactos do gestor do banco NÃO foram enviados ao cliente nem ao consultor — falta ' . $what . '.'
                );

                return 'Os contactos do gestor do banco NÃO foram enviados ao cliente nem ao consultor: falta '
                    . $what . '. Preenche os Dados do Gestor Responsável (Bancos Mutuantes) e envia-os ao cliente à mão.';
            }

            $data = [
                'proposal_id'        => $proposal->id,
                'proposal_number'    => $proposal->number,
                'old_stage'          => $oldStage,
                'new_stage'          => $newStage,
                'client_name'        => $firstHolder?->name,
                'bank_name'          => $manager['bank_name'],
                'bank_manager_name'  => trim((string) $manager['gestor_nome']),
                'bank_manager_phone' => trim((string) $manager['gestor_contacto']),
                'bank_manager_email' => filter_var($manager['email'], FILTER_VALIDATE_EMAIL) ? trim((string) $manager['email']) : null,
            ];

            // LF-100438: sempre, como nas outras etapas — sendClientStageEmail
            // trata o «sem titular» e o «tipo desligado» (linha + aviso); antes,
            // `$clientOn && $firstHolder` calava os dois casos.
            // O link de retirada RGPD é do CLIENTE (leva o token dele): só
            // entra nos dados deste envio, nunca nos do consultor, cuja
            // notificação fica guardada na base de dados (sininho).
            $this->sendClientStageEmail($proposal, 'funding_deed_scheduled_client', $data + [
                'rgpd_withdraw_url' => \App\Models\ProposalRgpdConsent::withdrawUrlForProposal($proposal),
            ], $firstHolder, $clientEmailTypes, $skippedClientTypes, $resend);
            // Uma vez por entrada na etapa, como o email ao cliente: recuar e
            // voltar a «Escrituras Agendada» não repete o aviso ao consultor
            // (o registo de emails do processo é a memória).
            $consultantSentAt = $consultantOn ? $this->stageEmailSentAt($proposal, 'funding_deed_scheduled_consultant', $newStage) : null;
            if ($consultantSentAt) {
                $this->writeStageHistory(
                    $proposal,
                    'Email ao consultor não reenviado (já enviado em ' . $consultantSentAt->format('d/m/Y H:i') . '): '
                    . \App\Models\ProposalEmailLog::attemptedTypeName('funding_deed_scheduled_consultant') . '.'
                );
            }
            if ($consultantOn && !$consultantSentAt) {
                $this->sendInternalAfterResponse('funding_deed_scheduled_consultant', $proposal, fn () => \App\Services\EmailNotificationService::send(
                    'funding_deed_scheduled_consultant',
                    $data + ['proposal_detail_url' => url("/processos/detalhe/{$proposal->detailKey()}")],
                    $proposal
                ));
            }
        } catch (\Throwable $e) {
            Log::warning('LF-1112: contactos do gestor do banco não enviados', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * LF-1112 — o contacto do gestor do banco escolhido, como este processo o
     * resolve. Lido de bankContactsResolvedFor() (o mesmo que a caixa de envio
     * aos bancos usa), de modo que quem mudar a precedência dos contactos
     * (LF-1102) muda também isto. O nome do banco escolhido vem do Mapa de
     * Simulações (texto da coluna), por isso compara-se com BankNameMatcher.
     *
     * @return array{bank_name: string, gestor_nome: ?string, email: ?string, gestor_contacto: ?string}|null
     */
    private function deedBankManager(Proposal $proposal): ?array
    {
        $chosen = trim((string) $proposal->selected_bank_name);
        if ($chosen === '') {
            return null;
        }

        $bank = $this->bankContactsResolvedFor($proposal)
            ->first(fn ($bc) => \App\Support\BankNameMatcher::matches($bc->bank_name, $chosen));
        if (!$bank) {
            return null;
        }

        return [
            'bank_name'       => (string) $bank->bank_name,
            'gestor_nome'     => $bank->gestor_nome,
            'email'           => $bank->email,
            'gestor_contacto' => $bank->gestor_contacto,
        ];
    }

    public function updateStage(Request $request, $id)
    {
        $this->checkAccess();

        $validStages = [
            'Novo',
            'RGPD enviado',
            'RGPD Submetido',
            'Documentos requisitados',
            'Documentos em validação',
            'Documentos Aprovados',
            'Simulação banco',
            'Simulação de Bancos Enviada',
            'Banco Selecionado',
            'Crédito Aprovado',
            'Escrituras Agendada',
            'Escriturado',
            'Cancelado',
            'Descontinuado',
        ];

        $validated = $request->validate([
            'stage' => ['required', 'string', 'in:' . implode(',', $validStages)],
            'cancel_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        // Check if user can edit stage
        if (!$this->canEditProposal($proposal, 'stage')) {
            abort(403, 'Não tem permissão para alterar a etapa.');
        }

        $oldStage = $proposal->stage;
        $newStage = $validated['stage'];

        // Motivo obrigatório (mín. 5 caracteres, como no modal) ao mover PARA
        // Cancelado/Descontinuado — segue no email ao cliente ("Esta ação
        // deveu-se a ..."). Re-gravações de um processo já nesse estado não o
        // exigem.
        $cancelReason = trim((string) ($validated['cancel_reason'] ?? ''));
        if (in_array($newStage, ['Cancelado', 'Descontinuado'], true)
            && $oldStage !== $newStage
            && mb_strlen($cancelReason) < 5) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'cancel_reason' => 'Indica o motivo para ' . ($newStage === 'Descontinuado' ? 'descontinuar' : 'cancelar') . ' o processo (mínimo 5 caracteres).',
            ]);
        }

        // Check if trying to set final stage (only CreditManager/CEO can)
        $finalStages = ['Escriturado', 'Cancelado', 'Descontinuado'];
        if (in_array($newStage, $finalStages) && !$this->canSetFinalStage()) {
            abort(403, 'Apenas o CEO, a Super Gestor(a) de Crédito e a Gestor(a) de Crédito podem fechar um processo.');
        }

        $this->rejectBankStageForNonCreditRole($oldStage, $newStage);

        // LF-100483: sair de uma etapa final pede confirmação explícita — antes
        // de qualquer efeito (o reenvio do RGPD logo abaixo já envia email).
        $this->requireConfirmationToLeaveFinalStage($request, $oldStage, $newStage);

        $this->rejectIfAutoManagedTarget($proposal, $newStage);
        $this->rejectIfEscrituradoWithoutDocs($proposal, $newStage);

        $this->ensureRgpdConsentAllowsStage($proposal, $newStage);

        if ($newStage === 'RGPD enviado') {
            $this->handleRgpdResendOnStageChange($proposal, $request);
        }

        // LF-100416: gravar a etapa que o processo já tem não é uma mudança de
        // etapa — não grava, não notifica. Antes reenviava o
        // funding_stage_changed à equipa inteira (8 destinatários na validação)
        // de cada vez que alguém carregava em Guardar sem mexer na etapa.
        if ($oldStage === $newStage) {
            return $this->unchangedStageResponse($request, $proposal, jsonForApi: true);
        }

        // Auto-assign process number if leaving "Novo" stage and number is null
        if ($oldStage === 'Novo' && $newStage !== 'Novo' && !$proposal->number) {
            $proposal->number = $this->generateProposalNumber();
        }

        // Track when the proposal entered/left the "Escriturado" stage so the
        // completed view can group escriturados into monthly folders.
        if ($newStage === 'Escriturado' && $oldStage !== 'Escriturado') {
            $proposal->escriturado_at = now();
        } elseif ($newStage !== 'Escriturado' && $oldStage === 'Escriturado') {
            $proposal->escriturado_at = null;
        }

        $proposal->stage = $newStage;
        $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal) {
            $proposal->save();
        });

        // LF-100483: a mudança manual deixa a mesma linha de histórico que as
        // automáticas (quem, de → para).
        $this->recordManualStageChange($proposal, $oldStage, $newStage);

        // LF-100476: recuar à mão para antes da fase dos bancos também pára o
        // envio agendado — senão sairia com o dossier velho quando o processo
        // voltasse a avançar.
        $this->cancelBankSendsOnStageRollback($proposal, $newStage);

        // Send email notification
        $clientEmailTypes = [];
        $skippedClientTypes = [];
        $deedWarning = null; // LF-1112
        try {
            $proposal->loadProposalDetails();
            $holders = $proposal->proposalDetails?->accountHolders;
            $firstHolder = $holders?->firstWhere('first_holder', true) ?? $holders?->first();
            $clientName = $firstHolder?->name;

            // LF-100506: os avisos INTERNOS da mudança de etapa (até 8
            // destinatários) saem depois da resposta — ninguém lê o seu
            // resultado aqui. Os emails ao CLIENTE ficam no pedido: o aviso
            // «NÃO foi enviado» (LF-1133) faz parte desta resposta.
            $stageChangedData = [
                'old_stage' => $oldStage,
                'new_stage' => $newStage,
                'proposal_id' => $proposal->id,
                'proposal_number' => $proposal->number,
                'client_name' => $clientName,
            ];
            $actorId = auth()->id();
            $this->sendInternalAfterResponse('funding_stage_changed', $proposal, fn () => \App\Services\EmailNotificationService::send('funding_stage_changed', $stageChangedData, $proposal, null, $actorId));

            // Cancelamento/Descontinuação: notifica o staff (consultor + gestão de
            // crédito + responsáveis) e o cliente (email próprio). O texto dos
            // templates adapta-se ao estado (Cancelado/Descontinuado). O guard
            // oldStage !== newStage evita reenvios ao re-gravar um processo que
            // já estava nesse estado.
            if (in_array($newStage, ['Cancelado', 'Descontinuado'], true) && $oldStage !== $newStage) {
                $cancelData = [
                    'proposal_id'     => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'old_stage'       => $oldStage,
                    'new_stage'       => $newStage,
                    'client_name'     => $clientName,
                    'cancel_reason'   => $cancelReason,
                ];
                $this->sendInternalAfterResponse('funding_cancelled', $proposal, fn () => \App\Services\EmailNotificationService::send('funding_cancelled', $cancelData, $proposal));
                // LF-1133: o endereço segue tal como está — um email inválido
                // é o serviço que o regista como falha visível no processo.
                // LF-100438: sem titular também se avisa (e regista).
                $this->sendClientStageEmail($proposal, 'funding_cancelled_client', $cancelData, $firstHolder, $clientEmailTypes, $skippedClientTypes, $request->boolean('resend_client_email'));
            }

            // Crédito aprovado (LF-241): até aqui esta etapa só disparava o
            // alerta interno acima e o cliente ficava a saber pelo consultor.
            //
            // O guard no oldStage evita o reenvio ao RE-GRAVAR um processo que
            // já está em 'Crédito Aprovado'; recuar e voltar a avançar também
            // não reenvia (LF-100483: sendClientStageEmail consulta o registo
            // de emails e deixa uma linha no histórico).
            if ($newStage === 'Crédito Aprovado' && $oldStage !== 'Crédito Aprovado') {
                $approvedData = [
                    'proposal_id'     => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'old_stage'       => $oldStage,
                    'new_stage'       => $newStage,
                    'client_name'     => $clientName,
                ];
                // LF-1133: o endereço segue tal como está — um email inválido
                // é o serviço que o regista como falha visível no processo.
                // LF-100438: sem titular também se avisa (e regista).
                $this->sendClientStageEmail($proposal, 'funding_approved_client', $approvedData, $firstHolder, $clientEmailTypes, $skippedClientTypes, $request->boolean('resend_client_email'));
            }

            // Escritura: além do genérico 'funding_stage_changed' acima, envia um
            // email dedicado ao responsável (staff) e ao cliente. Guarda no
            // oldStage para não reenviar se 'Escriturado' for gravado novamente.
            if ($newStage === 'Escriturado' && $oldStage !== 'Escriturado') {
                $deededData = [
                    'proposal_id'     => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'old_stage'       => $oldStage,
                    'new_stage'       => $newStage,
                    'client_name'     => $clientName,
                ];
                $this->sendInternalAfterResponse('funding_deeded', $proposal, fn () => \App\Services\EmailNotificationService::send('funding_deeded', $deededData, $proposal));
                // LF-1133: o endereço segue tal como está — um email inválido
                // é o serviço que o regista como falha visível no processo.
                // LF-100438: sem titular também se avisa (e regista).
                $this->sendClientStageEmail($proposal, 'funding_deeded_client', $deededData, $firstHolder, $clientEmailTypes, $skippedClientTypes, $request->boolean('resend_client_email'));
            }

            // The two client-facing stage messages on WhatsApp (LF-152). One
            // call, because this whole block is duplicated verbatim between
            // updateStage and updateStageFromDetail — adding six lines twice per
            // type would have doubled a duplication that already exists.
            // LF-1112: «Escrituras Agendada» → contactos do gestor do banco ao
            // cliente e ao consultor (ou o aviso à GC, sem gestor registado).
            $deedWarning = $this->sendDeedScheduledContacts($proposal, $oldStage, $newStage, $firstHolder, $clientEmailTypes, $skippedClientTypes, $request->boolean('resend_client_email'));

            $this->sendClientStageWhatsApp($proposal, $firstHolder, $oldStage, $newStage, $skippedClientTypes);
        } catch (\Exception $e) {
            Log::warning('Failed to send funding stage changed notification: ' . $e->getMessage());
        }

        // LF-1133: a etapa mudou, mas se o email ao cliente que essa mudança
        // dispara (aprovado / escriturado / cancelado) não saiu, quem gravou
        // tem de o saber agora — não só no histórico.
        $clientEmailWarning = $this->stageClientEmailWarning($proposal, $clientEmailTypes);
        $clientEmailWarning = implode(' ', array_filter([$clientEmailWarning, $deedWarning])) ?: null;

        // If this is an Inertia request, redirect back to reload the page
        if ($request->header('X-Inertia')) {
            return $clientEmailWarning
                ? redirect()->back()->with('warning', $clientEmailWarning)
                : redirect()->back();
        }

        // Otherwise return JSON (for API calls)
        return response()->json([
            'success' => true,
            'warning' => $clientEmailWarning,
            'message' => 'Stage updated successfully',
            'number' => $proposal->number,
        ]);
    }

    /**
     * Update proposal stage from detail page (with notes)
     */
    public function updateStageFromDetail(Request $request, $id)
    {
        $this->checkAccess();

        $validStages = [
            'Novo',
            'RGPD enviado',
            'RGPD Submetido',
            'Documentos requisitados',
            'Documentos em validação',
            'Documentos Aprovados',
            'Simulação banco',
            'Simulação de Bancos Enviada',
            'Banco Selecionado',
            'Crédito Aprovado',
            'Escrituras Agendada',
            'Escriturado',
            'Cancelado',
            'Descontinuado',
        ];

        $validated = $request->validate([
            'stage' => ['required', 'string', 'in:' . implode(',', $validStages)],
            'notes' => 'nullable|string|max:1000',
            'cancel_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        // Check if user can edit stage
        if (!$this->canEditProposal($proposal, 'stage')) {
            abort(403, 'Não tem permissão para alterar a etapa.');
        }

        $oldStage = $proposal->stage;
        $newStage = $validated['stage'];

        // Motivo obrigatório (mín. 5 caracteres, como no modal) ao mover PARA
        // Cancelado/Descontinuado — segue no email ao cliente ("Esta ação
        // deveu-se a ..."). Re-gravações de um processo já nesse estado não o
        // exigem.
        $cancelReason = trim((string) ($validated['cancel_reason'] ?? ''));
        if (in_array($newStage, ['Cancelado', 'Descontinuado'], true)
            && $oldStage !== $newStage
            && mb_strlen($cancelReason) < 5) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'cancel_reason' => 'Indica o motivo para ' . ($newStage === 'Descontinuado' ? 'descontinuar' : 'cancelar') . ' o processo (mínimo 5 caracteres).',
            ]);
        }

        // Check if trying to set final stage (only CreditManager/CEO can)
        $finalStages = ['Escriturado', 'Cancelado', 'Descontinuado'];
        if (in_array($newStage, $finalStages) && !$this->canSetFinalStage()) {
            abort(403, 'Apenas o CEO, a Super Gestor(a) de Crédito e a Gestor(a) de Crédito podem fechar um processo.');
        }

        $this->rejectBankStageForNonCreditRole($oldStage, $newStage);

        // LF-100483: sair de uma etapa final pede confirmação explícita — antes
        // de qualquer efeito (o reenvio do RGPD logo abaixo já envia email).
        $this->requireConfirmationToLeaveFinalStage($request, $oldStage, $newStage);

        $this->rejectIfAutoManagedTarget($proposal, $newStage);
        $this->rejectIfEscrituradoWithoutDocs($proposal, $newStage);

        $this->ensureRgpdConsentAllowsStage($proposal, $newStage);

        if ($newStage === 'RGPD enviado') {
            $this->handleRgpdResendOnStageChange($proposal, $request);
        }

        // LF-100416: gravar a etapa que o processo já tem não é uma mudança de
        // etapa — não grava, não notifica. Antes reenviava o
        // funding_stage_changed à equipa inteira (8 destinatários na validação)
        // de cada vez que alguém carregava em Guardar sem mexer na etapa.
        if ($oldStage === $newStage) {
            return $this->unchangedStageResponse($request, $proposal, jsonForApi: false);
        }

        // Auto-assign process number if leaving "Novo" stage and number is null
        if ($oldStage === 'Novo' && $newStage !== 'Novo' && !$proposal->number) {
            $proposal->number = $this->generateProposalNumber();
        }

        // Track when the proposal entered/left the "Escriturado" stage so the
        // completed view can group escriturados into monthly folders.
        if ($newStage === 'Escriturado' && $oldStage !== 'Escriturado') {
            $proposal->escriturado_at = now();
        } elseif ($newStage !== 'Escriturado' && $oldStage === 'Escriturado') {
            $proposal->escriturado_at = null;
        }

        $proposal->stage = $newStage;
        $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal) {
            $proposal->save();
        });

        // LF-100483: a mudança manual deixa a mesma linha de histórico que as
        // automáticas (quem, de → para).
        $this->recordManualStageChange($proposal, $oldStage, $newStage);

        // LF-100476: recuar à mão para antes da fase dos bancos também pára o
        // envio agendado — senão sairia com o dossier velho quando o processo
        // voltasse a avançar.
        $this->cancelBankSendsOnStageRollback($proposal, $newStage);

        // Send email notification
        $clientEmailTypes = [];
        $skippedClientTypes = [];
        $deedWarning = null; // LF-1112
        try {
            $proposal->loadProposalDetails();
            $holders = $proposal->proposalDetails?->accountHolders;
            $firstHolder = $holders?->firstWhere('first_holder', true) ?? $holders?->first();
            $clientName = $firstHolder?->name;

            // LF-100506: os avisos INTERNOS da mudança de etapa (até 8
            // destinatários) saem depois da resposta — ninguém lê o seu
            // resultado aqui. Os emails ao CLIENTE ficam no pedido: o aviso
            // «NÃO foi enviado» (LF-1133) faz parte desta resposta.
            $stageChangedData = [
                'old_stage' => $oldStage,
                'new_stage' => $newStage,
                'proposal_id' => $proposal->id,
                'proposal_number' => $proposal->number,
                'client_name' => $clientName,
            ];
            $actorId = auth()->id();
            $this->sendInternalAfterResponse('funding_stage_changed', $proposal, fn () => \App\Services\EmailNotificationService::send('funding_stage_changed', $stageChangedData, $proposal, null, $actorId));

            // Cancelamento/Descontinuação: notifica o staff (consultor + gestão de
            // crédito + responsáveis) e o cliente (email próprio). O texto dos
            // templates adapta-se ao estado (Cancelado/Descontinuado). O guard
            // oldStage !== newStage evita reenvios ao re-gravar um processo que
            // já estava nesse estado.
            if (in_array($newStage, ['Cancelado', 'Descontinuado'], true) && $oldStage !== $newStage) {
                $cancelData = [
                    'proposal_id'     => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'old_stage'       => $oldStage,
                    'new_stage'       => $newStage,
                    'client_name'     => $clientName,
                    'cancel_reason'   => $cancelReason,
                ];
                $this->sendInternalAfterResponse('funding_cancelled', $proposal, fn () => \App\Services\EmailNotificationService::send('funding_cancelled', $cancelData, $proposal));
                // LF-1133: o endereço segue tal como está — um email inválido
                // é o serviço que o regista como falha visível no processo.
                // LF-100438: sem titular também se avisa (e regista).
                $this->sendClientStageEmail($proposal, 'funding_cancelled_client', $cancelData, $firstHolder, $clientEmailTypes, $skippedClientTypes, $request->boolean('resend_client_email'));
            }

            // Crédito aprovado (LF-241): até aqui esta etapa só disparava o
            // alerta interno acima e o cliente ficava a saber pelo consultor.
            //
            // O guard no oldStage evita o reenvio ao RE-GRAVAR um processo que
            // já está em 'Crédito Aprovado'; recuar e voltar a avançar também
            // não reenvia (LF-100483: sendClientStageEmail consulta o registo
            // de emails e deixa uma linha no histórico).
            if ($newStage === 'Crédito Aprovado' && $oldStage !== 'Crédito Aprovado') {
                $approvedData = [
                    'proposal_id'     => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'old_stage'       => $oldStage,
                    'new_stage'       => $newStage,
                    'client_name'     => $clientName,
                ];
                // LF-1133: o endereço segue tal como está — um email inválido
                // é o serviço que o regista como falha visível no processo.
                // LF-100438: sem titular também se avisa (e regista).
                $this->sendClientStageEmail($proposal, 'funding_approved_client', $approvedData, $firstHolder, $clientEmailTypes, $skippedClientTypes, $request->boolean('resend_client_email'));
            }

            // Escritura: além do genérico 'funding_stage_changed' acima, envia um
            // email dedicado ao responsável (staff) e ao cliente. Guarda no
            // oldStage para não reenviar se 'Escriturado' for gravado novamente.
            if ($newStage === 'Escriturado' && $oldStage !== 'Escriturado') {
                $deededData = [
                    'proposal_id'     => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'old_stage'       => $oldStage,
                    'new_stage'       => $newStage,
                    'client_name'     => $clientName,
                ];
                $this->sendInternalAfterResponse('funding_deeded', $proposal, fn () => \App\Services\EmailNotificationService::send('funding_deeded', $deededData, $proposal));
                // LF-1133: o endereço segue tal como está — um email inválido
                // é o serviço que o regista como falha visível no processo.
                // LF-100438: sem titular também se avisa (e regista).
                $this->sendClientStageEmail($proposal, 'funding_deeded_client', $deededData, $firstHolder, $clientEmailTypes, $skippedClientTypes, $request->boolean('resend_client_email'));
            }

            // The two client-facing stage messages on WhatsApp (LF-152). One
            // call, because this whole block is duplicated verbatim between
            // updateStage and updateStageFromDetail — adding six lines twice per
            // type would have doubled a duplication that already exists.
            // LF-1112: «Escrituras Agendada» → contactos do gestor do banco ao
            // cliente e ao consultor (ou o aviso à GC, sem gestor registado).
            $deedWarning = $this->sendDeedScheduledContacts($proposal, $oldStage, $newStage, $firstHolder, $clientEmailTypes, $skippedClientTypes, $request->boolean('resend_client_email'));

            $this->sendClientStageWhatsApp($proposal, $firstHolder, $oldStage, $newStage, $skippedClientTypes);
        } catch (\Exception $e) {
            Log::warning('Failed to send funding stage changed notification: ' . $e->getMessage());
        }

        // LF-1133: a etapa mudou, mas se o email ao cliente que essa mudança
        // dispara (aprovado / escriturado / cancelado) não saiu, quem gravou
        // tem de o saber agora — não só no histórico. 'warning' e não 'error':
        // a gravação aconteceu; foi a notificação que falhou.
        $clientEmailWarning = $this->stageClientEmailWarning($proposal, $clientEmailTypes);
        $clientEmailWarning = implode(' ', array_filter([$clientEmailWarning, $deedWarning])) ?: null;
        if ($clientEmailWarning) {
            return redirect()->back()->with('warning', $clientEmailWarning);
        }

        return redirect()->back()->with('success', 'Processo guardado com sucesso.');
    }

    /**
     * LF-100483: etapas finais de que se sai com confirmação — as fechadas
     * (COMPLETED_STAGES) menos as de recusa (WRITE_LOCKED_STAGES), que já têm
     * a sua própria guarda. Fonte única: Proposal.
     */
    private function requireConfirmationToLeaveFinalStage(Request $request, ?string $oldStage, string $newStage): void
    {
        if ($oldStage === $newStage
            || !in_array($oldStage, Proposal::finalStagesRequiringExitConfirmation(), true)
            || $request->boolean('confirm_leave_final')) {
            return;
        }

        throw \Illuminate\Validation\ValidationException::withMessages([
            'confirm_leave_final' => 'O processo está em «' . $oldStage . '». Sair desta etapa?',
            'stage'               => 'O processo está em «' . $oldStage . '». Sair desta etapa? É preciso confirmar.',
        ]);
    }

    /** LF-100483: «Etapa alterada de X para Y por <nome>» no histórico do processo. */
    private function recordManualStageChange(Proposal $proposal, ?string $oldStage, string $newStage): void
    {
        $this->writeStageHistory(
            $proposal,
            'Etapa alterada de «' . ($oldStage ?: '—') . '» para «' . $newStage . '» por ' . (auth()->user()?->name ?: 'utilizador') . '.'
        );
    }

    private function writeStageHistory(Proposal $proposal, string $description): void
    {
        try {
            \App\Models\ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => auth()->id(),
                'description'        => $description,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to write stage history', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * LF-100483: envia o email ao cliente de uma etapa (aprovado / escriturado /
     * cancelado / descontinuado) UMA vez por etapa: se o registo de emails já
     * tem esse tipo enviado AO CLIENTE (não às cópias da equipa) para a MESMA
     * etapa, a re-entrada não o repete — fica uma linha no histórico.
     * `funding_cancelled_client` serve Cancelado, Descontinuado e Recusado RGPD,
     * por isso a chave é tipo + etapa, não só o tipo.
     * `resend_client_email` no pedido força o envio (e deixa linha no histórico).
     * (Os emails à equipa seguem as Definições e continuam a sair.)
     */
    /**
     * LF-100506 — um aviso interno (à equipa) que não precisa de estar na
     * resposta: corre depois de o browser a receber (ReleaseClientEarly, mod_php
     * — o defer() sozinho não liberta o cliente). Best effort como sempre: uma
     * falha fica no log (só ids) e nunca chega ao utilizador.
     */
    private function sendInternalAfterResponse(string $typeKey, Proposal $proposal, \Closure $send): void
    {
        $proposalId = $proposal->id;
        $done = false;
        \App\Support\ReleaseClientEarly::afterResponse(function () use (&$done, $send, $typeKey, $proposalId) {
            // Uma vez: num processo que serve vários pedidos (os testes), os
            // terminating() acumulam-se e correriam outra vez (MailboxEmailSender).
            if ($done) {
                return;
            }
            $done = true;
            try {
                $send();
            } catch (\Throwable $e) {
                Log::warning('Aviso interno falhou depois da resposta', [
                    'type' => $typeKey,
                    'proposal_id' => $proposalId,
                    'error' => get_class($e),
                ]);
            }
        });
    }

    private function sendClientStageEmail(Proposal $proposal, string $typeKey, array $data, $holder, array &$clientEmailTypes, array &$skippedClientTypes, bool $resend = false): void
    {
        $offReason = $this->clientEmailTypeOffReason($typeKey);

        // LF-100438: um processo sem titular não avisa ninguém — tem de o dizer,
        // como a rota das notas já diz. Com o tipo desligado, manda esse motivo
        // (stageClientEmailWarning); senão a falha fica registada e no aviso.
        if (! $holder) {
            if (! $offReason) {
                \App\Models\ProposalEmailLog::recordClientFailure(
                    $proposal,
                    $typeKey,
                    null,
                    null,
                    'O processo não tem titular.',
                    null,
                    true,
                    \App\Models\ProposalEmailLog::REASON_NO_HOLDER
                );
            }
            $clientEmailTypes[] = $typeKey;

            return;
        }

        $stage = (string) ($data['new_stage'] ?? '');
        $sentAt = $this->clientStageEmailSentAt($proposal, $typeKey, $stage, $holder->email);

        if ($sentAt) {
            if ($resend) {
                $this->writeStageHistory(
                    $proposal,
                    'Email ao cliente reenviado a pedido de ' . (auth()->user()?->name ?: 'utilizador')
                    . ' (já tinha sido enviado em ' . $sentAt->format('d/m/Y H:i') . '): '
                    . \App\Models\ProposalEmailLog::attemptedTypeName($typeKey) . '.'
                );
            } else {
                $skippedClientTypes[] = $typeKey;
                $this->writeStageHistory(
                    $proposal,
                    'Email ao cliente não reenviado (já enviado em ' . $sentAt->format('d/m/Y H:i') . '): '
                    . \App\Models\ProposalEmailLog::attemptedTypeName($typeKey) . '.'
                );

                return;
            }
        }

        // LF-100438: com o tipo desligado o aviso no ecrã desaparece com o
        // toast; a linha em «Emails enviados» (e o aviso vermelho do topo) é o
        // que fica a dizer que o cliente não foi avisado. Sem entrar no aviso
        // desta resposta: esse já leva o motivo (stageClientEmailWarning).
        if ($offReason) {
            \App\Models\ProposalEmailLog::recordClientFailure(
                $proposal,
                $typeKey,
                $holder->email,
                $holder->name,
                \Illuminate\Support\Str::ucfirst($offReason) . '.',
                null,
                false,
                \App\Models\ProposalEmailLog::REASON_TYPE_OFF
            );
            $clientEmailTypes[] = $typeKey;

            return;
        }

        // Chaves literais em cada send(): o ClientFacingKeysCoverageTest (LF-100152)
        // deriva CLIENT_FACING_KEYS lendo-as do código; uma variável derrota-o.
        match ($typeKey) {
            'funding_cancelled_client' => \App\Services\EmailNotificationService::send('funding_cancelled_client', $data, $proposal, $holder->email),
            'funding_approved_client'  => \App\Services\EmailNotificationService::send('funding_approved_client', $data, $proposal, $holder->email),
            'funding_deeded_client'    => \App\Services\EmailNotificationService::send('funding_deeded_client', $data, $proposal, $holder->email),
            'funding_deed_scheduled_client' => \App\Services\EmailNotificationService::send('funding_deed_scheduled_client', $data, $proposal, $holder->email),
            default => throw new \InvalidArgumentException("Tipo de email ao cliente desconhecido: {$typeKey}"),
        };
        $clientEmailTypes[] = $typeKey;
    }

    /**
     * LF-100483: quando foi enviado ao cliente (endereço do titular) o email
     * deste tipo para esta etapa. A etapa vem do contexto do registo
     * (`new_stage`, gravado pelo LogProposalEmail); nos registos anteriores a
     * isso deduz-se do tipo e, no cancelado, do assunto (que diz
     * «cancelado» / «descontinuado» / «recusado»).
     */
    private function clientStageEmailSentAt(Proposal $proposal, string $typeKey, string $stage, ?string $recipient): ?\Illuminate\Support\Carbon
    {
        if (! $recipient) {
            return null;
        }

        $rows = \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', $typeKey)
            ->where('recipient_email', $recipient)
            ->whereNotNull('sent_at')
            ->orderBy('sent_at')
            ->get(['sent_at', 'context', 'subject']);

        foreach ($rows as $row) {
            if ($this->clientStageEmailStage($typeKey, $row) === $stage) {
                return \Illuminate\Support\Carbon::parse($row->sent_at);
            }
        }

        return null;
    }

    /**
     * LF-1112: quando saiu um email deste tipo para esta etapa, a qualquer
     * destinatário (o do consultor resolve-se nas Definições de Email, por isso
     * não se compara o endereço).
     */
    private function stageEmailSentAt(Proposal $proposal, string $typeKey, string $stage): ?\Illuminate\Support\Carbon
    {
        $rows = \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', $typeKey)
            ->whereNotNull('sent_at')
            ->orderBy('sent_at')
            ->get(['sent_at', 'context', 'subject']);

        foreach ($rows as $row) {
            if ($this->clientStageEmailStage($typeKey, $row) === $stage) {
                return \Illuminate\Support\Carbon::parse($row->sent_at);
            }
        }

        return null;
    }

    private function clientStageEmailStage(string $typeKey, \App\Models\ProposalEmailLog $row): ?string
    {
        $fromContext = is_array($row->context) ? ($row->context['new_stage'] ?? null) : null;
        if (is_string($fromContext) && $fromContext !== '') {
            return $fromContext;
        }

        return match ($typeKey) {
            'funding_approved_client' => 'Crédito Aprovado',
            'funding_deeded_client'   => 'Escriturado',
            'funding_deed_scheduled_client' => 'Escrituras Agendada',
            'funding_deed_scheduled_consultant' => 'Escrituras Agendada',
            'funding_cancelled_client' => match (true) {
                str_contains(mb_strtolower((string) $row->subject), 'descontinuado') => 'Descontinuado',
                str_contains(mb_strtolower((string) $row->subject), 'recusado')      => 'Recusado RGPD',
                default                                                                => 'Cancelado',
            },
            default => null,
        };
    }

    /**
     * LF-100416 — resposta a uma «mudança» de etapa para a etapa que o processo
     * já tem: nada gravado, nada notificado. A única coisa que pode ter saído é
     * o reenvio do pedido de RGPD («RGPD enviado» → «RGPD enviado» com
     * confirmação, handleRgpdResendOnStageChange), e se esse falhou para o
     * cliente a GC tem de o saber, como numa mudança a sério.
     */
    private function unchangedStageResponse(Request $request, Proposal $proposal, bool $jsonForApi)
    {
        $warning = \App\Models\ProposalEmailLog::failureWarning(
            \App\Models\ProposalEmailLog::takeRecordedFailures($proposal->id)
        );

        // Não se diz «ninguém foi notificado»: o reenvio do RGPD pode ter saído.
        $unchanged = 'O processo já estava em «' . $proposal->stage . '»: a etapa não mudou.';

        if ($jsonForApi && ! $request->header('X-Inertia')) {
            return response()->json([
                'success'   => true,
                'unchanged' => true,
                'warning'   => $warning,
                'message'   => $unchanged,
                'number'    => $proposal->number,
            ]);
        }

        if ($warning) {
            return redirect()->back()->with('warning', $warning);
        }

        // O kanban (flashToastPayload) mostra este texto em vez de «Processo
        // movido para …»; o detalhe mantém o seu «Processo guardado».
        return $jsonForApi
            ? redirect()->back()->with('success', $unchanged)
            : redirect()->back();
    }

    /**
     * O aviso de uma mudança de etapa sobre os emails AO CLIENTE que ela
     * dispara: os que falharam no envio (LF-1133) e — LF-100416 — os que nem
     * foram tentados porque o tipo está desligado em Admin → Definições de
     * Email. Sem a segunda parte a resposta dizia «Stage updated successfully»
     * e a GC ficava convencida de que o cliente tinha sido avisado. Mesmo
     * texto que a rota das notas usa para o tipo desligado.
     *
     * @param string[] $clientEmailTypes tipos de cliente que a mudança pediu
     */
    private function stageClientEmailWarning(Proposal $proposal, array $clientEmailTypes): ?string
    {
        $parts = [\App\Models\ProposalEmailLog::failureWarning(
            \App\Models\ProposalEmailLog::takeRecordedFailures($proposal->id)
        )];

        foreach (array_unique($clientEmailTypes) as $typeKey) {
            $offReason = $this->clientEmailTypeOffReason($typeKey);
            if (! $offReason) {
                continue;
            }
            $parts[] = 'A etapa foi guardada, mas o email ao cliente NÃO foi enviado: ' . $offReason . '.';
        }

        $parts = array_filter($parts);

        return $parts ? implode(' ', $parts) : null;
    }

    /**
     * LF-100438 — porque é que um tipo de email ao cliente não pode sair, ou
     * null se pode. «Desligado em Admin → Definições de Email» só é verdade
     * quando lá há um interruptor para o ligar: um tipo inexistente ou com
     * is_active=false não se liga nessa página, e mandar a GC procurá-lo lá
     * era mandá-la ao sítio errado. Mesma decisão que
     * EmailNotificationService::isEnabled(), separada por motivo.
     */
    private function clientEmailTypeOffReason(string $typeKey): ?string
    {
        if (\App\Services\EmailNotificationService::isEnabled($typeKey)) {
            return null;
        }

        $type = \App\Models\EmailNotificationType::where('key', $typeKey)->first();
        $name = '"' . \App\Models\ProposalEmailLog::attemptedTypeName($typeKey) . '"';

        if (! $type) {
            return 'o tipo ' . $name . ' não existe na plataforma e não se pode ligar em Admin → Definições de Email (contacte o suporte técnico)';
        }
        if (! $type->is_active) {
            return 'o tipo ' . $name . ' está inativo na plataforma e não se pode ligar em Admin → Definições de Email (contacte o suporte técnico)';
        }

        return 'o tipo ' . $name . ' está desligado em Admin → Definições de Email';
    }

    /**
     * Update account holder information
     */
    public function updateAccountHolder(Request $request, $proposalId, $holderId)
    {
        $this->checkAccess();

        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            'name' => self::HOLDER_NAME_RULE,
            'email' => 'required|string|email|max:255',
            'phone' => 'required|string|max:50',
            // RGPD opt-in for the WhatsApp channel (LF-152). Optional — omitted
            // requests leave the stored value untouched.
            //
            // 'boolean' and NOT 'nullable|boolean': under nullable, a request
            // carrying an explicit null passed validation, satisfied the
            // array_key_exists check below and was cast to false, silently
            // WITHDRAWING a consent. Absent still means "leave alone"; present
            // now has to say true or false.
            'whatsapp_opt_in' => 'sometimes|boolean',
            // LF-1646 (race): the value the card was showing when it was opened.
            // Without it the server cannot tell "staff ticked the box" from "the
            // form still shows a consent the client withdrew a minute ago on the
            // public page" — and the second re-enabled the withdrawn permission.
            // Required whenever the opt-in is sent, so no caller can bring the
            // stale-form overwrite back by leaving it out.
            'whatsapp_opt_in_seen' => 'required_with:whatsapp_opt_in|boolean',
            // Nullable, NOT required, and deliberately so: the column was made
            // nullable by 2025_12_03_221256 and holders created before the field
            // was collected still have it empty. Requiring it here would block
            // editing those holders' name or email until somebody invented a
            // birth date. Same date rules as emission and process creation.
            'birth_date' => self::HOLDER_BIRTH_DATE_RULE,
        ], [
            'birth_date.date' => 'A data de nascimento deve ser uma data válida.',
            'birth_date.before_or_equal' => 'A data de nascimento deve ser hoje ou no passado.',
        ]);

        // The date input posts '' when cleared. Store NULL instead, so "unknown"
        // has one representation in a column that is a string, not a date.
        $birthDate = ($validated['birth_date'] ?? '') !== '' ? $validated['birth_date'] : null;

        // Check if this is a mock process
        if (str_starts_with($proposalId, 'mock_process_')) {
            if (!MockModeService::isMockModeEnabled()) {
                abort(404);
            }

            $mockProcess = collect(MockModeService::getMockProcesses())->firstWhere('id', $proposalId);
            if (!$mockProcess || $mockProcess['creator_id'] != Auth::id()) {
                abort(404);
            }

            // Update account holder in mock process
            $accountHolders = $mockProcess['proposal_details']['account_holders'] ?? [];
            $holderIndex = null;

            // Find holder by ID (could be mock_holder_X or index)
            foreach ($accountHolders as $index => $holder) {
                $holderIdInArray = $holder['id'] ?? 'mock_holder_' . $index;
                if ($holderIdInArray == $holderId ||
                    (is_numeric($holderId) && $index == (int)$holderId) ||
                    $holderId == 'mock_holder_' . $index) {
                    $holderIndex = $index;
                    break;
                }
            }

            if ($holderIndex !== null && isset($accountHolders[$holderIndex])) {
                $accountHolders[$holderIndex]['name'] = $validated['name'];
                $accountHolders[$holderIndex]['email'] = $validated['email'];
                $accountHolders[$holderIndex]['phone'] = $validated['phone'];
                $accountHolders[$holderIndex]['phone_number'] = $validated['phone'];
                if (array_key_exists('whatsapp_opt_in', $validated)) {
                    $optIn = (bool) $validated['whatsapp_opt_in'];
                    $accountHolders[$holderIndex]['whatsapp_opt_in'] = $optIn;
                    // Mirror the evidence too, so a trainee's card reads the same
                    // sentence a real gestor's does instead of falling into the
                    // "sem registo" branch meant for pre-2026-09 rows. Stores the
                    // NAME, not an id: the mock read path has no User lookup.
                    // Same transition rule as the model — stamp on the way in,
                    // clear on the way out.
                    if ($optIn && empty($accountHolders[$holderIndex]['whatsapp_opt_in_at'])) {
                        $accountHolders[$holderIndex]['whatsapp_opt_in_at'] = now()->format('d-m-Y H:i');
                        $accountHolders[$holderIndex]['whatsapp_opt_in_by'] = Auth::user()?->name;
                        $accountHolders[$holderIndex]['whatsapp_opt_in_source'] = \App\Models\AccountHolder::WHATSAPP_SOURCE_STAFF;
                    } elseif (!$optIn) {
                        $accountHolders[$holderIndex]['whatsapp_opt_in_at'] = null;
                        $accountHolders[$holderIndex]['whatsapp_opt_in_by'] = null;
                        $accountHolders[$holderIndex]['whatsapp_opt_in_source'] = null;
                    }
                }
                $accountHolders[$holderIndex]['birth_date'] = $birthDate;

                $mockProcess['proposal_details']['account_holders'] = $accountHolders;
                MockModeService::updateMockProcess($proposalId, $mockProcess);

                return redirect()->back()->with('success', 'Titular guardado.');
            }

            abort(404, 'Account holder not found');
        }

        // Fail-safe: Ensure we're NOT in mock mode before database operations
        MockModeService::ensureNotMockMode();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);

        // Check if user can edit account holder
        if (!$this->canEditProposal($proposal, 'account_holder')) {
            abort(403, 'Não tem permissão para editar os dados do titular.');
        }

        $proposal->loadProposalDetails();

        // LF-100125: no funding_proposals row → there is no titular to update.
        // 404, same as an unknown holder id — not a 500 on a null dereference.
        $details = $proposal->proposalDetails;
        if (!$details instanceof FundingProposal) {
            abort(404);
        }

        [$linksChanged, $consent] = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($holderId, $proposal, $validated, $request, $birthDate) {
            $proposal->unsetRelations()->refresh();
            if (! $this->canEditProposal($proposal, 'account_holder')) {
                abort(403, 'Não tem permissão para editar os dados do titular.');
            }
            $proposal->loadProposalDetails();
            if (! $proposal->proposalDetails instanceof FundingProposal) {
                abort(404);
            }
            // Re-read email AND WhatsApp evidence under the same locks (LF-1646).
            $holder = $proposal->proposalDetails->accountHolders()->whereKey($holderId)->lockForUpdate()->firstOrFail();
            // LF-100918: the coordinator roles see the holder masked («Nome
            // (Anónimo)», anonymized@example.com, N/A, no birth date) and the card
            // posts those values back on every save. They never saw the real ones,
            // so for them the save keeps what is stored (no email change, no link
            // rotation); only the WhatsApp permission below can change.
            $masked = ProcessManagementAccess::hidesDocumentPanels(Auth::user());
            $rotate = ! $masked && strcasecmp(trim((string) $holder->email), trim($validated['email'])) !== 0;
            if (! $masked) {
                $holder->name = $validated['name'];
                $holder->email = $validated['email'];
                $holder->phone_number = $validated['phone'];
                $holder->birth_date = $birthDate;
            }
            $stored = (bool) $holder->whatsapp_opt_in;

            // Only a change the person made on the card counts: the box differs
            // from what the card showed when it was opened. A name save that
            // leaves the box as it was must not touch the consent, whatever the
            // client did on the public page meanwhile — a withdrawal always wins
            // over a form that was simply re-sent.
            if (array_key_exists('whatsapp_opt_in', $validated)
                && (bool) $validated['whatsapp_opt_in'] !== (bool) $validated['whatsapp_opt_in_seen']) {
                // The transition rule (stamp only on false→true, leave a standing
                // consent alone, clear the whole evidence set on withdrawal) lives on
                // the model, because this is one of THREE places that record this
                // consent — the public financing form and the RGPD signing page are
                // the others, and writing the rule out three times is how the "an
                // unrelated re-save moved the Art. 7 date" bug gets back in.
                //
                // The staff label, not the client's first-person sentence: storing
                // the latter here would claim the client read something he was never
                // shown. whatsapp_opt_in_source is what tells the two apart later.
                $holder->recordWhatsAppOptIn(
                    (bool) $validated['whatsapp_opt_in'],
                    \App\Models\AccountHolder::WHATSAPP_SOURCE_STAFF,
                    \App\Models\AccountHolder::WHATSAPP_CONSENT_TEXT_STAFF,
                    Auth::id(),
                    $request->ip(),
                );
            }
            $holder->save();

            // LF-1646: the permission moving is evidence (Art. 7) — one line in
            // the process history when the value really changed, same rule as
            // the public RGPD toggle. A refused grant (2nd titular) is no event.
            if ((bool) $holder->whatsapp_opt_in !== $stored) {
                \App\Services\WhatsAppConsentHistory::byStaff(
                    (int) $proposal->id,
                    $proposal->proposal_status_id,
                    Auth::id(),
                    (bool) $holder->first_holder,
                    (bool) $holder->whatsapp_opt_in,
                );
            }
            if (! $rotate) {
                return [false, null];
            }
            \App\Models\ProposalRgpdConsent::where('proposal_id', $proposal->id)
                ->where('account_holder_id', $holder->id)
                ->whereNull('signed_at')
                ->whereNull('rejected_at')
                ->whereNull('superseded_at')
                ->update(['superseded_at' => now()]);

            return [true, $proposal->rotateClientLinksFor($holder)];
        });

        if ($linksChanged) {
            // The email and every revocation are committed before a notice can leave.
            $reissue = $consent?->sendLinkReissuedEmail($validated['email']);

            return match ($reissue) {
                'failed' => redirect()->back()->with('warning', 'Titular atualizado e links anteriores desativados, mas o email com o novo link de retirada do RGPD não saiu: o cliente não tem esse link até ao próximo email do processo. Verifique as Definições de Email e avise o cliente.'),
                'shared_address' => redirect()->back()->with('warning', 'Titular atualizado e links anteriores desativados. O novo endereço é partilhado com outro titular, por isso o link de retirada do RGPD não foi enviado e os emails seguintes também não o levam. Corrija o email do titular para um endereço só dele: o link segue quando o guardar.'),
                default => redirect()->back()->with('success', 'Titular atualizado. Como o email mudou, os links enviados para o endereço anterior deixaram de funcionar. Se houver pedidos em curso, reenvie-os a partir do processo.'
                    . ($reissue === 'sent' ? ' O novo link para consultar ou retirar o consentimento foi enviado para o novo endereço.' : '')),
            };
        }

        return redirect()->back()->with('success', 'Titular guardado.');
    }

    /**
     * How long an identical free-text WhatsApp to the same process is treated as
     * a repeat of the one already sent (L-12). Long enough to swallow a double
     * click or a retried request, short enough that a deliberate "sim" typed
     * twice a minute apart still goes out twice.
     *
     * Since LF-152 the only sender is a process note addressed to the client
     * with the WhatsApp channel ticked — see addProcessNote().
     */
    private const WHATSAPP_REPLY_DEDUPE_SECONDS = 60;

    /**
     * Strip URLs out of a WhatsApp body before it is rendered in the backoffice.
     *
     * Used only on OUTBOUND rows, whose body is our own snapshot of a Meta
     * template. Both templates end in a capability URL — the RGPD signing token
     * and the documents upload token — and neither is something a member of
     * staff needs in order to read the conversation.
     *
     * Replaced rather than truncated so the line still reads as the sentence
     * that was sent, which is the whole point of showing the body at all.
     */
    public static function withoutLinks(?string $body): ?string
    {
        if ($body === null || $body === '') {
            return $body;
        }

        return preg_replace('~https?://\S+~i', '[ligação]', $body);
    }


    /**
     * Whether the current user may add a 2.º titular to a running process
     * (LF-100084). Deliberately stricter than 'account_holder', which lets a
     * consultant fix a typo in his own client's name: adding a titular rewinds
     * the process, re-opens the documentation and mails the client, so it is
     * the credit team's call. Same audience as the documentation validation.
     */
    private function canAddAccountHolder($proposal): bool
    {
        return $this->canManageDocsValidation($proposal);
    }

    /**
     * Add a 2.º titular to a process already under way.
     *
     * The stage/documentation consequences all live in SecondHolderService —
     * see the rule documented there.
     */
    public function addAccountHolder(Request $request, $proposalId)
    {
        $this->checkAccess();

        MockModeService::ensureNotMockMode();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);

        if (!$this->canAddAccountHolder($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode adicionar um titular ao processo.');
        }

        // LF-1494: on a company process the person added is a managing partner.
        $proposal->loadProposalDetails();
        $isCompany = \App\Support\FinancingType::isCompany($proposal->proposalDetails?->financing_type);
        $who = $isCompany ? 'sócio-gerente' : '2.º titular';

        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            'name'       => 'required|string|max:255',
            'email'      => 'required|string|email|max:255',
            'phone'      => ['required', 'string', 'max:50', 'regex:/^[0-9+\s-]{7,20}$/'],
            'birth_date' => 'required|date|before_or_equal:today',
            'nif'        => 'nullable|digits:9',
        ], [
            'name.required'                => "O nome do {$who} é obrigatório.",
            'email.required'               => "O email do {$who} é obrigatório.",
            'email.email'                  => 'Indica um email válido — é para lá que segue o pedido de RGPD.',
            'phone.required'               => "O contacto telefónico do {$who} é obrigatório.",
            'phone.regex'                  => 'O telefone deve ter entre 7 e 20 caracteres (números, espaços, hífens ou +).',
            'birth_date.required'          => "A data de nascimento do {$who} é obrigatória.",
            'birth_date.before_or_equal'   => 'A data de nascimento deve ser hoje ou no passado.',
            'nif.digits'                   => 'O NIF deve ter 9 dígitos.',
        ]);

        $result = \App\Services\SecondHolderService::add($proposal, $validated, Auth::user());

        $message = $isCompany ? 'Sócio-gerente adicionado.' : '2.º titular adicionado.';
        $message .= $result['email_sent']
            ? ' Pedido de RGPD enviado a ' . $result['holder']->name . '.'
            : ' O pedido de RGPD não saiu — usa "Enviar novo pedido" no cartão do ' . ($isCompany ? 'sócio-gerente' : 'titular') . '.';

        if ($result['rewound_from']) {
            $message .= ' O processo recuou de «' . $result['rewound_from'] . '» para «RGPD enviado»'
                . ($isCompany ? '.' : '; a documentação já validada do 1.º titular mantém-se.');
        }

        return redirect()->back()->with('success', $message);
    }

    /**
     * Remove a titular who was added to a running process, and put the process
     * back where it was. The way out when the added titular refuses the RGPD
     * or never signs — see SecondHolderService::remove().
     */
    public function removeAccountHolder(Request $request, $proposalId, $holderId)
    {
        $this->checkAccess();

        MockModeService::ensureNotMockMode();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);

        if (!$this->canAddAccountHolder($proposal)) {
            abort(403, 'Apenas a gestão de crédito pode remover um titular do processo.');
        }

        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails?->accountHolders()->where('id', $holderId)->first();

        if (!$holder) {
            return back()->withErrors(['titular' => 'Titular não encontrado.']);
        }

        $result = \App\Services\SecondHolderService::remove($proposal, $holder, Auth::user());

        $message = 'Titular ' . $result['holder_name'] . ' removido do processo,'
            . ' juntamente com os documentos, o consentimento RGPD e as mensagens de WhatsApp dele.';

        if ($result['restored_to']) {
            $message .= ' O processo voltou a «' . $result['restored_to'] . '».';
        }

        return redirect()->back()->with('success', $message);
    }

    /**
     * Upload document for proposal or account holder
     */
    public function uploadDocument(Request $request, $proposalId)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:16384', // 16MB max
            'holder_id' => 'nullable',
            'document_type' => 'nullable|string|max:255',
            'funding_required_document_id' => 'nullable|integer|exists:funding_required_documents,id',
        ], [
            'file.required' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.file' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.mimes' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.max' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
        ]);

        // Check if this is a mock process
        if (str_starts_with($proposalId, 'mock_process_')) {
            if (!MockModeService::isMockModeEnabled()) {
                abort(404);
            }

            $mockProcess = collect(MockModeService::getMockProcesses())->firstWhere('id', $proposalId);
            if (!$mockProcess || $mockProcess['creator_id'] != Auth::id()) {
                abort(404);
            }

            $file = $request->file('file');
            $user = Auth::user();
            $user_role = $user->getRoleNames()->first();

            // For Trainee users in mock mode, don't store the file - just store metadata
            $tempPath = null; // No file storage for trainees

            // Generate mock document ID
            $documents = $mockProcess['documents'] ?? [];
            $documentId = 'mock_doc_' . str_replace('mock_process_', '', $proposalId) . '_' . (count($documents) + 1);

            // Normalize holder_id - could be mock_holder_X or index
            $holderId = $validated['holder_id'] ?? null;
            if ($holderId !== null) {
                // If it's numeric, convert to mock_holder_X format
                if (is_numeric($holderId)) {
                    $holderId = 'mock_holder_' . (int)$holderId;
                }
            }

            $document = [
                'id' => $documentId,
                'name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'url' => '#', // No real URL for mock documents
                'temp_path' => $tempPath,
                'proposal_id' => $proposalId,
                'account_holder_id' => $holderId,
                'document_type' => $validated['document_type'] ?? 'other',
                'is_mock' => true,
                'created_at' => now()->toDateTimeString(),
            ];

            $documents[] = $document;
            $mockProcess['documents'] = $documents;
            MockModeService::updateMockProcess($proposalId, $mockProcess);

            // If this is an Inertia request, redirect back to reload the page
            if ($request->header('X-Inertia')) {
                return redirect()->back();
            }

            // Otherwise return JSON (for API calls)
            return response()->json([
                'success' => true,
                'message' => 'Document uploaded successfully',
                'document' => [
                    'id' => $documentId,
                    'name' => $document['name'],
                    'url' => $document['url'],
                ],
            ]);
        }

        // Fail-safe: Ensure we're NOT in mock mode before database operations
        MockModeService::ensureNotMockMode();

        // Validate holder_id exists for real processes
        $request->validate([
            'holder_id' => 'nullable|exists:account_holders,id',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);

        if (!$this->canEditProposal($proposal, 'upload_document')) {
            abort(403, 'Não tem permissão para carregar documentos neste processo.');
        }

        // O holder_id tem de pertencer a ESTE processo. A regra
        // exists:account_holders,id só garante que o titular existe — não que é
        // deste processo; sem esta verificação um id de outro processo era aceite
        // e o ficheiro ficava associado a um titular alheio.
        if (!empty($validated['holder_id'])) {
            $proposal->loadProposalDetails();
            $belongsToProposal = $proposal->proposalDetails?->accountHolders
                ?->contains('id', (int) $validated['holder_id']) ?? false;
            if (!$belongsToProposal) {
                abort(404, 'Titular não pertence a este processo.');
            }
        }

        // Slot upload: the file is being assigned to one of the financing's
        // required documents. Allowed at any point of the documental window
        // (client decision 19/08: "sempre") — before the client submits the file
        // pre-fills his page and the reminders stop asking for it; after approval
        // it stays outside the closed validation cycle (see outside_cycle in the
        // checklist payload). While a cycle is open it enters validation like any
        // client upload.
        if (!empty($validated['funding_required_document_id'])) {
            $requiredDoc = FundingRequiredDocument::findOrFail($validated['funding_required_document_id']);
            // LF-1101: um pedido «Outros documentos» só existe no processo que o fez.
            if ($requiredDoc->isExtraSlot() && (int) $requiredDoc->proposal_id !== (int) $proposal->id) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'funding_required_document_id' => 'Esse pedido não pertence a este processo.',
                ]);
            }
            $holderId = $requiredDoc->is_per_holder ? ($validated['holder_id'] ?? null) : null;

            $this->writeUnlessRgpdWithdrawn($proposal, function () use ($request, $proposal, $requiredDoc, $holderId) {
                try {
                    $slotDoc = FundingDocumentRequestService::storeUploadedDocument(
                        $request->file('file'),
                        $proposal,
                        $requiredDoc,
                        $holderId
                    );
                    // Upload feito pela staff → publica-o de imediato (submitted_at)
                    // para aparecer no painel "Documentos Submetidos pelo Cliente" e
                    // na página pública do cliente. Sem isto, o documento ficava
                    // invisível (o painel só mostra submitted_at). created_by marca-o
                    // como carregado pela staff (via "Outros Documentos"), para o
                    // distinguir dos submetidos pelo cliente — é também o que o
                    // exclui do botão "Submeter" do cliente e, fora da janela de
                    // validação, do contador de categorias validadas.
                    $slotDoc->update(['submitted_at' => now(), 'created_by' => Auth::id()]);
                } catch (\Throwable $e) {
                    Log::error('Failed to store staff slot document', [
                        'proposal_id'  => $proposal->id,
                        'required_doc' => $requiredDoc->id,
                        'error'        => $e->getMessage(),
                    ]);
                    // ValidationException (not back()->withErrors): the card posts via
                    // axios with Accept: application/json — a 302 redirect would be
                    // followed silently and read as success (the §13.7 false-positive).
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'file' => 'Falha ao guardar o ficheiro. Tenta novamente.',
                    ]);
                }
            });

            if ($request->header('X-Inertia')) {
                return redirect()->back();
            }
            return response()->json(['success' => true, 'message' => 'Document uploaded successfully']);
        }

        $file = $request->file('file');
        $originalFileSize = $file->getSize();
        $fileSize = $originalFileSize;
        $pdfCompression = null;

        // Compress PDF server-side with Ghostscript (silent — no user-facing errors)
        if (strtolower($file->getClientOriginalExtension()) === 'pdf') {
            $pdfService = app(PdfCompressionService::class);
            if ($pdfService->isAvailable()) {
                $result = $pdfService->compress($file->getRealPath());
                if ($result['compressed']) {
                    $fileSize = $result['compressedSize'];
                }
                $pdfCompression = [
                    'originalSize' => $originalFileSize,
                    'compressedSize' => $fileSize,
                    'compressed' => $result['compressed'],
                ];
            }
        }

        // PRIVATE disk (LF-100089): these are the client's own documents —
        // identity papers, payslips, bank statements attached to a credit
        // process. On the public disk each one was readable at
        // /storage/documents/{hash}.{ext} by anyone at all, and that URL was
        // both handed to the frontend and stored in the row. Reads go through
        // documents.view / documents.download, which authorize first.
        $document = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($file, $fileSize, $proposal, $validated) {
            $path = DocumentStorageService::storePersonalFile($file, 'documents');

            $document = Document::create([
                'name' => $file->getClientOriginalName(),
                'path' => $path,
                'size' => $fileSize,
                // Not web-served any more; payloads emit the authenticated route.
                'url' => null,
                'proposal_id' => $proposal->id,
                'account_holder_id' => $validated['holder_id'] ?? null,
                'created_by' => Auth::id(),
                'document_type' => $validated['document_type'] ?? 'other',
            ]);

            return $document;
        });

        // If this is an Inertia request, redirect back to reload the page
        if ($request->header('X-Inertia')) {
            return redirect()->back();
        }

        // Otherwise return JSON (for API calls)
        $response = [
            'success' => true,
            'message' => 'Document uploaded successfully',
            'document' => [
                'id' => $document->id,
                'name' => $document->name,
                'url' => $document->viewUrl(),
            ],
        ];

        if ($pdfCompression) {
            $response['pdfCompression'] = $pdfCompression;
        }

        return response()->json($response);
    }

    /**
     * Delete document
     */
    public function deleteDocument(Request $request, $documentId)
    {
        $this->checkAccess();

        // Check if this is a mock document
        if (str_starts_with($documentId, 'mock_doc_')) {
            if (!MockModeService::isMockModeEnabled()) {
                abort(404);
            }

            // Extract proposal ID from document ID (format: mock_doc_{processNumber}_{index})
            // Find all mock processes and search for the document
            $mockProcesses = MockModeService::getMockProcesses();
            $mockProcess = null;
            $proposalId = null;

            foreach ($mockProcesses as $process) {
                if ($process['creator_id'] != Auth::id()) {
                    continue;
                }
                $documents = $process['documents'] ?? [];
                foreach ($documents as $doc) {
                    if ($doc['id'] === $documentId) {
                        $mockProcess = $process;
                        $proposalId = $process['id'];
                        break 2;
                    }
                }
            }

            if (!$mockProcess || !$proposalId) {
                abort(404, 'Mock document not found');
            }

            $mockProcess = collect(MockModeService::getMockProcesses())->firstWhere('id', $proposalId);
            if (!$mockProcess || $mockProcess['creator_id'] != Auth::id()) {
                abort(404);
            }

            // Remove document from mock process
            $documents = $mockProcess['documents'] ?? [];
            $documents = array_filter($documents, function($doc) use ($documentId) {
                return $doc['id'] !== $documentId;
            });
            $mockProcess['documents'] = array_values($documents);
            MockModeService::updateMockProcess($proposalId, $mockProcess);

            // If this is an Inertia request, redirect back to reload the page
            if ($request->header('X-Inertia')) {
                return redirect()->back();
            }

            // Otherwise return JSON (for API calls)
            return response()->json([
                'success' => true,
                'message' => 'Document deleted successfully',
            ]);
        }

        // Em modo formação (Formando) só existem os documentos de exercício
        // (mock_doc_…), tratados acima. Um id real é um documento que ele não
        // tem: 404, como o documento de exercício que não é dele — e não o 500
        // do fail-safe logo abaixo, que continua lá como segunda defesa.
        if (MockModeService::isMockModeEnabled()) {
            abort(404, 'Documento não encontrado.');
        }

        // Fail-safe: Ensure we're NOT in mock mode before database operations
        MockModeService::ensureNotMockMode();

        $document = Document::findOrFail($documentId);

        // Get the proposal to check permissions
        $proposal = Proposal::where('business_sector_id', 2)
            ->where('id', $document->proposal_id)
            ->firstOrFail();

        // Check if user can delete documents (Consultants cannot delete)
        if (!$this->canEditProposal($proposal, 'delete_document')) {
            abort(403, 'Não tem permissão para eliminar documentos.');
        }

        // LF-100415: apagar o Cartão de Cidadão do cliente segue a regra de
        // IdentityDocumentAccess, como em /propostas/…/cc-documents. Sem isto
        // um TeamDirector interno apagava aqui, no processo da sua equipa, o CC
        // de crédito que as duas portas lhe recusam.
        if (\App\Support\IdentityDocumentAccess::isIdentityDocument($document)
            && !\App\Support\IdentityDocumentAccess::allows(Auth::user(), $proposal)) {
            abort(403, 'Não tem permissão para apagar este documento.');
        }

        // LF-100101: deleting a document the credit team had ALREADY validated
        // silently reopened its slot to "Não submetido" — the client only found
        // out from the next generic reminder, or never. Capture whether it was
        // validated (and its client-facing name) BEFORE the row is gone, so we
        // can notify him to reenviar. Rejecting is the preferred path (it carries
        // a reason and its own email); this covers the exceptional deletion.
        $wasValidated = $document->review_status === 'approved';
        $removedLabel = $this->documentClientLabel($document, $proposal);

        // Delete the file from storage. Everything lives on the private disk
        // since LF-100089; rows predating documents:move-to-private may still
        // have their only copy on the public one — deleteFile() covers both.
        DocumentStorageService::deleteFile($document->path);

        $document->delete();

        // Notify the client that a validated document was removed and must be
        // reenviado. Gated through EmailNotificationService (admin-toggleable);
        // best-effort, so a mail failure never blocks the deletion.
        if ($wasValidated) {
            try {
                \App\Services\FundingDocumentRequestService::notifyValidatedDocumentRemoved($proposal, $removedLabel);
            } catch (\Throwable $e) {
                Log::warning('Failed to notify client of validated document removal', [
                    'proposal_id' => $proposal->id,
                    'document_id' => $documentId,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        // If this is an Inertia request, redirect back to reload the page
        if ($request->header('X-Inertia')) {
            return redirect()->back();
        }

        // Otherwise return JSON (for API calls)
        return response()->json([
            'success' => true,
            'message' => 'Document deleted successfully',
        ]);
    }

    /**
     * Client-facing name of a document, for the "documento removido" notice: the
     * required-document title when it fills a slot (e.g. "Recibos de vencimento"),
     * otherwise the file's own label/name. Mirrors how the validation panel and
     * the rejection email name a document.
     */
    private function documentClientLabel(Document $document, Proposal $proposal): string
    {
        // fieldLabel() is the required-document title for a slot doc;
        // identityLabel() names an identity document; otherwise the file's name.
        $label = trim((string) ($document->fieldLabel() ?: $document->identityLabel() ?: $document->name));
        if ($label === '') {
            $label = 'Documento';
        }

        // With two titulares the same category exists twice ("Recibos de
        // vencimento" for each). The notice goes to the 1st holder's inbox, so
        // without the name he cannot tell WHICH holder's document to reenviar —
        // prefix it, exactly as the rejection email does.
        if ($document->account_holder_id) {
            $proposal->loadProposalDetails();
            $holders = $proposal->proposalDetails?->accountHolders()
                ->orderByDesc('first_holder')->orderBy('id')->get(['id', 'name', 'first_holder']);
            if ($holders && $holders->count() > 1) {
                $holder = $holders->firstWhere('id', $document->account_holder_id);
                $name = trim((string) ($holder?->name ?? ''));
                if ($name !== '') {
                    $label = $name . ' — ' . $label;
                }
            }
        }

        return $label;
    }

    /**
     * Add a new process note (comment)
     */
    /**
     * Normalise the note's assigned_to value into a whitelisted set of recipient
     * tokens: consultor (process handler / Gestor(a) de Crédito), cliente,
     * parceiro (Parceiro(a) de Negócio). Accepts a comma-joined string and the
     * legacy "ambos" value (= consultor + cliente). Unknown tokens are dropped.
     */
    private function parseNoteTargets(?string $assigned): array
    {
        if ($assigned === null || trim($assigned) === '') {
            return [];
        }

        $tokens = collect(explode(',', $assigned))
            ->map(fn ($t) => trim($t))
            ->flatMap(fn ($t) => $t === 'ambos' ? ['consultor', 'cliente'] : [$t])
            ->filter(fn ($t) => in_array($t, ['consultor', 'cliente', 'parceiro'], true))
            ->unique()
            ->values()
            ->all();

        return $tokens;
    }

    /**
     * LF-1478 (fase 1): «Chamada Zoom» / «Relatório Zoom» ainda não ligam ao
     * Zoom; só deixam o pedido registado na timeline como nota INTERNA de texto
     * fixo (sem destinatários, sem canais: nem email, nem WhatsApp, nem sino).
     * A autorização é a de «Criar nota» (authz:canEditProposal na rota + o
     * mesmo canEditProposal 'add_note' do addProcessNote): não há permissão nova.
     */
    public function requestZoom(Request $request, $id)
    {
        $this->checkAccess();

        $validated = $request->validate(['kind' => 'required|in:call,report']);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        if (!$this->canEditProposal($proposal, 'add_note')) {
            abort(403, 'Não tem permissão para adicionar notas a este processo.');
        }

        $name = Auth::user()->name;
        $text = $validated['kind'] === 'call'
            ? "Reunião Zoom pedida por {$name}"
            : "Relatório Zoom pedido por {$name}";

        // Sob o bloqueio do processo: «Recusado RGPD» está fechado e expurgado.
        $note = $this->writeUnlessRgpdWithdrawn($proposal, fn () => \App\Models\ProcessNote::create([
            'proposal_id' => $proposal->id,
            'user_id' => Auth::id(),
            'note' => $text,
            'assigned_to' => null,
            'delivery_channels' => null,
            'recipient_holder_id' => null,
        ]));

        return response()->json(['success' => true, 'note' => ['id' => $note->id, 'note' => $note->note]]);
    }

    /**
     * Rótulo do autor de uma nota + a preposição contraída correta para a frase
     * "Foi adicionada uma nova nota ao processo <preposição> <rótulo>".
     *
     * Em pt-PT a preposição "por" contrai obrigatoriamente com o artigo do
     * papel: "pela" (feminino) / "pelo" (masculino). Centralizar aqui garante
     * que a construção funciona para TODOS os papéis (LF-332) e não apenas para
     * a Gestora de Crédito — o bug original interpolava o rótulo depois de um
     * "por" fixo, produzindo "por Gestora de Crédito" em vez de "pela Gestora
     * de Crédito". Papéis sem rótulo mapeado caem em "por" (sem contração), que
     * é gramaticalmente seguro.
     *
     * @return array{label: ?string, preposition: string}
     */
    private function noteAuthorAttribution(?string $role): array
    {
        return match (true) {
            in_array($role, ['CreditTeamManager', 'CreditManager', 'CEO'], true)
                => ['label' => 'Gestora de Crédito', 'preposition' => 'pela'],
            $role === 'Consultant'
                => ['label' => 'Consultor', 'preposition' => 'pelo'],
            default
                => ['label' => $role ?: null, 'preposition' => 'por'],
        };
    }

    public function addProcessNote(Request $request, $id)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'note' => 'required|string|max:5000',
            // assigned_to is a set of recipient tokens (comma-joined). Tokens:
            //   consultor  -> the process handler (Gestor(a) de Crédito, LF-242)
            //   cliente    -> the account holder
            //   parceiro   -> the Parceiro(a) de Negócio associated with the process
            // Legacy value "ambos" is still accepted (= consultor + cliente).
            'assigned_to' => 'nullable|string|max:64',
            'delivery_channels' => 'nullable|array',
            // "whatsapp" only reaches the CLIENT, and only inside Meta's 24h
            // reply window — both enforced below, not here, because a note must
            // still be SAVED when the channel cannot carry it.
            'delivery_channels.*' => 'in:email,site,whatsapp',
            // LF-100371: um PDF ou uma imagem que segue ao cliente por WhatsApp,
            // a seguir ao texto da nota. O limite do validador é o maior da Meta
            // (documento, 100 MB); o de cada tipo é verificado abaixo.
            'whatsapp_attachment' => 'nullable|file|max:102400',
            // LF-100467: o titular a quem a nota ao cliente vai (WhatsApp e
            // email). Ausente (API, Mida) = o 1.º titular; nunca «quem escreveu
            // por último». Tem de ser titular DESTE processo (verificado abaixo).
            'holder_id' => 'nullable|integer',
        ]);

        // Normalise + whitelist the recipient tokens; drop anything unknown.
        $targets = $this->parseNoteTargets($validated['assigned_to'] ?? null);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        if (!$this->canEditProposal($proposal, 'add_note')) {
            abort(403, 'Não tem permissão para adicionar notas a este processo.');
        }

        // LF-100467: destinatário explícito da cópia ao cliente. Um titular de
        // outro processo (ou inexistente) é um pedido inválido, não um envio.
        $noteHolders = \App\Services\WhatsAppService::holdersOf($proposal);
        if (!empty($validated['holder_id'])) {
            $recipientHolder = $noteHolders->firstWhere('id', (int) $validated['holder_id']);
            if (!$recipientHolder) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'holder_id' => 'O titular escolhido não pertence a este processo.',
                ]);
            }
        } else {
            $recipientHolder = \App\Services\WhatsAppService::defaultRecipientFor($proposal);
        }

        // LF-100472: «Recusado RGPD» está fechado e expurgado — uma nota dirigida
        // ao cliente ou ao parceiro (email/WhatsApp/sino) não se grava nem sai. As notas internas
        // entre a equipa continuam permitidas (ver ProcessNoteSingleBellTest).
        if (array_intersect(['cliente', 'parceiro'], $targets) !== [] && ($refusal = $proposal->rgpdRefusedWriteRefusal())) {
            abort(403, $refusal, self::REFUSAL_REASON_HEADER);
        }

        // O anexo decide-se ANTES de a nota ser gravada: um ficheiro recusado
        // não pode deixar para trás uma nota que diz ter ido com ele.
        $whatsappAttachment = $request->file('whatsapp_attachment');
        $whatsappAttachmentMime = null;
        if ($whatsappAttachment !== null) {
            // Os ficheiros da conversa seguem a regra dos documentos do
            // processo — enviar um também (o Consultor e a rede externa não).
            if (!$this->canViewProposalDocuments($proposal)) {
                abort(403, 'Não tem permissão para enviar ficheiros neste processo.');
            }
            if (!in_array('whatsapp', $validated['delivery_channels'] ?? [], true) || !in_array('cliente', $targets, true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'whatsapp_attachment' => 'O anexo só segue por WhatsApp: atribui a nota ao Cliente e escolhe a via WhatsApp.',
                ]);
            }
            $whatsappAttachmentMime = $this->checkWhatsAppAttachment($whatsappAttachment);
        }

        $processNote = \App\Models\ProcessNote::create([
            'proposal_id' => $proposal->id,
            'user_id' => Auth::id(),
            'note' => $validated['note'],
            'assigned_to' => !empty($targets) ? implode(',', $targets) : null,
            'delivery_channels' => !empty($validated['delivery_channels']) ? array_values($validated['delivery_channels']) : null,
            // Só quando a nota segue mesmo ao cliente por email ou WhatsApp.
            'recipient_holder_id' => in_array('cliente', $targets, true)
                && array_intersect(['email', 'whatsapp'], $validated['delivery_channels'] ?? []) !== []
                ? $recipientHolder?->id
                : null,
        ]);

        // Load the user relationship
        $processNote->load('user');

        // Send email + in-app notification to CreditManager(s), excluding the note author.
        // LF-100515: corre DEPOIS da resposta (agendado com o sino LF-332, mais
        // abaixo) — com o servidor de email em baixo, gravar uma nota interna
        // esperava o timeout SMTP (~15 s) antes de responder.
        $authorId = Auth::id();
        $managedNotice = function () use ($proposal, $processNote, $authorId) {
            try {
                $proposal->loadProposalDetails();

                // LF-100516: sem o nome do cliente — o sino e o email à equipa levam
                // o número do processo e o autor (o nome ficava na lista de
                // notificações, até depois de o processo ser eliminado).
                \App\Services\EmailNotificationService::send(
                    'process_note_added',
                    [
                        'proposal_id' => $proposal->id,
                        'proposal_number' => $proposal->number,
                        'author_name' => $processNote->user->name,
                        'note' => $processNote->note,
                        // LF-100453: identifica a nota no sino gerido (ver o LF-332 abaixo).
                        'note_id' => $processNote->id,
                    ],
                    $proposal,
                    null,
                    $authorId
                );
            } catch (\Throwable $e) {
                // Throwable, not Exception: an \Error here must not skip the LF-332 bell that runs next.
                Log::warning('Failed to send process note added notification: ' . $e->getMessage());
            }
        };

        // Alerta por email ao(s) destinatário(s) escolhido(s) — Gestor(a) de
        // Crédito (o responsável pelo processo) / cliente / Parceiro(a) de
        // Negócio — quando o canal "Email" está marcado. O "Site" é in-app (a
        // nota fica visível no processo); o "Whatsapp" fica pendente de fornecedor.
        //
        // Regra L&F: todos os emails passam pela página de Definições de Email.
        // Os destinatários deste alerta são escolhidos por nota (funcionalidade
        // do chat do processo), mas o interruptor geral vem da configuração —
        // usa-se o mesmo tipo gerido "process_note_added" (o envio gerido em
        // cima já o respeita). Se o tipo estiver desativado, este envio direto
        // também não dispara.
        $channels = $processNote->delivery_channels ?? [];
        // O slot "consultor" é o interlocutor interno e depende de quem escreve:
        // Consultor → Gestor(a) de Crédito (credit_manager_id); Gestor(a)/CEO →
        // Consultor (criador da proposta). #159 (chat do processo).
        $authorRole = Auth::user()?->getRoleNames()->first();
        $authorIsConsultant = $authorRole === 'Consultant';
        $noteEmailsEnabled = \App\Services\EmailNotificationService::isEnabled('process_note_added');
        // LF-100230: um envio que não sai tem de se ver. Estes dois acumuladores
        // são a diferença entre "a nota foi para o cliente" e "a nota ficou no
        // processo": alimentam o aviso devolvido a quem escreveu e as linhas de
        // "Emails enviados" (incluindo as que falharam). Antes o email podia não
        // sair por qualquer razão — tipo desligado nas Definições de Email,
        // titular sem email, erro do servidor de mail — e o único sinal era um
        // Log::warning que ninguém lê: a equipa via "Nota adicionada" e ficava a
        // pensar que o cliente tinha sido contactado.
        $emailProblems = [];
        $emailWentOut = false;
        $emailRequested = in_array('email', $channels, true) && !empty($targets);
        $targetLabels = [
            'consultor' => $authorIsConsultant ? 'Gestor(a) de Crédito' : 'Consultor responsável',
            'cliente'   => 'Cliente',
            'parceiro'  => 'Parceiro(a) de Negócio',
        ];
        if ($emailRequested && !$noteEmailsEnabled) {
            foreach ($targets as $target) {
                $emailProblems[] = [
                    'target' => $targetLabels[$target] ?? $target,
                    'reason' => 'o tipo "Nova nota em processo de financiamento" está desligado em Admin → Definições de Email',
                ];
            }
        }
        if ($noteEmailsEnabled && $emailRequested) {
            try {
                // proposalDetails carrega-se via método próprio (não é uma relação
                // eager-loadable normal — loadMissing('proposalDetails...') rebenta).
                $proposal->loadMissing('creator', 'assignee', 'businessPartner');
                $proposal->loadProposalDetails();
                $processNumber = $proposal->number ?: ('GC ' . $proposal->id);

                // LF-332: rótulo do autor + preposição contraída correta. Em
                // pt-PT "por" contrai com o artigo do papel — "pela" (feminino) /
                // "pelo" (masculino) — por isso a frase do email é montada com a
                // preposição resolvida por papel, e não com um "por" fixo que
                // produzia "por Gestora de Crédito" em vez de "pela Gestora de
                // Crédito". Ver noteAuthorAttribution() (funciona p/ todos os papéis).
                $attribution = $this->noteAuthorAttribution($authorRole);
                $authorLabel = $attribution['label'];
                $authorPreposition = $attribution['preposition'];

                $recipients = [];
                // LF-242 + #159: o token "consultor" é o interlocutor interno; quem
                // o recebe depende de quem escreve (chat do processo):
                //   Consultor        → Gestor(a) de Crédito
                //   Gestor(a)/CEO    → Consultor (criador da proposta)
                //
                // CORREÇÃO (Job B / LF-148): o Gestor(a) de Crédito é o ATRIBUÍDO
                // ao processo (credit_manager_id / gcManager), NÃO o criador. Quando
                // a GC é reatribuída (LF-148), o criador deixa de ser a GC mostrada
                // no cartão, mas o alerta seguia à mesma para o criador. Passa a
                // resolver-se por credit_manager_id, recaindo no criador só quando
                // não há GC atribuída.
                // NB: comportamento a confirmar com a L&F.
                if (in_array('consultor', $targets, true)) {
                    // O consultor responsável é o ATRIBUÍDO ao processo
                    // (assigned_id / "Responsável"), recaindo no criador só quando
                    // não há ninguém atribuído. Usar só o criador falhava nos
                    // registos internos criados pela GC/DE e atribuídos a um
                    // consultor (o alerta ia para o criador em vez do responsável).
                    $internal = $authorIsConsultant
                        ? ($proposal->creditManager()->first() ?? $proposal->creator)
                        : ($proposal->assignee ?? $proposal->creator);
                    if ($internal && (int) $internal->id === (int) Auth::id()) {
                        // LF-100453: o autor nunca recebe o email directo a si
                        // próprio (é também o consultor responsável e escolheu
                        // «consultor»). Não é um problema de envio.
                    } elseif ($internal && filter_var($internal->email, FILTER_VALIDATE_EMAIL)) {
                        $recipients[] = ['email' => $internal->email, 'name' => $internal->name];
                    } else {
                        $emailProblems[] = [
                            'target' => $targetLabels['consultor'],
                            'reason' => $authorIsConsultant
                                ? 'o processo não tem Gestor(a) de Crédito com email válido'
                                : 'o processo não tem consultor responsável com email válido',
                        ];
                    }
                }
                if (in_array('cliente', $targets, true)) {
                    // LF-100467: o titular escolhido (por omissão o 1.º).
                    $holder = $recipientHolder;
                    if ($holder && filter_var($holder->email, FILTER_VALIDATE_EMAIL)) {
                        // is_client: só a cópia do CLIENTE mostra os contactos da
                        // GC atribuída no rodapé (LF-100134); internos/parceiro
                        // mantêm os contactos genéricos da empresa.
                        $recipients[] = ['email' => $holder->email, 'name' => $holder->name, 'is_client' => true];
                    } else {
                        // O cliente é o único destinatário cuja falha alimenta o
                        // aviso persistente no topo do processo e se resolve
                        // sozinha quando o email corrigido sai (LF-1133) — por
                        // isso não passa por $emailProblems, que serve os
                        // destinatários sem essa maquinaria.
                        //
                        // Cobre também o processo SEM titulares ($holder null),
                        // que a LF-1133 deixava passar em branco.
                        \App\Models\ProposalEmailLog::recordClientFailure(
                            $proposal,
                            self::PROCESS_NOTE_EMAIL_TYPE,
                            $holder?->email,
                            $holder?->name,
                            \App\Models\ProposalEmailLog::invalidAddressReason($holder?->email),
                            null,
                            true,
                            // LF-100438: sem titular, a linha fecha quando o processo tiver um.
                            $holder ? null : \App\Models\ProposalEmailLog::REASON_NO_HOLDER
                        );
                    }
                }
                if (in_array('parceiro', $targets, true)) {
                    $partner = $proposal->businessPartner;
                    if ($partner && filter_var($partner->email, FILTER_VALIDATE_EMAIL)) {
                        $recipients[] = ['email' => $partner->email, 'name' => $partner->name];
                    } else {
                        $emailProblems[] = [
                            'target' => $targetLabels['parceiro'],
                            'reason' => 'o Parceiro(a) de Negócio do processo não tem email válido',
                        ];
                    }
                }

                $clientFooterContact = $proposal->footerContact();
                $clientSender = $proposal->clientCreditSender();
                $subject = "Nova nota no seu processo de crédito {$processNumber}";
                // Um destinatário de cada vez: a falha de um não pode calar os
                // outros — com o try a envolver o ciclo inteiro, um endereço
                // recusado cancelava os envios seguintes (a nota ao cliente
                // morria por causa da cópia interna, e vice-versa).
                //
                // A falha do CLIENTE passa pela maquinaria da LF-1133 (aviso
                // persistente no processo, resolução automática quando o email
                // corrigido sai, toast); a do consultor e a do parceiro ficam
                // no registo (LF-100230), que de outro modo não mostrava nada
                // quando uma nota ao parceiro não saía.
                foreach ($recipients as $r) {
                    $isClient = !empty($r['is_client']);
                    // LF-100448: minted before the send, like the bank emails,
                    // so the client's reply (it quotes this id) comes back to
                    // the process. Every attempt below reuses the same id.
                    $messageId = \App\Services\BankEmailCorrelation::messageId($proposal);
                    try {
                        // Se o relay recusar o endereço da GC como remetente,
                        // a perna do cliente sai de novo dos financiamentos
                        // (GcSenderFallback) — um Mailable novo por tentativa.
                        \App\Support\GcSenderFallback::send(
                            $isClient && !empty($clientSender['is_gc']) ? $clientSender : null,
                            fn (?array $sender) => \Illuminate\Support\Facades\Mail::to($r['email'])->send(new \App\Mail\ProcessNoteAlertMail(
                                noteText: $processNote->note,
                                processNumber: $processNumber,
                                recipientName: $r['name'],
                                authorLabel: $authorLabel,
                                authorPreposition: $authorPreposition,
                                footerContact: $isClient ? $clientFooterContact : null,
                                // LF-308 + decisão de 30/09: só a perna do cliente
                                // sai em nome da GC atribuída (ou dos financiamentos,
                                // sem GC); internos/parceiro mantêm o default.
                                forClient: $isClient,
                                clientSender: $isClient ? ($sender ?? $clientSender) : null,
                                outgoingMessageId: $messageId,
                            )),
                            ['proposal_id' => $proposal->id, 'email' => self::PROCESS_NOTE_EMAIL_TYPE],
                        );
                        $emailWentOut = true;

                        // O alerta de nota é um Mailable directo: não passa pelo
                        // listener NotificationSent que alimenta "Emails
                        // enviados". Sem esta linha o email que SAIU não deixava
                        // rasto — e, pior, nunca resolvia uma falha anterior,
                        // porque pendingFor() procura um sucesso com a mesma
                        // chave e o mesmo endereço.
                        $this->logProcessNoteEmail(
                            $proposal,
                            $processNote,
                            $r['email'],
                            $r['name'] ?? null,
                            $subject,
                            null,
                            $messageId
                        );
                    } catch (\Throwable $e) {
                        if ($isClient) {
                            \App\Models\ProposalEmailLog::recordClientFailure(
                                $proposal,
                                self::PROCESS_NOTE_EMAIL_TYPE,
                                $r['email'],
                                $r['name'] ?? null,
                                $e->getMessage(),
                                $subject
                            );
                        } else {
                            $this->logProcessNoteEmail(
                                $proposal,
                                $processNote,
                                $r['email'],
                                $r['name'] ?? null,
                                $subject,
                                'o servidor de email recusou a mensagem'
                            );
                            $emailProblems[] = [
                                'target' => $r['name'] ?: $r['email'],
                                'reason' => 'o servidor de email recusou a mensagem',
                                // Já registado aqui — a varredura no fim não
                                // pode escrever uma segunda linha.
                                'logged' => true,
                            ];
                        }
                        Log::warning('Failed to send process note email alert', [
                            'proposal_id' => $proposal->id,
                            'recipient'   => $r['email'],
                            'error'       => $e->getMessage(),
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                $emailProblems[] = ['target' => 'Destinatários da nota', 'reason' => 'erro inesperado ao preparar o envio'];
                Log::warning('Failed to send process note email alert: ' . $e->getMessage());
            }
        }

        // Cada destinatário que NÃO recebeu deixa a sua própria linha vermelha em
        // "Emails enviados". O aviso no ecrã desaparece assim que a página muda;
        // o registo é o que fica, e é ali que a equipa vai perguntar "o cliente
        // foi contactado?". Sem esta linha o painel mostrava só as cópias
        // internas geridas e lia-se como se o envio ao cliente tivesse falhado
        // em silêncio — que era exactamente o que acontecia.
        foreach ($emailProblems as $problem) {
            if (!empty($problem['logged'])) {
                continue;
            }
            $this->logProcessNoteEmail(
                $proposal,
                $processNote,
                null,
                $problem['target'],
                'Nova nota no seu processo de crédito ' . ($proposal->number ?: ('GC ' . $proposal->id)),
                $problem['reason']
            );
        }

        // ------------------------------------------------------------------
        // Terceira via: WhatsApp ao cliente (LF-152).
        //
        // Esta é a ÚNICA rota de texto livre para o cliente. Vive aqui, e não
        // num compositor próprio no painel da conversa, porque escrever ao
        // cliente é escrever ao cliente: o destinatário e a via escolhem-se no
        // mesmo sítio em que já se escolhem para o email.
        //
        // Só se aplica ao token "cliente": não há canal de WhatsApp para o
        // consultor nem para o Parceiro(a) de Negócio. Uma nota dirigida a
        // vários destinatários leva a cópia de WhatsApp só ao cliente.
        $whatsappRequested = in_array('whatsapp', $channels, true)
            && in_array('cliente', $targets, true);
        $whatsappProblem = null;
        $whatsappAttachmentProblem = null;
        $whatsappWentOut = false;

        if ($whatsappRequested) {
            try {
                // O mesmo estado que o painel da conversa mostra — uma só fonte
                // de verdade para "posso escrever ao cliente agora?".
                $state = \App\Services\WhatsAppService::replyStateFor($proposal, $recipientHolder);

                if ($state['state'] !== 'ok') {
                    // A interface desactiva a opção nestes estados, por isso
                    // chegar aqui é uma corrida: a janela fechou entre carregar
                    // a página e guardar a nota. O texto explica o que mudou.
                    $whatsappProblem = match ($state['state']) {
                        'disabled'        => 'o envio por WhatsApp está desligado nas Definições de Email',
                        'not_configured'  => 'faltam as credenciais Meta da integração',
                        'no_conversation' => 'o cliente ainda não escreveu neste processo, e a Meta só permite texto livre nas 24 horas seguintes a uma mensagem dele',
                        'window_closed'   => 'a janela de 24 horas fechou e só reabre quando o cliente voltar a escrever',
                        'no_opt_in'       => 'o cliente não autorizou o contacto por WhatsApp',
                        'phone_mismatch'  => 'o número que iniciou a conversa já não corresponde ao telefone do titular',
                        default           => 'o canal não está disponível neste momento',
                    };
                } else {
                    // LF-100467: o titular escolhido, nunca o do último inbound
                    // (num casal com o mesmo número a mensagem recebida fica no
                    // titular que o webhook apanhou primeiro).
                    $waHolder = $recipientHolder;
                    $replyPhone = \App\Services\WhatsAppService::replyPhoneFor($waHolder);

                    if ($replyPhone === null) {
                        $whatsappProblem = 'o titular não tem um telefone utilizável no processo';
                    } else {
                        // Idempotência: o mesmo texto, para o mesmo processo,
                        // dentro da janela de dedupe conta como UM envio. Uma
                        // submissão repetida (duplo clique, POST reenviado)
                        // punha duas mensagens iguais no telemóvel do cliente —
                        // o envio é um efeito no mundo real, por isso o guarda
                        // fica no servidor e não no estado do botão.
                        $duplicate = \App\Models\WhatsAppMessage::where('proposal_id', $proposal->id)
                            ->where('direction', 'outbound')
                            ->where('type_key', \App\Services\WhatsAppService::MANUAL_REPLY_TYPE)
                            ->where('body', $processNote->note)
                            ->where('status', '!=', \App\Services\WhatsAppService::STATUS_NOT_SENT_TEST)
                            ->where('created_at', '>=', now()->subSeconds(self::WHATSAPP_REPLY_DEDUPE_SECONDS))
                            ->exists();

                        if ($duplicate) {
                            $whatsappWentOut = true;
                        } else {
                            $sent = \App\Services\WhatsAppService::sendText(
                                $waHolder ? \App\Services\WhatsAppService::optInFor($proposal, $waHolder) : false,
                                $replyPhone,
                                $processNote->note,
                                $proposal,
                                $waHolder?->id,
                                Auth::id(),
                            );

                            if (!$sent) {
                                $whatsappProblem = 'o canal recusou o envio — verifica o consentimento e a configuração';
                            } elseif ($sent->status === 'failed') {
                                $whatsappProblem = 'a Meta recusou a mensagem (ver o registo na conversa do processo)';
                            } elseif ($sent->status === \App\Services\WhatsAppService::STATUS_NOT_SENT_TEST) {
                                $whatsappProblem = 'não enviado (ambiente de testes)';
                            } else {
                                $whatsappWentOut = true;
                            }
                        }

                        // O anexo (LF-100371) segue depois do texto, e só se o
                        // texto seguiu: um ficheiro sem a mensagem que o explica
                        // chegava ao cliente sem contexto. Mesmo guarda de
                        // duplicados do texto, pelo conteúdo do ficheiro.
                        if ($whatsappAttachment !== null && $whatsappWentOut) {
                            $attachmentSha = hash_file('sha256', $whatsappAttachment->getRealPath());
                            $attachmentDuplicate = \App\Models\WhatsAppMessage::where('proposal_id', $proposal->id)
                                ->where('direction', 'outbound')
                                ->where('type_key', \App\Services\WhatsAppService::MANUAL_REPLY_TYPE)
                                ->where('media_sha256', $attachmentSha)
                                ->where('created_at', '>=', now()->subSeconds(self::WHATSAPP_REPLY_DEDUPE_SECONDS))
                                ->exists();

                            if (!$attachmentDuplicate) {
                                $sentFile = \App\Services\WhatsAppService::sendMedia(
                                    $waHolder ? \App\Services\WhatsAppService::optInFor($proposal, $waHolder) : false,
                                    $replyPhone,
                                    $whatsappAttachment,
                                    $whatsappAttachmentMime,
                                    $proposal,
                                    $waHolder?->id,
                                    Auth::id(),
                                );

                                // The text DID go: this is the attachment's own
                                // problem, worded apart (validação do #434) —
                                // «não seguiu por WhatsApp» followed by «o texto
                                // seguiu» contradicted itself.
                                if (!$sentFile) {
                                    $whatsappAttachmentProblem = 'o canal recusou o envio do ficheiro';
                                } elseif ($sentFile->status === 'failed') {
                                    $whatsappAttachmentProblem = 'a Meta recusou o ficheiro (ver o registo na conversa do processo)';
                                } elseif ($sentFile->status === \App\Services\WhatsAppService::STATUS_NOT_SENT_TEST) {
                                    $whatsappAttachmentProblem = 'não enviado (ambiente de testes)';
                                }
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to deliver a process note over WhatsApp: ' . $e->getMessage(), [
                    'proposal_id' => $proposal->id,
                    'note_id'     => $processNote->id,
                ]);
                $whatsappProblem = 'erro inesperado ao enviar por WhatsApp';
            }
        }

        // LF-100467: a nota diz «Via: WhatsApp» só se a mensagem saiu mesmo;
        // recusada (consentimento, janela, Meta), grava-se a via realmente usada.
        if ($whatsappRequested && !$whatsappWentOut) {
            $usedChannels = array_values(array_diff($processNote->delivery_channels ?? [], ['whatsapp']));
            $processNote->forceFill([
                'delivery_channels' => $usedChannels ?: null,
                'recipient_holder_id' => array_intersect(['email', 'whatsapp'], $usedChannels) !== []
                    ? $processNote->recipient_holder_id
                    : null,
            ])->save();
        }

        // Alerta "Site" (in-app / sino) — para o interlocutor interno, que tem
        // conta na app (Consultor → Gestor(a) de Crédito; Gestor(a)/CEO →
        // Consultor). Nem o cliente nem o Parceiro(a) de Negócio têm login
        // (decisão de 13/08: o parceiro é um contacto, não um utilizador) — para
        // eles o "Site" resume-se à nota ficar visível no processo.
        //
        // LF-332: o sino do interlocutor interno responsável (o consultor
        // responsável, no caso de uma nota escrita pela Gestora de Crédito)
        // dispara SEMPRE que outra pessoa adiciona uma nota — deixou de depender
        // de o autor ter marcado o canal "Site" e o destinatário "consultor" no
        // compositor. O email continua a respeitar os canais/destinatários
        // escolhidos (envio explícito); o sino é a notificação natural in-app
        // para o dono do processo, que antes não chegava a ser gerada.
        //
        // LF-100515: decide-se DEPOIS da cópia gerida, no mesmo trabalho pós-
        // resposta — o «um sino por nota» (LF-100453) lê o sino que ela gravou.
        $siteAlert = function () use ($proposal, $processNote, $authorIsConsultant, $authorId) {
            try {
                $proposal->loadMissing('creator', 'assignee');
                // Mesmo destinatário do canal Email: o consultor responsável é o
                // ATRIBUÍDO ao processo (assigned_id / "Responsável"), recaindo no
                // criador só sem ninguém atribuído. (A GC continua a resolver-se
                // por credit_manager_id quando é o consultor a escrever.)
                $internal = $authorIsConsultant
                    ? ($proposal->creditManager()->first() ?? $proposal->creator)
                    : ($proposal->assignee ?? $proposal->creator);
                if ($internal
                    && (int) $internal->id !== (int) $authorId
                    // LF-100453: um sino por nota e por utilizador — quem já
                    // recebeu o da cópia gerida não recebe este. Decide-se pelo
                    // sino que FOI gravado (desde o LF-100506 o sino vai antes
                    // do email, por isso fica mesmo com o email a falhar; num
                    // processo «Recusado RGPD» a cópia gerida é travada e o
                    // LF-332 mantém-se).
                    && !\Illuminate\Notifications\DatabaseNotification::query()
                        ->where('notifiable_type', \App\Models\User::class)
                        ->where('notifiable_id', $internal->id)
                        ->where('type', \App\Notifications\ProcessNoteAddedNotification::class)
                        ->where('data->data->note_id', $processNote->id)
                        ->exists()) {
                    $internal->notify(new \App\Notifications\ProcessNoteSiteAlertNotification([
                        'proposal_id' => $proposal->id,
                        'proposal_number' => $proposal->number,
                        'author_name' => $processNote->user->name,
                        'note' => mb_substr($processNote->note, 0, 140),
                    ], $proposal));
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to send process note site alert: ' . $e->getMessage());
            }
        };
        $this->sendInternalAfterResponse('process_note_added', $proposal, function () use ($managedNotice, $siteAlert) {
            $managedNotice();
            $siteAlert();
        });

        // Quem escolheu o canal "Email" tem de saber se o email saiu. A nota é
        // sempre guardada (por isso não é um erro de validação), mas um "Nota
        // adicionada" seco depois de um envio que não aconteceu leva a equipa a
        // dar o destinatário por contactado.
        //
        // Duas origens, um aviso só: as falhas do CLIENTE vêm do colector da
        // LF-1133 (as mesmas que alimentam o aviso persistente no processo) e
        // as dos restantes destinatários de $emailProblems (LF-100230).
        $warningParts = array_filter([
            \App\Models\ProposalEmailLog::failureWarning(
                \App\Models\ProposalEmailLog::takeRecordedFailures($proposal->id)
            ),
        ]);

        if ($emailRequested && !empty($emailProblems)) {
            $warningParts[] = ($emailWentOut
                ? 'A nota foi guardada e o email seguiu para uns destinatários mas não para outros: '
                : 'A nota foi guardada, mas o email NÃO foi enviado: ')
                . implode('; ', $this->describeNoteEmailProblems($emailProblems)) . '.';
        }

        // O WhatsApp tem frase própria: dizer "o email NÃO foi enviado" quando o
        // que falhou foi o WhatsApp mandaria a equipa corrigir o endereço errado.
        if ($whatsappProblem !== null) {
            $warningParts[] = 'A nota foi guardada, mas não seguiu por WhatsApp: ' . $whatsappProblem . '.';
        }
        if ($whatsappAttachmentProblem !== null) {
            $warningParts[] = 'A nota foi guardada e o texto seguiu por WhatsApp, mas o anexo não: ' . $whatsappAttachmentProblem . '.';
        }

        $emailWarning = $warningParts ? implode(' ', $warningParts) : null;

        // If this is an Inertia request, redirect back to reload the page
        if ($request->header('X-Inertia')) {
            return $emailWarning
                ? redirect()->back()->with('warning', $emailWarning)
                : redirect()->back();
        }

        // Otherwise return JSON (for API calls)
        return response()->json([
            'success' => true,
            'warning' => $emailWarning,
            'whatsapp_sent' => $whatsappWentOut,
            'message' => 'Process note added successfully',
            'note' => [
                'id' => $processNote->id,
                'note' => $processNote->note,
                'user' => [
                    'id' => $processNote->user->id,
                    'name' => $processNote->user->name,
                ],
                'created_at' => $processNote->created_at,
            ],
        ]);
    }

    /**
     * "Cliente (o 1.º titular não tem email preenchido)" — um problema por
     * destinatário, para o aviso dizer A QUEM não chegou e não só que algo
     * correu mal. Com dois destinatários escolhidos, saber qual deles ficou
     * por contactar é a diferença entre repetir o envio e telefonar.
     *
     * @param  list<array{target: string, reason: string}>  $problems
     * @return list<string>
     */
    private function describeNoteEmailProblems(array $problems): array
    {
        if (empty($problems)) {
            return ['não foi possível apurar um destinatário'];
        }

        return array_values(array_unique(array_map(
            fn (array $p) => $p['target'] . ' (' . $p['reason'] . ')',
            $problems
        )));
    }

    /**
     * Uma linha em "Emails enviados" por cada alerta de nota do processo.
     *
     * O alerta é um Mailable directo (Mail::to()->send()), não uma
     * BaseNotification, por isso o listener LogProposalEmail — que escreve o
     * registo para todo o resto do processo — nunca o vê. Sem esta escrita
     * explícita o painel mostrava apenas as cópias internas geridas, e um email
     * ao cliente ficava sem qualquer prova de ter saído.
     *
     * Best effort: o registo nunca pode quebrar o envio que o originou.
     */
    private function logProcessNoteEmail(
        Proposal $proposal,
        \App\Models\ProcessNote $processNote,
        ?string $email,
        ?string $name,
        string $subject,
        ?string $failureReason = null,
        ?string $messageId = null
    ): void {
        $log = null;

        try {
            $log = \App\Models\ProposalEmailLog::create([
                'proposal_id'     => $proposal->id,
                // Chave distinta para o que não saiu, como já se faz com os
                // bancos (BANK_EMAIL_FAILED_TYPE): uma tentativa falhada não
                // pode ler-se como mais um email enviado.
                'email_type_key'  => $failureReason
                    ? self::PROCESS_NOTE_EMAIL_FAILED_TYPE
                    : self::PROCESS_NOTE_EMAIL_TYPE,
                // Sem endereço válido não há "Para: alguém" — fica o destinatário
                // que a nota pretendia ("Cliente", "Parceiro(a) de Negócio"), que
                // é a informação que interessa a quem lê o registo.
                'recipient_email' => $email ?: '—',
                'recipient_name'  => $name,
                'subject'         => $subject,
                'context'         => [
                    'body_preview'   => mb_substr($processNote->note, 0, 200),
                    'is_manual'      => true,
                    'failed'         => $failureReason !== null,
                    // `error` é o nome que a LF-1133 usa em todo o lado
                    // (ProposalEmailLog, o painel, o aviso) — um campo só.
                    'error'          => $failureReason,
                ],
                'sent_at'         => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to write process note email log', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);

            return;
        }

        // LF-100448: only an email that went out can be replied to. A second,
        // separately guarded write, as in logBankEmail(): losing the id is
        // cheaper than losing the row.
        if ($failureReason !== null || !$messageId) {
            return;
        }

        // sent_at is written again with its own value: on a server whose column
        // still has ON UPDATE CURRENT_TIMESTAMP (database clock in UTC), this
        // UPDATE would otherwise move it an hour back in summer.
        try {
            \App\Models\ProposalEmailLog::whereKey($log->id)->update([
                'message_id' => $messageId,
                'sent_at'    => $log->sent_at,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Message-ID of the process note email could not be stored — a reply to it will not reach the process', [
                'proposal_id' => $proposal->id,
                'log_id'      => $log->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * Guardar os "Dados do Gestor Responsável" de um banco NESTE processo
     * (secção por baixo do mapa de simulações). É por processo — não toca no
     * cadastro global do banco (bank_contacts) nem no padrão da gestora
     * (user_bank_contacts). Um campo por chamada (onBlur); `reset` repõe o
     * contacto inteiro da camada de baixo. Gravar vazio devolve a esse campo o
     * valor da camada de baixo.
     */
    public function updateBankManager(Request $request, $id)
    {
        $this->checkAccess();
        $userRole = Auth::user()?->getRoleNames()->first();
        if (!in_array($userRole, ['CreditTeamManager', 'CreditManager', 'CEO'], true)) {
            abort(403, 'Sem permissão.');
        }

        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:255'],
            'gestor_nome' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'gestor_contacto' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reset' => ['sometimes', 'boolean'],
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);

        // LF-100472: o processo recusou o RGPD — não se mexe nos contactos dos bancos.
        if ($refusal = $proposal->rgpdRefusedWriteRefusal()) {
            abort(403, $refusal, self::REFUSAL_REASON_HEADER);
        }

        // LF-1102: a camada do processo guarda o contacto INTEIRO. A primeira
        // edição parte do que o processo mostrava (padrão da gestora ou empresa);
        // limpar um campo devolve-lhe o valor da camada de baixo; `reset` repõe o
        // contacto todo. Nunca toca no padrão da gestora nem na empresa.
        $layers = \App\Support\BankContactLayers::forProposal($proposal);
        $bank = \App\Models\BankContact::where('bank_name', $data['bank_name'])->first();
        $own = $layers->processRow($data['bank_name']);
        $base = $layers->base($bank);

        if ($request->boolean('reset')) {
            $next = $base;
        } else {
            $next = \App\Support\BankManagerPrecedence::hasContact($own)
                ? \App\Support\BankManagerPrecedence::contactOf($own)
                : $base;
            foreach (\App\Support\BankManagerPrecedence::FIELDS as $field) {
                if (!array_key_exists($field, $data)) {
                    continue;
                }
                $value = trim((string) ($data[$field] ?? ''));
                $next[$field] = $value !== '' ? $value : $base[$field];
            }
        }

        $this->writeProcessContact($proposal, $data['bank_name'], $next, $base);

        return redirect()->back()->with('success', 'Gestor do processo atualizado.');
    }

    /**
     * LF-1100 — os emails em CC de um banco NESTE processo (um ou mais). Rota
     * própria e fora de BankManagerPrecedence::FIELDS: o CC não existe no
     * cadastro do banco, por isso não tem camada de baixo nem entra no «repor».
     * Vazio limpa. Um endereço inválido recusa o pedido inteiro, a dizer qual.
     */
    public function updateBankManagerCc(Request $request, $id)
    {
        $this->checkAccess();
        $userRole = Auth::user()?->getRoleNames()->first();
        if (!in_array($userRole, ['CreditTeamManager', 'CreditManager', 'CEO'], true)) {
            abort(403, 'Sem permissão.');
        }

        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:255'],
            'cc' => ['nullable', 'string', 'max:2000'],
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);

        if ($refusal = $proposal->rgpdRefusedWriteRefusal()) {
            abort(403, $refusal, self::REFUSAL_REASON_HEADER);
        }

        [$emails, $invalid] = \App\Support\BankProcessCc::parse($data['cc'] ?? null);
        if ($invalid !== []) {
            return redirect()->back()->withErrors(['cc' => 'Email inválido em CC: ' . implode(', ', $invalid) . '.']);
        }
        if (count($emails) > \App\Support\BankProcessCc::MAX) {
            return redirect()->back()->withErrors(['cc' => 'No máximo ' . \App\Support\BankProcessCc::MAX . ' emails em CC por banco.']);
        }

        $row = \App\Models\ProposalBankManager::where('proposal_id', $proposal->id)
            ->where('bank_name', $data['bank_name'])->first();
        if ($row === null && $emails === []) {
            return redirect()->back()->with('success', 'CC do banco limpo.');
        }

        \App\Models\ProposalBankManager::updateOrCreate(
            ['proposal_id' => $proposal->id, 'bank_name' => $data['bank_name']],
            ['cc_emails' => $emails === [] ? null : $emails]
        );

        return redirect()->back()->with('success', $emails === [] ? 'CC do banco limpo.' : 'CC do banco atualizado.');
    }

    /**
     * Send the process documents to the banks with the GC's personalised note.
     * Gestora de Crédito / Super Gestora / CEO only. Bank emails are persisted
     * per process (proposal_bank_managers), never in the shared bank_contacts.
     */
    public function sendDocumentsToBanks(Request $request, $id)
    {
        $this->checkAccess();
        MockModeService::ensureNotMockMode();

        $userRole = Auth::user()?->getRoleNames()->first();
        if (!in_array($userRole, ['CreditTeamManager', 'CreditManager', 'CEO'], true)) {
            abort(403, 'Sem permissão para enviar documentos aos bancos.');
        }

        $validated = $request->validate([
            'note' => 'required|string|max:5000',
            'recipients' => 'required|array|min:1',
            'recipients.*.bank_name' => 'required|string|max:255',
            'recipients.*.email' => 'required|email|max:255',
            'recipients.*.gestor_nome' => 'nullable|string|max:255',
            'recipients.*.gestor_contacto' => 'nullable|string|max:255',
            'document_ids' => 'nullable|array',
            'document_ids.*' => 'integer',
            // Ad-hoc files the GC attaches to a custom email (LF-356). The
            // documents of the process travel through document_ids instead.
            'attachments' => 'nullable|array|max:10',
            'attachments.*' => ['file', 'max:15360', 'mimes:' . self::BANK_ATTACHMENT_EXTENSIONS],
            'subject' => 'nullable|string|max:255',
        ], [
            'note.required' => 'Escreva a nota a enviar aos bancos.',
            'recipients.required' => 'Selecione pelo menos um banco com email.',
            'recipients.min' => 'Selecione pelo menos um banco com email.',
            'recipients.*.email.email' => 'Há um email de banco inválido.',
            'attachments.max' => 'No máximo 10 anexos por email.',
            'attachments.*.max' => 'Cada anexo pode ter no máximo 15 MB.',
            'attachments.*.mimes' => self::BANK_ATTACHMENT_REFUSAL,
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);
        $this->assertNotRgpdWithdrawn($proposal);

        $this->assertRecipientsAllowedForFinancingType($proposal, $validated['recipients']);

        // LF-100464: nada sai para um banco de um processo fechado nem sem o
        // consentimento RGPD vivo de TODOS os titulares.
        if ($refusal = $proposal->outgoingSendRefusal()) {
            return redirect()->back()->withErrors(['recipients' => $refusal]);
        }

        // Duplo clique / duplo envio: o mesmo pedido a chegar duas vezes em
        // poucos segundos não pode pôr dois emails iguais no banco. A reserva é
        // atómica (Cache::add) e é largada se nada tiver saído, para a GC poder
        // tentar de novo.
        $sendClaim = 'bank_send_claim:' . $proposal->id . ':' . sha1(json_encode([
            $validated['note'],
            $validated['subject'] ?? null,
            $validated['recipients'],
            $validated['document_ids'] ?? [],
            array_map(fn ($f) => [$f->getClientOriginalName(), $f->getSize()], $request->file('attachments', [])),
        ]));
        if (!\Illuminate\Support\Facades\Cache::add($sendClaim, true, now()->addSeconds(20))) {
            return redirect()->back()->with('success', 'Este envio já foi feito há instantes: não foi repetido.');
        }

        // Os anexos só entram no disco debaixo do bloqueio do processo. O envio
        // que se segue já não fica dentro dele (não se prende uma linha durante
        // uma conversa SMTP): uma retirada que termine a meio do envio deixa sair
        // esse email, como deixaria um já enviado.
        $attachments = $this->writeUnlessRgpdWithdrawn(
            $proposal,
            fn () => $this->storeBankEmailAttachments($proposal, $request->file('attachments', []))
        );

        try {
            [$sent, $failed, $noDocs, $blocked, $failureReasons] = $this->dispatchBankDocuments(
                $proposal,
                $validated['note'],
                $validated['recipients'],
                $validated['document_ids'] ?? [],
                $attachments,
                $validated['subject'] ?? null
            );
        } catch (\App\Exceptions\BankDossierIncompleteException $e) {
            // Some of the selected files are unavailable on the server: the
            // send was blocked before anything left (LF-1119). The message
            // names the files and tells the GC what to do.
            \Illuminate\Support\Facades\Cache::forget($sendClaim);

            return redirect()->back()->withErrors(['recipients' => $e->getMessage()]);
        }

        if (empty($sent)) {
            \Illuminate\Support\Facades\Cache::forget($sendClaim);
        }

        if ($blocked) {
            return redirect()->back()->withErrors([
                'recipients' => 'O envio de emails aos bancos está desativado em Definições de Email.',
            ]);
        }

        if ($noDocs) {
            // Truthful wording (LF-1119): this branch fires when the selected
            // ids match no documents on the process any more (or the ZIP could
            // not be created at all) — NOT when the GC forgot to select. Files
            // that exist in the DB but are gone from disk take the blocking
            // path above, which names them.
            return redirect()->back()->withErrors([
                'recipients' => 'Não foi possível preparar os documentos selecionados — já não existem no processo ou não puderam ser lidos. Atualiza a página e volta a escolher os documentos.',
            ]);
        }

        if (!empty($failed)) {
            // A partial failure is not a failure. Some banks already have the
            // documentation, and saying only "falha no envio" invited the GC to
            // press Enviar again — which re-sent to everyone who had succeeded.
            // Name both halves, and hand the frontend the list that succeeded so
            // it can untick exactly those.
            $message = empty($sent)
                ? 'Falha no envio para: ' . implode(', ', $failed) . '.'
                : 'Enviado a ' . implode(', ', $sent) . '. Falhou para: ' . implode(', ', $failed)
                    . '. Reenvia só a estes — os restantes já receberam.';

            // When the relay refused the GC's OWN address (550 sender-verify),
            // the fix is on her side, not the bank's — say so, naming the
            // rejected sender (LF-1118). The reason is the same for every bank
            // in that case, hence the de-duplication.
            $actionable = implode(' ', array_unique(array_filter($failureReasons)));
            if ($actionable !== '') {
                $message .= ' ' . $actionable;
            }

            return redirect()->back()
                ->with('bankSendPartial', ['sent' => array_values($sent), 'failed' => array_values($failed)])
                ->withErrors(['recipients' => $message]);
        }

        return redirect()->back()->with('success', 'Email enviado a ' . count($sent) . ' banco(s).');
    }

    /**
     * What a Gestora de Crédito may attach to an email going out to a bank.
     *
     * The list is deliberately a whitelist of the paperwork this conversation is
     * actually made of. Without it the only limits were "a file" and 15 MB, and
     * the outgoing Content-Type came from the browser's own declaration — so the
     * platform could be talked into delivering an executable to a bank, from the
     * credit manager's own address, with a Content-Type of its sender's
     * choosing. The mime that goes on the wire is derived from the file's
     * contents below, never from what the client claimed.
     */
    public const BANK_ATTACHMENT_EXTENSIONS = 'pdf,doc,docx,odt,rtf,txt,xls,xlsx,ods,csv,ppt,pptx,jpg,jpeg,png,gif,webp,heic,zip';

    private const BANK_ATTACHMENT_REFUSAL = 'Tipo de anexo não permitido. Envie documentos (PDF, Word, Excel, texto), imagens ou um ZIP.';

    /** Where a process's ad-hoc bank attachments live on the private disk. */
    private static function bankAttachmentsDirectory(Proposal|int $proposal): string
    {
        return 'bank-attachments/' . ($proposal instanceof Proposal ? $proposal->id : $proposal);
    }

    /**
     * Park the files the GC attached to a bank email on the private disk.
     *
     * They live only as long as the send they belong to: an immediate send
     * consumes them on its way out, a scheduled one keeps them until its hour
     * arrives (or until it is cancelled). deleteBankEmailAttachments() is the
     * other half — nothing here is meant to accumulate, both because it would
     * grow without bound and because these are client documents sitting outside
     * the RGPD purge that covers the `documents` table.
     *
     * @param  array<int, \Illuminate\Http\UploadedFile>  $files
     * @return array<int, array{path: string, name: string, mime: ?string, size: int}>
     */
    private function storeBankEmailAttachments(Proposal $proposal, array $files): array
    {
        $stored = [];

        foreach ($files as $file) {
            if (!$file || !$file->isValid()) {
                continue;
            }

            try {
                // Read the type off the contents, not off the request: the
                // browser-declared getClientMimeType() is attacker-controlled
                // and would travel straight onto the outgoing message.
                $mime = $file->getMimeType() ?: 'application/octet-stream';

                $relative = $file->store(self::bankAttachmentsDirectory($proposal), 'private');
                if (!$relative) {
                    continue;
                }

                $stored[] = [
                    'path' => $relative,
                    // The name is shown and used as the attachment filename, so
                    // strip any path the client may have smuggled into it.
                    'name' => basename($file->getClientOriginalName()),
                    'mime' => $mime,
                    'size' => $file->getSize(),
                ];
            } catch (\Throwable $e) {
                Log::error('Falha ao guardar anexo para o banco', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return $stored;
    }

    /**
     * Drop the parked files of a send that is over — delivered, refused or
     * cancelled. The history keeps the names; the bytes have no reason to stay.
     *
     * @param  array<int, array<string, mixed>>  $attachments
     */
    public static function deleteBankEmailAttachments(?array $attachments): void
    {
        foreach ($attachments ?? [] as $a) {
            $relative = $a['path'] ?? null;
            if (!$relative) {
                continue;
            }

            try {
                Storage::disk('private')->delete($relative);
            } catch (\Throwable $e) {
                Log::warning('Falha ao apagar anexo de email ao banco', [
                    'path'  => $relative,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Everything this process ever parked for a bank email. Used by the RGPD
     * purge, which walks the `documents` table and would otherwise leave these
     * behind — they are client paperwork just the same.
     */
    public static function purgeBankEmailAttachments(Proposal|int $proposal): void
    {
        $proposalId = $proposal instanceof Proposal ? $proposal->id : $proposal;
        $directory  = self::bankAttachmentsDirectory($proposal);

        try {
            // A mesma armadilha do purgeFines() (LF-100200): o disco tem
            // `throw => false`, por isso um apagamento falhado devolve `false`
            // em vez de lançar, e o expurgo seguia como se nada fosse.
            $deleted = Storage::disk('private')->deleteDirectory($directory);

            if (! $deleted || ! Storage::disk('private')->directoryMissing($directory)) {
                Log::error('Expurgo RGPD: os anexos de email aos bancos NÃO saíram do disco', [
                    'proposal_id' => $proposalId,
                    'directory'   => $directory,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Falha ao expurgar os anexos de email aos bancos', [
                'proposal_id' => $proposalId,
                'directory'   => $directory,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * Turn stored attachment records into what the Mailable wants: absolute
     * paths. Rows whose file vanished are dropped rather than failing the send.
     *
     * @param  array<int, array<string, mixed>>  $attachments
     * @return array<int, array{path: string, name: ?string, mime: ?string}>
     */
    private function resolveBankEmailAttachments(array $attachments): array
    {
        $resolved = [];

        foreach ($attachments as $a) {
            $relative = $a['path'] ?? null;
            if (!$relative || !Storage::disk('private')->exists($relative)) {
                continue;
            }

            $resolved[] = [
                'path' => Storage::disk('private')->path($relative),
                'name' => $a['name'] ?? basename($relative),
                'mime' => $a['mime'] ?? null,
            ];
        }

        return $resolved;
    }

    /**
     * Envia a cada banco a nota da GC, com os documentos indicados em anexo
     * (num ZIP) e os ficheiros que ela tenha anexado à mão. Reutilizado pelo
     * envio imediato e pelo comando de agendamento.
     *
     * $documentIds says which documents ride along; an empty list (or null)
     * attaches none, which is the plain message to a bank that LF-356/LF-357
     * ask to stay available at any moment. Every caller picks its documents
     * explicitly — the reminder tab used to pass an empty list and get the
     * entire dossier re-attached to a one-line nudge.
     *
     * @param  array<int, array<string, mixed>>  $attachments  ad-hoc files, as stored by storeBankEmailAttachments()
     * @return array{0: array<string>, 1: array<string>, 2: bool, 3: bool, 4: array<string, ?string>}
     *         [sent, failed, noDocs, blocked, failureReasons] — failureReasons maps a failed bank to an
     *         actionable message (sender rejected by the relay) or null when the failure is generic.
     */
    public function dispatchBankDocuments(
        Proposal $proposal,
        string $note,
        array $recipients,
        ?array $documentIds = null,
        array $attachments = [],
        ?string $subjectOverride = null
    ): array {
        // Bank mail obeys Admin → Definições de Email like everything else. The
        // banks themselves are chosen on the process; the page holds the switch
        // and who gets an internal copy (LF-100188, sendBankEmailCopies()).
        if (!\App\Services\EmailNotificationService::isEnabled('documents_sent_to_bank')) {
            // Nothing will go out, so the parked files have no future.
            self::deleteBankEmailAttachments($attachments);

            return [[], [], false, true, []];
        }

        // LF-100449 (passo 1): o que a GC escreveu na grelha fica NESTE processo
        // (proposal_bank_managers) e nunca no cadastro partilhado do banco, que
        // só a página Bancos Mutuantes escreve.
        $this->rememberRecipientsForProcess($proposal, $recipients);

        // No documents asked for is a decision ("send a message, attach
        // nothing"), so only build a ZIP when some were named — and only then
        // can the absence of one be an error.
        $wantsDocuments = !empty($documentIds);
        $zip = $wantsDocuments ? $this->zipProcessDocuments($proposal, $documentIds) : null;
        if ($wantsDocuments && !$zip) {
            self::deleteBankEmailAttachments($attachments);

            return [[], [], true, false, []];
        }

        // The bank must never receive a silently incomplete dossier (LF-1119):
        // if ANY selected file could not go into the ZIP — gone from disk, or
        // undecryptable — the whole send is blocked and the GC is told exactly
        // which ones, instead of the bank getting 7 of 19 papers with a
        // warning only the server log ever saw (process 240). She can then
        // re-upload the files, or deliberately unselect them.
        if ($wantsDocuments && !empty($zip['missing'])) {
            if (!empty($zip['path']) && is_file($zip['path'])) {
                @unlink($zip['path']);
            }
            self::deleteBankEmailAttachments($attachments);

            throw new \App\Exceptions\BankDossierIncompleteException($zip['missing']);
        }

        if ($zip && $zip['path'] === null) {
            // Defensive: an all-missing zip with no missing list cannot happen,
            // but a null path must never reach the Mailable as an attachment.
            self::deleteBankEmailAttachments($attachments);

            return [[], [], true, false, []];
        }

        $resolvedAttachments = $this->resolveBankEmailAttachments($attachments);

        $proposal->loadProposalDetails();
        $holders = $proposal->proposalDetails?->accountHolders;
        $firstHolder = $holders?->firstWhere('first_holder', true) ?? $holders?->first();
        $clientName = $firstHolder?->name;
        $processNumber = $proposal->number ?: ('GC ' . $proposal->id);

        // The email that carries the documentation to a bank for the FIRST time
        // has to ask THAT bank for the simulations (L&F, 19/08 — LF-354).
        //
        // Two things make this narrower than "has this bank heard from us":
        //   • per bank, not per process — LF-353 makes partial sends the normal
        //     way of working (the BPI hears from us today, the CGD tomorrow), so
        //     a process-wide flag would greet every bank after the first with
        //     documentation and nothing asked of it;
        //   • it has to be an email that actually CARRIED documents — a
        //     one-line "alguma novidade?" from the reminder tab must not use up
        //     the bank's first impression.
        // Read once, before the loop starts writing its own log rows.
        //
        // Compared by the bank's CURRENT registry name (LF-100133): a bank
        // renamed in Bancos Mutuantes between two sends is still the bank that
        // already had the dossier, and must not be asked again.
        $bankIdentity = \App\Support\BankIdentity::forProposal($proposal->id);
        $alreadySentDocuments = \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->get()
            ->filter(function ($log) {
                $context = is_array($log->context)
                    ? $log->context
                    : (json_decode((string) $log->context, true) ?: []);

                if (!empty($context['daily_reminder'])) {
                    return false; // a nudge never carries the dossier
                }

                // Rows written before this branch have no has_documents key,
                // and the code that wrote them always attached the documents.
                return !array_key_exists('has_documents', $context) || $context['has_documents'];
            })
            ->map(fn ($log) => \App\Support\BankIdentity::normalise($bankIdentity->currentName($log->recipient_name, $log->bank_contact_id)))
            ->filter()
            ->unique()
            ->all();

        // The subject is a correlation key, not a label. BankEmailCorrelation
        // owns the shape — "[LF-5001] Nome (NIF …) — Documentação do processo" —
        // and puts the token back in front of anything the GC typed that lost
        // it, because a reply with no token is a reply nothing can match to a
        // process later (LF-1094/LF-1095/LF-100095).
        // LF-1755: one subject per bank, because each carries L&F's own number
        // at that bank (BankInternalNumber) right after the token.
        $subjectFor = fn (?string $bankInternalNumber) => \App\Services\BankEmailCorrelation::subject(
            $proposal,
            $zip ? 'Documentação do processo' : 'Processo de crédito',
            $subjectOverride,
            $bankInternalNumber
        );

        // Sender: the process's credit manager (user decision 18/08), so the
        // bank's reply lands in her inbox — that is how she learns a bank
        // answered and marks it. Falls back to the app-wide sender when the
        // process has no GC assigned.
        $gc = $proposal->creditManagerSender();
        $senderEmail = $gc?->email;

        $sent = [];
        $failed = [];
        $failureReasons = [];
        foreach ($recipients as $r) {
            $bankInternalNumber = \App\Support\BankInternalNumber::for(
                isset($r['bank_contact_id']) ? (int) $r['bank_contact_id'] : null,
                $r['bank_name'] ?? null,
                $proposal->id
            );
            $subject = $subjectFor($bankInternalNumber);
            // LF-1100: the CC this process set for this bank (none = TO only).
            $cc = \App\Support\BankProcessCc::for($proposal->id, [$r['bank_name'] ?? null], $r['email'] ?? null, isset($r['bank_contact_id']) ? (int) $r['bank_contact_id'] : null);
            try {
                // Minted here, before the send, so it is known whatever the
                // transport does with it — this is the id a bank's reply quotes
                // in In-Reply-To, and the column holding it cannot ever be
                // filled in after the fact.
                $messageId = \App\Services\BankEmailCorrelation::messageId($proposal);

                // A Mailable is built per attempt: if the relay refuses the
                // GC's own address as sender, GcSenderFallback sends it once
                // more from the financing mailbox (and logs whose mailbox to
                // fix) — a sent Mailable keeps the first attempt's recipients
                // and Message-ID callback, so it cannot be reused.
                $buildMail = function (?array $from, ?string $messageId) use ($r, $note, $processNumber, $clientName, $zip, $alreadySentDocuments, $bankIdentity, $resolvedAttachments, $subject, $bankInternalNumber) {
                    $mail = new \App\Mail\ProcessDocumentsToBanksMail(
                        bankName: $r['bank_name'],
                        noteText: $note,
                        processNumber: $processNumber,
                        clientName: $clientName,
                        zipPath: $zip['path'] ?? null,
                        zipName: $zip['name'] ?? null,
                        asksForSimulations: (bool) $zip && !in_array(
                            \App\Support\BankIdentity::normalise($bankIdentity->currentName($r['bank_name'])),
                            $alreadySentDocuments,
                            true
                        ),
                        extraAttachments: $resolvedAttachments,
                        subjectOverride: $subject,
                        outgoingMessageId: $messageId,
                        keepSubjectNotice: true,
                        bankInternalNumber: $bankInternalNumber,
                    );
                    if ($from) {
                        $mail->from($from['address'], $from['name'])->replyTo($from['address'], $from['name']);
                    }

                    return $mail;
                };
                $sendToBank = function (?array $from) use ($r, $buildMail, $messageId, $cc) {
                    $pending = \Illuminate\Support\Facades\Mail::to($r['email']);
                    // Only when there is one: no CC = the exact call as before.
                    ($cc !== [] ? $pending->cc($cc) : $pending)->send($buildMail($from, $messageId));
                };
                \App\Support\GcSenderFallback::send(
                    $senderEmail ? ['address' => $senderEmail, 'name' => $gc->name] : null,
                    $sendToBank,
                    ['proposal_id' => $proposal->id, 'email' => 'documents_sent_to_bank', 'bank' => $r['bank_name']],
                );
                $sent[] = $r['bank_name'];

                self::logBankEmail($proposal, [
                    'recipient_email' => $r['email'],
                    'recipient_name'  => $r['bank_name'],
                    'bank_contact_id' => $r['bank_contact_id'] ?? $bankIdentity->idFor($r['bank_name']),
                    'subject'         => $subject,
                    'context'         => [
                        'bank_name' => $r['bank_name'],
                        // LF-1100: who was copied, for the history line.
                        'cc' => $cc,
                        // The history line has to say WHICH email went out,
                        // not just that one did (LF-1085) — with several
                        // reminders and custom emails per bank the rows were
                        // indistinguishable from each other.
                        'body_preview' => self::emailBodyPreview($note),
                        'has_documents' => (bool) $zip,
                        // WHICH documents went, not just that some did. The ZIP
                        // is one opaque file, so this is the only record of it —
                        // and partial sends are the normal way of working
                        // (LF-353), which makes "what has this bank already
                        // had?" a question the GC has to answer constantly.
                        //
                        // Split in two on purpose: `document_categories` is
                        // structural and survives the RGPD purge (see the
                        // allowlist in RgpdConsentWithdrawalService),
                        // `document_labels` carries filenames and does not.
                        'document_labels' => $zip['manifest'] ?? [],
                        'document_categories' => array_values(array_unique(
                            array_column($zip['manifest'] ?? [], 'category')
                        )),
                        'attachment_names' => array_values(array_map(
                            fn ($a) => $a['name'],
                            $resolvedAttachments
                        )),
                    ],
                ], $messageId);

                // LF-100188: as cópias internas que Admin → Definições de Email
                // pedir para este tipo (por omissão, nenhuma). Só depois do
                // registo: o banco já recebeu, e uma cópia que fique pendurada
                // até ao limite de tempo do PHP não pode levar consigo a linha
                // do histórico que a cadência de lembretes lê.
                self::sendBankEmailCopies(
                    $proposal,
                    'documents_sent_to_bank',
                    $r['email'],
                    fn () => $buildMail(null, null),
                    ['bank' => $r['bank_name']],
                    $cc
                );
            } catch (\Throwable $e) {
                $failed[] = $r['bank_name'];
                $reason = self::bankSenderRejectionMessage($e, $senderEmail);
                $failureReasons[$r['bank_name']] = $reason;
                Log::error('Falha ao enviar documentos ao banco', [
                    'proposal_id' => $proposal->id,
                    'bank'        => $r['bank_name'],
                    'error'       => $e->getMessage(),
                ]);

                // The failure goes into the process's email history too, as a
                // row the GC can SEE (LF-1118). A manual send gets a toast, but
                // a scheduled send fires with nobody looking — its only trace
                // was the server log, and process 240 collected four silent
                // 550s that way. Written under its own type key so nothing
                // that reads 'documents_sent_to_bank' (the reminder cadence,
                // "already contacted", the day-after rule) mistakes a failed
                // attempt for a contacted bank.
                self::logBankEmail($proposal, [
                    'recipient_email' => $r['email'],
                    'recipient_name'  => $r['bank_name'],
                    'bank_contact_id' => $r['bank_contact_id'] ?? $bankIdentity->idFor($r['bank_name']),
                    'subject'         => $subject,
                    'context'         => [
                        'bank_name'      => $r['bank_name'],
                        'cc'             => $cc,
                        'failed'         => true,
                        'failure_reason' => $reason ?: \Illuminate\Support\Str::limit($e->getMessage(), 300),
                        'body_preview'   => self::emailBodyPreview($note),
                    ],
                ], null, self::BANK_EMAIL_FAILED_TYPE);
            }
        }

        if ($zip && is_file($zip['path'])) {
            @unlink($zip['path']);
        }

        // The attachments have left the building (or failed to). Either way this
        // send is over and the parked copies are done — see
        // storeBankEmailAttachments() on why they must not linger.
        self::deleteBankEmailAttachments($attachments);

        // The draft is what the GC was still preparing. Once an email actually
        // went out its purpose ended — and from here on the box takes over the
        // page, so leaving it behind would keep an unreachable row around
        // forever. Same cleanup scheduleBankSend already does.
        if (!empty($sent)) {
            \App\Models\BankSendDraft::where('proposal_id', $proposal->id)->delete();

            // The anchor of the reminder cadence: the first automatic reminder
            // may only go out from the DAY AFTER this (L&F, 19/08 — LF-355).
            // It used to be missing, and the daily command, finding no
            // last_sent_on, fired within a minute of the send — one action by
            // the GC, two rows in the history (LF-1084).
            //
            // Only an email that CARRIED THE DOCUMENTATION counts. A one-line
            // "alguma novidade?" from the reminder tab travels with no
            // documents, and letting it set the anchor meant the cadence could
            // start counting from a message the bank had nothing to act on —
            // and, while the anchor also gated LF-354, silently cost the real
            // documentation email its request for the simulations.
            if ($zip && $proposal->banks_first_sent_at === null) {
                $proposal->banks_first_sent_at = now();
                $proposal->banks_daily_reminder_last_sent_on = self::lisbonToday();
            }
        }

        // First real send to the banks moves the process forward: the ball is
        // now in the banks' court, so the stage becomes "Simulação banco" and
        // pending_side flips to Banco via the stage sync on Proposal::booted().
        // Only from "Documentos Aprovados" — reminders and re-sends on a
        // process already past that stage must not touch it, and neither a
        // draft nor a not-yet-fired schedule reaches this point (client
        // decision 18/08: the stage moves when the email actually goes out).
        //
        // What the first send deliberately does NOT do any more is switch the
        // daily reminder on. Automatic mail towards a bank now waits for the GC
        // to ask for it, process by process (André, 23/08 — LF-355/LF-357):
        // the cadence exists as the Margarida specified it, but nothing leaves
        // for a bank on a timer that nobody armed.
        $movedStage = !empty($sent) && $proposal->stage === 'Documentos Aprovados';
        if ($movedStage) {
            $proposal->stage = 'Simulação banco';
        }

        if ($proposal->isDirty()) {
            $proposal->save();
        }

        if ($movedStage) {
            try {
                \App\Models\ProposalStatusHistory::create([
                    'proposal_id'        => $proposal->id,
                    'proposal_status_id' => $proposal->proposal_status_id,
                    'user_id'            => Auth::id() ?? $proposal->creator_id,
                    'description'        => 'Documentos enviados aos bancos (' . count($sent) . ') — processo avançou para Simulação banco.',
                ]);
            } catch (\Throwable $e) {
                Log::warning('Failed to write bank-send stage history', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        // LF-1460: o que seguiu mesmo para um banco (o que entrou no ZIP) fica
        // fechado para o cliente.
        if (!empty($sent) && $zip) {
            \App\Services\PropertyDocumentRequestService::lockSentToBank($proposal, $zip['ids'] ?? []);
        }

        return [$sent, $failed, false, false, $failureReasons];
    }

    /**
     * Ledger key of a bank email that did NOT go out. Deliberately distinct
     * from 'documents_sent_to_bank': that key is read as "this bank was
     * contacted" by the reminder cadence, the first-contact greeting and the
     * checkbox defaults, and a failed attempt is none of those things.
     */
    public const BANK_EMAIL_FAILED_TYPE = 'bank_email_failed';

    /**
     * Ledger key of the note alert sent from the process chat ("Notas sobre o
     * processo"). Distinct from 'process_note_added' — that key belongs to the
     * managed notification that goes to the credit team, while this one is the
     * email the author explicitly addressed to the client, the consultant or
     * the business partner. Keeping them apart is the whole point: the two rows
     * answer different questions ("was the team told" vs "was the client told").
     */
    public const PROCESS_NOTE_EMAIL_TYPE = 'process_note_alert';

    /**
     * Ledger key of a note alert that did NOT reach its addressee — no valid
     * address, the type switched off in Definições de Email, or the mail server
     * refusing the message. Same reasoning as BANK_EMAIL_FAILED_TYPE: the panel
     * is where the team asks "was the client told?", and an attempt that never
     * left must not sit there looking like an email that did.
     */
    public const PROCESS_NOTE_EMAIL_FAILED_TYPE = 'process_note_alert_failed';

    /**
     * Turn an SMTP sender rejection into something the Gestora can act on.
     *
     * The From of every bank email is the process's GC (decision 18/08, kept
     * on 28/08) — so when her mailbox does not exist on the sending server the
     * relay refuses the ENVELOPE, e.g. «550 Verification failed for
     * gc2@lfimovida.pt … Sender verify failed». That failure has nothing to do
     * with the bank, and the generic «Falha no envio para: BPI» sent her
     * chasing the bank's address instead of her own (LF-1118).
     *
     * Returns the actionable PT message when the exception looks like a
     * sender rejection, null otherwise (the caller keeps its generic wording).
     */
    public static function bankSenderRejectionMessage(\Throwable $e, ?string $senderEmail): ?string
    {
        // no custom From — a rejection cannot be about the GC; and the
        // transport message must name her OWN address (GcSenderFallback).
        if (!\App\Support\GcSenderFallback::isSenderRejection($e, $senderEmail)) {
            return null;
        }

        return 'O servidor de email rejeitou o remetente ' . $senderEmail
            . ' — a mailbox da Gestora não existe ou está inválida. '
            . 'Corrige o email da Gestora (ou cria a mailbox) e tenta de novo.';
    }

    /**
     * LF-100188 — cópias internas de um email a um banco. O banco é o
     * destinatário principal e é escolhido no processo; quem recebe cópia é o
     * que Admin → Definições de Email configura para o tipo ($typeKey), lido
     * por EmailNotificationService::copyRecipients(). Cada cópia é um email
     * próprio, sem o Message-ID de correlação (é o do banco que uma resposta
     * cita) e do remetente por omissão. Uma cópia que falhe fica no log e não
     * mexe no estado do banco: o banco recebeu. A cópia não leva anexos
     * (André, 23/10): o corpo diz que os documentos foram ao banco e estão no
     * processo.
     *
     * @param  callable(): \App\Mail\ProcessDocumentsToBanksMail  $build  um Mailable novo por cópia
     * @return int quantas cópias saíram
     */
    public static function sendBankEmailCopies(Proposal $proposal, string $typeKey, string $bankEmail, callable $build, array $context = [], array $bankCc = []): int
    {
        $sent = 0;
        // LF-1100: whoever is already in the bank email's CC got it — no
        // second, internal copy to the same address.
        foreach (\App\Services\EmailNotificationService::copyRecipients($typeKey, $proposal, [$bankEmail, ...$bankCc]) as $copy) {
            try {
                \Illuminate\Support\Facades\Mail::to($copy['email'])->send($build()->asInternalCopy());
                $sent++;
            } catch (\Throwable $e) {
                Log::warning('Falha ao enviar cópia interna de email ao banco', $context + [
                    'proposal_id' => $proposal->id,
                    'email'       => $typeKey,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    /**
     * Write one bank email into the process's history.
     *
     * Two things this deliberately does NOT do. It does not let a logging
     * failure break a send that already happened — the email is gone, refusing
     * afterwards helps nobody. And it does not stay quiet about one: the
     * previous version swallowed every exception into an empty catch, so a
     * `proposal_email_logs` that did not match the code (LF production applies
     * migrations by hand, after the code is already live) meant emails going
     * out with no trace at all — the history blank, every bank greeted as a
     * first contact forever, and the reminder cadence, which reads this table
     * to know who was contacted, silently idle. All of it invisible.
     *
     * message_id goes in a second, separately guarded write for the same
     * reason: it is the newest column, so it is the one most likely to be
     * missing on a half-migrated environment, and losing the correlation id is
     * much cheaper than losing the whole row.
     *
     * @param  array{recipient_email: string, recipient_name: ?string, bank_contact_id?: ?int, subject: ?string, context: array}  $row
     */
    public static function logBankEmail(Proposal $proposal, array $row, ?string $messageId = null, string $emailTypeKey = 'documents_sent_to_bank'): void
    {
        // Uma retirada que termine a MEIO do envio (ver sendDocumentsToBanks): o
        // email já saiu — isso não se desfaz —, mas esta linha é um registo
        // durável, escrito depois de o purgeLateNotificationLogs() já ter corrido.
        // Escreve-se na mesma, porque o envio aconteceu e o histórico é o que a
        // cadência de lembretes lê, mas com o que o anonymiseEmailLogs() deixaria
        // de pé: que banco, quando, se levava documentos. Fora ficam o assunto
        // (nome + NIF desde o LF-100095), a pré-visualização da nota da GC e os
        // nomes dos ficheiros do cliente.
        if ($proposal->fresh()?->rgpdWithdrawn()) {
            $row['subject'] = \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;
            $row['context'] = array_intersect_key(
                $row['context'] ?? [],
                array_flip(\App\Services\RgpdConsentWithdrawalService::EMAIL_LOG_KEEP_CONTEXT_KEYS)
            );
        }

        $id = null;
        $sentAt = now();

        $insert = [
            'proposal_id'     => $proposal->id,
            'email_type_key'  => $emailTypeKey,
            'recipient_email' => $row['recipient_email'],
            'recipient_name'  => $row['recipient_name'] ?? null,
            'subject'         => $row['subject'] ?? null,
            'context'         => json_encode($row['context'] ?? []),
            'sent_at'         => $sentAt,
            'created_at'      => now(),
            'updated_at'      => now(),
        ];
        // LF-100133: QUE banco, não só como se chamava hoje — renomear o banco
        // no cadastro não pode apagar o histórico deste processo. Quem chama
        // pode passar o id; senão lê-se do cadastro pelo nome que o envio usou.
        if (\App\Support\BankIdentity::hasIdColumn()) {
            $insert['bank_contact_id'] = $row['bank_contact_id']
                ?? \App\Support\BankIdentity::registryIdFor($row['recipient_name'] ?? null);
        }

        try {
            $id = \Illuminate\Support\Facades\DB::table('proposal_email_logs')->insertGetId($insert);
        } catch (\Throwable $e) {
            Log::warning('Email ao banco enviado mas NÃO registado no histórico', [
                'proposal_id' => $proposal->id,
                'bank'        => $row['recipient_name'] ?? null,
                'error'       => $e->getMessage(),
            ]);

            return;
        }

        if (!$messageId || !$id) {
            return;
        }

        try {
            \Illuminate\Support\Facades\DB::table('proposal_email_logs')
                ->where('id', $id)
                // sent_at again with its own value — see logProcessNoteEmail().
                ->update(['message_id' => $messageId, 'sent_at' => $sentAt]);
        } catch (\Throwable $e) {
            Log::warning('Message-ID do email ao banco não pôde ser guardado — a resposta deste banco não será associável', [
                'proposal_id' => $proposal->id,
                'log_id'      => $id,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * The text of an email, for the process's email history.
     *
     * Every row used to read "email enviado ao BPI" and nothing else, which
     * made a week of reminders and custom messages indistinguishable — both for
     * the GC scrolling the box and for the Mida reading the ledger to know what
     * has already been said to whom (LF-1085).
     *
     * It started as the first 160 characters on one line. That was enough to
     * tell rows apart and not enough to read back what was said (LF-100174):
     * a normal email to a bank runs to a few hundred characters and a couple
     * of paragraphs. The limit is now 1000 and the paragraph breaks survive —
     * horizontal whitespace still collapses, and a run of blank lines becomes
     * one. Rows written before this keep their 160 characters.
     *
     * The body is PLAIN TEXT — what the GC typed in the box, sent to the bank
     * escaped inside a pre-wrap cell — so it is not passed through
     * strip_tags(): that treated "spread <1,2%" or "<joao@banco.pt>" as an
     * unterminated tag and dropped everything after the "<". The limit is
     * a display width (Str::limit → mb_strimwidth): a wide glyph counts 2.
     */
    public static function emailBodyPreview(?string $body, int $limit = 1000): ?string
    {
        $normalised = str_replace(["\r\n", "\r"], "\n", (string) $body);
        // preg_replace returns null on malformed UTF-8 (the /u modifier makes
        // the subject fail to compile as a string of code points). Falling
        // through with null lost the preview AND raised a deprecation inside
        // trim() — on the one email most likely to be worth reading back.
        $patterns = ['/[^\S\n]+/', '/ *\n */', '/\n{3,}/'];
        $replacements = [' ', "\n", "\n\n"];
        $collapsed = preg_replace(array_map(fn ($p) => $p . 'u', $patterns), $replacements, $normalised)
            ?? preg_replace($patterns, $replacements, $normalised)
            ?? $normalised;
        $text = trim($collapsed);

        if ($text === '') {
            return null;
        }

        return \Illuminate\Support\Str::limit($text, $limit);
    }

    /**
     * Today, and the time of day, as the office sees them.
     *
     * APP_TIMEZONE is UTC, so now() is UTC — while every hour a Gestora de
     * Crédito types into the box ("o lembrete sai às 09:00") means 09:00 in
     * Lisbon. In summer the two are an hour apart, which is enough to send a
     * 09:00 cadence at 10:00 and to let a late-evening send be "reminded" on
     * what the office still calls the same day.
     */
    public const OFFICE_TIMEZONE = 'Europe/Lisbon';

    public static function lisbonNow(): \Illuminate\Support\Carbon
    {
        return now()->timezone(self::OFFICE_TIMEZONE);
    }

    public static function lisbonToday(): string
    {
        return self::lisbonNow()->toDateString();
    }

    /**
     * Guardar rascunho do envio aos bancos (persistente, 1 por processo).
     */
    public function saveBankSendDraft(Request $request, $id)
    {
        $this->checkAccess();
        $userRole = Auth::user()?->getRoleNames()->first();
        if (!in_array($userRole, ['CreditTeamManager', 'CreditManager', 'CEO'], true)) {
            abort(403, 'Sem permissão.');
        }

        $data = $request->validate([
            'note' => 'nullable|string|max:5000',
            'recipients' => 'nullable|array',
            'recipients.*.bank_name' => 'required_with:recipients|string|max:255',
            'recipients.*.email' => 'nullable|email|max:255',
            // Without a rule of their own these two are stripped by validate(),
            // so a draft lost the manager's name and phone the GC had typed.
            'recipients.*.gestor_nome' => 'nullable|string|max:255',
            'recipients.*.gestor_contacto' => 'nullable|string|max:255',
            'document_ids' => 'nullable|array',
            'document_ids.*' => 'integer',
            'scheduled_at' => ['nullable', 'date', 'before:' . now()->addYears(2)->toDateTimeString()],
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);
        $this->assertNotRgpdWithdrawn($proposal);

        $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $data) {
            \App\Models\BankSendDraft::updateOrCreate(
                ['proposal_id' => $proposal->id],
                [
                    'note' => $data['note'] ?? null,
                    'recipients' => $data['recipients'] ?? [],
                    'document_ids' => $data['document_ids'] ?? [],
                    'scheduled_at' => $data['scheduled_at'] ?? null,
                    'updated_by' => Auth::id(),
                ]
            );
        });

        return redirect()->back()->with('success', 'Rascunho guardado.');
    }

    /**
     * Agendar o envio aos bancos para uma data/hora futura. Um comando agendado
     * (SendScheduledBankDocuments) trata do envio quando chega a altura.
     */
    public function scheduleBankSend(Request $request, $id)
    {
        $this->checkAccess();
        $userRole = Auth::user()?->getRoleNames()->first();
        if (!in_array($userRole, ['CreditTeamManager', 'CreditManager', 'CEO'], true)) {
            abort(403, 'Sem permissão para enviar documentos aos bancos.');
        }

        $data = $request->validate([
            'note' => 'required|string|max:5000',
            'recipients' => 'required|array|min:1',
            'recipients.*.bank_name' => 'required|string|max:255',
            'recipients.*.email' => 'required|email|max:255',
            'recipients.*.gestor_nome' => 'nullable|string|max:255',
            'recipients.*.gestor_contacto' => 'nullable|string|max:255',
            'document_ids' => 'nullable|array',
            'document_ids.*' => 'integer',
            'attachments' => 'nullable|array|max:10',
            'attachments.*' => ['file', 'max:15360', 'mimes:' . self::BANK_ATTACHMENT_EXTENSIONS],
            // Was missing, so a subject the GC typed on a SCHEDULED custom
            // email was stripped by validate() and never reached the send.
            'subject' => 'nullable|string|max:255',
            // Teto (LF-100468): o ano 9999 passava a validação e dava um 500.
            'scheduled_at' => ['required', 'date', 'after:now', 'before:' . now()->addYears(2)->toDateTimeString()],
        ], [
            'scheduled_at.after' => 'A data/hora do agendamento tem de ser no futuro.',
            'scheduled_at.before' => 'A data/hora do agendamento não pode ir além de dois anos.',
            'recipients.min' => 'Selecione pelo menos um banco com email.',
            'attachments.max' => 'No máximo 10 anexos por email.',
            'attachments.*.max' => 'Cada anexo pode ter no máximo 15 MB.',
            'attachments.*.mimes' => self::BANK_ATTACHMENT_REFUSAL,
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);
        $this->assertNotRgpdWithdrawn($proposal);

        $this->assertRecipientsAllowedForFinancingType($proposal, $data['recipients']);

        // LF-100464: o mesmo portão do envio imediato (e é repetido à hora de
        // disparar, em banks:send-scheduled).
        if ($refusal = $proposal->outgoingSendRefusal()) {
            return redirect()->back()->withErrors(['recipients' => $refusal]);
        }

        // Duplo clique: o mesmo agendamento (anexos incluídos) a chegar duas
        // vezes não cria duas linhas. Reserva atómica, como no envio imediato.
        $scheduleClaim = 'bank_schedule_claim:' . $proposal->id . ':' . sha1(json_encode([
            $data['note'],
            $data['subject'] ?? null,
            $data['recipients'],
            $data['document_ids'] ?? [],
            $data['scheduled_at'],
            array_map(fn ($f) => [$f->getClientOriginalName(), $f->getSize()], $request->file('attachments', [])),
        ]));
        if (!\Illuminate\Support\Facades\Cache::add($scheduleClaim, true, now()->addSeconds(20))) {
            return redirect()->back()->with('success', 'Este agendamento já tinha sido feito: não foi repetido.');
        }

        // LF-100449 (passo 1): só a camada deste processo, nunca bank_contacts.
        $this->rememberRecipientsForProcess($proposal, $data['recipients']);

        $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $data, $request) {
            \App\Models\ScheduledBankSend::create([
                'proposal_id' => $proposal->id,
                'note' => $data['note'],
                // The GC's subject has to survive the wait. It used to be dropped
                // by validate() and forgotten, so a scheduled custom email went out
                // hours later under the generic subject she had replaced.
                'subject' => $data['subject'] ?? null,
                // LF-1100: the bank's id travels with its name, so a rename
                // between scheduling and sending does not lose its CC.
                'recipients' => $this->withBankContactIds($proposal, $data['recipients']),
                'document_ids' => $data['document_ids'] ?? [],
                // Parked on the private disk now so they are still there when the
                // scheduled hour arrives (LF-356).
                'attachments' => $this->storeBankEmailAttachments($proposal, $request->file('attachments', [])),
                'scheduled_at' => $data['scheduled_at'],
                'status' => 'pending',
                'created_by' => Auth::id(),
            ]);
            // LF-1460: um documento do imóvel agendado para um banco já não se
            // apaga da página do cliente (o envio ficaria sem ele).
            \App\Services\PropertyDocumentRequestService::lockSentToBank($proposal, $data['document_ids'] ?? []);
        });

        // Limpa o rascunho depois de agendado.
        \App\Models\BankSendDraft::where('proposal_id', $proposal->id)->delete();

        return redirect()->back()->with('success', 'Envio agendado com sucesso.');
    }

    /**
     * Marcar "Todos os bancos responderam".
     *
     * Isto desliga a AUTOMAÇÃO e mais nada (L&F, 19/08 — LF-357): os lembretes
     * diários param, os agendamentos por sair são cancelados, e a caixa continua
     * a permitir escrever para qualquer banco, com anexos, a qualquer momento. A
     * versão anterior fechava a secção inteira e só deixava lá o histórico, o
     * que tirava à GC o único sítio onde podia falar com um banco a partir da
     * plataforma.
     *
     * Gestora de Crédito / Super Gestora / CEO apenas.
     */
    public function markBanksResponded(Request $request, $id)
    {
        $this->checkAccess();
        $userRole = Auth::user()?->getRoleNames()->first();
        if (!in_array($userRole, ['CreditTeamManager', 'CreditManager', 'CEO'], true)) {
            abort(403, 'Sem permissão.');
        }

        $data = $request->validate([
            'responded' => 'nullable|boolean',
        ]);
        $responded = $data['responded'] ?? true;

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);

        // LF-100480: «Recusado RGPD» é terminal — nada se grava.
        if ($refusal = $proposal->rgpdRefusedWriteRefusal()) {
            abort(403, $refusal, self::REFUSAL_REASON_HEADER);
        }

        if ($responded) {
            $proposal->banks_responded_at = now();
            $proposal->banks_responded_by = Auth::id();
            // Only the automation stops. The compose box stays.
            $proposal->banks_auto_reminders_enabled = false;
            $proposal->save();

            // Já não faz sentido continuarem a sair lembretes agendados — e os
            // ficheiros que esses agendamentos tinham em espera deixam de ter
            // para onde ir.
            $cancelled = \App\Models\ScheduledBankSend::where('proposal_id', $proposal->id)
                ->where('status', 'pending')
                ->get();
            foreach ($cancelled as $send) {
                self::deleteBankEmailAttachments($send->attachments);
            }
            \App\Models\ScheduledBankSend::whereIn('id', $cancelled->pluck('id'))
                ->update(['status' => 'cancelled', 'attachments' => null]);

            return redirect()->back()->with('success', 'Marcado: todos os bancos responderam. Os lembretes automáticos foram desligados.');
        }

        // Reabrir a cadência (desfazer, em caso de engano). O histórico fica.
        $proposal->banks_responded_at = null;
        $proposal->banks_responded_by = null;
        $proposal->save();

        return redirect()->back()->with('success', 'Lembretes automáticos reativáveis — o processo volta a estar à espera dos bancos.');
    }

    /**
     * Mark (or unmark) ONE bank as having replied on this process (LF-118).
     * A responded bank stops receiving the daily reminders.
     *
     * It does NOT close the channel, and that is the fix for LF-358. Marking
     * the last CONTACTED bank used to flip the whole process to "todos os
     * bancos responderam", which is how a GC who ticked Bankinter and CGD — the
     * only two banks this process had ever emailed — ended up staring at a page
     * that said every bank had answered, next to four banks she had not touched.
     * The action was right, the panel's vocabulary was not: "todos" meant "all
     * the ones contacted" while the grid showed the whole registry. Closing is
     * now only ever the explicit button, and marking N banks marks exactly N.
     */
    public function markBankResponded(Request $request, $id)
    {
        $this->checkAccess();
        $userRole = Auth::user()?->getRoleNames()->first();
        if (!in_array($userRole, ['CreditTeamManager', 'CreditManager', 'CEO'], true)) {
            abort(403, 'Sem permissão.');
        }

        $data = $request->validate([
            'bank_name' => 'required|string|max:255',
            'responded' => 'nullable|boolean',
        ]);
        $responded = $data['responded'] ?? true;

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);

        // LF-100133: a linha do banco mesmo que tenha sido gravada com o nome
        // que o banco tinha antes de ser renomeado no cadastro.
        $bankIdentity = \App\Support\BankIdentity::forProposal($proposal->id);

        if (!$responded) {
            $row = $bankIdentity->responseRow($proposal->id, $data['bank_name']);

            if ($row) {
                // The row may also be carrying a reminder opt-out, which is a
                // different decision and must survive un-marking the reply.
                if ($row->reminders_muted_at) {
                    $row->update(['responded_at' => null, 'responded_by' => null]);
                } else {
                    $row->delete();
                }
            }

            return redirect()->back()->with('success', 'Resposta do banco desmarcada.');
        }

        $bankIdentity->saveResponse($proposal->id, $data['bank_name'], ['responded_at' => now(), 'responded_by' => Auth::id()]);

        // Nothing else changes state here. When the banks still waited on run
        // out, say so — the GC decides whether that means the process is done
        // with the banks, because only she knows if a bank she never emailed
        // still has to be brought in.
        $contacted = \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->get()
            // LF-101139: toBase() — with no bank emailed yet, map() over an EMPTY
            // Eloquent collection stays Eloquent, and diff() below then called getKey()
            // on the bank-name strings: a 500 after the response was already saved.
            ->toBase()
            ->map(fn ($l) => $bankIdentity->currentName($l->recipient_name, $l->bank_contact_id))
            ->filter()->unique()->values();
        $respondedNames = \App\Models\ProposalBankResponse::where('proposal_id', $proposal->id)
            ->whereNotNull('responded_at')
            ->pluck('bank_name')
            ->map(fn ($n) => $bankIdentity->currentName($n));
        $outstanding = $contacted->diff($respondedNames);

        if ($contacted->isNotEmpty() && $outstanding->isEmpty()) {
            return redirect()->back()->with(
                'success',
                'Banco marcado como respondido. Já responderam todos os bancos contactados neste processo ('
                . $contacted->implode(', ') . ').'
            );
        }

        return redirect()->back()->with('success', 'Banco marcado como respondido.');
    }

    /**
     * Cancel a scheduled send that has not fired yet.
     *
     * The box could create one and had no way to undo it. The only thing that
     * cancelled a pending schedule was "Todos os bancos responderam" — an
     * enormously bigger action that also disarms the cadence and closes the
     * channel — so a GC who scheduled a send for tomorrow and changed her mind
     * had to declare every bank answered to stop it. With the schedule sitting
     * right there in the box announcing itself, "cancel" is the first thing she
     * reaches for.
     *
     * Note the guard: `checkBankManagerAccess()` rather than the inline
     * `getRoleNames()->first()` block its siblings use. That helper is the
     * correct one (it uses hasAnyRole, so a multi-role user is recognised
     * whatever their lowest role id happens to be) and this is new code — there
     * is no reason to add another instance of a pattern already carded as a
     * defect. The other seven endpoints are a separate sweep, deliberately not
     * reopened here.
     */
    public function cancelScheduledBankSend(Request $request, $id)
    {
        $this->checkBankManagerAccess();

        $data = $request->validate([
            'scheduled_id' => 'required|integer',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);

        // Scoped to THIS proposal and to rows that have not gone out: a
        // schedule id alone must never reach across processes, and a send that
        // already fired cannot be "cancelled" after the bank has it.
        $send = \App\Models\ScheduledBankSend::where('proposal_id', $proposal->id)
            ->where('status', 'pending')
            ->find($data['scheduled_id']);

        if (!$send) {
            return redirect()->back()->withErrors([
                'scheduled' => 'Esse agendamento já não está pendente — pode ter sido enviado entretanto.',
            ]);
        }

        self::deleteBankEmailAttachments($send->attachments);
        $send->update([
            'status'      => 'cancelled',
            'attachments' => null,
            'error'       => 'Cancelado pela Gestora de Crédito.',
        ]);

        return redirect()->back()->with('success', 'Envio agendado cancelado.');
    }

    /**
     * Take ONE bank out of the automatic reminder cadence, or put it back.
     *
     * This is the "retirar da seleção" the L&F asked for on 19/08 ("todos os
     * dias até que ela retire da seleção", LF-355) and the only per-bank stop
     * that is not a claim about the bank. Until now the sole way to quieten a
     * single bank was "Marcar resposta", which writes a reply that never
     * happened into the very ledger the Mida reads back.
     */
    public function muteBankReminders(Request $request, $id)
    {
        $this->checkAccess();
        $userRole = Auth::user()?->getRoleNames()->first();
        if (!in_array($userRole, ['CreditTeamManager', 'CreditManager', 'CEO'], true)) {
            abort(403, 'Sem permissão.');
        }

        $data = $request->validate([
            'bank_name' => 'required|string|max:255',
            'muted' => 'nullable|boolean',
        ]);
        $muted = $data['muted'] ?? true;

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);

        // LF-100480: «Recusado RGPD» é terminal — nada se grava.
        if ($refusal = $proposal->rgpdRefusedWriteRefusal()) {
            abort(403, $refusal, self::REFUSAL_REASON_HEADER);
        }

        $bankIdentity = \App\Support\BankIdentity::forProposal($proposal->id);

        if (!$muted) {
            $row = $bankIdentity->responseRow($proposal->id, $data['bank_name']);

            if ($row) {
                // Same care as un-marking a reply: only the mute goes away.
                if ($row->responded_at) {
                    $row->update(['reminders_muted_at' => null, 'reminders_muted_by' => null]);
                } else {
                    $row->delete();
                }
            }

            return redirect()->back()->with('success', 'Banco de volta aos lembretes automáticos.');
        }

        $bankIdentity->saveResponse($proposal->id, $data['bank_name'], ['reminders_muted_at' => now(), 'reminders_muted_by' => Auth::id()]);

        return redirect()->back()->with('success', 'Banco retirado dos lembretes automáticos.');
    }

    /**
     * Change (or switch off, with null) the hour of the daily bank reminder.
     */
    public function setBanksDailyReminder(Request $request, $id)
    {
        $this->checkAccess();
        $userRole = Auth::user()?->getRoleNames()->first();
        if (!in_array($userRole, ['CreditTeamManager', 'CreditManager', 'CEO'], true)) {
            abort(403, 'Sem permissão.');
        }

        $data = $request->validate([
            'time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            // LF-1098: optional, so a caller that only changes the hour keeps
            // the frequency the process already has.
            'interval' => ['nullable', 'integer', \Illuminate\Validation\Rule::in(array_keys(\App\Console\Commands\SendDailyBankReminders::REMINDER_INTERVALS))],
        ], [
            'time.regex' => 'A hora do lembrete diário é inválida.',
            'interval.in' => 'A frequência do lembrete é inválida.',
            'interval.integer' => 'A frequência do lembrete é inválida.',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);

        // LF-100480: «Recusado RGPD» é terminal — nada se grava.
        if ($refusal = $proposal->rgpdRefusedWriteRefusal()) {
            abort(403, $refusal, self::REFUSAL_REASON_HEADER);
        }
        $time = $data['time'] ?? null;
        $wasArmed = (bool) $proposal->banks_auto_reminders_enabled;

        $proposal->banks_daily_reminder_time = $time;
        // The hour IS the opt-in: setting one arms the cadence for this process,
        // clearing it disarms it. Automatic mail to a bank never starts on its
        // own (André, 23/08 — LF-355), so this endpoint is the only thing that
        // can turn the flag on.
        $proposal->banks_auto_reminders_enabled = $time !== null;
        if ($time !== null && isset($data['interval'])) {
            $proposal->banks_reminder_interval_business_days = (int) $data['interval'];
        }

        // Arming the cadence must not fire it the same day — the toast promises
        // "a partir de amanhã" and that has to be true. Stamping only when the
        // column was null left a process that had been muted for a week with a
        // stale past date, which the command reads as "due today". Changing the
        // hour of a cadence that is ALREADY running is left alone, so today's
        // reminder is not silently skipped.
        if ($time !== null && !$wasArmed) {
            $proposal->banks_daily_reminder_last_sent_on = self::lisbonToday();
        }

        $proposal->save();

        if ($time === null) {
            return redirect()->back()->with('success', 'Lembretes automáticos desligados.');
        }

        // The toast names the frequency and the date the command will really
        // use — "a partir de amanhã" is only true for every-working-day.
        $frequency = \App\Console\Commands\SendDailyBankReminders::REMINDER_INTERVALS[
            \App\Console\Commands\SendDailyBankReminders::intervalFor($proposal)
        ];
        $next = \App\Console\Commands\SendDailyBankReminders::nextReminderDateFor($proposal);

        return redirect()->back()->with('success', 'Lembretes automáticos ligados — ' . mb_strtolower($frequency) . ' às ' . $time
            . ($next ? ', o próximo a ' . $next->format('d-m-Y') : '') . '.');
    }

    /**
     * Reopen the client's bank choice (LF-100065): clears the recorded pick so
     * the public page accepts a new one. The stage is deliberately left alone —
     * whether to move the process back is the GC's call, made in the stage
     * selector like any other manual override.
     */
    public function reopenBankChoice(Request $request, $id)
    {
        $this->checkAccess();
        $userRole = Auth::user()?->getRoleNames()->first();
        if (!in_array($userRole, ['CreditTeamManager', 'CreditManager', 'CEO'], true)) {
            abort(403, 'Sem permissão.');
        }

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);

        if (!$proposal->selected_bank_name) {
            return redirect()->back()->withErrors(['bank_choice' => 'Este processo não tem nenhuma escolha registada.']);
        }

        // Limpar é inofensivo, mas isto não limpa apenas: escreve uma linha de
        // histórico a NOMEAR o banco que o cliente escolheu, num processo que foi
        // erradicado a pedido dele — um registo NOVO da escolha do cliente, feito
        // depois do expurgo, da mesma família das linhas do histórico de emails.
        // E reabre um fluxo virado ao cliente num processo morto.
        $this->assertNotRgpdWithdrawn($proposal);

        // E a leitura acima é pré-bloqueio: uma retirada que termine entre ela e
        // a escrita deixava a linha de histórico passar à mesma. A escrita relê a
        // etapa debaixo do bloqueio da linha do processo, como os irmãos.
        $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal) {
            $previous = $proposal->selected_bank_name;
            $proposal->selected_bank_name = null;
            $proposal->bank_selected_at = null;
            $proposal->bank_selected_confirmed_ip = null;
            // LF-1109: a stale scenario would outlive the choice and be read by the
            // map highlight once the client chooses again without one.
            $proposal->bank_selected_scenario_index = null;
            $proposal->bank_selected_scenario_fingerprint = null;
            $proposal->save();

            try {
                \App\Models\ProposalStatusHistory::create([
                    'proposal_id'        => $proposal->id,
                    'proposal_status_id' => $proposal->proposal_status_id,
                    'user_id'            => Auth::id() ?? $proposal->creator_id,
                    'description'        => "Escolha do banco reaberta (o cliente tinha escolhido {$previous}).",
                ]);
            } catch (\Throwable $e) {
                Log::warning('Failed to write bank-choice reopen history', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        });

        return redirect()->back()->with('success', 'Escolha do banco reaberta — o cliente pode escolher de novo.');
    }

    /**
     * Gestão dos Bancos Mutuantes (Fase 3) — only the credit management roles may
     * manage FINES / the client report on a process.
     */
    private function checkBankManagerAccess(): void
    {
        $this->checkAccess();
        MockModeService::ensureNotMockMode();

        // hasAnyRole(), not getRoleNames()->first(): a user may hold more than one
        // role, and the role gate must recognise the grant regardless of which role
        // happens to have the lowest (seed-order) id. Consistent with the
        // hasRole()/hasAnyRole() logic in assertBankManagerProcessScope.
        if (!Auth::user()?->hasAnyRole(['CreditTeamManager', 'CreditManager', 'CEO'])) {
            abort(403, 'Sem permissão para gerir os bancos mutuantes deste processo.');
        }
    }

    /**
     * «Recusado RGPD» é terminal e o processo já foi expurgado (LF-100200): nada
     * pode voltar a trazer dados do cliente para lá. O canEditProposal() já o
     * garante nas edições gerais; os endpoints dos Bancos Mutuantes têm o seu
     * próprio portão de papéis e passavam-lhe ao lado — dava para carregar uma
     * FINE nova, com nome, NIF e taxas, que nenhum expurgo voltava a apanhar.
     *
     * Vale também para o rascunho da nota aos bancos (validação do #291): o
     * expurgo apaga os rascunhos, mas um modal deixado aberto voltava a gravar
     * o texto da GC sobre o cliente por cima de um processo já erradicado.
     */

    // ------------------------------------------------------------------
    // Ficheiros da conversa WhatsApp (LF-100371)
    // ------------------------------------------------------------------

    /**
     * Valida o anexo que a gestora quer mandar ao cliente e devolve o tipo
     * verificado.
     *
     * Três verificações, nenhuma confiada ao browser: o tipo detetado pelo
     * servidor a partir dos bytes (não o Content-Type do pedido) tem de ser PDF,
     * JPEG ou PNG; a extensão do nome tem de lhe corresponder; e o conteúdo tem
     * de começar pela assinatura desse tipo e não ser um executável
     * (WhatsAppMediaService::inspectFile). O tamanho é o limite da Meta para o
     * tipo: 5 MB numa imagem, 100 MB num documento.
     */
    private function checkWhatsAppAttachment(\Illuminate\Http\UploadedFile $file): string
    {
        $fail = fn (string $why) => throw \Illuminate\Validation\ValidationException::withMessages([
            'whatsapp_attachment' => $why,
        ]);

        // Pelos bytes, explicitamente (finfo), e não pelo que o pedido ou o
        // nome dizem.
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $mime = \App\Services\WhatsAppMediaService::normaliseMime($detected === false ? null : $detected);
        $spec = \App\Services\WhatsAppMediaService::SEND_MIMES[$mime] ?? null;
        if ($spec === null) {
            $fail('Só se pode anexar um PDF ou uma imagem (JPG ou PNG).');
        }

        $ext = strtolower($file->getClientOriginalExtension());
        $allowedExt = $mime === 'application/pdf' ? ['pdf'] : ($mime === 'image/png' ? ['png'] : ['jpg', 'jpeg']);
        if (!in_array($ext, $allowedExt, true)) {
            $fail('A extensão do ficheiro não corresponde ao seu conteúdo.');
        }

        if ((int) $file->getSize() > $spec['max']) {
            $fail($spec['type'] === 'image'
                ? 'A imagem excede 5 MB, o máximo que o WhatsApp aceita.'
                : 'O PDF excede 100 MB, o máximo que o WhatsApp aceita.');
        }

        $refusal = \App\Services\WhatsAppMediaService::inspectFile($file->getRealPath(), $mime);
        if ($refusal !== null) {
            $fail('O ficheiro foi recusado: ' . (\App\Services\WhatsAppMediaService::REFUSAL_REASONS[$refusal] ?? 'não é aceite') . '.');
        }

        return $mime;
    }

    /**
     * O que a conversa recebe sobre o ficheiro de uma mensagem.
     *
     * Quem não vê os documentos do processo (canViewProposalDocuments: o
     * Consultor, a rede externa) fica a saber que houve um ficheiro e de que
     * tipo — a conversa continua a ler-se —, mas não o nome, o tamanho nem o
     * endereço para o abrir. O endereço sozinho não bastaria (a rota recusa-o),
     * mas o nome do ficheiro já é informação do cliente.
     */
    public static function whatsappMediaPayload(\App\Models\WhatsAppMessage $m, Proposal $proposal, bool $canView, bool $canSave, ?Document $savedCopy = null, array $holderLabels = []): array
    {
        $savedCopyExists = $savedCopy !== null;
        $status = $m->media_status;
        $base = [
            'kind'   => $m->media_type,
            'status' => $status,
        ];

        if (! $canView) {
            return $base + ['hidden' => true];
        }

        $stored = $status === \App\Services\WhatsAppMediaService::STATUS_STORED;
        $url = $stored
            ? route('process.whatsapp.media', ['proposalId' => $proposal->id, 'messageId' => $m->id])
            : null;

        // LF-1465 — a nota de voz pode ser transcrita a pedido. O endereço só
        // vai quando há serviço configurado e ainda não há texto; o texto já
        // guardado só sai após revalidar conversa, áudio e lifecycle RGPD.
        $isVoiceNote = \App\Services\WhatsAppTranscriptionService::isVoiceNote($m);
        $transcriptionState = ['status' => 'idle', 'attempt' => null, 'transcription' => null, 'transcribed_at' => null, 'no_speech' => false, 'message' => null];
        if ($isVoiceNote && Auth::user()) {
            try {
                $transcriptionState = app(\App\Services\WhatsAppTranscriptionService::class)->authorizeAndStatus(Auth::user(), $proposal->id, $m->id);
            } catch (\Throwable) {
                // Cache retirado/sem acesso não pode entrar nas props nem no log.
                $isVoiceNote = false;
            }
        }
        $hasTranscription = $transcriptionState['status'] === 'completed' && $transcriptionState['transcription'] !== '';
        $noSpeech = $transcriptionState['no_speech'];
        $transcribeUrl = $isVoiceNote && ! $hasTranscription && app(\App\Services\Speech\SpeechTranscriber::class)->configured()
            ? route('process.whatsapp.transcribe', ['proposalId' => $proposal->id, 'messageId' => $m->id])
            : null;

        return $base + [
            'hidden'            => false,
            'transcription'     => $hasTranscription ? $transcriptionState['transcription'] : null,
            'transcribed_at_formatted' => $hasTranscription ? $transcriptionState['transcribed_at'] : null,
            'transcription_status' => $transcriptionState['status'],
            'transcription_attempt' => $transcriptionState['attempt'],
            'transcription_error' => $transcriptionState['message'],
            'transcription_status_url' => $isVoiceNote
                ? route('process.whatsapp.transcription-status', ['proposalId' => $proposal->id, 'messageId' => $m->id]) : null,
            'transcription_no_speech' => $isVoiceNote && $noSpeech,
            'transcribe_url'    => $transcribeUrl,
            'name'              => $stored ? \App\Services\WhatsAppMediaService::displayName($m) : null,
            'mime'              => $stored ? $m->media_mime : null,
            'size_label'        => $stored ? \App\Services\WhatsAppMediaService::sizeLabel((int) $m->media_size) : null,
            'url'               => $url,
            'download_url'      => $url ? $url . '?download=1' : null,
            'saved_document_id' => $savedCopyExists ? $m->media_document_id : null,
            // "Declaração de IRS + Nota de Liquidação", plus " · 2º Titular" on a
            // two-holder process — where the manager finds the saved copy.
            'saved_document_label' => $savedCopyExists
                ? (implode(' · ', array_filter([
                    $savedCopy->fundingRequiredDocument?->title,
                    $holderLabels[$savedCopy->account_holder_id] ?? null,
                ])) ?: null)
                : null,
            'can_save'          => $canSave
                && $m->direction === 'inbound'
                && ! $savedCopyExists
                && \App\Services\WhatsAppMediaService::savableAsDocument($m),
        ];
    }

    /**
     * Abre (ou descarrega, com ?download=1) o ficheiro de uma mensagem WhatsApp.
     *
     * A mesma regra dos documentos do processo — canViewProposalDocuments —,
     * verificada aqui e não só no ecrã: esconder o link nunca substitui recusar
     * a rota. A mensagem tem de ser DESTE processo (um id de outro processo é um
     * 404, não um ficheiro alheio), e o caminho tem de estar dentro da pasta do
     * processo (WhatsAppMediaService::safePathFor).
     *
     * Servido com o tipo que nós verificámos à entrada, nunca com o que o
     * cliente declarou, com nosniff e CSP sandbox: um ficheiro do cliente nunca
     * corre como página da nossa origem. Só imagem, PDF, áudio e vídeo abrem no
     * browser; o resto é sempre descarregado.
     */
    public function whatsappMedia(Request $request, $proposalId, $messageId)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (! $this->canViewProposalDocuments($proposal)) {
            abort(403, 'Não tem permissão para ver os ficheiros deste processo.');
        }

        $message = \App\Models\WhatsAppMessage::where('proposal_id', $proposal->id)->findOrFail($messageId);
        $path = \App\Services\WhatsAppMediaService::safePathFor($message);
        $disk = Storage::disk(DocumentStorageService::DISK);
        if ($message->media_status !== \App\Services\WhatsAppMediaService::STATUS_STORED || $path === null || ! $disk->exists($path)) {
            abort(404, 'Ficheiro não encontrado.');
        }

        $mime = in_array($message->media_mime, \App\Services\WhatsAppMediaService::INLINE_MIMES, true)
            ? $message->media_mime
            : null;
        $name = \App\Services\WhatsAppMediaService::displayName($message);
        $disposition = ($mime !== null && ! $request->boolean('download')) ? 'inline' : 'attachment';

        // `sandbox` breaks the browser's own media document: a voice note or a
        // video opened in a tab showed a disabled player at «0:00» (validação
        // do #434). Audio and video are checked by their signature on the way
        // in and served with that verified type and nosniff, so they get a
        // policy that lets only the media itself load; everything else keeps
        // the sandbox, so a client file never runs as a page of our origin.
        $isPlayable = $mime !== null && (str_starts_with($mime, 'audio/') || str_starts_with($mime, 'video/'));
        $policy = $isPlayable ? "default-src 'none'; media-src 'self'" : 'sandbox';

        return response()->file($disk->path($path), [
            'Content-Type'            => $mime ?? 'application/octet-stream',
            'Content-Disposition'     => \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition(
                $disposition,
                $name,
                Str::ascii($name) !== '' ? str_replace(['/', '\\', '%'], '_', Str::ascii($name))
                    : 'ficheiro.' . \App\Services\WhatsAppMediaService::extensionFor((string) $message->media_mime)
            ),
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => $policy,
            'Cache-Control'           => 'private, no-cache, no-store, must-revalidate',
        ]);
    }

    /**
     * «Guardar como documento»: o ficheiro que o cliente mandou por WhatsApp
     * passa a documento do processo, na categoria escolhida.
     *
     * É o mesmo caminho do upload da equipa para uma categoria (uploadDocument
     * com funding_required_document_id): FundingDocumentRequestService guarda-o
     * cifrado no disco privado, e submitted_at + created_by publicam-no no
     * painel dos documentos como upload da equipa — fora do ciclo de validação,
     * implicitamente validado, como um documento que o cliente mandou à GC por
     * email (decisão do cliente de 19/08; validação do #434). O painel diz que
     * veio pela conversa WhatsApp (via_whatsapp). O ficheiro
     * da conversa fica onde está; o documento é uma cópia, com o seu próprio
     * ciclo (validar, rejeitar, apagar) e o seu próprio expurgo (purgeDocuments).
     *
     * O Cartão de Cidadão fica de fora: é guardado por lados (frente/verso) e
     * substitui o anterior, um caminho próprio (CCDocumentController) que um
     * ficheiro sem lado não pode seguir.
     */
    public function saveWhatsAppMediaAsDocument(Request $request, $proposalId, $messageId)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'funding_required_document_id' => 'required|integer',
            'holder_id'                    => 'nullable|integer',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (! $this->canViewProposalDocuments($proposal) || ! $this->canEditProposal($proposal, 'upload_document')) {
            abort(403, 'Não tem permissão para guardar documentos neste processo.');
        }

        $message = \App\Models\WhatsAppMessage::where('proposal_id', $proposal->id)
            ->where('direction', 'inbound')
            ->findOrFail($messageId);

        // A categoria tem de ser uma das deste processo (a mesma lista que o
        // detalhe mostra, pelo modo escolhido em Documentos Exigidos).
        $proposal->loadProposalDetails();
        $financingType = $proposal->proposalDetails?->financing_type ?? '';
        $requiredDocs = \App\Support\FundingDocumentsMode::rowsForProposal($financingType, $proposal->id);
        $requiredDoc = $requiredDocs->firstWhere('id', (int) $validated['funding_required_document_id']);
        if (! $requiredDoc) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'funding_required_document_id' => 'Essa categoria não pertence a este processo.',
            ]);
        }
        if ($requiredDoc->isCcSlot()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'funding_required_document_id' => 'O Cartão de Cidadão guarda-se por lados: descarrega o ficheiro e carrega-o em «Outros Documentos», indicando a frente ou o verso.',
            ]);
        }

        $holderId = null;
        if ($requiredDoc->is_per_holder) {
            $holderId = (int) ($validated['holder_id'] ?? 0);
            $belongs = $proposal->proposalDetails?->accountHolders?->contains('id', $holderId) ?? false;
            if (! $belongs) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'holder_id' => 'Escolhe o titular a quem pertence este documento.',
                ]);
            }
        }

        $document = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $message, $requiredDoc, $holderId) {
            $fresh = \App\Models\WhatsAppMessage::whereKey($message->id)->lockForUpdate()->first();
            // Guardado quer dizer que a cópia ainda existe: se a apagaram
            // (categoria errada), o ficheiro pode voltar a ser guardado.
            if (! $fresh || ($fresh->media_document_id && Document::whereKey($fresh->media_document_id)->exists())) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'file' => 'Este ficheiro já foi guardado como documento do processo.',
                ]);
            }
            if (! \App\Services\WhatsAppMediaService::savableAsDocument($fresh)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'file' => 'Só um PDF ou uma imagem (JPG/PNG) até 16 MB pode seguir para os documentos do processo.',
                ]);
            }
            $path = \App\Services\WhatsAppMediaService::safePathFor($fresh);
            $disk = Storage::disk(DocumentStorageService::DISK);
            if ($path === null || ! $disk->exists($path)) {
                abort(404, 'Ficheiro não encontrado.');
            }

            // O ficheiro da conversa vestido de upload, para seguir exatamente
            // o caminho de um upload da equipa. O nome leva a extensão do tipo
            // que verificámos, não a que o cliente escreveu.
            $ext = \App\Services\WhatsAppMediaService::extensionFor((string) $fresh->media_mime);
            $base = pathinfo(\App\Services\WhatsAppMediaService::displayName($fresh), PATHINFO_FILENAME) ?: 'whatsapp';
            $asUpload = new \Illuminate\Http\UploadedFile($disk->path($path), $base . '.' . $ext, $fresh->media_mime, null, true);

            $document = FundingDocumentRequestService::storeUploadedDocument($asUpload, $proposal, $requiredDoc, $holderId);
            $document->update(['submitted_at' => now(), 'created_by' => Auth::id()]);
            $fresh->update(['media_document_id' => $document->id]);

            return $document;
        });

        Log::info('WhatsApp media guardado como documento do processo', [
            'proposal_id' => $proposal->id,
            'message_id'  => $message->id,
            'document_id' => $document->id,
        ]);

        if ($request->header('X-Inertia')) {
            return redirect()->back()->with('success', 'Ficheiro guardado nos documentos do processo.');
        }

        return response()->json(['success' => true, 'document_id' => $document->id]);
    }

    /**
     * A recusa por retirada de consentimento, e o cabeçalho que a marca como
     * NOSSA — é o que autoriza o handler de erros a mostrá-la ao utilizador.
     *
     * A passagem da mensagem é por ADESÃO e não por omissão: o handler apanha
     * todos os 403 da aplicação, e as mensagens de `abort(403, …)` eram 51 de
     * 118 em inglês até ao LF-100226 (hoje estão em pt-PT). Sem o cabeçalho,
     * uma mensagem não decidida chegava ao ecrã — o contrário do que esta
     * mudança quer.
     * Assim, uma mensagem só chega ao utilizador quando quem a escreveu o
     * decidiu.
     */
    public const RGPD_WITHDRAWN_REFUSAL = Proposal::RGPD_CLOSED_REFUSAL_WITHDRAWN;

    private const REFUSAL_REASON_HEADER = ['X-Refusal-Reason' => '1'];

    private function assertNotRgpdWithdrawn(Proposal $proposal): void
    {
        if ($proposal->stage === 'Recusado RGPD') {
            abort(403, Proposal::rgpdClosedRefusalFor((int) $proposal->id), self::REFUSAL_REASON_HEADER);
        }
    }

    /**
     * A mesma guarda, mas DENTRO da escrita e debaixo do bloqueio da linha do
     * processo (revisão de 11/09).
     *
     * O assertNotRgpdWithdrawn() lê o processo no início do pedido. O withdraw()
     * é uma transação: expurga as FINEs, os relatórios, os rascunhos… e só no fim
     * põe a etapa em «Recusado RGPD». Um pedido que leu o processo antes desse
     * commit passava a guarda e escrevia DEPOIS — uma FineExtraction nascida já
     * depois da varredura não tem purged_at, e o nome, o NIF e as taxas ficavam
     * gravados num processo erradicado, sem expurgo nenhum à frente.
     *
     * O withdraw() bloqueia a linha do processo logo à entrada; aqui bloqueia-se
     * a mesma linha antes de escrever e relê-se a etapa. Leitura e escrita ficam
     * ordenadas pelo mesmo bloqueio, e não pela sorte do relógio: ou a escrita
     * acaba antes e o expurgo apanha a linha, ou a retirada acaba antes e a
     * escrita é recusada.
     */
    /**
     * LF-1164 — quem escolhe o canal das notificações automáticas: a gestão de
     * crédito (Gestora de Crédito, Diretora de Crédito, CEO), e só num processo
     * que já pode editar (o âmbito de sempre, canEditProposal).
     */
    private function canChooseNotificationChannel(Proposal $proposal): bool
    {
        return $this->holdsNotificationChannelRole()
            && $this->canEditProposal($proposal, 'account_holder');
    }

    /** O cargo que canChooseNotificationChannel exige, sem o âmbito do processo. */
    private function holdsNotificationChannelRole(): bool
    {
        $user = Auth::user();

        return $user
            && $user->hasAnyRole(['CreditTeamManager', 'CreditManager', 'CEO', 'SuperAdmin']);
    }

    /**
     * LF-1164 — PUT /processos/{proposalId}/canal-notificacoes: a GC escolhe
     * «Email» ou «Email + WhatsApp» para as notificações automáticas ao cliente.
     * «Email + WhatsApp» só com o canal ligado e o consentimento de um titular
     * registado (ProcessNotificationChannels::whatsappBlockedReason); mesmo
     * escolhido, cada envio continua a passar pelas guardas do WhatsAppService.
     * Fica uma nota no processo com quem mudou e para quê.
     */
    public function updateNotificationChannel(Request $request, $proposalId)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        // = canChooseNotificationChannel(), escrito por extenso para que a
        // guarda declarada na rota (authz:canEditProposal) seja chamada aqui
        // (WriteRouteAuthorizationTest).
        if (! $this->holdsNotificationChannelRole()
            || ! $this->canEditProposal($proposal, 'account_holder')) {
            abort(403, 'Não tens permissão para mudar o canal das notificações deste processo.');
        }

        $validated = $request->validate([
            'channel' => ['required', 'string', \Illuminate\Validation\Rule::in(\App\Support\ProcessNotificationChannels::CHOICES)],
        ]);
        $channel = $validated['channel'];

        if ($channel === \App\Support\ProcessNotificationChannels::EMAIL_WHATSAPP) {
            $blocked = \App\Support\ProcessNotificationChannels::whatsappBlockedReason($proposal);
            if ($blocked !== null) {
                return back()->withErrors(['channel' => $blocked === 'whatsapp_off'
                    ? 'O WhatsApp está desligado na plataforma (Definições de Email).'
                    : 'Nenhum titular autorizou o WhatsApp: as notificações só podem ir por email.']);
            }
        }

        if (\App\Support\ProcessNotificationChannels::choice($proposal) === $channel
            && $proposal->client_notification_channel !== null) {
            return back()->with('success', 'O canal das notificações já era este.');
        }

        $label = \App\Support\ProcessNotificationChannels::LABELS[$channel];
        $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $channel, $label) {
            $proposal->forceFill([
                'client_notification_channel' => $channel,
                'client_notification_channel_set_by' => Auth::id(),
                'client_notification_channel_set_at' => now(),
            ])->save();

            \App\Models\ProcessNote::create([
                'proposal_id' => $proposal->id,
                'user_id' => Auth::id(),
                'note' => 'Canal das notificações automáticas ao cliente: ' . $label . ' (escolhido por ' . Auth::user()->name . ').',
                'assigned_to' => null,
                'delivery_channels' => null,
                'recipient_holder_id' => null,
            ]);
        });

        return back()->with('success', 'Canal das notificações automáticas: ' . $label . '.');
    }

    private function writeUnlessRgpdWithdrawn(Proposal $proposal, callable $write): mixed
    {
        return DB::transaction(function () use ($proposal, $write) {
            if (Proposal::whereKey($proposal->id)->lockForUpdate()->value('stage') === 'Recusado RGPD') {
                abort(403, Proposal::rgpdClosedRefusalFor((int) $proposal->id), self::REFUSAL_REASON_HEADER);
            }

            return $write();
        });
    }

    /**
     * Per-process scope guard for the bank-manager / FINE endpoints. The role
     * gate (checkBankManagerAccess) allows CreditManager, CEO and the Gestor(a)
     * de Crédito (CreditTeamManager). CreditManager/CEO manage every process,
     * but a CreditTeamManager may only act on processes within HER scope — the
     * same per-process assignment check used for her other edits
     * (proposalAssignedToGc). Blocks a GC on another team's process.
     */
    /**
     * Os contactos dos bancos como ESTE processo os resolve: o override do
     * processo (proposal_bank_managers) por cima do cadastro partilhado, pela
     * mesma BankManagerPrecedence do mapa. É o que a grelha de envio, o cartão
     * «Comunicação com os Bancos» e o pré-preenchimento do mapa leem (LF-100449).
     * Cada linha leva `overrides`, para o ecrã dizer o que é deste processo.
     */
    private function bankContactsResolvedFor(Proposal $proposal)
    {
        $layers = \App\Support\BankContactLayers::forProposal($proposal);

        return $this->bankContactsFor($proposal)->map(function ($bc) use ($layers) {
            $resolved = $layers->resolve($bc);
            foreach ([...\App\Support\BankManagerPrecedence::FIELDS, 'horario'] as $field) {
                $bc->setAttribute($field, $resolved[$field]);
            }
            $bc->setAttribute('overrides', $resolved['overrides']);
            $bc->setAttribute('contact_source', $resolved['source']);

            return $bc;
        })->values();
    }

    /**
     * LF-1100: each scheduled recipient carries its bank's registry id next to
     * the name, so a rename before the scheduled hour still finds the bank.
     *
     * @param  array<int, array<string, mixed>>  $recipients
     * @return array<int, array<string, mixed>>
     */
    private function withBankContactIds(Proposal $proposal, array $recipients): array
    {
        $identity = \App\Support\BankIdentity::forProposal($proposal->id);

        return array_map(function ($r) use ($identity) {
            $r['bank_contact_id'] = $identity->idFor($r['bank_name'] ?? null);

            return $r;
        }, $recipients);
    }

    /**
     * Guarda o que a GC pôs na grelha de envio na camada DESTE processo
     * (proposal_bank_managers). Nunca escreve em bank_contacts (LF-100449) nem
     * no padrão da gestora (LF-1102): uma correção feita num processo fica nesse
     * processo. Só grava quando algum campo difere do que o processo já resolve,
     * para um envio sem alterações não congelar no processo valores que as
     * camadas de baixo ainda podem corrigir. Grava o contacto INTEIRO (o que foi
     * enviado, e o que já se resolvia nos campos que vieram vazios): a camada do
     * processo ganha sempre por inteiro.
     *
     * @param  array<int, array<string, mixed>>  $recipients
     */
    private function rememberRecipientsForProcess(Proposal $proposal, array $recipients): void
    {
        $layers = \App\Support\BankContactLayers::forProposal($proposal);

        foreach ($recipients as $r) {
            $bankName = $r['bank_name'] ?? null;
            if (!is_string($bankName) || $bankName === '') {
                continue;
            }

            $bank = \App\Models\BankContact::where('bank_name', $bankName)->first();
            $own = $layers->processRow($bankName);
            $base = $layers->base($bank);
            $current = \App\Support\BankManagerPrecedence::hasContact($own)
                ? \App\Support\BankManagerPrecedence::contactOf($own)
                : $base;

            $next = $current;
            foreach (\App\Support\BankManagerPrecedence::FIELDS as $field) {
                $sent = $r[$field] ?? null;
                if (is_string($sent) && $sent !== '') {
                    $next[$field] = $sent;
                }
            }

            if ($next === $current) {
                continue;
            }

            $this->writeProcessContact($proposal, $bankName, $next, $base);
        }
    }

    /**
     * Grava o contacto inteiro de um banco na camada do processo. Igual à camada
     * de baixo = sem contacto próprio (campos a null): o processo volta a seguir
     * o padrão da gestora / a empresa. A linha fica (como até aqui ao limpar),
     * porque também diz que este processo lidou com o banco (processBankRecipients).
     *
     * @param  array<string, string>  $contact
     * @param  array<string, string>  $base
     */
    private function writeProcessContact(Proposal $proposal, string $bankName, array $contact, array $base): void
    {
        $values = $contact === $base
            ? array_fill_keys(\App\Support\BankManagerPrecedence::FIELDS, null)
            : array_map(fn ($v) => $v === '' ? null : $v, $contact);

        $existing = \App\Models\ProposalBankManager::where('proposal_id', $proposal->id)
            ->where('bank_name', $bankName)->first();
        if ($existing === null && $contact === $base) {
            return;
        }

        \App\Models\ProposalBankManager::updateOrCreate(
            ['proposal_id' => $proposal->id, 'bank_name' => $bankName],
            $values
        );
    }

    /**
     * The bank registry as this process may see it (LF-267).
     *
     * Every product but the exclusive ones gets the whole registry, unchanged.
     * A product sold through a single lender gets only that lender — matched
     * canonically, because the registry spells it "NOVOBANCO" while the rule is
     * written "Novo Banco".
     */
    private function bankContactsFor(Proposal $proposal, array $columns = ['id', 'bank_name', 'email', 'gestor_nome', 'gestor_contacto', 'horario', 'canal_preferencial', 'logo', 'lf_internal_number'])
    {
        $contacts = \App\Models\BankContact::orderBy('bank_name')->get($columns);

        $proposal->loadProposalDetails();
        $financingType = $proposal->proposalDetails?->financing_type;

        if (BankEligibility::exclusiveBankFor($financingType) === null) {
            return $contacts;
        }

        return $contacts
            ->filter(fn ($c) => BankEligibility::allows($financingType, $c->bank_name))
            ->values();
    }

    /**
     * Refuse a send whose recipients the product does not allow (LF-267).
     *
     * Some financing types are sold through a single lender — see
     * App\Support\BankEligibility. This has to be enforced HERE and not only by
     * filtering the list the modal renders: the endpoint trusts the posted
     * recipients, and dispatchBankDocuments() then updateOrCreates a
     * bank_contacts row for whatever bank_name it receives. A screen-only
     * restriction would be bypassed by any direct POST, and would quietly
     * register a phantom bank on the way.
     *
     * @param  array<int, array{bank_name?: string}>  $recipients
     */
    private function assertRecipientsAllowedForFinancingType(Proposal $proposal, array $recipients): void
    {
        $proposal->loadProposalDetails();
        $financingType = $proposal->proposalDetails?->financing_type;

        if (BankEligibility::exclusiveBankFor($financingType) === null) {
            return;
        }

        foreach ($recipients as $recipient) {
            if (!BankEligibility::allows($financingType, $recipient['bank_name'] ?? null)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'recipients' => BankEligibility::refusalMessage($financingType),
                ]);
            }
        }
    }

    private function assertBankManagerProcessScope(Proposal $proposal): void
    {
        $user = Auth::user();

        // hasRole(), not getRoleNames()->first(). This is a RESTRICTION, so it
        // must fire whenever the user holds the role — and `first()` returns
        // whichever of the user's roles has the lowest role id, i.e. it depends
        // on the order the roles were SEEDED, not on anything about this user.
        // Basing a security decision on that is fragile even where it happens
        // to be correct today.
        //
        // The exemption is what keeps it correct: CreditManager and CEO manage
        // every process, so someone who holds one of those AND the GC role stays
        // global. Without it, a CEO who also carries CreditTeamManager would be
        // locked out of every process that is not personally hers.
        if ($user?->hasRole('CreditTeamManager')
            && !$user->hasAnyRole(['CreditManager', 'CEO'])
            && !$this->proposalAssignedToGc($proposal, $user)) {
            abort(403, 'Sem permissão para gerir os bancos mutuantes deste processo.');
        }
    }

    /**
     * Disk holding submitted FINE PDFs (BankFine::path). Private on purpose —
     * see uploadFine. Every read goes through an authorization check first:
     * viewFine below (internal users) or BankChoiceController::viewFine (the
     * client, scoped to their bank-choice token).
     */
    public const FINE_DISK = 'private';

    /**
     * The one directory every FINE of a process lives in — the submitted ones
     * (`bank_fines.path`) and the ones a GC only analysed
     * (`fine_extractions.stored_path`), because analysing stores the PDF where
     * submitting would promote it to, with no second copy.
     */
    public static function finesDirectory(Proposal|int $proposal): string
    {
        return 'fines/' . ($proposal instanceof Proposal ? $proposal->id : $proposal);
    }

    /**
     * Where `fines:move-to-private` parks the public FINE files that had no
     * `bank_fines` row: `fines-quarantine/{proposal_id}/…` on the private disk.
     */
    public const FINES_QUARANTINE_DIRECTORY = 'fines-quarantine';

    /**
     * Every FINE PDF this process ever stored. Used by the RGPD purge, which
     * walks the `documents` table and would otherwise leave these behind — a
     * FINE carries the client's name, NIF, loan amount, term and rates
     * (LF-100183).
     *
     * The whole directory goes, on BOTH disks: the private one where FINEs
     * live since LF-100074, and the public one, where installations that have
     * not run `fines:move-to-private` may still hold a copy — the same pair
     * `deleteFine` deletes from. Deleting the directory (rather than walking
     * the rows) also catches an analysed FINE whose extraction row was already
     * gone, and a file whose row was hard-deleted.
     *
     * Two other places hold this process's FINE bytes outside that directory,
     * and both are reached too: the private quarantine folder
     * `fines:move-to-private` fills with orphaned public copies, and any file a
     * row still points at elsewhere — between 11/08 and 23/08 "Analisar FINE"
     * stored under a flat `fine/` folder, and `submitAnalysedFine` promotes that
     * same path into `bank_fines.path`. Callers must run this BEFORE clearing
     * the rows: for those files the row is the only pointer. A caller that must
     * clear the rows first (a delete inside a transaction, files after commit)
     * collects them with fineFilePathsOutsideDirectory() beforehand and passes
     * them in as $outsidePaths.
     */
    public static function purgeFines(Proposal|int $proposal, ?array $outsidePaths = null): void
    {
        $proposalId = $proposal instanceof Proposal ? $proposal->id : $proposal;
        $directory  = self::finesDirectory($proposal);

        $targets = [
            [self::FINE_DISK, $directory],
            ['public', $directory],
            [self::FINE_DISK, self::FINES_QUARANTINE_DIRECTORY . '/' . $proposalId],
        ];

        foreach ($targets as [$disk, $directory]) {
            try {
                // Os discos locais estão configurados com `throw => false`
                // (config/filesystems.php), por isso um deleteDirectory que
                // falha NÃO lança: devolve `false`. Sem olhar para o valor de
                // retorno, um expurgo falhado era MUDO — a linha da FINE ficava
                // carimbada com purged_at, a FINE saía do detalhe e do Mapa, e o
                // PDF com o nome, o NIF e as taxas do cliente continuava no
                // disco sem uma única linha de log. Numa erradicação RGPD,
                // falhar em silêncio é pior do que falhar.
                $deleted = Storage::disk($disk)->deleteDirectory($directory);

                if ($deleted && Storage::disk($disk)->directoryMissing($directory)) {
                    continue;
                }

                Log::error('Expurgo RGPD: as FINEs do processo NÃO saíram do disco', [
                    'proposal_id' => $proposalId,
                    'disk'        => $disk,
                    'directory'   => $directory,
                ]);
            } catch (\Throwable $e) {
                // Continua alcançável: um symlink dentro da pasta faz o
                // Flysystem lançar SymbolicLinkEncountered, que não é o
                // UnableToDeleteDirectory que o `throw => false` engole.
                Log::error('Falha ao expurgar as FINEs do processo', [
                    'proposal_id' => $proposalId,
                    'disk'        => $disk,
                    'directory'   => $directory,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        self::purgeFileFinesOutsideDirectory($proposalId, $outsidePaths ?? self::fineFilePathsOutsideDirectory($proposal));
    }

    /**
     * The FINE files this process's rows point at outside its own directory
     * (the legacy flat `fine/{hash}.pdf`). Read from the rows, so it must run
     * while they still exist.
     *
     * @return list<string>
     */
    public static function fineFilePathsOutsideDirectory(Proposal|int $proposal): array
    {
        $proposalId = $proposal instanceof Proposal ? $proposal->id : $proposal;
        $directory  = self::finesDirectory($proposal);

        return \App\Models\BankFine::where('proposal_id', $proposalId)->whereNotNull('path')->pluck('path')
            ->merge(FineExtraction::where('proposal_id', $proposalId)->whereNotNull('stored_path')->pluck('stored_path'))
            // Inside the directory they are already gone, and a path that
            // climbs out of the disk root is never followed.
            ->reject(fn (string $path) => str_starts_with($path, $directory . '/') || str_contains($path, '..'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Deletes, one by one and on both disks, the given FINE files (see
     * fineFilePathsOutsideDirectory). Same failure handling as the directory
     * delete: a file that stays on disk is logged as an error, never swallowed.
     */
    private static function purgeFileFinesOutsideDirectory(int $proposalId, array $paths): void
    {
        foreach ($paths as $path) {
            foreach ([self::FINE_DISK, 'public'] as $disk) {
                try {
                    if (Storage::disk($disk)->missing($path)) {
                        continue;
                    }

                    if (Storage::disk($disk)->delete($path) && Storage::disk($disk)->missing($path)) {
                        continue;
                    }

                    Log::error('Expurgo RGPD: uma FINE do processo NÃO saiu do disco', [
                        'proposal_id' => $proposalId,
                        'disk'        => $disk,
                        'path'        => $path,
                    ]);
                } catch (\Throwable $e) {
                    Log::error('Falha ao expurgar uma FINE do processo', [
                        'proposal_id' => $proposalId,
                        'disk'        => $disk,
                        'path'        => $path,
                        'error'       => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * Upload a FINE PDF submitted to a specific bank for this process.
     */
    public function uploadFine(Request $request, $id)
    {
        $this->checkBankManagerAccess();

        $data = $request->validate([
            'bank_contact_id' => ['nullable', 'integer', 'exists:bank_contacts,id'],
            // Coluna do Mapa de Simulações ("CGD", "BPI"…) quando a FINE é
            // submetida a partir do mapa e não da lista de bancos.
            'bank_name' => ['nullable', 'string', 'max:255'],
            // Um dos cinco cenários de taxa (LF-343). Cada PDF de FINE traz um
            // só cenário (LF-100181); NULL = cenário não identificado.
            'scenario_type' => ['nullable', 'string', \Illuminate\Validation\Rule::in(\App\Support\SimulationScenarioType::keys())],
            // LF-1524 — FINE_MAX_UPLOAD_MB (era 20 MB fixo), o mesmo da análise.
            'file' => ['required', 'file', 'mimes:pdf', 'max:' . self::fineMaxUploadKb()],
            // LF-100380 — the same choice as the analysed submission when this
            // bank already has a FINE in this scenario.
            'fine_action'     => ['nullable', 'string', \Illuminate\Validation\Rule::in(['replace', 'new_offer', 'main'])],
            'replace_fine_id' => ['nullable', 'integer', 'required_if:fine_action,replace'],
            'offer_label'     => ['nullable', 'string', 'max:' . \App\Models\BankFine::OFFER_LABEL_MAX, 'required_if:fine_action,new_offer'],
        ], [
            'file.mimes' => 'A FINE tem de ser um ficheiro PDF.',
            'file.max' => self::fineTooLargeMessage(),
            'scenario_type.in' => 'Cenário inválido.',
            'fine_action.in' => 'Escolha substituir a FINE existente ou criar um novo cenário de comparação.',
            'replace_fine_id.required_if' => 'Escolha a FINE a substituir.',
            'offer_label.required_if' => 'Dê um nome ao novo cenário de comparação.',
            'offer_label.max' => 'O nome do novo cenário de comparação pode ter até ' . \App\Models\BankFine::OFFER_LABEL_MAX . ' caracteres.',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);
        $this->assertNotRgpdWithdrawn($proposal);
        $bank = !empty($data['bank_contact_id']) ? \App\Models\BankContact::find($data['bank_contact_id']) : null;

        // Sem contacto escolhido mas com um nome de banco, procura o cadastro
        // correspondente: uma FINE sem banco nunca chega à página do cliente
        // (LF-1092 — foi o que a Margarida teve de associar à mão).
        if (! $bank && ! empty($data['bank_name'])) {
            $bank = \App\Models\BankContact::all(['id', 'bank_name'])
                ->first(fn ($bc) => \App\Support\BankNameMatcher::matches($bc->bank_name, $data['bank_name']));
        }

        $file = $request->file('file');
        // PRIVATE disk (LF-100074): a FINE carries the client's name, loan amount
        // and rates. On the public disk it was reachable by anyone who knew (or
        // guessed) /storage/fines/{proposal_id}/{hash}.pdf — no auth at all.
        // Reads go through the authenticated stream routes instead.
        $bankName = $bank?->bank_name ?: ($data['bank_name'] ?? null);
        $scenarioType = $data['scenario_type'] ?? null;
        $labelBank = trim((string) ($data['bank_name'] ?? '')) !== '' && \App\Support\BankNameMatcher::matches($data['bank_name'], (string) $bankName)
            ? $data['bank_name'] : (string) $bankName;

        $result = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($file, $proposal, $bank, $bankName, $scenarioType, $labelBank, $data) {
            // LF-100380: the manual path used to add a second main FINE to a taken
            // slot, and «most recent wins» hid the first one from the map and the
            // client. Same choice and same rules as the analysed submission; a
            // FINE without a bank has no slot to share.
            $offerLabel = null;
            $replacedIds = [];
            if ($bankName !== null && $bankName !== '') {
                $choice = self::fineSlotChoice(
                    $this->lockedFineSlot($proposal, $bank, $bankName, $scenarioType),
                    $data['fine_action'] ?? null,
                    $data['replace_fine_id'] ?? null,
                    $data['offer_label'] ?? null,
                    $labelBank,
                );
                if (isset($choice['refusal'])) {
                    return $choice['refusal'];
                }
                $offerLabel = $choice['offer_label'];
                $replacedIds = $this->discardReplacedFines($choice['replace']);
            }

            $path = $file->store(self::finesDirectory($proposal), self::FINE_DISK);

            $bankFine = \App\Models\BankFine::create([
                'proposal_id' => $proposal->id,
                'bank_contact_id' => $bank?->id,
                'bank_name' => $bankName,
                // Guardar o cenário é o que torna as FINEs do mesmo banco
                // distinguíveis no mapa e na página do cliente (LF-100181).
                'scenario_type' => $scenarioType,
                'offer_label' => $offerLabel,
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'uploaded_by' => Auth::id(),
            ]);

            // LF-100233 — the map columns that pointed at a replaced FINE now
            // point at this one, as in the analysed submission.
            if ($replacedIds) {
                \App\Models\FundingSimulationMap::where('proposal_id', $proposal->id)
                    ->whereIn('source_bank_fine_id', $replacedIds)
                    ->update(['source_bank_fine_id' => $bankFine->id]);
            }

            return null;
        });

        // A refusal decided under the lock: nothing was written.
        if (is_array($result)) {
            return redirect()->back()->withErrors(['fine_action' => $result['message']]);
        }

        return redirect()->back()->with('success', 'FINE submetida.');
    }

    /**
     * Associar (ou corrigir) o banco — e o cenário — de uma FINE já submetida.
     * LF-1092 (banco) + LF-100181 (cenário). Uma FINE sem banco não aparece na
     * página de escolha do cliente, e uma com o cenário errado aparece na coluna
     * errada; em vez de obrigar a remover e voltar a carregar, a GC corrige aqui.
     */
    public function assignFineBank(Request $request, $id, $fineId)
    {
        $this->checkBankManagerAccess();

        $data = $request->validate([
            'bank_contact_id' => ['nullable', 'integer', 'exists:bank_contacts,id'],
            'scenario_type' => ['nullable', 'string', \Illuminate\Validation\Rule::in(\App\Support\SimulationScenarioType::keys())],
        ], [
            'scenario_type.in' => 'Cenário inválido.',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        // O portão de papéis sozinho deixava uma Gestora de Crédito corrigir o
        // banco (ou o cenário) de uma FINE de QUALQUER processo: a FINE é
        // procurada dentro do processo do URL, o que trava um id de FINE de
        // outro processo mas não um id de PROCESSO de outra equipa. Mesma guarda
        // dos endpoints irmãos, e antes da do estado terminal, para quem está
        // fora do âmbito não ficar a saber que houve aqui uma retirada.
        $this->assertBankManagerProcessScope($proposal);
        $this->assertNotRgpdWithdrawn($proposal);

        // Scoped to the process in the URL: a fine id from another process is a
        // 404, not a silent cross-process edit.
        $fine = \App\Models\BankFine::where('id', $fineId)
            ->where('proposal_id', $proposal->id)
            ->firstOrFail();
        $bank = !empty($data['bank_contact_id']) ? \App\Models\BankContact::find($data['bank_contact_id']) : null;

        // MED-5 (#190 review): só se escreve quando um contacto resolveu. Uma
        // FINE pode ter sido submetida com um bank_name em texto livre (uma
        // coluna do mapa sem BankContact); apagá-lo por causa de um PATCH sem
        // bank_contact_id devolvia a FINE ao balde "não aparece ao cliente".
        // Limpar a associação é uma intenção diferente e precisa de rota própria.
        // Mesma regra do banco (MED-5 do #190), aplicada ao cenário: só se
        // escreve quando o campo VEM no pedido. Um PATCH que só corrige o banco
        // não pode apagar o cenário, e vice-versa — são intenções diferentes.
        // Aqui, ao contrário do banco, um `scenario_type` presente e vazio É uma
        // intenção legítima ("não identificado"), por isso basta `has()`.
        $scenarioChanged = false;
        if ($request->has('scenario_type')) {
            $fine->scenario_type = $data['scenario_type'] ?? null;
            // LF-1467: um cenário extra é de UM tipo; mudar o tipo da FINE tira-a
            // dele (volta ao cenário de sempre do novo tipo).
            if ($fine->isDirty('scenario_type')) {
                $fine->scenario_key = null;
            }
            $scenarioChanged = true;
        }

        if ($bank) {
            // LF-100380: o nome de uma oferta a mais («CGD – Aquisição + obras»)
            // é do banco antigo. Passar a FINE para outro banco com ele fazia a
            // coluna da CGD mostrar a FINE do BPI; sai, e a FINE fica a oferta
            // principal do banco novo.
            if ($fine->offer_label !== null && ! \App\Support\BankNameMatcher::matches($fine->bank_name, $bank->bank_name)) {
                $fine->offer_label = null;
            }
            $fine->bank_contact_id = $bank->id;
            $fine->bank_name = $bank->bank_name;
        }

        if ($bank || $scenarioChanged) {
            // A guarda acima é pré-bloqueio como as outras: relê a etapa debaixo
            // do bloqueio da linha do processo antes de gravar.
            // LF-100380: in its new slot, an offer's name may not repeat another
            // live FINE of the same bank there (two identical map columns, one of
            // them hidden from the client). Same slot rule as the submission —
            // free-text bank names included — and read under the same lock, so
            // two concurrent moves cannot both pass.
            $clash = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $fine) {
                if ($fine->offer_label !== null) {
                    $slot = $this->lockedFineSlot(
                        $proposal,
                        $fine->bank_contact_id ? \App\Models\BankContact::find($fine->bank_contact_id) : null,
                        $fine->bank_name,
                        $fine->scenario_type,
                        $fine->id,
                        $fine->scenario_key,
                    );
                    $label = \App\Support\BankNameMatcher::normalize($fine->offer_label);
                    if ($slot->contains(fn ($f) => \App\Support\BankNameMatcher::normalize($f->offer_label ?? $f->bank_name) === $label)) {
                        return true;
                    }
                }
                $fine->save();

                return false;
            });
            if ($clash) {
                return redirect()->back()->withErrors(['scenario_type' => 'Já existe uma FINE «' . $fine->offer_label . '» neste cenário. Remova uma delas ou escolha outro cenário.']);
            }
        }

        $scenarioLabel = \App\Support\SimulationScenarioType::label($fine->scenario_type) ?? 'sem cenário';

        if ($bank) {
            return redirect()->back()->with('success', "FINE associada ao banco {$bank->bank_name} ({$scenarioLabel}).");
        }

        if ($scenarioChanged) {
            return redirect()->back()->with('success', "Cenário da FINE atualizado: {$scenarioLabel}.");
        }

        return redirect()->back()->with(
            'success',
            $fine->bank_name
                ? "FINE mantida no banco {$fine->bank_name}."
                : 'FINE sem banco associado.'
        );
    }

    /**
     * Remove a submitted FINE (file + row).
     */
    public function deleteFine($fineId)
    {
        $this->checkBankManagerAccess();

        // Uma FINE expurgada é o rasto de que o banco apresentou uma oferta e
        // de que ela foi apagada por RGPD (LF-100200): apagar a linha desfazia-o.
        $fine = \App\Models\BankFine::whereNull('purged_at')->findOrFail($fineId);
        // firstOrFail (not find + if), so the scope guard fails CLOSED: an orphan
        // FINE whose process was hard-deleted (bank_fines.proposal_id has no FK)
        // 404s instead of skipping the check and letting an out-of-scope GC delete it.
        $fineProposal = Proposal::where('business_sector_id', 2)
            ->where('id', $fine->proposal_id)
            ->firstOrFail();
        $this->assertBankManagerProcessScope($fineProposal);
        // Delete from the private disk, and from the public one too: rows created
        // before LF-100074 may still point at a public-disk copy on installations
        // where fines:move-to-private has not run yet.
        foreach ([self::FINE_DISK, 'public'] as $disk) {
            if ($fine->path && \Illuminate\Support\Facades\Storage::disk($disk)->exists($fine->path)) {
                \Illuminate\Support\Facades\Storage::disk($disk)->delete($fine->path);
            }
        }
        // A FINE submitted via "Analisar e submeter" shares its file with the
        // FineExtraction that produced it; null that pointer so it doesn't dangle at
        // a path we just deleted (#187 review LOW).
        if ($fine->path) {
            FineExtraction::where('stored_path', $fine->path)->update(['stored_path' => null]);
        }
        $fine->delete();

        return redirect()->back()->with('success', 'FINE removida.');
    }

    /**
     * Stream a submitted FINE PDF to an internal user (LF-100074).
     *
     * Replaces the public /storage/fines/... URL: the bank managers of the
     * process (CreditManager/CEO globally, the Gestora de Crédito only on a
     * process of hers) are the only ones who get the bytes.
     */
    public function viewFine($id, $fineId)
    {
        $this->checkBankManagerAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        // A CreditTeamManager is scoped to her own processes — the SAME helper
        // every other bank-manager endpoint uses (hasRole + CreditManager/CEO
        // exemption). Not getRoleNames()->first(): a CEO who also holds the GC
        // role would otherwise be locked out of every FINE not personally hers.
        $this->assertBankManagerProcessScope($proposal);

        $fine = \App\Models\BankFine::where('id', $fineId)
            ->where('proposal_id', $proposal->id)
            // Uma FINE expurgada não se serve: a linha fica, os bytes não.
            ->whereNull('purged_at')
            ->firstOrFail();

        return $this->streamFine($fine);
    }

    /**
     * Shared FINE streaming response. Callers MUST authorize first.
     * Falls back to the public disk for rows predating fines:move-to-private.
     */
    public static function streamFine(\App\Models\BankFine $fine)
    {
        $disk = null;
        foreach ([self::FINE_DISK, 'public'] as $candidate) {
            if ($fine->path && Storage::disk($candidate)->exists($fine->path)) {
                $disk = $candidate;
                break;
            }
        }
        if (! $disk) {
            abort(404);
        }

        $contents = Storage::disk($disk)->get($fine->path);

        // HeaderUtils::makeDisposition escapes the name correctly and adds a
        // filename* for accented PT names (Simulação…pdf), which the hand-built
        // addslashes header mangled (#187 review LOW).
        // makeDisposition throws on '/' or '\\' in the name and on '%' (or any
        // non-ASCII) in the fallback — a FINE saved as "LTV 80%.pdf" used to 500
        // here, on the client's page too. Sanitize instead of trusting the name.
        $name = $fine->original_name ?: ('FINE-' . $fine->id . '.pdf');
        $name = str_replace(['/', '\\'], '_', $name);
        $fallback = str_replace('%', '_', preg_replace('/[^\x20-\x7e]/', '_', $name));
        $disposition = \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition(
            \Symfony\Component\HttpFoundation\HeaderUtils::DISPOSITION_INLINE,
            $name,
            $fallback
        );

        return response()->stream(function () use ($contents) {
            echo $contents;
        }, 200, [
            'Content-Type'           => 'application/pdf',
            'Content-Length'         => strlen($contents),
            'Content-Disposition'    => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-cache, no-store, must-revalidate',
        ]);
    }

    /**
     * LF-289 — o DE (TeamDirector) e o DDJ (JuniorDistrictDirector) mais próximos
     * na cadeia de supervisores do consultor responsável. Sobe de supervisor em
     * supervisor com conjunto de visitados e limite de profundidade (uma cadeia
     * com ciclo não pode prender o pedido). Cada chave só existe quando essa
     * pessoa existe na cadeia.
     *
     * @return array{team_director?: array, district_director?: array}
     */
    private function resolveStructureHeads(?User $base): array
    {
        $heads = [];
        $visited = [];
        $current = $base?->supervisor_id ? User::find($base->supervisor_id) : null;
        for ($depth = 0; $current && $depth < 25 && !in_array($current->id, $visited, true); $depth++) {
            $visited[] = $current->id;
            $role = $current->getRoleNames()->first();
            $key = match ($role) {
                'TeamDirector' => 'team_director',
                'JuniorDistrictDirector' => 'district_director',
                default => null,
            };
            if ($key && !isset($heads[$key])) {
                $heads[$key] = [
                    'id' => $current->id,
                    'name' => $current->name,
                    'email' => $current->email,
                    'phone' => $current->phone_number,
                ];
            }
            $current = $current->supervisor_id ? User::find($current->supervisor_id) : null;
        }

        return $heads;
    }

    /**
     * Superior hierárquico de um processo para o relatório ao cliente: parte do
     * consultor responsável (atribuído → criador) e sobe a cadeia, saltando a
     * Gestora de Crédito (CreditTeamManager), que tem o seu próprio papel. Igual
     * ao cartão "Superior Hierárquico" do detalhe, mas a partir do responsável
     * (não só do criador) para funcionar em processos reatribuídos, sem consultor
     * (vindos do site) ou quando o superior está acima de uma GC. NULL quando não
     * há superior na cadeia.
     */
    private function resolveReportSuperior(Proposal $proposal): ?User
    {
        $base = $proposal->responsibleConsultant(); // atribuído ?? criador
        $superior = $base?->supervisor;
        $visited = [];
        while ($superior
            && $superior->getRoleNames()->first() === 'CreditTeamManager'
            && !in_array($superior->id, $visited, true)) {
            $visited[] = $superior->id;
            $superior = $superior->supervisor_id ? User::find($superior->supervisor_id) : null;
        }

        return $superior;
    }

    /**
     * LF-1146 — disco da simulação de seguro carregada pela GC.
     *
     * PRIVADO pela mesma razão que as FINEs (LF-100074): a simulação da Real
     * Vida traz o nome do cliente, o capital e o prazo. Nunca há um URL
     * /storage/…; a única leitura é a rota autenticada viewClientReportInsurance.
     */
    public const CLIENT_REPORT_INSURANCE_DISK = 'private';

    private static function clientReportInsuranceDirectory(Proposal|int $proposal): string
    {
        return 'client-report-insurance/' . ($proposal instanceof Proposal ? $proposal->id : $proposal);
    }

    /**
     * Nome com que um PDF de simulação de seguro viaja no email.
     *
     * O nome vem do browser (o gerado pelo frontend no LF-1099, ou o do
     * ficheiro que a GC escolheu no LF-1146), por isso é saneado aqui: ASCII,
     * sem separadores de caminho, com um fallback quando não sobra nada legível.
     */
    private static function insuranceAttachmentName(?string $originalName): string
    {
        $base = pathinfo($originalName ?: '', PATHINFO_FILENAME);
        $base = trim(
            preg_replace('/[^A-Za-z0-9._-]+/', '_', \Illuminate\Support\Str::ascii($base)),
            '._-'
        );

        return preg_match('/[A-Za-z0-9]/', $base)
            ? $base . '.pdf'
            : 'Simulacao Seguro de Vida.pdf';
    }

    /**
     * LF-100380 — the name a FINE is attached under in the client report. Two
     * offers of the same bank often come as files with the same name, so an
     * offer is attached under its own name («FINE - CGD - Aquisicao + obras.pdf»).
     * ASCII, without path or reserved characters, like the other attachments.
     * A FINE without an offer name keeps its original file name, as before.
     */
    private static function fineAttachmentName(\App\Models\BankFine $fine): string
    {
        if ($fine->offer_label !== null && trim($fine->offer_label) !== '') {
            $label = \Illuminate\Support\Str::ascii($fine->offer_label);
            $label = trim(preg_replace('/\s+/', ' ', preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/', ' ', $label)));
            if (preg_match('/[A-Za-z0-9]/', $label)) {
                return 'FINE - ' . $label . '.pdf';
            }
        }

        return $fine->original_name ?: ('FINE-' . $fine->id . '.pdf');
    }

    /**
     * A simulação de seguro que a GC carregou para ESTE processo, ou null.
     * Devolve null (em vez de um ponteiro morto) quando a linha aponta para um
     * ficheiro que já não existe no disco.
     */
    private static function storedClientReportInsurance(?\App\Models\ProposalClientReport $report): ?\App\Models\ProposalClientReport
    {
        if (! $report || ! $report->insurance_pdf_path) {
            return null;
        }

        return Storage::disk(self::CLIENT_REPORT_INSURANCE_DISK)->exists($report->insurance_pdf_path)
            ? $report
            : null;
    }

    /**
     * LF-1146 — carregar a simulação de seguro emitida pela Real Vida.
     *
     * Fica guardada NO PROCESSO (disco privado) e não no formulário: a GC pode
     * fechar e reabrir a caixa do relatório, ou carregá-la hoje e enviar
     * amanhã, sem voltar a escolher o ficheiro. Uma por processo — carregar
     * outra substitui a anterior, apagando o ficheiro antigo do disco.
     *
     * Mesmo portão de papéis e de âmbito do envio do relatório: só quem já pode
     * enviar o relatório deste processo pode carregar o que vai nele.
     */
    public function uploadClientReportInsurance(Request $request, $id)
    {
        $this->checkBankManagerAccess();

        $request->validate([
            // `mimes` valida a extensão adivinhada a partir do CONTEÚDO e
            // `mimetypes` o tipo lido do conteúdo — as duas juntas recusam um
            // .exe renomeado para .pdf, que só a extensão deixaria passar.
            'file' => ['required', 'file', 'mimes:pdf', 'mimetypes:application/pdf', 'max:20480'],
        ], [
            'file.required'  => 'Escolhe o PDF da simulação de seguro.',
            'file.mimes'     => 'A simulação de seguro tem de ser um ficheiro PDF.',
            'file.mimetypes' => 'A simulação de seguro tem de ser um ficheiro PDF.',
            'file.max'       => 'A simulação de seguro não pode exceder 20MB.',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);
        $this->assertNotRgpdWithdrawn($proposal);

        $file = $request->file('file');
        $stored = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($file, $proposal) {
            $path = $file->store(self::clientReportInsuranceDirectory($proposal), self::CLIENT_REPORT_INSURANCE_DISK);
            if (! $path) {
                return null;
            }

            $report = \App\Models\ProposalClientReport::firstOrNew(['proposal_id' => $proposal->id]);
            $previous = $report->insurance_pdf_path;

            $report->fill([
                // basename(): o nome é escolhido pelo browser e é usado como nome do
                // anexo — nenhum caminho pode viajar dentro dele. Cortado a 200
                // caracteres para caber na coluna (o anexo recebe sempre .pdf em
                // insuranceAttachmentName, por isso o corte não perde a extensão útil).
                'insurance_pdf_name'        => \Illuminate\Support\Str::limit(
                    basename($file->getClientOriginalName() ?: 'simulacao-seguro.pdf'),
                    200,
                    ''
                ),
                'insurance_pdf_path'        => $path,
                'insurance_pdf_size'        => $file->getSize(),
                'insurance_pdf_uploaded_by' => Auth::id(),
                'insurance_pdf_uploaded_at' => now(),
            ]);
            if (! $report->exists) {
                $report->status = 'draft';
                $report->updated_by = Auth::id();
            }
            $report->save();

            return [$path, $previous, $report];
        });
        if ($stored === null) {
            return redirect()->back()->withErrors(['file' => 'Não foi possível guardar a simulação de seguro. Tenta novamente.']);
        }
        [$path, $previous, $report] = $stored;

        // Uma por processo: o ficheiro anterior deixa de ter dono, e é papelada
        // do cliente — não fica a acumular no disco.
        if ($previous && $previous !== $path) {
            self::deleteClientReportInsuranceFile($previous);
        }

        return redirect()->back()->with('success', 'Simulação de seguro carregada. Segue no relatório em vez da simulação gerada pelo sistema.');
    }

    /**
     * LF-1146 — remover a simulação carregada. O relatório volta a seguir com a
     * simulação gerada a partir do mapa (o comportamento do LF-1099).
     */
    public function deleteClientReportInsurance($id)
    {
        $this->checkBankManagerAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);

        $report = \App\Models\ProposalClientReport::where('proposal_id', $proposal->id)->first();
        if ($report && $report->insurance_pdf_path) {
            self::deleteClientReportInsuranceFile($report->insurance_pdf_path);
            $report->forceFill([
                'insurance_pdf_path'        => null,
                'insurance_pdf_name'        => null,
                'insurance_pdf_size'        => null,
                'insurance_pdf_uploaded_by' => null,
                'insurance_pdf_uploaded_at' => null,
            ])->save();
        }

        return redirect()->back()->with('success', 'Simulação de seguro removida. Volta a seguir a simulação gerada pelo sistema.');
    }

    /**
     * LF-1146 — ler a simulação carregada. Rota AUTENTICADA (o ficheiro está no
     * disco privado, tal como as FINEs desde LF-100074).
     */
    public function viewClientReportInsurance($id)
    {
        $this->checkBankManagerAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);

        $report = self::storedClientReportInsurance(
            \App\Models\ProposalClientReport::where('proposal_id', $proposal->id)->first()
        );
        if (! $report) {
            abort(404);
        }

        $contents = Storage::disk(self::CLIENT_REPORT_INSURANCE_DISK)->get($report->insurance_pdf_path);

        // Mesmo tratamento do nome que streamFine: makeDisposition rebenta com
        // '/' ou '%' no nome, e uma simulação chamada "LTV 80%.pdf" dava 500.
        $name = $report->insurance_pdf_name ?: 'Simulacao Seguro de Vida.pdf';
        $name = str_replace(['/', '\\'], '_', $name);
        $fallback = str_replace('%', '_', preg_replace('/[^\x20-\x7e]/', '_', $name));
        $disposition = \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition(
            \Symfony\Component\HttpFoundation\HeaderUtils::DISPOSITION_INLINE,
            $name,
            $fallback
        );

        return response()->stream(function () use ($contents) {
            echo $contents;
        }, 200, [
            'Content-Type'           => 'application/pdf',
            'Content-Length'         => strlen($contents),
            'Content-Disposition'    => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-cache, no-store, must-revalidate',
        ]);
    }

    private static function deleteClientReportInsuranceFile(string $path): void
    {
        try {
            Storage::disk(self::CLIENT_REPORT_INSURANCE_DISK)->delete($path);
        } catch (\Throwable $e) {
            Log::warning('Falha ao apagar a simulação de seguro do relatório ao cliente', [
                'path'  => $path,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Tudo o que este processo guardou como simulação de seguro do relatório.
     * Usado pelo expurgo RGPD, que percorre a tabela `documents` e deixaria
     * este ficheiro para trás — é papelada do cliente na mesma.
     */
    public static function purgeClientReportInsurance(Proposal|int $proposal): void
    {
        $proposalId = $proposal instanceof Proposal ? $proposal->id : $proposal;

        $directory = self::clientReportInsuranceDirectory($proposal);
        $disk      = Storage::disk(self::CLIENT_REPORT_INSURANCE_DISK);

        try {
            // `throw => false` (LF-100200): sem olhar para o retorno, um
            // apagamento falhado deixava o PDF no disco sem uma linha de log.
            $deleted = $disk->deleteDirectory($directory);

            if (! $deleted || ! $disk->directoryMissing($directory)) {
                Log::error('Expurgo RGPD: a simulação de seguro do relatório NÃO saiu do disco', [
                    'proposal_id' => $proposalId,
                    'directory'   => $directory,
                ]);
            }

            // O ponteiro vai com os bytes: o nome do ficheiro é escolhido pela
            // GC e costuma trazer o nome do cliente.
            \App\Models\ProposalClientReport::where('proposal_id', $proposalId)
                ->update([
                    'insurance_pdf_path'        => null,
                    'insurance_pdf_name'        => null,
                    'insurance_pdf_size'        => null,
                    'insurance_pdf_uploaded_by' => null,
                    'insurance_pdf_uploaded_at' => null,
                ]);
        } catch (\Throwable $e) {
            Log::error('Falha ao expurgar a simulação de seguro do relatório ao cliente', [
                'proposal_id' => $proposalId,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * Save (draft) or send the client report for this process. When action is
     * "send" the report is emailed to the process's first account holder.
     */
    public function saveClientReport(Request $request, $id)
    {
        $this->checkBankManagerAccess();

        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:20000'],
            'action' => ['required', 'in:draft,send'],
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        // Same per-process scope as the FINE endpoints. Without it the role gate
        // alone let a Gestora de Crédito write — and, with action=send, EMAIL —
        // the client report of any process in the system, including another
        // team's client.
        $this->assertBankManagerProcessScope($proposal);
        $this->assertNotRgpdWithdrawn($proposal);

        $report = \App\Models\ProposalClientReport::firstOrNew(['proposal_id' => $proposal->id]);
        $report->body = $data['body'] ?? '';
        $report->updated_by = Auth::id();

        if ($data['action'] === 'draft') {
            if (!$report->status) {
                $report->status = 'draft';
            }
            $this->writeUnlessRgpdWithdrawn($proposal, fn () => $report->save());
            return redirect()->back()->with('success', 'Rascunho guardado.');
        }

        // action === 'send'
        if (trim((string) $report->body) === '') {
            return redirect()->back()->withErrors(['body' => 'Escreve o relatório antes de enviar.']);
        }

        // LF-100464: nem com o processo fechado, nem sem o consentimento RGPD
        // de todos os titulares: o relatório leva o link de escolha de banco.
        if ($refusal = $proposal->outgoingSendRefusal()) {
            return redirect()->back()->withErrors(['body' => $refusal]);
        }

        // LF-100094: o relatório ao cliente TEM de passar pelo mesmo portão das
        // Definições de Email que todo o resto — nunca um envio invisível ao
        // painel. O tipo "client_report_sent" (Relatório enviado ao cliente)
        // governa o envio INTEIRO: se estiver desligado no Admin → Definições de
        // Email, não sai nada (nem ao cliente, nem as cópias internas) e o
        // processo NÃO avança de estado. Antes, só as cópias internas eram
        // filtradas por este interruptor e o cliente recebia sempre — contornando
        // o painel. Verificado ANTES de qualquer mutação (token, estado, "sent").
        if (!\App\Services\EmailNotificationService::isEnabled('client_report_sent')) {
            return redirect()->back()->withErrors([
                'body' => 'O envio do relatório ao cliente está desligado nas Definições de Email. Ativa "Relatório enviado ao cliente" em Admin → Definições de Email para poder enviar.',
            ]);
        }

        $request->validate([
            'map_pdf' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            // LF-1099 — o PDF da simulação do Seguro de Vida (gerado no browser,
            // como o do mapa) segue anexado quando o cenário ativo tem células
            // calculadas pelo nosso simulador; sem elas o frontend não o envia.
            'insurance_pdf' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'scenario_index' => ['nullable', 'integer', 'min:0'],
        ]);

        // O cenário que segue para o cliente tem de ter valores. Com os cinco
        // cenários de taxa (LF-343) basta um clique no seletor "+ Cenário de
        // taxa" para a aba ativa ser uma aba vazia, e o link de escolha do
        // banco abriria numa comparação sem números.
        $scenarioIndex = (int) $request->input('scenario_index', $proposal->bank_choice_scenario_index ?? 0);
        $scenarios = \App\Services\SimulationMapService::scenariosFor($proposal);
        // Mapa vazio: o relatório levava uma página de escolha sem números e o
        // processo avançava para «Simulação de Bancos Enviada» (LF-100464).
        if (empty($scenarios)) {
            return redirect()->back()->withErrors([
                'body' => 'O mapa de simulações está vazio: preenche pelo menos um cenário antes de enviar o relatório ao cliente.',
            ]);
        }
        if (! empty($scenarios)) {
            $chosen = collect($scenarios)->firstWhere('index', $scenarioIndex) ?? $scenarios[0];
            // scenarioIsPublishable — o MESMO portão que a página do cliente
            // aplica (SimulationMapService::clientScenarios). Se aqui deixasse
            // sair um cenário que lá não é publicável, o email apontava para
            // uma página a dizer que ainda não há simulações.
            //
            // Além de "tem algum valor", exige que pelo menos uma coluna de
            // banco seja COMPARÁVEL — prestação + seguro de vida + multirriscos
            // preenchidos. Um separador com só a prestação escrita chegava ao
            // cliente com todos os totais em destaque a 0,00€.
            if (! \App\Services\SimulationMapService::scenarioIsPublishable($chosen)) {
                return redirect()->back()->withErrors([
                    'body' => 'O cenário selecionado do mapa de simulações ainda não permite comparar bancos: é preciso '
                        . 'pelo menos uma coluna com prestação, seguro de vida e multirriscos preenchidos (escreve 0 numa '
                        . 'parcela que não se aplique). Completa-o — ou muda para outro cenário — antes de enviar o relatório ao cliente.',
                ]);
            }
        }

        // Public bank-choice link (LF-100065): the report email carries the
        // tokenized URL where the client compares the banks and confirms one.
        // Token generated once (a re-send reuses the same link, like the docs
        // request); the scenario the GC had active is what the page shows.
        if (empty($proposal->bank_choice_token)) {
            do {
                $token = \Illuminate\Support\Str::random(64);
            } while (Proposal::where('bank_choice_token', $token)->exists());
            $proposal->bank_choice_token = $token;
            // Só o token, e já: o link do email tem de abrir assim que chega.
            // Sozinho não mostra nada à GC — o «link enviado em» lê o sent_at.
            $proposal->save();
        }
        // LF-1157: a data de envio e o cenário só são gravados depois de o
        // email do CLIENTE sair (ver o ciclo de envio). Antes eram gravados
        // aqui, e um envio falhado deixava o processo a dizer «Aguarda a
        // escolha do banco (link enviado em …)» com o botão de copiar o link
        // — e, num reenvio falhado, mudava o cenário do link que o cliente já
        // tinha.
        // M2: o índice é uma POSIÇÃO num array e o mapa é apagado-e-recriado a
        // cada gravação automática, por isso apagar um separador renumera todos
        // os de baixo. Guarda-se também QUE cenário foi enviado, para a página
        // do cliente poder recusar-se a mostrar outro no mesmo índice.
        $scenarioFingerprint = isset($chosen)
            ? \App\Services\SimulationMapService::scenarioFingerprint($chosen)
            : null;
        $choiceUrl = route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]);

        $proposal->loadProposalDetails();
        $holders = $proposal->proposalDetails?->accountHolders;
        $firstHolder = $holders?->firstWhere('first_holder', true) ?? $holders?->first();

        if (!$firstHolder || !filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
            // LF-1133: fica no histórico como qualquer outra falha de entrega.
            if ($firstHolder) {
                \App\Models\ProposalEmailLog::recordClientFailure(
                    $proposal,
                    'client_report_sent',
                    $firstHolder->email,
                    $firstHolder->name,
                    \App\Models\ProposalEmailLog::invalidAddressReason($firstHolder->email)
                );
            }

            return redirect()->back()->withErrors(['body' => 'O cliente não tem um email válido para receber o relatório.']);
        }

        $processNumber = $proposal->number ?: ('GC ' . $proposal->id);

        // Anexos: PDF do mapa de simulações (gerado no browser, enviado no pedido)
        // + todas as FINES submetidas neste processo.
        $attachments = [];
        $tempMapPath = null;
        if ($request->hasFile('map_pdf')) {
            $tempMapPath = $request->file('map_pdf')->store('temp');
            $attachments[] = [
                'path' => Storage::disk('local')->path($tempMapPath),
                'name' => 'Mapa de Simulacoes.pdf',
                'mime' => 'application/pdf',
            ];
        }
        // PDF da simulação do Seguro de Vida. Duas proveniências, uma só vaga:
        //
        //  - LF-1146 — a simulação REAL emitida pela Real Vida, carregada pela
        //    GC e guardada no processo (disco privado). Quando existe, é ESTA
        //    que segue; o PDF gerado no browser é ignorado. É a razão de ser do
        //    cartão: enquanto as coberturas do nosso simulador (PR #274) não
        //    estiverem confirmadas, este upload é a via fiável para o cliente
        //    receber o valor certo.
        //  - LF-1099 — na falta dela, o PDF gerado a partir do mapa (mesmo
        //    pipeline @react-pdf do mapa), exatamente como até aqui. O nome vem
        //    do frontend (cliente + cenário + capital, como os que as GCs
        //    anexavam à mão — "…_TxMista3Anos_100000.pdf") e é saneado porque é
        //    um nome de ficheiro fornecido pelo browser.
        $tempInsurancePath = null;
        $withInsurancePdf = false;
        // 'uploaded' | 'generated' | 'none' — fica no histórico de emails e na
        // confirmação, para se saber sempre qual das duas foi.
        $insuranceSource = 'none';
        $insuranceName = null;
        $uploadedInsurance = self::storedClientReportInsurance($report);
        if ($uploadedInsurance) {
            $insuranceName = self::insuranceAttachmentName($uploadedInsurance->insurance_pdf_name);
            $attachments[] = [
                'path' => Storage::disk(self::CLIENT_REPORT_INSURANCE_DISK)->path($uploadedInsurance->insurance_pdf_path),
                'name' => $insuranceName,
                'mime' => 'application/pdf',
            ];
            $withInsurancePdf = true;
            $insuranceSource = 'uploaded';
        } elseif ($request->hasFile('insurance_pdf')) {
            $tempInsurancePath = $request->file('insurance_pdf')->store('temp');
            $insuranceName = self::insuranceAttachmentName($request->file('insurance_pdf')->getClientOriginalName());
            $attachments[] = [
                'path' => Storage::disk('local')->path($tempInsurancePath),
                'name' => $insuranceName,
                'mime' => 'application/pdf',
            ];
            $withInsurancePdf = true;
            $insuranceSource = 'generated';
        }
        foreach (\App\Models\BankFine::where('proposal_id', $proposal->id)->get() as $fine) {
            // Private disk since LF-100074; 'public' stays as a fallback for rows
            // whose file has not been moved yet.
            foreach ([self::FINE_DISK, 'public'] as $disk) {
                if ($fine->path && Storage::disk($disk)->exists($fine->path)) {
                    $attachments[] = [
                        'path' => Storage::disk($disk)->path($fine->path),
                        'name' => self::fineAttachmentName($fine),
                        'mime' => 'application/pdf',
                    ];
                    break;
                }
            }
        }

        // Destinatários: o cliente (1º titular) recebe o relatório do "seu"
        // processo; e, em emails INDIVIDUAIS (cada um o seu, não em Bcc), as
        // cópias internas configuradas na página de Configurações de Emails
        // (tipo "client_report_sent" — por defeito CEO e superior; o consultor
        // só com a opção ligada, LF-1526).
        // Todos recebem o mesmo relatório + anexos, mas com a saudação adaptada
        // (cliente vs interno). Um admin altera os destinatários pela página.
        $recipients = [
            strtolower($firstHolder->email) => [
                'email' => $firstHolder->email,
                'name' => $firstHolder->name,
                'audience' => 'client',
            ],
        ];
        $reportSetting = \App\Models\EmailNotificationType::where('key', 'client_report_sent')
            ->first()?->setting;
        if ($reportSetting && $reportSetting->is_enabled) {
            // O consultor responsável E o superior hierárquico são resolvidos de
            // forma ROBUSTA a partir do RESPONSÁVEL (atribuído → criador), para
            // funcionarem em processos vindos do site (sem criador) e reatribuídos,
            // e com o superior acima de uma Gestora de Crédito. Por isso desligamos
            // as versões genéricas do serviço (superior direto do criador;
            // user_related = criador) APENAS nesta chamada (em memória; não é
            // gravado na config) e ficamos só com funções + emails específicos.
            $wantSuperior = (bool) $reportSetting->include_supervisor;
            // LF-1526 (André 05/11): o relatório leva os dados da FINE e o
            // consultor só recebe cópia com a opção «Enviar cópia ao consultor
            // responsável» da página (include_assigned neste tipo), desligada
            // por omissão. O «Campo do Utilizador Relacionado» deixa de contar
            // aqui: a página já não o mostra para este tipo, e um valor antigo
            // lá gravado não pode voltar a juntar o consultor.
            $wantConsultant = (bool) $reportSetting->include_assigned;
            $origSupervisor = $reportSetting->include_supervisor;
            $origField = $reportSetting->user_related_field;
            $origAssigned = $reportSetting->include_assigned;
            $reportSetting->include_supervisor = false;
            $reportSetting->user_related_field = null;
            $reportSetting->include_assigned = false;
            $configRecipients = \App\Services\EmailNotificationService::getRecipients($reportSetting, $proposal);
            $reportSetting->include_supervisor = $origSupervisor;
            $reportSetting->user_related_field = $origField;
            $reportSetting->include_assigned = $origAssigned;

            foreach ($configRecipients as $rec) {
                $email = $rec instanceof User ? $rec->email : (is_string($rec) ? $rec : null);
                $name = $rec instanceof User ? $rec->name : $email;
                $key = $email ? strtolower($email) : null;
                // Não duplicar quem já está na lista (ex.: o próprio cliente).
                if ($key && filter_var($email, FILTER_VALIDATE_EMAIL) && !isset($recipients[$key])) {
                    $recipients[$key] = ['email' => $email, 'name' => $name, 'audience' => 'internal'];
                }
            }

            // Consultor responsável (só com a opção ligada, LF-1526): o
            // atribuído → senão o criador. Garante que em processos do site
            // (sem criador) o responsável atribuído também recebe.
            if ($wantConsultant) {
                $consultant = $proposal->responsibleConsultant();
                if ($consultant && filter_var($consultant->email, FILTER_VALIDATE_EMAIL)) {
                    $key = strtolower($consultant->email);
                    if (!isset($recipients[$key])) {
                        $recipients[$key] = ['email' => $consultant->email, 'name' => $consultant->name, 'audience' => 'internal'];
                    }
                }
            }

            // Responsável hierárquico (se ligado na config): superior do consultor
            // responsável (atribuído → criador), subindo a cadeia e saltando a
            // Gestora de Crédito.
            if ($wantSuperior) {
                $superior = $this->resolveReportSuperior($proposal);
                if ($superior && filter_var($superior->email, FILTER_VALIDATE_EMAIL)) {
                    $key = strtolower($superior->email);
                    if (!isset($recipients[$key])) {
                        $recipients[$key] = ['email' => $superior->email, 'name' => $superior->name, 'audience' => 'internal'];
                    }
                }
            }
        }
        $internalCopies = array_values(array_map(
            fn ($r) => $r['name'],
            array_filter($recipients, fn ($r) => $r['audience'] === 'internal')
        ));

        // LF-100134: a cópia do CLIENTE mostra os contactos da GC atribuída
        // no rodapé; as cópias internas mantêm os contactos da empresa.
        $clientFooterContact = $proposal->footerContact();
        // A cópia do CLIENTE sai em nome da GC atribuída (decisão de 30/09),
        // ou dos financiamentos quando não há GC; as internas, do default.
        $clientSender = $proposal->clientCreditSender();
        $reportSubject = "Relatório do seu processo de crédito {$processNumber}";
        // Cópias internas que não saíram — o cliente recebeu, o relatório
        // conta como enviado, mas quem enviou tem de saber quem ficou de fora.
        $internalCopyFailures = [];
        foreach ($recipients as $r) {
            try {
                // Se o relay recusar o endereço da GC como remetente, a cópia
                // do cliente sai de novo dos financiamentos (GcSenderFallback).
                $forClient = $r['audience'] === 'client';
                \App\Support\GcSenderFallback::send(
                    $forClient && !empty($clientSender['is_gc']) ? $clientSender : null,
                    fn (?array $sender) => \Illuminate\Support\Facades\Mail::to($r['email'])->send(new \App\Mail\ClientReportMail(
                        bodyText: $report->body,
                        processNumber: $processNumber,
                        clientName: $firstHolder->name,
                        attachmentFiles: $attachments,
                        recipientName: $r['name'],
                        audience: $r['audience'],
                        // Only the client gets the choice button — internal copies
                        // must not carry the client's action link.
                        choiceUrl: $forClient ? $choiceUrl : null,
                        footerContact: $forClient ? $clientFooterContact : null,
                        // A caixa "Em anexo" do email só menciona a simulação do
                        // Seguro de Vida quando ela segue mesmo anexada.
                        withInsurancePdf: $withInsurancePdf,
                        clientSender: $forClient ? ($sender ?? $clientSender) : null,
                        // LF-252: só o cliente leva o link de retirada do RGPD.
                        rgpdWithdrawUrl: $forClient ? \App\Models\ProposalRgpdConsent::withdrawUrlForHolder($proposal, $firstHolder->id) : null,
                    )),
                    ['proposal_id' => $proposal->id, 'email' => 'client_report_sent'],
                );
            } catch (\Throwable $e) {
                Log::error('Falha ao enviar relatório ao cliente', [
                    'proposal_id' => $proposal->id,
                    'recipient'   => $r['email'],
                    'audience'    => $r['audience'],
                    'error'       => $e->getMessage(),
                ]);

                if ($r['audience'] !== 'client') {
                    $internalCopyFailures[] = $r['name'] ?: $r['email'];
                    continue;
                }

                // LF-1133: a cópia do CLIENTE — a única que faz o processo
                // andar — não saiu. Fica no histórico do processo (endereço,
                // tipo e motivo do relay), o relatório continua por enviar e a
                // GC vê o motivo, não um "tente novamente" cego. O cliente é o
                // primeiro da lista, por isso nada foi ainda para as cópias
                // internas.
                \App\Models\ProposalEmailLog::recordClientFailure(
                    $proposal,
                    'client_report_sent',
                    $r['email'],
                    $r['name'],
                    $e->getMessage(),
                    $reportSubject
                );
                if ($tempMapPath) {
                    Storage::disk('local')->delete($tempMapPath);
                }
                if ($tempInsurancePath) {
                    Storage::disk('local')->delete($tempInsurancePath);
                }

                return redirect()->back()->withErrors([
                    'body' => 'O relatório NÃO foi enviado ao cliente (' . $r['email'] . '): '
                        . $e->getMessage()
                        . ' — a falha ficou registada em «Emails enviados». Verifica o email do 1.º titular e tenta de novo.',
                ]);
            }

            // LF-1157: o cliente recebeu o link — só agora conta como enviado.
            // Gravado já (o cliente é o primeiro da lista), não no fim: as
            // cópias internas ainda podem demorar e o cliente pode abrir o
            // link entretanto. Se a escrita falhar, o email já saiu: regista-se
            // e segue (cópias internas, histórico, etapa) em vez de um 500 que
            // levaria a GC a reenviar.
            if ($r['audience'] === 'client') {
                $proposal->bank_choice_sent_at = now();
                $proposal->bank_choice_scenario_index = $scenarioIndex;
                $proposal->bank_choice_scenario_fingerprint = $scenarioFingerprint;
                try {
                    $proposal->save();
                } catch (\Throwable $e) {
                    Log::error('Relatório enviado ao cliente, mas a data de envio do link não foi gravada', [
                        'proposal_id' => $proposal->id,
                        'error'       => $e->getMessage(),
                    ]);
                }
            }
        }

        if ($tempMapPath) {
            Storage::disk('local')->delete($tempMapPath);
        }
        if ($tempInsurancePath) {
            Storage::disk('local')->delete($tempInsurancePath);
        }

        // Os emails já saíram; o que ainda se pode impedir é gravar o texto do
        // relatório por cima de um processo retirado entretanto (o modelo foi
        // lido antes da retirada e o save() reescrevia o «Removido»).
        $this->writeUnlessRgpdWithdrawn($proposal, function () use ($report) {
            $report->status = 'sent';
            $report->sent_at = now();
            $report->save();
        });

        try {
            \Illuminate\Support\Facades\DB::table('proposal_email_logs')->insert([
                'proposal_id'     => $proposal->id,
                'email_type_key'  => 'client_report_sent',
                'recipient_email' => $firstHolder->email,
                'recipient_name'  => $firstHolder->name,
                'subject'         => $reportSubject,
                // LF-1146: o histórico tem de dizer QUAL simulação de seguro
                // seguiu — a carregada pela GC ou a gerada por nós. Sem isto,
                // dois envios do mesmo processo liam-se exatamente da mesma
                // maneira e ninguém sabia que valor chegou ao cliente.
                'context'         => json_encode([
                    'internal_copies'           => array_values($internalCopies),
                    'insurance_attachment'      => $insuranceSource,
                    'insurance_attachment_name' => $insuranceName,
                ]),
                'sent_at'         => now(),
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);
        } catch (\Throwable $e) {
            // Never let the log table shape block the send.
        }

        // Sending the simulations report to the client is the event that moves
        // the process to "Simulação de Bancos Enviada" (pending side flips to
        // Cliente via the stage sync). Only forward from the two stages that
        // precede it — a re-send on a process further along must not regress it.
        if (in_array($proposal->stage, ['Documentos Aprovados', 'Simulação banco'], true)) {
            $proposal->stage = 'Simulação de Bancos Enviada';
            $proposal->save();

            try {
                \App\Models\ProposalStatusHistory::create([
                    'proposal_id'        => $proposal->id,
                    'proposal_status_id' => $proposal->proposal_status_id,
                    'user_id'            => Auth::id() ?? $proposal->creator_id,
                    'description'        => 'Relatório enviado ao cliente — processo avançou para Simulação de Bancos Enviada.',
                ]);
            } catch (\Throwable $e) {
                Log::warning('Failed to write client-report stage history', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return redirect()->back()->with('success', match ($insuranceSource) {
            'uploaded'  => 'Relatório enviado ao cliente — com a simulação de seguro carregada por ti.',
            'generated' => 'Relatório enviado ao cliente — com a simulação de seguro gerada pelo sistema.',
            default     => 'Relatório enviado ao cliente.',
        });
    }

    /**
     * LF-100091 — Mida writes the FINE report. Generate a suggested report from
     * the GC-APPROVED simulation map (never the FINE PDF) and store it in the
     * SEPARATE `ai_draft` column — NEVER over `body`. Sends nothing: the GC still
     * reviews, edits and presses "Enviar" (saveClientReport) to reach the client.
     *
     * Same feature flag as FINE extraction (404 when off) and the same bank-
     * manager access as the rest of Fase 3.
     */
    public function generateClientReportDraft(Request $request, $id)
    {
        if (! config('services.fine.enabled')) {
            abort(404);
        }

        $this->checkBankManagerAccess();

        $data = $request->validate([
            // The scenario the client will be shown on the bank-choice page —
            // the report is written for THAT scenario (the UI posts the active
            // one). Null falls back to the first filled scenario in the writer.
            'scenario_index' => ['nullable', 'integer', 'min:0'],
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        // Same per-process scope as saveClientReport and the FINE endpoints.
        // Without it the role gate alone let any Gestora de Crédito generate
        // (and read back) the AI draft of ANY process in the system.
        $this->assertBankManagerProcessScope($proposal);
        $this->assertNotRgpdWithdrawn($proposal);

        try {
            $writer = app(\App\Services\Fine\FineReportWriter::class);
            $result = $writer->writeFor($proposal, $data['scenario_index'] ?? null);

            // Write ONLY the separate ai_draft column — the human `body` is never
            // touched here. firstOrNew keeps any existing draft/body intact. Kept
            // inside the try/catch so an oversized draft is a 422, not a 500.
            $report = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $result) {
                $report = \App\Models\ProposalClientReport::firstOrNew(['proposal_id' => $proposal->id]);
                if (! $report->status) {
                    $report->status = 'draft';
                }
                $report->ai_draft = $result['draft'];
                $report->ai_draft_generated_at = now();
                $report->ai_draft_model = $result['model'] ?? null;
                $report->ai_draft_recommendation = $result['recommendation'] ?? null;
                $report->updated_by = Auth::id();
                $report->save();

                return $report;
            });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            // A recusa de dentro do bloqueio (abort 403 do writeUnlessRgpdWithdrawn)
            // é uma HttpException — que é RuntimeException — e não um erro do
            // modelo: tem de sair como 403, não como o 422 abaixo.
            throw $e;
        } catch (\RuntimeException $e) {
            // Domain errors carry a message meant for the GC (empty map, model
            // recommended a different bank, etc.).
            Log::info('FINE report writing rejected', [
                'proposal_id' => $proposal->id,
                'reason'      => $e->getMessage(),
            ]);

            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            // Anything else (DB, oversized column, provider) must NOT leak
            // internals to the GC.
            Log::error('FINE report writing failed', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Não foi possível gerar o rascunho da Mida. Tenta novamente.',
            ], 422);
        }

        return response()->json([
            'success'        => true,
            'ai_draft'       => $report->ai_draft,
            'generated_at'   => $report->ai_draft_generated_at?->toIso8601String(),
            // LF-100233 — bancos cuja FINE de origem foi apagada, excluídos
            // deste rascunho; a GC deve rever o mapa antes de enviar.
            'excluded_banks' => $result['excluded_banks'] ?? [],
        ]);
    }

    /**
     * Build a ZIP of all the process documents (same gathering as the
     * "Descarregar todos" download). Returns ['path' => tempFile, 'name' => zip,
     * 'manifest' => rows, 'missing' => names] or null when there is nothing to
     * send. Caller must unlink the temp file.
     *
     * 'missing' lists the presentation names of every selected document whose
     * file could NOT go in (gone from disk, or undecryptable). It used to be a
     * server-side warning only, and on process 240 the bank would have received
     * 7 of 19 papers with nobody told (LF-1119) — the caller now blocks the
     * send on it. When ALL files are missing the array shape still comes back
     * (with 'path' => null), so that case is distinguishable from "nothing was
     * selected at all".
     */
    private function zipProcessDocuments(Proposal $proposal, ?array $onlyIds = null): ?array
    {
        $documents = Document::where('proposal_id', $proposal->id)
            ->when(
                !empty($onlyIds),
                // Seleção explícita: confia nos IDs escolhidos na checklist (que já
                // são documentos submetidos válidos) — sem re-filtrar por
                // submitted_at, que excluiria p.ex. o Cartão de Cidadão dado na
                // criação.
                fn ($q) => $q->whereIn('id', $onlyIds),
                // Sem seleção: todos os submetidos (comportamento antigo).
                fn ($q) => $q->where(fn ($w) => $w->whereNull('funding_required_document_id')->orWhereNotNull('submitted_at'))
            )
            ->with('fundingRequiredDocument')
            ->get();

        if ($documents->isEmpty()) {
            return null;
        }

        $zipTempPath = tempnam(sys_get_temp_dir(), 'lf_bankzip_');
        if (!$zipTempPath) {
            return null;
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipTempPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($zipTempPath);
            return null;
        }

        // Labels for the history line: the ZIP travels as ONE opaque file, so
        // without this the record of what a bank actually received collapses
        // into a boolean ("documentos em anexo"), while the ad-hoc files the GC
        // dragged in from her computer were listed by name — the incidental
        // named, the substance not.
        //
        // Mirrors the labels of the picker the GC chose from
        // (Detail.jsx bankAttachableDocuments): the holder prefix appears ONLY
        // when the process has a second holder, exactly like the frontend's
        // `[group.label, category.title].filter(Boolean).join(' · ')`. Two
        // holders means the same document type exists twice, so "Cartão de
        // Cidadão" alone would not say whose.
        $holderLabels = self::documentHolderLabels($proposal);
        $manifest = [];
        $missing = [];

        $addedNames = [];
        // LF-1460: os ids que entraram mesmo no ZIP (o fecho ao cliente dos
        // documentos do imóvel segue o que foi, não o que foi pedido).
        $addedIds = [];
        foreach ($documents as $document) {
            $name = $document->presentationFilename();
            if (in_array($name, $addedNames)) {
                $ext = pathinfo($name, PATHINFO_EXTENSION);
                $base = pathinfo($name, PATHINFO_FILENAME);
                $i = 2;
                do {
                    $name = $base . ' (' . $i . ')' . ($ext ? '.' . $ext : '');
                    $i++;
                } while (in_array($name, $addedNames));
            }

            if ($document->encrypted) {
                try {
                    $zip->addFromString($name, DocumentStorageService::getDecryptedContents($document));
                    $addedNames[] = $name;
                    $manifest[] = self::bankDocumentLabel($document, $name, $holderLabels);
                    $addedIds[] = $document->id;
                } catch (\Throwable $e) {
                    // Do not fall through to the raw file — that would send the
                    // bank the ciphertext under the document's own name.
                    $missing[] = $name;
                    \Log::warning('ZIP para bancos: falha ao desencriptar', [
                        'document_id' => $document->id,
                        'error'       => $e->getMessage(),
                    ]);
                }
                continue;
            }

            $absolutePath = DocumentStorageService::absolutePath($document);
            if ($absolutePath) {
                $zip->addFile($absolutePath, $name);
                $addedNames[] = $name;
                $manifest[] = self::bankDocumentLabel($document, $name, $holderLabels);
                $addedIds[] = $document->id;
                continue;
            }

            $missing[] = $name;
            \Log::warning('ZIP para bancos: ficheiro não encontrado', [
                'document_id' => $document->id,
                'path'        => $document->path,
            ]);
        }

        if (empty($addedNames)) {
            $zip->close();
            if (file_exists($zipTempPath)) {
                @unlink($zipTempPath);
            }

            // Every selected file is unavailable. Coming back null here made
            // this case indistinguishable from "nothing selected", and the GC
            // was told «Não há documentos selecionados para enviar» — she HAD
            // selected them; the server lost them (LF-1119).
            return empty($missing) ? null : [
                'path'     => null,
                'name'     => null,
                'manifest' => [],
                'missing'  => $missing,
            ];
        }

        $zip->close();

        return [
            'path' => $zipTempPath,
            'name' => 'documentos-processo-' . $proposal->id . '.zip',
            // Only what actually made it in: a document that failed to decrypt
            // or whose file was missing is logged as a warning above and left
            // out of the ZIP, so claiming it reached the bank would be a lie
            // in the very record meant to prove what was sent.
            'manifest' => $manifest,
            'missing'  => $missing,
            'ids'      => $addedIds,
        ];
    }

    /**
     * Map account_holder_id → "1º Titular" / "2º Titular", but ONLY for a
     * process that has a second holder.
     *
     * With a single holder every document is his, so the prefix would be noise
     * on every line — which is why the picker drops it too (Detail.jsx builds
     * that group with `label: null`). Returning an empty map is how "no prefix"
     * travels from here.
     *
     * @return array<int, string>
     */
    public static function documentHolderLabels(Proposal $proposal): array
    {
        $proposal->loadProposalDetails();
        $holders = $proposal->proposalDetails?->accountHolders;

        if (!$holders || $holders->count() < 2) {
            return [];
        }

        // LF-1494: «Sócio-gerente N» on a company process.
        return \App\Support\HolderLabel::map($proposal->proposalDetails, 'title');
    }

    /**
     * One manifest entry: what the GC saw in the picker, split so the RGPD
     * purge can keep half of it.
     *
     *   category — "1º Titular · Cartão de Cidadão". Structural, no personal
     *              data, so it survives a consent withdrawal and still answers
     *              "what kind of paper went to this bank".
     *   name     — the filename as it travels inside the ZIP. MAY carry the
     *              client's name ("CC_Joao_Silva.pdf"), so it is deliberately
     *              NOT in the purge allowlist and disappears with the rest.
     *
     * @param  array<int, string>  $holderLabels
     * @return array{category: string, name: string}
     */
    private static function bankDocumentLabel(Document $document, string $name, array $holderLabels): array
    {
        $type = $document->fundingRequiredDocument?->title
            ?: ($document->category ?: 'Documento');

        $holder = $document->account_holder_id !== null
            ? ($holderLabels[$document->account_holder_id] ?? null)
            // LF-1460: os documentos do imóvel vão no grupo «Imóvel», como no
            // seletor (Detail.jsx bankAttachableDocuments).
            : ($document->fundingRequiredDocument?->isPropertySlot()
                ? 'Imóvel'
                // No holder on a two-holder process is the shared checklist, which
                // the picker groups under this same heading.
                : (empty($holderLabels) ? null : 'Documentos Comuns'));

        return [
            'category' => $holder ? ($holder . ' · ' . $type) : $type,
            // The bare type, so the UI can tell "the filename adds nothing"
            // (Cartão de Cidadão.pdf) from "the filename disambiguates"
            // (Cartão de Cidadão (2).pdf — the ZIP's own numbering for a second
            // file of the same type) without re-parsing the category apart.
            'type'     => $type,
            // Kept apart so the history can GROUP by holder. Joined into one
            // string, fourteen documents rendered as "1º Titular · X, 2º
            // Titular · Y, 1º Titular · Z…" — the prefix repeated on every
            // item, which is exactly what makes it unreadable.
            'holder'   => $holder,
            'name'     => $name,
        ];
    }

    /**
     * Update funding details
     */
    public function updateFundingDetails(Request $request, $id)
    {
        $this->checkAccess();

        // LF-1494: only the credit-management roles edit a process's company,
        // like the acquisition value. Other roles that may save this card (e.g.
        // a Coordinator) receive masked company data; whatever they send back
        // is dropped before validation, so it can neither fail nor overwrite.
        $canEditCompany = in_array(Auth::user()?->getRoleNames()->first(), \App\Support\FinancingType::BACK_OFFICE_ROLES, true);
        if (!$canEditCompany) {
            $request->replace($request->except(['company_name', 'company_nif', 'company_email']));
        }

        $validated = $request->validate([
            // Keep in step with the public form's enum (FinanciamentoController)
            // and with FINANCING_TYPES in Detail.jsx. The public form can create
            // a proposal of any type it offers, and this endpoint re-sends the
            // stored type on EVERY save of the funding-details card — so a type
            // missing here does not just hide an option, it makes the whole card
            // (notes, values, everything) unsaveable for those proposals.
            'financing_type' => ['required', 'string', \Illuminate\Validation\Rule::in([
                'Financiamento a 100%', 'Nova Aquisição', 'Transferência', 'Crédito Pessoal', 'Crédito ao Consumo',
                'Crédito Empresarial',
            ])],
            // LF-1494: the company of a company-type process, edited on the same card.
            'company_name' => 'nullable|string|max:255',
            'company_nif' => 'nullable|digits:9',
            'company_email' => 'nullable|string|email|max:255',
            'notes' => 'nullable|string|max:5000',
            'down_payment' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'loan_capital' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'acquisition_value' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            // When true, a financing_type change is logged to the history. The
            // frontend sets it only for FINAL changes (not for changes that will
            // be followed by the resend flow, which logs its own entry, nor for a
            // cancel/revert).
            'log_type_change' => 'nullable|boolean',
        ], [
            'financing_type.required' => 'O tipo de financiamento é obrigatório.',
            'financing_type.in' => 'O tipo de financiamento selecionado é inválido.',
            'company_nif.digits' => 'O NIF da empresa deve ter 9 dígitos.',
            'company_email.email' => 'O email da empresa deve ser um endereço válido.',
            'down_payment.max' => 'O valor de entrada não pode exceder 999.999.999.999,99 €.',
            'loan_capital.max' => 'O capital de empréstimo não pode exceder o limite.',
        ]);

        // Check if this is a mock process
        if (str_starts_with($id, 'mock_process_')) {
            if (!MockModeService::isMockModeEnabled()) {
                abort(404);
            }

            $mockProcess = collect(MockModeService::getMockProcesses())->firstWhere('id', $id);
            if (!$mockProcess || $mockProcess['creator_id'] != Auth::id()) {
                abort(404);
            }

            // Update funding details in mock process
            if (!isset($mockProcess['proposal_details'])) {
                $mockProcess['proposal_details'] = [];
            }

            $mockProcess['proposal_details']['financing_type'] = $validated['financing_type'] ?? null;
            $mockProcess['proposal_details']['notes'] = $validated['notes'] ?? null;
            $mockProcess['proposal_details']['down_payment'] = $validated['down_payment'] ?? null;
            $mockProcess['proposal_details']['loan_capital'] = $validated['loan_capital'] ?? null;
            if (array_key_exists('acquisition_value', $validated)) {
                $mockProcess['proposal_details']['acquisition_value'] = $validated['acquisition_value'] ?? null;
            }

            MockModeService::updateMockProcess($id, $mockProcess);

            // If this is an Inertia request, redirect back to reload the page
            if ($request->header('X-Inertia')) {
                return redirect()->back();
            }

            // Otherwise return JSON (for API calls)
            return response()->json([
                'success' => true,
                'message' => 'Funding details updated successfully',
            ]);
        }

        // Fail-safe: Ensure we're NOT in mock mode before database operations
        MockModeService::ensureNotMockMode();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        // Check if user can edit funding details
        if (!$this->canEditProposal($proposal, 'funding_details')) {
            abort(403, 'Não tem permissão para editar os dados de financiamento.');
        }

        $proposal->loadProposalDetails();

        if (!$proposal->proposalDetails) {
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors(['message' => 'Funding proposal details not found']);
            }
            return response()->json([
                'success' => false,
                'message' => 'Funding proposal details not found',
            ], 404);
        }

        $fundingProposal = $proposal->proposalDetails;
        $oldType = $fundingProposal->financing_type;
        $oldAcquisition = $fundingProposal->acquisition_value;

        // LF-100475: sem o direito de etapa, o tipo não muda depois da
        // documentação submetida — nada é gravado (nem as notas nem os valores
        // deste mesmo envio), para nunca ficar tipo novo com documentos velhos.
        if (($validated['financing_type'] ?? null) !== $oldType && $this->typeChangeLockedByStage($proposal)) {
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors(['financing_type' => $this->typeChangeLockedReason($proposal)]);
            }
            return response()->json(['success' => false, 'message' => $this->typeChangeLockedReason($proposal)], 422);
        }
        // LF-1494: a company process and a private-person process hold different
        // people (managing partners vs holders) and a company record; switching
        // between the two after creation would leave one of them wrong. The
        // company type is chosen on the create form, and stays.
        if (\App\Support\FinancingType::isCompany($validated['financing_type'] ?? null) !== \App\Support\FinancingType::isCompany($oldType)) {
            $reason = 'O «Crédito Empresarial (Hipotecário)» só pode ser escolhido ao criar o processo e não pode ser trocado por outro tipo.';
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors(['financing_type' => $reason]);
            }
            return response()->json(['success' => false, 'message' => $reason], 422);
        }
        if (\App\Support\FinancingType::isCompany($oldType) && $canEditCompany) {
            $companyErrors = [];
            foreach (['company_name' => 'O nome da empresa é obrigatório.', 'company_nif' => 'O NIF da empresa é obrigatório.', 'company_email' => 'O email da empresa é obrigatório.'] as $field => $message) {
                if (array_key_exists($field, $validated) && trim((string) $validated[$field]) === '') {
                    $companyErrors[$field] = $message;
                }
            }
            if ($companyErrors) {
                if ($request->header('X-Inertia')) {
                    return redirect()->back()->withErrors($companyErrors);
                }
                return response()->json(['success' => false, 'message' => reset($companyErrors)], 422);
            }
            foreach (['company_name', 'company_nif', 'company_email'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $value = trim((string) $validated[$field]);
                    $fundingProposal->{$field} = $field === 'company_email' ? Str::lower($value) : $value;
                }
            }
        }
        $fundingProposal->financing_type = $validated['financing_type'] ?? null;
        $fundingProposal->notes = $validated['notes'] ?? null;
        $fundingProposal->down_payment = $validated['down_payment'] ?? null;
        $fundingProposal->loan_capital = $validated['loan_capital'] ?? null;
        // Valor de Aquisição — only the credit-management roles (GC / SGC / CEO)
        // may change it. Other roles that can edit the rest of the funding details
        // (DE, DDJ, Coordenador…) cannot touch it. The consultant's original
        // submitted value (acquisition_value_submitted) is never overwritten here.
        $editorRole = Auth::user()?->getRoleNames()->first();
        $canEditAcquisition = in_array($editorRole, ['CreditTeamManager', 'CreditManager', 'CEO'], true);
        $newAcquisition = ($canEditAcquisition && array_key_exists('acquisition_value', $validated))
            ? $validated['acquisition_value']
            : $fundingProposal->acquisition_value;
        $fundingProposal->acquisition_value = $newAcquisition;
        $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $fundingProposal, $request, $oldType, $oldAcquisition, $newAcquisition) {
            $fundingProposal->save();

            // LF-100475: tipo mudado ANTES de o cliente submeter (pedido feito,
            // uploads parciais): os uploads ficam nos slots do tipo antigo e a
            // página do cliente (que lê o tipo atual) contava «0 de N». Re-liga-os
            // à lista nova na mesma gravação — sem mudar de etapa nem enviar
            // email; os exclusivos do tipo antigo ficam como anexos, nada se
            // apaga aqui. Com a documentação submetida/aprovada é o reenvio
            // (resendDocsForTypeChange) que o faz.
            if ($oldType !== $fundingProposal->financing_type && !$proposal->docs_submitted_at && !$proposal->docs_approved_at) {
                \App\Services\FundingDocumentRequestService::relinkSlotDocumentsToCurrentType($proposal, deleteExclusive: false);
            }

            // LF-1163 (#697 validation, F2): a calculated deed-tax cell was worked
            // out for the OLD type (purchase IMT, or none on a transfer). It is our
            // derived value, not the bank's or the GC's: clear it, so the map shows
            // «calcular» / «sem escritura» for the new type instead of a stale
            // figure still counted in the totals. Hand-written values stay.
            if ($oldType !== $fundingProposal->financing_type) {
                \App\Models\FundingSimulationMap::where('proposal_id', $proposal->id)
                    ->where('impostos_escritura_fonte', \App\Services\CreditSimulatorService::DEED_TAXES_SOURCE)
                    ->update(['impostos_escritura' => null, 'impostos_escritura_fonte' => null]);
            }

            // Log a Valor de Aquisição change to the process history.
            if ((float) $oldAcquisition !== (float) $newAcquisition) {
                try {
                    $fmt = fn ($v) => $v !== null && $v !== '' ? number_format((float) $v, 2, ',', '.') . ' €' : '—';
                    ProposalStatusHistory::create([
                        'proposal_id'        => $proposal->id,
                        'proposal_status_id' => $proposal->proposal_status_id,
                        'user_id'            => Auth::id(),
                        'description'        => 'Valor de Aquisição alterado de «' . $fmt($oldAcquisition) . '» para «' . $fmt($newAcquisition) . '».',
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('Failed to write acquisition-value-change history', [
                        'proposal_id' => $proposal->id,
                        'error'       => $e->getMessage(),
                    ]);
                }
            }

            // Log a final financing_type change to the process history (visible on the
            // detail page). Skipped when the change will be followed by the resend flow
            // (which logs its own entry) or when it's a cancel/revert — the frontend
            // controls this via log_type_change.
            if ($request->boolean('log_type_change') && $oldType !== $fundingProposal->financing_type) {
                try {
                    ProposalStatusHistory::create([
                        'proposal_id'        => $proposal->id,
                        'proposal_status_id' => $proposal->proposal_status_id,
                        'user_id'            => Auth::id(),
                        'description'        => 'Tipo de financiamento alterado de «' . ($oldType ?: '—')
                            . '» para «' . ($fundingProposal->financing_type ?: '—') . '».',
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('Failed to write financing-type-change history', [
                        'proposal_id' => $proposal->id,
                        'error'       => $e->getMessage(),
                    ]);
                }
            }

            // If this is an Inertia request, redirect back to reload the page
        });

        if ($request->header('X-Inertia')) {
            return redirect()->back();
        }

        // Otherwise return JSON (for API calls)
        return response()->json([
            'success' => true,
            'message' => 'Funding details updated successfully',
        ]);
    }

    /**
     * Update simulation map data
     */
    public function updateSimulationMap(Request $request, $id)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        // Check if user can edit simulation map
        if (!$this->canEditProposal($proposal, 'simulation_map')) {
            abort(403, 'Não tem permissão para editar mapas de simulação.');
        }

        // New payload: scenarios[] ("multiopções"). Legacy payload: a flat banks[]
        // is wrapped into a single scenario for backward compatibility.
        // NOTE: a bank name is still required|string — the frontend
        // (buildSimMapPayload) drops half-added, unnamed bank columns before
        // sending, so a blank "+ Adicionar banco" column can never block the
        // rest of the map. `scenarios.*.banks` is `present|array` (not
        // `required`) so a scenario that momentarily has zero named banks does
        // not 422 the whole auto-save.
        // Limites (LF-100468): todas as colunas do mapa são varchar(255) (o tipo
        // de cenário e a fonte do seguro, 32), e uma célula é um valor simples.
        // Sem isto um texto de 70 mil caracteres ou um array numa célula davam
        // um 500 no autosave em vez de um 422.
        $cell = function (string $attribute, mixed $value, \Closure $fail) {
            if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
                return;
            }
            if (!is_string($value)) {
                $fail('Cada valor do mapa de simulações tem de ser um texto ou um número simples.');
            } elseif (mb_strlen($value) > 255) {
                $fail('Cada valor do mapa de simulações pode ter no máximo 255 caracteres.');
            }
        };
        $bankRules = fn (string $prefix) => [
            "{$prefix}.name" => 'required|string|max:255',
            "{$prefix}.loan_amount" => [$cell],
            "{$prefix}.expenses" => 'required|array|max:40',
            "{$prefix}.expenses.*" => [$cell],
            "{$prefix}.expenses.seguroVidaFonte" => 'nullable|string|max:32',
            // LF-1163: proveniência dos impostos de escritura (metadado, não valor).
            "{$prefix}.expenses.impostosEscrituraFonte" => 'nullable|string|max:32',
            "{$prefix}.rates" => 'required|array|max:40',
            "{$prefix}.rates.*" => [$cell],
        ];

        if ($request->has('scenarios')) {
            $validated = $request->validate([
                'scenarios' => 'required|list|max:20',
                'scenarios.*.name' => 'nullable|string|max:255',
                // LF-343: one of the five named rate scenarios. NULL keeps a
                // free "multiopções" scenario (LF-303) or a map filled before.
                'scenarios.*.type' => ['nullable', 'string', \Illuminate\Validation\Rule::in(\App\Support\SimulationScenarioType::keys())],
                // LF-1467: identidade de um cenário EXTRA do mesmo tipo.
                'scenarios.*.key' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
                'scenarios.*.loan_amount' => 'nullable|string|max:255',
                // LF-1150: IMT + Imposto do Selo são um valor DO CENÁRIO — não
                // dependem do banco. Vem ao nível do cenário e é aplicado a
                // todas as colunas que não tenham valor próprio.
                'scenarios.*.impostos_escritura_comum' => 'nullable|string|max:255',
                'scenarios.*.banks' => 'present|array|max:30',
            ] + $bankRules('scenarios.*.banks.*'));
            $scenarios = $validated['scenarios'];
        } else {
            $validated = $request->validate([
                'banks' => 'required|array|max:30',
            ] + $bankRules('banks.*'));
            $scenarios = [['name' => null, 'loan_amount' => null, 'banks' => $validated['banks']]];
        }

        // O mesmo banco duas vezes no mesmo cenário viola o índice único
        // (processo, cenário, banco) e dava um 500; agora é um 422 que diz qual.
        foreach ($scenarios as $scenario) {
            $seen = [];
            foreach (($scenario['banks'] ?? []) as $bankData) {
                $key = mb_strtolower(trim((string) $bankData['name']));
                if (isset($seen[$key])) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'scenarios' => 'O banco «' . $bankData['name'] . '» aparece duas vezes no mesmo cenário. Cada banco só pode ter uma coluna por cenário.',
                    ]);
                }
                $seen[$key] = true;
            }
        }

        // ---- Optimistic concurrency (MED-6) ----
        // The auto-save writes continuously, so two GCs on the same process would
        // otherwise overwrite each other every second, both seeing green. The
        // client sends the version token it loaded/last saved (`base_version` =
        // the max row id of this proposal's map, which is strictly monotonic
        // because every save delete+recreates the rows with fresh ids). If it no
        // longer matches, someone else saved in between → 409, and the client
        // surfaces a conflict instead of clobbering.
        $expectedVersion = $request->has('base_version') ? (int) $request->input('base_version') : null;
        if ($expectedVersion === null) {
            // O cliente (Detail.jsx) manda sempre o token; sem ele a gravação
            // continua a ser aceite (testes, chamadas antigas), mas fica registada.
            Log::info('Mapa de simulações gravado sem base_version', ['proposal_id' => $proposal->id, 'user_id' => Auth::id()]);
        }

        // Replace the whole map for this proposal (all scenarios), atomically
        // (MED-5): the DELETE and the re-INSERTs run in one transaction, so an
        // auto-save that fails mid-way can never leave a half-destroyed map.
        //
        // LF-100474: a verificação de versão vive DENTRO da transação, depois do
        // bloqueio da linha do processo. Fora dela, 8 gravações com a mesma
        // base_version passavam todas a verificação e a última apagava as outras
        // (200,409,200,200,200,409,409,200). Com o bloqueio, a segunda lê a
        // versão já escrita pela primeira e leva 409.
        try {
            $outcome = DB::transaction(function () use ($proposal, $scenarios, $expectedVersion) {
                // A etapa relida debaixo do bloqueio da linha, antes de reescrever o
                // mapa: o canEditProposal() acima é uma leitura feita no início do
                // pedido e a retirada pode ter terminado entretanto (LF-100200).
                if (Proposal::whereKey($proposal->id)->lockForUpdate()->value('stage') === 'Recusado RGPD') {
                    abort(403, Proposal::rgpdClosedRefusalFor((int) $proposal->id), self::REFUSAL_REASON_HEADER);
                }

                if ($expectedVersion !== null) {
                    $currentVersion = (int) (FundingSimulationMap::where('proposal_id', $proposal->id)->max('id') ?? 0);
                    if ($currentVersion !== $expectedVersion) {
                        return ['conflict' => $currentVersion];
                    }
                }

                // LF-1467: os cenários extra que o mapa gravado tinha. Quem desaparece
                // neste pedido foi apagado pela GC (ver abaixo).
                $previousKeys = FundingSimulationMap::where('proposal_id', $proposal->id)
                    ->whereNotNull('scenario_key')->distinct()->pluck('scenario_key')->all();
                // As linhas desses cenários (nome, colunas e valores): a FINE que volta
                // ao base leva a sua coluna com ela (ver returnFinesToBaseScenario).
                $previousRows = FundingSimulationMap::where('proposal_id', $proposal->id)
                    ->whereNotNull('scenario_key')->orderBy('id')->get();
                $mapWasSaved = FundingSimulationMap::where('proposal_id', $proposal->id)->exists();

                FundingSimulationMap::where('proposal_id', $proposal->id)->delete();

                // LF-1467: o nome de um cenário extra nunca é vazio nem repete o de
                // outro extra do mesmo tipo, nem o rótulo do base («Taxa mista») —
                // o cliente, o relatório e a Mida distinguem-nos por ele. O editor
                // já o impede; isto é a rede. Os nomes acertados voltam na resposta.
                $usedExtraNames = [];
                $renamedExtras = [];
                foreach ($scenarios as $scenarioIndex => $scenario) {
                    $scenarioName = $scenario['name'] ?? null;
                    if (($scenario['key'] ?? null) !== null && $scenario['key'] !== '') {
                        $typeKey = (string) ($scenario['type'] ?? '');
                        $scenarioName = self::uniqueExtraScenarioName((string) $scenarioName, $scenario['type'] ?? null, $usedExtraNames[$typeKey] ?? []);
                        $usedExtraNames[$typeKey][] = \App\Support\BankNameMatcher::normalize($scenarioName);
                        if ($scenarioName !== ($scenario['name'] ?? null)) {
                            $renamedExtras[$scenario['key']] = $scenarioName;
                        }
                    }
                    // LF-1150 — o valor COMUM dos impostos da escritura deste
                    // cenário. `null` (chave ausente) = payload legado, anterior a
                    // esta funcionalidade: nesse caso cada coluna vale o que trouxer,
                    // exatamente como antes.
                    $hasShared = array_key_exists('impostos_escritura_comum', $scenario);
                    $sharedTax = $hasShared ? trim((string) ($scenario['impostos_escritura_comum'] ?? '')) : null;

                    foreach (($scenario['banks'] ?? []) as $bankData) {
                        $expenses = $bankData['expenses'] ?? [];
                        $rates = $bankData['rates'] ?? [];
                        // Esta coluna segue o valor comum ou tem valor próprio?
                        $taxIsOwn = filter_var($expenses['impostosEscrituraProprio'] ?? false, FILTER_VALIDATE_BOOLEAN);
                        $ownTax = $expenses['impostosEscritura'] ?? null;
                        // O valor EFETIVO da coluna, materializado por linha para que
                        // o PDF, a página do cliente e o FineReportWriter continuem a
                        // ler `impostos_escritura` sem saberem desta regra. Um valor
                        // comum em branco nunca apaga o que a coluna traz — é assim
                        // que um mapa gravado antes do LF-1150 sobrevive à primeira
                        // gravação seguinte (nenhuma reescrita de dados).
                        $effectiveTax = ($taxIsOwn || $sharedTax === null || $sharedTax === '')
                            ? $ownTax
                            : $sharedTax;
                        FundingSimulationMap::create([
                            'proposal_id' => $proposal->id,
                            'scenario_index' => $scenarioIndex,
                            'scenario_name' => $scenarioName,
                            'scenario_type' => $scenario['type'] ?? null,
                            'scenario_key' => ($scenario['key'] ?? null) !== '' ? ($scenario['key'] ?? null) : null,
                            // "Valor do empréstimo" agora é por banco.
                            'loan_amount' => $bankData['loan_amount'] ?? ($expenses['valorEmprestimo'] ?? $scenario['loan_amount'] ?? null),
                            'valor_aquisicao' => $expenses['valorAquisicao'] ?? null,
                            'bank_name' => $bankData['name'],
                            // LF-100233 — qual BankFine preencheu esta coluna
                            // (aplicada pela GC), se alguma. Nunca validado contra
                            // bank_fines aqui: uma FINE apagada depois disto tem de
                            // deixar o id "pendurado" para o FineReportWriter o
                            // detetar — não é reposto a null neste pedido.
                            // Só um inteiro positivo: is_numeric aceitava "-5" e "1e30",
                            // que numa coluna UNSIGNED davam um 500 no autosave.
                            'source_bank_fine_id' => ctype_digit((string) ($expenses['sourceBankFineId'] ?? '')) && (int) $expenses['sourceBankFineId'] > 0
                                ? (int) $expenses['sourceBankFineId']
                                : null,
                            // "Valor do crédito" is stored in the legacy "mensalidade" column.
                            'mensalidade' => $expenses['valorCredito'] ?? $expenses['mensalidade'] ?? null,
                            // "Mensalidade" (valor da prestação) — the monthly instalment.
                            'prestacao' => $expenses['prestacao'] ?? null,
                            'duracao' => $expenses['duracao'] ?? null,
                            'seguro_vida' => $expenses['seguroVida'] ?? null,
                            // Proveniência do seguro de vida (linha 340): "simulador_lf"
                            // quando veio do nosso simulador Real Vida. Nunca da FINE.
                            'seguro_vida_fonte' => $expenses['seguroVidaFonte'] ?? null,
                            'multirriscos' => $expenses['multirriscos'] ?? null,
                            'outras_obrigacoes' => $expenses['outrasObrigacoes'] ?? null,
                            'custos_operacao' => $expenses['custosOperacao'] ?? null,
                            // IMT + Imposto do Selo — linha própria, nunca somados ao
                            // DPA, e (LF-1150) iguais em todas as colunas do cenário
                            // salvo quando a coluna declara valor próprio.
                            'impostos_escritura' => $effectiveTax,
                            'impostos_escritura_comum' => $hasShared ? ($sharedTax === '' ? null : $sharedTax) : null,
                            'impostos_escritura_proprio' => $taxIsOwn,
                            // LF-1163: 'calculado_lf' quando a célula traz o nosso
                            // cálculo (IMT + Selo), vazio quando foi escrita à mão.
                            'impostos_escritura_fonte' => ($expenses['impostosEscrituraFonte'] ?? '') !== '' ? $expenses['impostosEscrituraFonte'] : null,
                            'despesas_totais' => $expenses['despesasTotais'] ?? null,
                            'spread' => $rates['spread'] ?? null,
                            'euribor' => $rates['euribor'] ?? null,
                            // Estrutura da taxa em texto — o que se comunica em vez de
                            // uma prestação futura projetada (decisão D2 de 20/08).
                            'estrutura_taxa' => $rates['estruturaTaxa'] ?? null,
                        ]);
                    }
                }

                // LF-1467: um cenário extra apagado devolve as suas FINEs ao cenário
                // de sempre (chave a NULL), na MESMA transação. Sem isto ficavam
                // com uma chave que já não existe: listadas em «FINEs submetidas»
                // mas sem alimentar cenário nenhum (sem link para o cliente, a
                // Mida ignora-as, fora do Substituir). Só as chaves que ESTAVAM no
                // mapa gravado: a FINE de um «Novo cenário» acabado de submeter
                // ainda não tem separador gravado e não pode perder a chave num
                // autosave que começou antes dele. Compara com as chaves do
                // pedido (não com as linhas): um separador momentaneamente sem
                // bancos nomeados continua a existir.
                //
                // Também as chaves órfãs (uma FINE com chave que o mapa gravado não
                // tinha), mas só quando já havia mapa gravado: com mapa, o «Novo
                // cenário» grava o separador na mesma transação (e muda a versão,
                // logo um autosave antigo leva 409); sem mapa, o separador só existe
                // no editor até ao 1.º autosave.
                $keptKeys = collect($scenarios)->pluck('key')->filter()->all();
                $candidateKeys = $previousKeys;
                if ($mapWasSaved) {
                    $candidateKeys = array_merge($candidateKeys, \App\Models\BankFine::where('proposal_id', $proposal->id)
                        ->whereNotNull('scenario_key')->distinct()->pluck('scenario_key')->all());
                }
                $removedKeys = array_values(array_unique(array_diff($candidateKeys, $keptKeys)));
                $returned = $removedKeys
                    ? $this->returnFinesToBaseScenario($proposal, $removedKeys, $previousRows)
                    : ['ids' => [], 'columns' => []];

                return [
                    'version' => (int) (FundingSimulationMap::where('proposal_id', $proposal->id)->max('id') ?? 0),
                    'returned' => $returned,
                    'renamed' => $renamedExtras,
                ];
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // O índice único (processo, cenário, banco) usa uma colagem que também
            // ignora acentos («Crédito Agrícola» = «Credito Agricola»): o que a
            // comparação em PHP não apanha chega aqui. A transação já desfez tudo.
            throw \Illuminate\Validation\ValidationException::withMessages([
                'scenarios' => 'Há dois bancos com o mesmo nome (ignorando maiúsculas e acentos) no mesmo cenário. Cada banco só pode ter uma coluna por cenário.',
            ]);
        }

        if (isset($outcome['conflict'])) {
            return response()->json([
                'success' => false,
                'conflict' => true,
                'message' => 'O mapa foi alterado por outro utilizador. Recarregue a página para ver a versão mais recente antes de guardar.',
                'current_version' => $outcome['conflict'],
            ], 409);
        }
        $newVersion = $outcome['version'];
        $returnedFines = $outcome['returned']['ids'] ?? [];

        // If this is an Inertia request, redirect back to reload the page
        if ($request->header('X-Inertia')) {
            return redirect()->back();
        }

        // Otherwise return JSON (for API calls / the debounced auto-save). The
        // fresh `version` lets the client keep its optimistic-concurrency token
        // in sync without a full page reload.
        return response()->json([
            'success' => true,
            'message' => 'Simulation map updated successfully',
            'version' => $newVersion,
            // LF-1467: FINEs que voltaram ao cenário base (separador apagado): o
            // editor recarrega a lista «FINEs submetidas».
            'returned_fine_ids' => $returnedFines,
            // E as colunas que vieram com elas para o separador base.
            'returned_columns' => $outcome['returned']['columns'] ?? [],
            // LF-1467: nome final de cada cenário extra que o servidor acertou
            // (vazio ou repetido), por chave — o editor passa a mostrá-lo.
            'scenario_names' => (object) ($outcome['renamed'] ?? []),
        ]);
    }

    /**
     * LF-1467 — o nome de um cenário extra: o dado, ou «<tipo> <n>» se vier
     * vazio; nunca o rótulo do cenário base do mesmo tipo («Taxa mista») nem um
     * nome em $taken (normalizados) — esses levam « (n)».
     */
    private static function uniqueExtraScenarioName(string $name, ?string $type, array $taken): string
    {
        $typeLabel = \App\Support\SimulationScenarioType::label($type) ?? 'Cenário';
        $taken[] = \App\Support\BankNameMatcher::normalize($typeLabel);
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        $isTaken = fn (string $candidate) => in_array(\App\Support\BankNameMatcher::normalize($candidate), $taken, true);
        if ($name === '') {
            for ($n = 2; $n < 99 && $isTaken("{$typeLabel} {$n}"); $n++);

            return "{$typeLabel} {$n}";
        }
        return self::uniqueWithSuffix($name, $taken);
    }

    /**
     * LF-1467 — $name, ou «$name (n)» com o 1.º n livre em $taken (normalizados).
     * Um « (n)» que o nome já traga sai antes do sufixo: nunca «Obras (2) (2)».
     */
    private static function uniqueWithSuffix(string $name, array $taken): string
    {
        $isTaken = fn (string $candidate) => in_array(\App\Support\BankNameMatcher::normalize($candidate), $taken, true);
        $unique = mb_substr($name, 0, \App\Models\BankFine::OFFER_LABEL_MAX);
        if (! $isTaken($unique)) {
            return $unique;
        }
        $stem = trim(preg_replace('/\s*\(\d+\)$/u', '', $name));
        $stem = $stem !== '' ? $stem : $name;
        for ($n = 2; $n < 99; $n++) {
            $unique = mb_substr($stem, 0, \App\Models\BankFine::OFFER_LABEL_MAX - 5) . " ({$n})";
            if (! $isTaken($unique)) {
                break;
            }
        }

        return $unique;
    }

    /**
     * LF-1467 — as FINEs de cenários extra que deixaram de existir voltam ao
     * cenário de sempre do seu tipo (chave a NULL), SEMPRE como OFERTA EXTRA
     * (offer_label «<banco> – <cenário>», o mecanismo da «Nova coluna»), nunca
     * como a principal do banco. Porquê: a coluna do banco no base tem números
     * que essa FINE não produziu (de outra FINE, ou escritos à mão); tornar a
     * que volta principal punha o «Ver FINE» do cliente a abri-la por trás
     * desses números (revisões B r2 HIGH e A r3 MED-1).
     *
     * A coluna vem com ela: os valores que a FINE tinha no separador apagado
     * passam ao separador base como coluna extra com esse nome, ligada à FINE —
     * o cliente vê-a e nada se escreve de novo. Sem valores lá (ou sem base do
     * tipo), fica só a oferta, sem coluna. Uma FINE que já era oferta mantém o
     * nome. Nomes repetidos levam « (n)». Locked: chamar dentro da transação do
     * mapa, DEPOIS de gravadas as linhas novas.
     *
     * @param  \Illuminate\Support\Collection  $previousRows  linhas extra do mapa gravado (antes de apagar)
     * @return array{ids: array<int>, columns: array<int, array{scenario_type: ?string, bank: array}>}
     */
    private function returnFinesToBaseScenario(Proposal $proposal, array $keys, $previousRows): array
    {
        $fines = \App\Models\BankFine::where('proposal_id', $proposal->id)
            ->whereIn('scenario_key', $keys)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $names = [];
        $rowOfFine = [];
        $copied = [];
        foreach ($previousRows as $row) {
            if (in_array($row->scenario_key, $keys, true)) {
                $names[$row->scenario_key] ??= $row->scenario_name;
                if ($row->source_bank_fine_id) {
                    $rowOfFine[(int) $row->source_bank_fine_id] ??= $row;
                }
            }
        }

        foreach ($fines as $fine) {
            $oldKey = $fine->scenario_key;
            $fine->scenario_key = null;
            if ($fine->purged_at !== null) {
                $fine->save();
                continue;
            }
            $oldRow = $rowOfFine[$fine->id] ?? null;
            $type = $oldRow?->scenario_type ?? $fine->scenario_type;
            // O separador base do tipo, como acabou de ser gravado.
            $baseRows = FundingSimulationMap::where('proposal_id', $proposal->id)
                ->whereNull('scenario_key')
                ->when($type !== null, fn ($q) => $q->where('scenario_type', $type), fn ($q) => $q->whereNull('scenario_type'))
                ->orderBy('scenario_index')->orderBy('id')->get();
            $baseIndex = $baseRows->first()?->scenario_index;
            $baseTab = $baseIndex === null ? collect() : $baseRows->where('scenario_index', $baseIndex);

            // Nomes tomados: as ofertas do banco no base e as colunas do separador base.
            $bank = $fine->bank_contact_id ? \App\Models\BankContact::find($fine->bank_contact_id) : null;
            $slot = $this->lockedFineSlot($proposal, $bank, $fine->bank_name, $fine->scenario_type, $fine->id);
            $taken = $slot->toBase()->map(fn ($f) => \App\Support\BankNameMatcher::normalize($f->offer_label ?? $f->bank_name))
                ->merge($baseTab->toBase()->map(fn ($r) => \App\Support\BankNameMatcher::normalize((string) $r->bank_name)))
                ->all();

            if (trim((string) $fine->offer_label) !== '') {
                $label = $fine->offer_label;
            } else {
                $column = $oldRow?->bank_name ?: (string) $fine->bank_name;
                $scenarioName = trim((string) ($names[$oldKey] ?? ''));
                $label = ($scenarioName !== '' ? \App\Models\BankFine::offerColumnName($column, $scenarioName) : null)
                    ?? \App\Models\BankFine::offerColumnName($column, 'Outro cenário')
                    ?? mb_substr($column . ' – Outro cenário', 0, \App\Models\BankFine::OFFER_LABEL_MAX);
            }
            $fine->offer_label = self::uniqueWithSuffix($label, $taken);
            $fine->save();

            // Só os valores da coluna (fora o que é do cenário ou da linha).
            $values = $oldRow === null ? [] : \Illuminate\Support\Arr::except($oldRow->getAttributes(), [
                'id', 'proposal_id', 'scenario_index', 'scenario_name', 'scenario_type', 'scenario_key',
                'impostos_escritura_comum', 'created_at', 'updated_at',
            ]);
            if ($oldRow !== null && $baseIndex !== null && \App\Services\SimulationMapService::bankColumnHasValue($values)) {
                $first = $baseTab->first();
                $common = $first->impostos_escritura_comum;
                // Os impostos da coluna são os do separador de onde vem (o valor
                // efetivo que lá tinha, comum desse separador ou próprio): ficam
                // PRÓPRIOS, senão o comum do base reescrevia-os no autosave seguinte
                // (revisão A r4 LOW-1).
                if (trim((string) ($values['impostos_escritura'] ?? '')) !== '') {
                    $values['impostos_escritura_proprio'] = true;
                }
                $copied[] = FundingSimulationMap::create(array_merge($values, [
                    'proposal_id' => $proposal->id,
                    'scenario_index' => $baseIndex,
                    'scenario_name' => $first->scenario_name,
                    'scenario_type' => $first->scenario_type,
                    'scenario_key' => null,
                    'impostos_escritura_comum' => $common,
                    'bank_name' => $fine->offer_label,
                    'source_bank_fine_id' => $fine->id,
                ]));
            }
        }

        return [
            'ids' => $fines->pluck('id')->all(),
            // As colunas copiadas para o base, na forma de scenariosFor(): o editor
            // junta-as ao seu separador base ANTES de adotar a versão nova, ou o
            // autosave seguinte (com essa versão) apagava-as (revisão A r4 MED).
            'columns' => array_map(fn ($row) => [
                'scenario_type' => $row->scenario_type,
                'bank' => \Illuminate\Support\Arr::except($row->fresh()->getAttributes(), [
                    'id', 'proposal_id', 'scenario_index', 'scenario_name', 'scenario_type', 'scenario_key',
                    'impostos_escritura_comum', 'created_at', 'updated_at',
                ]),
            ], $copied),
        ];
    }

    /** LF-1524 — o tamanho máximo de uma FINE carregada, em KB (regra `max` do Laravel). */
    private static function fineMaxUploadKb(): int
    {
        return max(1, (int) config('services.fine.max_upload_mb', 40)) * 1024;
    }

    private static function fineTooLargeMessage(): string
    {
        return 'A FINE não pode exceder ' . max(1, (int) config('services.fine.max_upload_mb', 40)) . ' MB.';
    }

    /**
     * FINE auto-analysis (Phase 1): accept an uploaded FINE PDF for a bank row of
     * the Mapa de Simulações, run it through the extraction service, store the
     * file + extracted JSON + per-field confidence + raw model response, and
     * return the prefill suggestion. Nothing is written onto the map here, and —
     * since HIGH-1 of the #187 review — nothing is submitted to the client either:
     * NO BankFine is created. The GC reviews the suggestion and, on confirm,
     * submitAnalysedFine both applies the values and publishes the FINE.
     */
    public function analyzeFine(Request $request, $id)
    {
        // Feature flag — inert until FINE_EXTRACTION_ENABLED is on.
        if (! config('services.fine.enabled')) {
            abort(404);
        }

        // MED-3 (#187 review): analysing is a bank-manager action, so it uses the
        // SAME gate as uploadFine/deleteFine — the Gestora de Crédito (the intended
        // user per #185) is in this set. It used to require canEditProposal
        // 'simulation_map' (CreditManager/CEO only), so the GC got a 403 on the very
        // button rendered for her.
        $this->checkBankManagerAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        // ...but the role gate alone is not enough: a GC may only act on HER
        // processes (#185, LF-100071). Same per-process scope as uploadFine.
        $this->assertBankManagerProcessScope($proposal);
        $this->assertNotRgpdWithdrawn($proposal);

        $validated = $request->validate([
            // LF-1524 — FINE_MAX_UPLOAD_MB (era 20 MB fixo; uma FINE de 87 páginas
            // digitalizada a 150 dpi tem ~30 MB).
            'fine' => 'required|file|mimes:pdf|max:' . self::fineMaxUploadKb(),
            'scenario_index' => 'nullable|integer|min:0',
            'bank_name' => 'nullable|string|max:255',
            // Same linkage as uploadFine: when the analysed column maps to a known
            // BankContact the frontend sends its id; free-text bank columns send none.
            'bank_contact_id' => ['nullable', 'integer', 'exists:bank_contacts,id'],
            // LF-1108 — upload único, sem coluna de destino: o frontend manda as
            // colunas do mapa e a resposta devolve a MAIS PROVÁVEL (mutuante da
            // FINE × BankNameMatcher) para pré-selecionar no dropdown de revisão.
            'bank_options' => ['nullable', 'array', 'max:50'],
            'bank_options.*' => ['nullable', 'string', 'max:255'],
        ], [
            // Without these the generic message surfaces the raw field name
            // ("O campo "fine" deve ser…"). uploadFine already words its own.
            'fine.required' => 'A FINE é obrigatória.',
            'fine.file' => 'A FINE tem de ser um ficheiro PDF.',
            'fine.mimes' => 'A FINE tem de ser um ficheiro PDF.',
            'fine.max' => self::fineTooLargeMessage(),
        ]);

        $file = $request->file('fine');

        // HIGH-1 (#187 review): ANALYSING MUST NOT PUBLISH. This endpoint only
        // extracts and previews — it creates NO BankFine, so nothing here reaches
        // the client (BankChoiceController::finesByBank and the client-report email
        // are both driven by BankFine rows). A GC can analyse several candidate
        // FINEs to compare them without any of them being sent to the client. The
        // actual submission is a separate, explicit step: submitAnalysedFine below,
        // reached only by confirming the review dialog.
        //
        // The PDF is stored on the PRIVATE disk (LF-100074) at fines/{proposal_id}
        // — the exact place a submitted FINE lives — so that submitAnalysedFine can
        // promote it into a BankFine with no second copy. Until that promotion the
        // file is unreferenced by any BankFine, so no route can stream it.
        [$storedPath, $extraction] = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($file, $proposal, $validated) {
            $storedPath = $file->store(self::finesDirectory($proposal), self::FINE_DISK);

            $extraction = FineExtraction::create([
                'proposal_id' => $proposal->id,
                'scenario_index' => $validated['scenario_index'] ?? 0,
                'bank_name' => $validated['bank_name'] ?? null,
                'original_filename' => $file->getClientOriginalName(),
                'stored_path' => $storedPath,
                'status' => 'processing',
                'created_by' => Auth::id(),
            ]);

            return [$storedPath, $extraction];
        });

        try {
            $service = app(\App\Services\Fine\FineExtractionService::class);
            // LF-100212 — o montante pedido (o mesmo que semeia «Valor do
            // empréstimo» no mapa): um montante da FINE muito diferente deixa uma nota.
            $funding = $proposal->proposalDetails instanceof FundingProposal ? $proposal->proposalDetails : null;
            // Um loan_capital 0 é «não preenchido», não um pedido de 0 €.
            $result = $service->extractFromPdf(Storage::disk(self::FINE_DISK)->path($storedPath), [
                'loan_amount' => (float) ($funding?->loan_capital ?? 0) > 0 ? $funding->loan_capital : $funding?->requested_capital,
                // Os intervalos plausíveis dependem do tipo de crédito.
                'financing_type' => $funding?->financing_type,
            ]);

            // The client can withdraw consent while the model is still reading
            // the PDF (LF-100183). The purge then clears this row and stamps
            // purged_at, and every later purge skips a stamped row — so writing
            // the result blindly would put the client's name, NIF and rates back
            // for good. The row lock orders this write against the purge's
            // update: whichever commits second sees the other's result.
            $written = \Illuminate\Support\Facades\DB::transaction(function () use ($extraction, $result, $proposal) {
                // Primeiro o processo, na mesma ordem do withdraw(): uma linha
                // criada depois da varredura não tem purged_at, e só a etapa
                // relida debaixo deste bloqueio diz que o processo foi retirado.
                if (Proposal::whereKey($proposal->id)->lockForUpdate()->value('stage') === 'Recusado RGPD') {
                    return false;
                }

                $row = FineExtraction::whereKey($extraction->id)->lockForUpdate()->first();
                if (! $row || $row->purged_at) {
                    return false;
                }

                $row->update([
                    'status' => 'completed',
                    'extracted' => $result['extracted'],
                    'confidence' => $result['confidence'],
                    'mapped' => $result['mapped'],
                    // Um bloco por cenário descrito na FINE (LF-343).
                    'scenarios' => $result['scenarios'] ?? [],
                    'raw_response' => $result['raw_response'],
                    // LF-100612 — quem leu: fireworks, azure ou azure_fallback.
                    'ai_provider' => $result['ai_provider'] ?? null,
                ]);

                return true;
            });

            if (! $written) {
                if (Storage::disk(self::FINE_DISK)->exists($storedPath)) {
                    Storage::disk(self::FINE_DISK)->delete($storedPath);
                }

                return response()->json([
                    'success' => false,
                    'message' => 'O consentimento RGPD deste processo foi retirado: a FINE analisada foi apagada.',
                ], 422);
            }

            $extraction->refresh();

            return response()->json([
                'success' => true,
                // The frontend hands this back to submitAnalysedFine on confirm.
                'extraction_id' => $extraction->id,
                'mapped' => $result['mapped'],
                'scenarios' => $result['scenarios'] ?? [],
                // O cenário que a extração identificou: valor pré-selecionado do
                // seletor de cenário do diálogo (LF-100181). NULL = não
                // identificado, e aí a GC escolhe.
                'detected_scenario_type' => self::detectedScenarioType($extraction->fresh()),
                // LF-100380 — a finalidade que a FINE indica («Aquisição e
                // obras»): pré-preenche o nome do novo cenário de comparação
                // quando o banco já tem FINE neste cenário.
                'fine_purpose' => self::finePurpose($result['extracted'] ?? []),
                'confidence' => $result['confidence'],
                'extracted' => $result['extracted'],
                // De onde veio o texto (text|ocr|vision): o diálogo de revisão avisa a GC para confirmar com o documento.
                'source' => $result['source'] ?? 'text',
                // LF-1524 — páginas lidas / total: com menos do que o total, o
                // diálogo diz «Só foram lidas as páginas 1–N de M». null = um
                // resultado sem esta informação (nada a dizer).
                'coverage' => $result['coverage'] ?? null,
                'low_confidence_threshold' => (float) config('services.fine.low_confidence_threshold', 0.7),
            ] + $this->fineBankMismatch($result['extracted'] ?? [], $validated['bank_name'] ?? null)
              + $this->fineBankSuggestion($result['extracted'] ?? [], $validated['bank_options'] ?? []));
        } catch (\Throwable $e) {
            Log::error('FINE extraction failed', [
                'proposal_id' => $proposal->id,
                'extraction_id' => $extraction->id,
                'error' => $e->getMessage(),
            ]);

            // HIGH-2 (#187 review): a failed extraction persists NOTHING that could
            // be retried into a duplicate. No BankFine was created, and the stored
            // PDF is removed here so repeated failed analyses of the same file don't
            // pile up unreferenced copies on the private disk.
            if (Storage::disk(self::FINE_DISK)->exists($storedPath)) {
                Storage::disk(self::FINE_DISK)->delete($storedPath);
            }
            // Guarded like the success path: the error message can cite the
            // client's file name, and a purged row must stay empty.
            FineExtraction::whereKey($extraction->id)
                ->whereNull('purged_at')
                ->update([
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                    'stored_path' => null,
                    // LF-100612 — quem falhou por último (o recurso, se o houve).
                    // (rescue: um duplo de teste do serviço não conhece o método.)
                    'ai_provider' => isset($service) ? rescue(fn () => $service->providerUsed(), null, false) : null,
                ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Não foi possível analisar a FINE.',
            ], 422);
        }
    }

    /**
     * LF-100130 — «Cancelar» no diálogo de revisão da FINE analisada. A análise
     * grava o PDF e a FineExtraction ANTES da confirmação; sem isto o ficheiro
     * ficava no disco privado para sempre. Mesma autorização do analyzeFine.
     * Idempotente: cancelar uma extração já cancelada responde 200.
     */
    public function cancelAnalysedFine(Request $request, $id, $extractionId)
    {
        if (! config('services.fine.enabled')) {
            abort(404);
        }

        $this->checkBankManagerAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        $this->assertBankManagerProcessScope($proposal);

        $extraction = FineExtraction::where('id', $extractionId)
            ->where('proposal_id', $proposal->id)
            ->firstOrFail();

        if ($extraction->status === FineExtraction::STATUS_CANCELLED || $extraction->purged_at !== null) {
            return response()->json(['success' => true]);
        }

        // A extração ainda corre: apagar agora o ficheiro deixaria o fim da corrida
        // reescrever a linha como «completed» sem stored_path (o expurgo salta-a).
        if ($extraction->status === 'processing') {
            return response()->json([
                'success' => false,
                'message' => 'A análise ainda está a decorrer; tente cancelar dentro de instantes.',
            ], 409);
        }

        if ($extraction->isApplied()) {
            return response()->json([
                'success' => false,
                'message' => 'Esta FINE já foi submetida e não pode ser cancelada aqui.',
            ], 409);
        }

        if (! $extraction->discardUnapplied(FineExtraction::STATUS_CANCELLED)) {
            Log::warning('FINE cancel: could not delete the stored file', [
                'proposal_id' => $proposal->id,
                'extraction_id' => $extraction->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Não foi possível apagar o ficheiro da FINE analisada.',
            ], 500);
        }

        return response()->json(['success' => true]);
    }

    /**
     * O banco que a própria FINE identifica (Secção 1 — Mutuante) contra a coluna
     * do Mapa de Simulações a partir da qual a análise foi lançada.
     *
     * O mutuante_nome já era extraído e deitado fora: uma FINE do BPI analisada
     * na coluna da CGD passava sem um único sinal, e a oferta vinculativa acabava
     * debaixo do nome errado no mapa, no PDF e na página do cliente. Isto devolve
     * só o aviso — a decisão continua da GC (há trocas intencionais), por isso o
     * "Aplicar" nunca é bloqueado.
     *
     * A comparação é CANÓNICA (BankNameMatcher, o mesmo comparador da página de
     * escolha de banco do cliente): "Banco Santander Totta, S.A." e a coluna
     * "SANTANDER" são o mesmo banco e não devem gerar aviso.
     *
     * Cala-se sempre que não tem a certeza — mutuante_nome ilegível, coluna sem
     * nome, ou a pseudo-coluna "ATUAL" (o empréstimo atual do cliente numa
     * Transferência, que não é uma coluna de banco). Um aviso que aparece a toda
     * a hora ensina a GC a ignorá-lo no dia em que está certo.
     *
     * @param  array  $extracted  o bloco 'extracted' da extração
     * @return array{fine_bank_name: ?string, bank_mismatch: bool}
     */
    private function fineBankMismatch(array $extracted, ?string $columnBankName): array
    {
        // O mapper devolve ['mutuante_nome' => ['value' => ..., 'raw' => ...]];
        // extrações anteriores (e stubs) trazem o valor em bruto.
        $fineBank = $extracted['mutuante_nome'] ?? null;
        if (is_array($fineBank)) {
            $fineBank = $fineBank['value'] ?? null;
        }
        $fineBank = is_scalar($fineBank) ? trim((string) $fineBank) : '';

        return [
            'fine_bank_name' => $fineBank !== '' ? $fineBank : null,
            'bank_mismatch' => BankNameMatcher::conflicts($fineBank, $columnBankName),
        ];
    }

    /**
     * LF-1108 — o banco MAIS PROVÁVEL para a FINE, escolhido entre as colunas do
     * Mapa de Simulações que o frontend enviou (upload único, sem coluna de
     * destino). O mutuante extraído (Secção 1) é comparado canonicamente
     * (BankNameMatcher) com cada coluna; a primeira que designa o MESMO banco é
     * a sugestão. A coluna do empréstimo ATUAL nunca é sugerida — nem a
     * pseudo-coluna «ATUAL» nem uma renomeada tipo "BCP ATUAL" (revisão 28/08:
     * a mesma regra do token "atual" de BankNameMatcher::isCurrentLoan(),
     * partilhada com o FineReportWriter e com o editor JS) — é o empréstimo
     * atual do cliente numa Transferência, não um banco.
     *
     * suggested_bank = null é o sinal de baixa confiança: mutuante ilegível, ou
     * um banco sem coluna no mapa. O dropdown de revisão fica então sem
     * pré-seleção e a GC escolhe à mão — a decisão é sempre dela.
     *
     * @param  array  $extracted  o bloco 'extracted' da extração
     * @param  array<int, ?string>  $options  as colunas do mapa
     * @return array{suggested_bank: ?string}
     */
    private function fineBankSuggestion(array $extracted, array $options): array
    {
        $fineBank = $extracted['mutuante_nome'] ?? null;
        if (is_array($fineBank)) {
            $fineBank = $fineBank['value'] ?? null;
        }
        $fineBank = is_scalar($fineBank) ? trim((string) $fineBank) : '';

        if ($fineBank === '') {
            return ['suggested_bank' => null];
        }

        foreach ($options as $option) {
            $option = is_scalar($option) ? trim((string) $option) : '';
            if ($option === '' || BankNameMatcher::isCurrentLoan($option)) {
                continue;
            }
            if (BankNameMatcher::matches($fineBank, $option)) {
                return ['suggested_bank' => $option];
            }
        }

        return ['suggested_bank' => null];
    }

    /**
     * Seguro de vida do Mapa de Simulações — SEMPRE o nosso (Excel linha 340 /
     * LF-100079: "O campo do seguro de vida da FINE não será tido em conta,
     * sendo que o seguro de vida aplicado é o nosso").
     *
     * Corre a simulação Vida Habitação da Real Vida com a data de nascimento
     * dos titulares do processo, o montante e o prazo da coluna do banco, e
     * devolve o prémio MENSAL já formatado para a célula do mapa. Sem os dados
     * necessários (ou com o simulador indisponível) devolve 422 com a razão — a
     * célula fica em branco para a GC preencher à mão, nunca com o valor do banco.
     */
    public function quoteLifeInsurance(Request $request, $id)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        if (! $this->canEditProposal($proposal, 'simulation_map')) {
            abort(403, 'Não tem permissão para editar mapas de simulação.');
        }

        $validated = $request->validate([
            'loan_amount' => 'required|string',
            // A linha "Duração" do mapa. É suposto estar em ANOS (é o que a
            // extração da FINE lá escreve), mas os mapas preenchidos à mão antes
            // disso têm MESES — daí a normalização abaixo em vez de um cast.
            'duracao' => 'required|string',
            'spread' => 'nullable|string',
            'euribor' => 'nullable|string',
        ]);

        $capital = \App\Services\Fine\FineFieldMapper::parseNumber($validated['loan_amount']);
        // Meses ou anos, o simulador recebe sempre ANOS (validação #190: 480
        // meses iam como 480 anos e o segurador recusava tudo).
        $termYears = \App\Services\Fine\FineFieldMapper::durationToYears(
            $validated['duracao'],
            \App\Services\Insurance\RealVidaHabitacaoSimulator::MAX_TERM_YEARS
        );
        // LF-1529: the map's «TAN» row travels as `euribor` but is the whole
        // rate; the insurer gets it split as Euribor + spread within its limits.
        $rates = \App\Services\Insurance\RealVidaHabitacaoSimulator::ratesFor(
            \App\Services\Fine\FineFieldMapper::parsePercent($validated['euribor'] ?? null),
            \App\Services\Fine\FineFieldMapper::parsePercent($validated['spread'] ?? null)
        );

        // Revisão L-19 (LF-100211): com a leitura estrita, uma Duração com dois
        // números («35 anos (420 meses)») dá null e o simulador respondia «Falta
        // a duração», com a célula preenchida. Diz o que corrigir.
        if ($termYears === null && preg_match_all('/\d+(?:[.,]\d+)?/', (string) $validated['duracao']) > 1) {
            return response()->json([
                'success' => false,
                'message' => 'A duração tem mais do que um valor — corrige a célula (ex.: 30).',
            ], 422);
        }

        $proposal->loadProposalDetails();
        $holders = $proposal->proposalDetails?->accountHolders;
        $first = $holders?->firstWhere('first_holder', true) ?? $holders?->first();
        $second = $holders?->first(fn ($h) => $h->id !== ($first->id ?? null));

        $birth = fn ($holder) => ($holder && ! empty($holder->birth_date)) ? (string) $holder->birth_date : null;

        // LF-100418 — a mensagem diz QUEM não tem a data e onde se preenche.
        // Era «O processo não tem a data de nascimento do titular», sem nome:
        // num processo de dois titulares a GC não sabia qual abrir. Se o 2.º
        // também não a tiver, diz-se já, para não haver uma segunda volta.
        // LF-100439 — o 2.º titular sem data também recusa. Antes só o 1.º
        // contava: ia `birth_date_2 = null` ao simulador, que cota UMA pessoa
        // (numPessoas = 1), e a GC recebia o prémio de um crédito de duas
        // pessoas como se fosse só de uma, sem aviso nenhum.
        $who = fn ($holder, string $ordinal) => trim((string) ($holder->name ?? '')) !== ''
            ? "do {$ordinal} titular (".trim((string) $holder->name).')'
            : "do {$ordinal} titular";
        $missing = [];
        if (! $birth($first)) {
            $missing[] = $who($first, '1.º');
        }
        if ($second && ! $birth($second)) {
            $missing[] = $who($second, '2.º');
        }

        if ($missing !== []) {
            $message = count($missing) === 1
                ? 'Falta a data de nascimento '.$missing[0].'. Preencha-a em «Editar» no cartão do titular'
                : 'Faltam as datas de nascimento '.implode(' e ', $missing).'. Preencha-as em «Editar» no cartão de cada titular';

            return response()->json([
                'success' => false,
                'message' => $message.' e simule de novo, ou preencha o seguro de vida à mão.',
            ], 422);
        }

        try {
            $quote = app(\App\Services\Insurance\RealVidaHabitacaoSimulator::class)->quoteMonthly([
                'birth_date_1' => $birth($first),
                'birth_date_2' => $birth($second),
                'capital' => $capital,
                'term_years' => (int) ($termYears ?? 0),
                'spread' => $rates['spread'],
                'euribor' => $rates['euribor'],
                // LF-1145: as coberturas (ITP 60%, Doenças Graves) e a
                // actualização do capital vêm das Configurações Gerais — sem
                // elas o SOAP cotava só Morte + IAD com o capital fixo, metade
                // do que as GCs simulavam à mão para o mesmo cliente.
            ] + \App\Models\GeneralSetting::lifeQuoteOptions());
        } catch (\RuntimeException $e) {
            // MED-2 (#190 review): as nossas mensagens de validação — dados em
            // falta, prazo fora do intervalo, ou a recusa de negócio que o
            // segurador explicou — são escritas para a GC ler e podem sair.
            Log::warning('Simulação de seguro de vida recusada', [
                'proposal_id' => $proposal->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Não foi possível simular o seguro de vida.',
            ], 422);
        } catch (\Throwable $e) {
            // Falha de transporte: a mensagem traz o CORPO da resposta do
            // segurador (páginas de erro, SOAP faults, hostnames internos). Fica
            // no log; ao browser vai um texto fixo.
            Log::warning('Simulação de seguro de vida falhou (transporte)', [
                'proposal_id' => $proposal->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'O simulador da Real Vida não respondeu. Preencha o valor do nosso seguro à mão.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'value' => \App\Services\Fine\FineFieldMapper::formatMoneyPt($quote['monthly']),
            'monthly' => $quote['monthly'],
            // Prémio ANUAL do 1.º ano e o que está coberto — o valor é uma
            // estimativa (a Real Vida recalcula todos os anos com a idade e o
            // capital em dívida) e o mapa/PDF dizem-no.
            'annual' => $quote['annual'],
            'coverages' => $quote['coverages_label'] ?? null,
            'estimated' => true,
            'source' => \App\Services\Insurance\RealVidaHabitacaoSimulator::SOURCE,
            'holders' => $birth($second) ? 2 : 1,
        ]);
    }

    /**
     * LF-1163 — Impostos de escritura (IMT + Imposto do Selo) de UMA coluna do
     * Mapa de Simulações, a partir do Valor de Aquisição, do Valor do
     * empréstimo e da Duração dessa coluna.
     *
     * Não há aqui segunda tabela nem segundo algoritmo: é
     * CreditSimulatorService::deedTaxesBreakdown(), com os escalões e as taxas
     * em vigor em Administração → Simulador de Crédito (apply()), exatamente o
     * que o simulador público mostra ao cliente. O valor só pré-preenche a
     * célula; a GC pode sempre escrever outro por cima.
     *
     * Pressupostos, devolvidos para o ecrã os dizer: IMT de habitação própria
     * e permanente no Continente (a única tabela que o simulador tem — 2.ª
     * habitação, IMT Jovem e regiões autónomas não são considerados), e numa
     * Transferência não há compra a tributar (só o Selo do crédito).
     */
    public function quoteDeedTaxes(Request $request, $id)
    {
        $this->checkAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        if (! $this->canEditProposal($proposal, 'simulation_map')) {
            abort(403, 'Não tem permissão para editar mapas de simulação.');
        }

        $validated = $request->validate([
            'valor_aquisicao' => 'nullable|string|max:64',
            // Nullable on purpose (#697 validation, F3): an empty cell gets the
            // readable refusal below, not «O campo "duracao" é obrigatório.».
            'loan_amount' => 'nullable|string|max:64',
            'duracao' => 'nullable|string|max:64',
        ]);

        $proposal->loadProposalDetails();
        $financingType = self::deedTaxFinancingType($proposal->proposalDetails?->financing_type);

        // Crédito Pessoal e Crédito ao Consumo (André, 23/10): não há escritura
        // de imóvel, logo não há impostos de escritura a calcular — nem os da
        // compra, com valor de aquisição preenchido ou não. A célula fica para a GC.
        if ($financingType === null) {
            return response()->json([
                'success' => false,
                'no_deed' => true,
                'message' => 'Num ' . \App\Support\FinancingType::label($proposal->proposalDetails?->financing_type)
                    . ' não há escritura de imóvel: os impostos de escritura não se calculam.',
            ], 422);
        }

        $loan = \App\Services\Fine\FineFieldMapper::parseMoney($validated['loan_amount'] ?? null);
        $acquisition = \App\Services\Fine\FineFieldMapper::parseMoney($validated['valor_aquisicao'] ?? null);
        $years = \App\Services\Fine\FineFieldMapper::durationToYears($validated['duracao'] ?? null);

        if ($loan === null || $loan <= 0 || $years === null) {
            return response()->json([
                'success' => false,
                'message' => 'Para calcular os impostos a coluna precisa do Valor do empréstimo e da Duração.',
            ], 422);
        }

        $quote = \App\Services\CreditSimulatorService::deedTaxesQuote($loan, $acquisition, $years, $financingType);

        return response()->json([
            'success' => true,
            'value' => \App\Services\Fine\FineFieldMapper::formatMoneyPt($quote['total']),
        ] + $quote + [
            'source' => \App\Services\CreditSimulatorService::DEED_TAXES_SOURCE,
        ]);
    }

    /**
     * O tipo de financiamento do processo, na linguagem do simulador (André,
     * 23/10):
     *  - Transferência: sem compra a tributar, só o Selo do crédito; os textos
     *    livres antigos («Transferência BBVA») contam como Transferência;
     *  - Financiamento a 100%: é a «Medida 100%» do simulador (LF-14 / LF-100235:
     *    ficam de fora exatamente o IMT e o Selo da aquisição, o Selo do crédito
     *    mantém-se);
     *  - Crédito Pessoal e Crédito ao Consumo (Empresarial): sem imóvel nem
     *    escritura — `null`, nada a calcular;
     *  - o resto é aquisição.
     */
    public static function deedTaxFinancingType(?string $processFinancingType): ?string
    {
        // Sem imóvel, sem escritura: a mesma lista que dispensa os documentos
        // do imóvel (FinancingType::WITHOUT_PROPERTY, LF-1460).
        if (! \App\Support\FinancingType::involvesProperty($processFinancingType)) {
            return null;
        }

        $type = mb_strtolower(trim((string) $processFinancingType));

        return match (true) {
            str_starts_with($type, 'transfer') => \App\Services\CreditSimulatorService::FINANCING_TRANSFER,
            $type === 'financiamento a 100%' => \App\Services\CreditSimulatorService::FINANCING_MEASURE_100,
            default => \App\Services\CreditSimulatorService::FINANCING_ACQUISITION,
        };
    }

    /**
     * Promote an analysed FINE into a submitted FINE (BankFine) — the SUBMIT half
     * that analyzeFine deliberately does not do (HIGH-1 #187 review).
     *
     * Reached only when the GC confirms the review dialog, so publishing to the
     * client is always an explicit act. Idempotent and de-duplicated so a
     * double-click, or re-analysing then submitting again for the same bank AND
     * scenario, never produces two client download links / two email attachments
     * (HIGH-2).
     *
     * The de-dup key includes the SCENARIO (LF-100181). A bank offering three
     * rate scenarios sends three FINEs, one per scenario; keyed on the bank alone
     * the second submission deleted the first one's row and its file.
     *
     * LF-100380: bank + scenario is no longer enough to delete anything. The same
     * bank can send two offers with the same rate type (CGD «aquisição» and
     * «aquisição + obras»); when the slot is taken the GC chooses in the dialog
     * — replace one specific FINE, or add a new named offer — and a request
     * without that choice gets a 409 listing the FINEs already there.
     */
    public function submitAnalysedFine(Request $request, $id)
    {
        if (! config('services.fine.enabled')) {
            abort(404);
        }

        $this->checkBankManagerAccess();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);
        // Publishing a FINE to the client is scoped to the GC's own processes,
        // exactly like uploadFine (#185).
        $this->assertBankManagerProcessScope($proposal);
        $this->assertNotRgpdWithdrawn($proposal);

        $validated = $request->validate([
            'extraction_id'   => ['required', 'integer'],
            'bank_contact_id' => ['nullable', 'integer', 'exists:bank_contacts,id'],
            'bank_name'       => ['nullable', 'string', 'max:255'],
            // Um dos cinco cenários de taxa (LF-343), ou ausente/NULL quando a
            // extração não identificou nenhum. A GC confirma-o no diálogo.
            'scenario_type'   => ['nullable', 'string', \Illuminate\Validation\Rule::in(\App\Support\SimulationScenarioType::keys())],
            // LF-100380 — o que fazer quando este banco JÁ tem FINE neste
            // cenário: substituir UMA delas (replace_fine_id) ou juntar uma
            // oferta nova com o seu nome (offer_label). Ausente = não há
            // conflito; havendo, a resposta é 409 e nada é apagado.
            // «main» = a oferta principal do banco, quando o lugar só tem ofertas a mais.
            'fine_action'     => ['nullable', 'string', \Illuminate\Validation\Rule::in(['replace', 'new_offer', 'main', 'new_scenario'])],
            'replace_fine_id' => ['nullable', 'integer', 'required_if:fine_action,replace'],
            'offer_label'     => ['nullable', 'string', 'max:' . \App\Models\BankFine::OFFER_LABEL_MAX, 'required_if:fine_action,new_offer'],
            // LF-1467 — «Novo cenário»: outro caso (montante / finalidade) do
            // mesmo tipo de taxa. O nome é o do separador do mapa.
            'scenario_name'   => ['nullable', 'string', 'max:' . \App\Models\BankFine::OFFER_LABEL_MAX, 'required_if:fine_action,new_scenario'],
            // O cenário EXTRA onde esta FINE entra (um «Novo cenário» criado
            // antes); ausente = o cenário de sempre do tipo.
            'scenario_key'    => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
        ], [
            'scenario_type.in' => 'Cenário inválido.',
            'fine_action.in' => 'Escolha substituir a FINE existente, juntar uma coluna neste cenário ou criar um novo cenário.',
            'replace_fine_id.required_if' => 'Escolha a FINE a substituir.',
            'offer_label.required_if' => 'Dê um nome à nova coluna.',
            'offer_label.max' => 'O nome da nova coluna pode ter até ' . \App\Models\BankFine::OFFER_LABEL_MAX . ' caracteres.',
            'scenario_name.required_if' => 'Dê um nome ao novo cenário.',
            'scenario_name.max' => 'O nome do novo cenário pode ter até ' . \App\Models\BankFine::OFFER_LABEL_MAX . ' caracteres.',
        ]);

        // Scope the extraction to THIS proposal, and require a completed analysis:
        // you cannot submit another process's file, nor one whose extraction failed
        // (that file was already deleted).
        $extraction = FineExtraction::where('id', $validated['extraction_id'])
            ->where('proposal_id', $proposal->id)
            ->where('status', 'completed')
            ->firstOrFail();

        $storedPath = $extraction->stored_path;
        if (! $storedPath || ! Storage::disk(self::FINE_DISK)->exists($storedPath)) {
            return response()->json([
                'success' => false,
                'message' => 'O ficheiro analisado já não está disponível. Analise a FINE novamente.',
            ], 422);
        }

        // Resolve the bank exactly like uploadFine: a known BankContact keeps its
        // canonical name; a free-text column keeps the typed bank_name.
        $bank = !empty($validated['bank_contact_id'])
            ? \App\Models\BankContact::find($validated['bank_contact_id'])
            : null;
        // LF-100380 (revisão r10 F1): como no uploadFine, uma coluna sem
        // contacto exato («CGD – AQUISIÇÃO», «CGD HABITAÇÃO») é do banco que o
        // nome designa. Sem isto, a FINE caía noutro «lugar» que as FINEs já
        // submetidas do mesmo banco e a escolha substituir/novo cenário nunca
        // era pedida.
        if (! $bank && ! empty($validated['bank_name']) && ! \App\Support\BankNameMatcher::isCurrentLoan($validated['bank_name'])) {
            $bank = \App\Models\BankContact::orderBy('id')->get(['id', 'bank_name'])
                ->first(fn ($bc) => \App\Support\BankNameMatcher::matches($bc->bank_name, $validated['bank_name']));
        }
        $bankName = $bank?->bank_name ?? ($validated['bank_name'] ?? $extraction->bank_name);

        // The scenario the GC confirmed in the dialog; when the request carries
        // none, fall back to what the extraction detected, so submitting without
        // touching the selector still files the FINE under the right scenario.
        $scenarioType = array_key_exists('scenario_type', $validated)
            ? $validated['scenario_type']
            : self::detectedScenarioType($extraction);

        // Idempotent: this exact analysed file is already a submitted FINE (e.g. a
        // double-click). Return it rather than deleting-then-recreating, which would
        // delete the file out from under the new row.
        $already = \App\Models\BankFine::where('proposal_id', $proposal->id)
            ->where('path', $storedPath)
            ->first();
        if ($already) {
            return response()->json(['success' => true, 'bank_fine' => $this->finePayload($proposal, $already)]);
        }

        // LF-100380 — coincidir banco + cenário já não chega para apagar uma
        // FINE: «aquisição» e «aquisição + obras» da CGD são duas ofertas com o
        // mesmo tipo de taxa, e a segunda apagava a primeira. Quem decide é a
        // GC, no diálogo: substituir UMA FINE concreta, ou criar uma oferta a
        // mais com o seu nome. Sem essa escolha, 409 e nada muda.
        //
        // A decisão lê o lugar DEBAIXO do bloqueio do processo
        // (writeUnlessRgpdWithdrawn), como o de-dup antigo: dois envios ao
        // mesmo tempo não podem ver ambos o lugar vazio, nem substituir ambos
        // a mesma FINE.
        $action = $validated['fine_action'] ?? null;
        // O nome da oferta parte do cabeçalho da coluna que a GC escolheu
        // («CGD»), o mesmo que o diálogo mostra — não do nome registado do
        // contacto («Caixa Geral de Depósitos»).
        // Só quando esse cabeçalho é mesmo do banco resolvido (revisão r4 F6).
        $labelBank = trim((string) ($validated['bank_name'] ?? '')) !== ''
            && \App\Support\BankNameMatcher::matches($validated['bank_name'], $bankName)
            ? $validated['bank_name'] : $bankName;
        $existingPayload = fn ($slot) => $slot->map(fn ($f) => [
            'id' => $f->id,
            'offer_label' => $f->offer_label,
            'original_name' => $f->original_name,
        ])->values();

        // Substituir continua a ser o comportamento de antes, mas só para a
        // FINE escolhida: a linha e o ficheiro (privado + qualquer cópia pública
        // antiga) saem, sem órfãos nem links velhos para o cliente.
        // LF-100233 — ids das FINEs que este envio substitui: as colunas do mapa
        // que lhes apontavam passam para a nova (aqui e no frontend, que devolve
        // o estado dele no próximo autosave).
        $replacedIds = [];
        $createdScenario = null;
        // LF-1467: o cenário EXTRA onde esta FINE entra (null = o de sempre).
        // «Novo cenário» abre um cenário próprio: chave nova, e a FINE é a
        // principal do banco nele — não há lugar a partilhar com ninguém.
        $targetKey = $validated['scenario_key'] ?? null;
        $newScenario = $action === 'new_scenario';
        $result = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $bank, $bankName, $labelBank, $scenarioType, $storedPath, $extraction, $action, $validated, $existingPayload, &$replacedIds, $targetKey, $newScenario, &$createdScenario) {
            // The slot, read under the process lock; the rules that decide what
            // this FINE does in it are shared with the manual upload.
            // LF-1467: entrar num cenário extra que o mapa gravado não tem (apagado,
            // ou inventado) deixava a FINE sem cenário nenhum: recusa-se.
            if (! $newScenario && $targetKey !== null
                && ! \App\Models\FundingSimulationMap::where('proposal_id', $proposal->id)->where('scenario_key', $targetKey)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Esse cenário já não existe no mapa. Atualize a página e escolha outro separador.',
                ], 422);
            }
            if ($newScenario) {
                $targetKey = \Illuminate\Support\Str::lower((string) \Illuminate\Support\Str::ulid());
                $sameSlot = collect();
                $choice = ['offer_label' => null, 'replace' => collect()];
            } else {
                $sameSlot = $this->lockedFineSlot($proposal, $bank, $bankName, $scenarioType, null, $targetKey);
                $choice = self::fineSlotChoice($sameSlot, $action, $validated['replace_fine_id'] ?? null, $validated['offer_label'] ?? null, $labelBank);
            }
            if (isset($choice['refusal'])) {
                $refusal = $choice['refusal'];

                return response()->json(array_filter([
                    'success' => false,
                    'code' => $refusal['code'] ?? null,
                    'message' => $refusal['message'],
                    'existing' => isset($refusal['code']) ? $existingPayload($sameSlot) : null,
                ], fn ($v) => $v !== null), $refusal['status']);
            }
            $offerLabel = $choice['offer_label'];
            $replacedIds = $this->discardReplacedFines($choice['replace']);

            $bankFine = \App\Models\BankFine::create([
                'proposal_id'     => $proposal->id,
                'bank_contact_id' => $bank?->id,
                'bank_name'       => $bankName,
                'scenario_type'   => $scenarioType,
                'scenario_key'    => $targetKey,
                'offer_label'     => $offerLabel,
                'path'            => $storedPath,
                'original_name'   => $extraction->original_filename,
                'size'            => Storage::disk(self::FINE_DISK)->size($storedPath),
                'uploaded_by'     => Auth::id(),
            ]);

            if ($replacedIds) {
                \App\Models\FundingSimulationMap::where('proposal_id', $proposal->id)
                    ->whereIn('source_bank_fine_id', $replacedIds)
                    ->update(['source_bank_fine_id' => $bankFine->id]);
            }

            // LF-1467: o separador do «Novo cenário» nasce AQUI, na mesma transação
            // que a FINE — a chave sozinha, sem separador, deixava a FINE em
            // cenário nenhum até um autosave que podia nunca chegar.
            if ($newScenario) {
                $createdScenario = $this->createExtraScenarioTab($proposal, $bankFine, (string) $labelBank, (string) ($validated['scenario_name'] ?? ''));
            }

            return $bankFine;
        });

        // Uma recusa (409/422) decidida debaixo do bloqueio: nada foi escrito.
        if ($result instanceof \Illuminate\Http\JsonResponse) {
            return $result;
        }

        return response()->json([
            'success' => true,
            'bank_fine' => $this->finePayload($proposal, $result),
            'replaced_fine_ids' => $replacedIds,
            // LF-1467: o separador criado (nome final, sem repetidos) e a nova versão do mapa.
            'scenario' => $createdScenario,
        ]);
    }

    /**
     * LF-1467 — o separador de um «Novo cenário»: uma linha de mapa (a coluna do
     * banco, já ligada à FINE) com a chave e o nome. O nome é o que a GC deu,
     * com sufixo « (n)» se outro cenário extra do mesmo tipo (ou o base) já o
     * tem. Um processo sem mapa gravado leva também a linha do cenário base.
     * Locked: chamar dentro de writeUnlessRgpdWithdrawn.
     *
     * @return array{key:string, name:string, map_version:int, base_version:int}
     */
    private function createExtraScenarioTab(Proposal $proposal, \App\Models\BankFine $fine, string $bankColumn, string $requestedName): array
    {
        $taken = \App\Models\FundingSimulationMap::where('proposal_id', $proposal->id)
            ->whereNotNull('scenario_key')
            ->when(
                $fine->scenario_type !== null,
                fn ($q) => $q->where('scenario_type', $fine->scenario_type),
                fn ($q) => $q->whereNull('scenario_type')
            )
            ->pluck('scenario_name')
            ->map(fn ($n) => \App\Support\BankNameMatcher::normalize((string) $n))
            ->all();
        $unique = self::uniqueExtraScenarioName($requestedName, $fine->scenario_type, $taken);
        $column = $bankColumn !== '' ? $bankColumn : (string) $fine->bank_name;

        // A versão do mapa ANTES deste separador: o editor só adota a nova se o
        // seu token for esta. Com outro token (outra GC gravou entretanto), o
        // seu próximo autosave tem de continuar a dar 409 — adotar às cegas
        // apagava as colunas da outra GC (revisão A r2 HIGH-1).
        $baseVersion = (int) (\App\Models\FundingSimulationMap::where('proposal_id', $proposal->id)->max('id') ?? 0);
        $maxIndex = \App\Models\FundingSimulationMap::where('proposal_id', $proposal->id)->max('scenario_index');
        if ($maxIndex === null) {
            // Processo sem mapa gravado: grava-se também o cenário base do tipo
            // (a coluna do banco), senão a chave ficava órfã até ao 1.º autosave
            // e a FINE caía no base ao lado da principal (revisão A r2 LOW-1).
            \App\Models\FundingSimulationMap::create([
                'proposal_id' => $proposal->id,
                'scenario_index' => 0,
                'scenario_type' => $fine->scenario_type,
                'bank_name' => $column,
            ]);
            $maxIndex = 0;
        }
        \App\Models\FundingSimulationMap::create([
            'proposal_id' => $proposal->id,
            'scenario_index' => (int) $maxIndex + 1,
            'scenario_name' => $unique,
            'scenario_type' => $fine->scenario_type,
            'scenario_key' => $fine->scenario_key,
            'bank_name' => $column,
            'source_bank_fine_id' => $fine->id,
        ]);
        $version = (int) \App\Models\FundingSimulationMap::where('proposal_id', $proposal->id)->max('id');

        return ['key' => $fine->scenario_key, 'name' => $unique, 'map_version' => $version, 'base_version' => $baseVersion];
    }

    /**
     * LF-100380 — the live FINEs sharing a "slot" with a FINE of this bank in
     * this scenario: the same bank (its contact, or any name that designates
     * it canonically — free-text columns included), the same rate scenario,
     * and the same side of the current-loan column («BCP ATUAL» is never an
     * offer of BCP). Purged rows are records of deleted FINEs, not FINEs.
     * Locked for update: call it inside writeUnlessRgpdWithdrawn.
     */
    private function lockedFineSlot(Proposal $proposal, ?\App\Models\BankContact $bank, ?string $bankName, ?string $scenarioType, ?int $exceptId = null, ?string $scenarioKey = null)
    {
        return \App\Models\BankFine::where('proposal_id', $proposal->id)
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            // LF-1467: um cenário extra do mesmo tipo é outro lugar; sem chave,
            // o lugar de sempre (as FINEs anteriores têm todas chave NULL).
            ->when(
                $scenarioKey !== null,
                fn ($q) => $q->where('scenario_key', $scenarioKey),
                fn ($q) => $q->whereNull('scenario_key')
            )
            ->when(
                $scenarioType !== null,
                fn ($q) => $q->where('scenario_type', $scenarioType),
                fn ($q) => $q->whereNull('scenario_type')
            )
            ->whereNull('purged_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->filter(fn ($f) => (($bank && (int) $f->bank_contact_id === (int) $bank->id)
                || \App\Support\BankNameMatcher::matches($f->bank_name, (string) $bankName))
                && \App\Support\BankNameMatcher::isCurrentLoan($f->bank_name) === \App\Support\BankNameMatcher::isCurrentLoan((string) $bankName))
            ->values();
    }

    /**
     * LF-100380 — what a new FINE does in its slot, from the GC's choice:
     * `replace` one specific FINE (it keeps that FINE's offer name), add a
     * `new_offer` with its own name, or be the bank's main FINE (`main`, or no
     * choice) — allowed only while the slot has no main FINE. Returns
     * ['offer_label' => ?string, 'replace' => Collection] or, when refused,
     * ['refusal' => ['status' => int, 'message' => string, 'code' => ?string]].
     */
    private static function fineSlotChoice($sameSlot, ?string $action, $replaceFineId, ?string $offerLabelInput, string $labelBank): array
    {
        if ($action === 'replace') {
            $toReplace = $sameSlot->where('id', (int) $replaceFineId)->values();
            if ($toReplace->isEmpty()) {
                return ['refusal' => [
                    'status' => 422,
                    'code' => 'fine_conflict',
                    'message' => 'A FINE a substituir já não existe, ou não é deste banco neste cenário. Escolha de novo.',
                ]];
            }

            return ['offer_label' => $toReplace->first()->offer_label, 'replace' => $toReplace];
        }

        if ($action === 'new_offer') {
            $offerLabel = \App\Models\BankFine::offerColumnName($labelBank, $offerLabelInput);
            if ($offerLabel === null) {
                return ['refusal' => [
                    'status' => 422,
                    'message' => 'O nome do novo cenário de comparação tem de dizer mais do que o banco (ex.: «' . $labelBank . ' – Aquisição + obras»).',
                ]];
            }
            // Two offers with the same name would be two identical map columns.
            $taken = $sameSlot->contains(fn ($f) => \App\Support\BankNameMatcher::normalize($f->offer_label ?? $f->bank_name)
                === \App\Support\BankNameMatcher::normalize($offerLabel));
            if ($taken) {
                return ['refusal' => [
                    'status' => 422,
                    'message' => 'Já existe uma FINE deste banco com o nome «' . $offerLabel . '» neste cenário. Escolha «Substituir» ou dê outro nome.',
                ]];
            }

            return ['offer_label' => $offerLabel, 'replace' => collect()];
        }

        if ($sameSlot->contains(fn ($f) => $f->offer_label === null)) {
            return ['refusal' => [
                'status' => 409,
                'code' => 'fine_conflict',
                'message' => 'Este banco já tem uma FINE neste cenário. Escolha se a nova FINE a substitui ou se é um novo cenário de comparação.',
            ]];
        }

        return ['offer_label' => null, 'replace' => collect()];
    }

    /**
     * LF-100380 — delete the FINEs a new one replaces (row, private file and
     * any legacy public copy) and unlink the extraction that produced each,
     * as deleteFine does. Returns their ids, so the map columns that pointed
     * at them can be re-pointed to the new FINE (LF-100233).
     */
    private function discardReplacedFines($toReplace): array
    {
        $ids = [];
        foreach ($toReplace as $old) {
            $ids[] = $old->id;
            foreach ([self::FINE_DISK, 'public'] as $disk) {
                if ($old->path && Storage::disk($disk)->exists($old->path)) {
                    Storage::disk($disk)->delete($old->path);
                }
            }
            if ($old->path) {
                FineExtraction::where('stored_path', $old->path)->update(['stored_path' => null]);
            }
            $old->delete();
        }

        return $ids;
    }

    /**
     * LF-100380 — a finalidade do empréstimo que a extração leu, em texto curto,
     * ou NULL. Só sugere o nome de uma oferta; nunca vai para o mapa.
     */
    private static function finePurpose(array $extracted): ?string
    {
        $value = $extracted['finalidade'] ?? null;
        if (is_array($value)) {
            $value = $value['value'] ?? null;
        }
        $value = is_scalar($value) ? trim(preg_replace('/\s+/u', ' ', (string) $value)) : '';

        return $value === '' ? null : mb_substr($value, 0, 80);
    }

    /**
     * The scenario an extraction actually identified — the pre-selected value of
     * the dialog's scenario selector and the fallback when a submission carries
     * none. A real FINE describes ONE scenario (LF-100181), so the first typed
     * block is the answer; NULL means the extraction typed none.
     */
    public static function detectedScenarioType(FineExtraction $extraction): ?string
    {
        foreach ($extraction->scenarios ?? [] as $scenario) {
            $type = is_array($scenario) ? ($scenario['type'] ?? null) : null;
            if (\App\Support\SimulationScenarioType::isValid($type)) {
                return $type;
            }
        }

        // Pre-LF-343 extractions have no `scenarios`; the flat mapped block is
        // where the type lived.
        $flat = $extraction->mapped['tipo_cenario'] ?? null;

        return \App\Support\SimulationScenarioType::isValid($flat) ? $flat : null;
    }

    /** The submitted-FINE shape the frontend adds to "FINEs submetidas". */
    private function finePayload(Proposal $proposal, \App\Models\BankFine $fine): array
    {
        return [
            'id'              => $fine->id,
            'bank_contact_id' => $fine->bank_contact_id,
            'bank_name'       => $fine->bank_name,
            'scenario_type'   => $fine->scenario_type,
            'scenario_key'    => $fine->scenario_key,
            'scenario_label'  => \App\Support\SimulationScenarioType::label($fine->scenario_type),
            'offer_label'     => $fine->offer_label,
            'original_name'   => $fine->original_name,
            'url'             => route('process.fines.view', ['id' => $proposal->id, 'fineId' => $fine->id]),
        ];
    }

    /**
     * Update pending side
     */
    public function updatePendingSide(Request $request, $id)
    {
        $this->checkAccess();

        $validated = $request->validate([
            // "Auto" switches back to automatic (stage-driven); the others pin a
            // manual side that the auto-sync must always respect.
            'pending_side' => 'required|in:Cliente,GC,Banco,C,Auto',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        // Check if user can edit pending side
        if (!$this->canEditProposal($proposal, 'pending_side')) {
            abort(403, 'Não tem permissão para alterar o lado da pendência.');
        }

        if ($validated['pending_side'] === 'Auto') {
            // Back to automatic: clear the manual lock and realign with the stage.
            $proposal->pending_side_manual = false;
            $autoSide = Proposal::pendingSideForStage($proposal->stage);
            if ($autoSide !== null) {
                $proposal->pending_side = $autoSide;
            }
        } else {
            // Manual pin: this side is respected even when the stage changes.
            $proposal->pending_side = $validated['pending_side'];
            $proposal->pending_side_manual = true;
        }

        $proposal->save();

        // If this is an Inertia request, redirect back to reload the page
        if ($request->header('X-Inertia')) {
            return redirect()->back();
        }

        // Otherwise return JSON (for API calls)
        return response()->json([
            'success' => true,
            'message' => 'Pending side updated successfully',
        ]);
    }

    /**
     * Show create proposal form
     */
    public function create(): Response|\Illuminate\Http\RedirectResponse
    {
        $this->checkAccess();

        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        // Roles that can create processes and associate agents (top management/coordinator roles)
        $canCreateProcesso = in_array($userRole, ['CreditManager', 'CEO', 'OperationsDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'JuniorDistrictDirector', 'TeamDirector', 'CreditTeamManager']);

        // LF-100369 D18 — o formulário só se oferece a quem o pode gravar: o
        // store() recusa (403) os outros cargos, e o Consultor abria o
        // formulário, preenchia-o e levava um 403 sem mensagem. O caminho dele
        // é a emissão de propostas. Não alarga permissões: é a mesma lista.
        if (! $canCreateProcesso) {
            return redirect()->route('processes')->with(
                'error',
                'O seu cargo não cria processos de crédito por aqui. Um processo nasce quando envia uma proposta de crédito.'
            );
        }

        // For users who can create processes, get list of eligible users based on their role
        $users = [];
        if ($canCreateProcesso) {
            if (in_array($userRole, ['CreditManager', 'CEO', 'OperationsDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'])) {
                // Top roles can assign to all eligible roles
                $users = User::role(['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'])
                    ->where('id', '!=', $user->id)
                    ->orderBy('name')
                    ->get(['id', 'name', 'email'])
                    ->toArray();
            } elseif ($userRole === 'JuniorDistrictDirector') {
                // JuniorDistrictDirector can assign to anyone in his structure
                // (TeamDirector, Consultant). The Gestor(a) de Crédito no longer
                // has a structure (assignment model) — she creates as herself.
                $subordinateIds = $user->getAllSubordinates()->pluck('id')->toArray();
                if (!empty($subordinateIds)) {
                    $users = User::whereIn('id', $subordinateIds)
                        ->orderBy('name')
                        ->get(['id', 'name', 'email'])
                        ->toArray();
                }
            } elseif ($userRole === 'TeamDirector') {
                // TeamDirector can assign to Consultant only (their direct subordinates)
                $subordinateIds = $user->getDirectSubordinates()->pluck('id')->toArray();
                if (!empty($subordinateIds)) {
                    $users = User::whereIn('id', $subordinateIds)
                        ->orderBy('name')
                        ->get(['id', 'name', 'email'])
                        ->toArray();
                }
            } elseif ($userRole === 'CreditTeamManager') {
                // The Gestor(a) de Crédito can only create on behalf of agents who
                // report directly to her. With none, the frontend hides the whole
                // "Associar Agente" block instead of showing an empty picker.
                $subordinateIds = $user->getDirectSubordinates()->pluck('id')->toArray();
                if (!empty($subordinateIds)) {
                    $users = User::whereIn('id', $subordinateIds)
                        ->orderBy('name')
                        ->get(['id', 'name', 'email'])
                        ->toArray();
                }
            }
        }

        return Inertia::render('ProcessManagement/Create', [
            'users' => $users,
            'canCreateProcesso' => $canCreateProcesso,
            // Types whose documents request is paused on Documentos Exigidos:
            // the form says so under the type, instead of promising a request.
            'pausedFinancingTypes' => array_values(array_filter(
                array_keys(\App\Support\FinancingType::LABELS),
                fn ($t) => \App\Support\FundingDocumentsMode::paused($t)
            )),
        ]);
    }

    /**
     * Store a new proposal manually
     */
    public function store(Request $request)
    {
        $this->checkAccess();

        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        // Roles that can create processes and associate agents (top management/coordinator roles)
        $canCreateProcesso = in_array($userRole, ['CreditManager', 'CEO', 'OperationsDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'JuniorDistrictDirector', 'TeamDirector', 'CreditTeamManager']);

        if (!$canCreateProcesso) {
            abort(403, 'Não tem permissão para criar processos de crédito.');
        }

        $request->merge([
            'client_email' => $request->client_email ? Str::lower($request->client_email) : '',
            'second_holder_email' => $request->second_holder_email ? Str::lower($request->second_holder_email) : '',
        ]);
        $validationRules = [
            'requested_capital' => 'required|numeric|min:0.01|max:999999999999.99',
            'client_name' => 'required|string|max:255',
            'client_birth_date' => 'required|date|before_or_equal:today',
            'client_email' => 'required|string|email|max:255',
            'client_phone' => ['required', 'string', 'max:255', 'regex:/^[0-9+\s-]{7,20}$/'],
            'priority' => 'nullable|in:alta,media,baixa',
            'financing_type' => 'nullable|string|max:255',
            'down_payment' => 'nullable|numeric|min:0|max:999999999999.99',
            'acquisition_value' => 'nullable|numeric|min:0|max:999999999999.99',
            'notes' => 'nullable|string',
            'has_second_holder' => 'nullable|boolean',
            'second_holder_name' => 'required_if:has_second_holder,true|nullable|string|max:255',
            'second_holder_birth_date' => 'required_if:has_second_holder,true|nullable|date|before_or_equal:today',
            'second_holder_email' => 'required_if:has_second_holder,true|nullable|string|email|max:255',
            'second_holder_phone' => ['required_if:has_second_holder,true', 'nullable', 'string', 'max:255', 'regex:/^[0-9+\s-]{7,20}$/'],
        ];

        $validationMessages = [
            'requested_capital.required' => 'O capital requisitado é obrigatório.',
            'requested_capital.numeric' => 'O capital requisitado deve ser um número.',
            'requested_capital.min' => 'O capital requisitado deve ser pelo menos 0,01.',
            'requested_capital.max' => 'O capital requisitado não pode exceder o limite.',
            'client_name.required' => 'O nome do cliente é obrigatório.',
            'client_name.max' => 'O nome não pode ter mais de 255 caracteres.',
            'client_birth_date.required' => 'A data de nascimento é obrigatória.',
            'client_birth_date.date' => 'A data de nascimento deve ser uma data válida.',
            'client_birth_date.before_or_equal' => 'A data de nascimento deve ser hoje ou no passado.',
            'client_email.required' => 'O email é obrigatório.',
            'client_email.email' => 'O email deve ser um endereço válido.',
            'client_phone.required' => 'O telefone é obrigatório.',
            'client_phone.regex' => 'O telefone deve ter entre 7 e 20 caracteres (números, espaços, hífens ou +).',
            'priority.in' => 'A prioridade deve ser Alta, Média ou Baixa.',
            'down_payment.numeric' => 'O valor de entrada deve ser um número.',
            'down_payment.min' => 'O valor de entrada não pode ser negativo.',
            'down_payment.max' => 'O valor de entrada não pode exceder 999.999.999.999,99 €.',
            'second_holder_name.required_if' => 'O nome do 2º titular é obrigatório quando tem segundo titular.',
            'second_holder_birth_date.required_if' => 'A data de nascimento do 2º titular é obrigatória.',
            'second_holder_birth_date.date' => 'A data de nascimento do 2º titular deve ser válida.',
            'second_holder_email.required_if' => 'O email do 2º titular é obrigatório.',
            'second_holder_email.email' => 'O email do 2º titular deve ser válido.',
            'second_holder_phone.required_if' => 'O telefone do 2º titular é obrigatório.',
            'second_holder_phone.regex' => 'O telefone do 2º titular deve ter entre 7 e 20 caracteres.',
            'creator_id.exists' => 'O agente selecionado não é válido.',
        ];

        // Only allow creator_id if user can create processes
        if ($canCreateProcesso) {
            $validationRules['creator_id'] = 'nullable|integer|exists:users,id';
        }

        // LF-1494: a company type («Crédito Empresarial (Hipotecário)») is only
        // offered to the credit-management roles. Its client is the company;
        // client_* is the first managing partner and `partners` the others,
        // with no limit. There is no «2º titular» on a company process.
        $isCompany = \App\Support\FinancingType::isCompany($request->input('financing_type'));
        if (!\App\Support\FinancingType::offeredToRole($request->input('financing_type'), $userRole)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'financing_type' => 'Este tipo de financiamento só pode ser criado pela gestão de crédito.',
            ]);
        }
        if ($isCompany) {
            $request->merge([
                'has_second_holder' => false,
                'company_email' => $request->company_email ? Str::lower($request->company_email) : '',
                'partners' => collect($request->input('partners', []))
                    ->map(fn ($p) => is_array($p) ? array_merge($p, ['email' => Str::lower((string) ($p['email'] ?? ''))]) : $p)
                    ->all(),
            ]);
            $validationRules += [
                'company_name' => 'required|string|max:255',
                'company_nif' => 'required|digits:9',
                'company_email' => 'required|string|email|max:255',
                'partners' => 'nullable|array',
                'partners.*.name' => 'required|string|max:255',
                'partners.*.birth_date' => 'required|date|before_or_equal:today',
                'partners.*.email' => 'required|string|email|max:255',
                'partners.*.phone' => ['required', 'string', 'max:255', 'regex:/^[0-9+\s-]{7,20}$/'],
            ];
            $validationMessages += [
                'company_name.required' => 'O nome da empresa é obrigatório.',
                'company_nif.required' => 'O NIF da empresa é obrigatório.',
                'company_nif.digits' => 'O NIF da empresa deve ter 9 dígitos.',
                'company_email.required' => 'O email da empresa é obrigatório.',
                'company_email.email' => 'O email da empresa deve ser um endereço válido.',
                'partners.*.name.required' => 'O nome do sócio-gerente é obrigatório.',
                'partners.*.birth_date.required' => 'A data de nascimento do sócio-gerente é obrigatória.',
                'partners.*.birth_date.date' => 'A data de nascimento do sócio-gerente deve ser válida.',
                'partners.*.birth_date.before_or_equal' => 'A data de nascimento do sócio-gerente deve ser hoje ou no passado.',
                'partners.*.email.required' => 'O email do sócio-gerente é obrigatório.',
                'partners.*.email.email' => 'O email do sócio-gerente deve ser válido.',
                'partners.*.phone.required' => 'O telefone do sócio-gerente é obrigatório.',
                'partners.*.phone.regex' => 'O telefone do sócio-gerente deve ter entre 7 e 20 caracteres.',
            ];
        }

        $validated = $request->validate($validationRules, $validationMessages);

        // LF-1494: the same person twice would get two RGPD requests and count
        // as two managing partners on the proof. SecondHolderService::add()
        // refuses the same for a partner added later.
        if ($isCompany) {
            $seen = [Str::lower(trim($validated['client_email'])) => true];
            foreach ($validated['partners'] ?? [] as $i => $partner) {
                $email = Str::lower(trim($partner['email']));
                if (isset($seen[$email])) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "partners.{$i}.email" => 'Este email já é de outro sócio-gerente deste processo. Cada sócio-gerente tem de ter o seu email.',
                    ]);
                }
                $seen[$email] = true;
            }
        }

        // LF-101113 — the 2nd holder with the 1st holder's email: each holder gets
        // their own RGPD consent request at that address, so one person would
        // answer for both. The wizard (FundingProposalEmissionController) and
        // SecondHolderService::add() already refuse it; Mida's
        // create_credit_process reaches this store too.
        if (!$isCompany && !empty($validated['has_second_holder'])
            && strcasecmp(trim((string) ($validated['second_holder_email'] ?? '')), trim((string) $validated['client_email'])) === 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'second_holder_email' => self::SAME_HOLDER_EMAIL_MESSAGE,
            ]);
        }

        // Check if mock mode is enabled
        if (MockModeService::isMockModeEnabled()) {
            return $this->handleMockProcessCreation($request, $validated);
        }

        // Fail-safe: Ensure we're NOT in mock mode before database operations
        MockModeService::ensureNotMockMode();

        try {
            DB::beginTransaction();

            // Determine creator_id: use provided one if user can create processes and set, otherwise use current user
            $creatorId = Auth::id();
            if ($canCreateProcesso && isset($validated['creator_id']) && $validated['creator_id']) {
                $selectedUser = User::find($validated['creator_id']);
                $isValidCreator = false;

                if ($selectedUser) {
                    // Validate based on user role hierarchy
                    if (in_array($userRole, ['CreditManager', 'CEO', 'OperationsDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'])) {
                        // Top roles can assign to all eligible roles
                        $isValidCreator = $selectedUser->hasAnyRole(['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator']);
                    } elseif ($userRole === 'JuniorDistrictDirector') {
                        // JuniorDistrictDirector can assign to anyone in his structure
                        $subordinateIds = $user->getAllSubordinates()->pluck('id')->toArray();
                        $isValidCreator = in_array($selectedUser->id, $subordinateIds);
                    } elseif ($userRole === 'TeamDirector') {
                        // TeamDirector can assign to their direct subordinates (Consultant only)
                        $subordinateIds = $user->getDirectSubordinates()->pluck('id')->toArray();
                        $isValidCreator = in_array($selectedUser->id, $subordinateIds);
                    } elseif ($userRole === 'CreditTeamManager') {
                        // Mirrors create(): agents reporting directly to the GC.
                        $subordinateIds = $user->getDirectSubordinates()->pluck('id')->toArray();
                        $isValidCreator = in_array($selectedUser->id, $subordinateIds);
                    }
                }

                if ($isValidCreator) {
                    $creatorId = $validated['creator_id'];
                }
            }

            // Create proposal
            $proposal = new Proposal();
            $proposal->business_sector_id = 2; // Funding
            $proposal->creator_id = $creatorId;
            // The responsible follows the process from the start: the agent picked in
            // "Associar Agente" when there is one, otherwise whoever created it. Still
            // reassignable afterwards from the detail page (CEO/CreditManager only, see
            // ProcessAssignmentService::CREDIT_REASSIGN_ROLES).
            $proposal->assigned_id = $creatorId;
            // Only someone who is herself a credit manager keeps the process she
            // creates (LF-148); everyone else creates it unassigned, and assigning
            // is a deliberate act afterwards. See creditManagerOnCreate().
            $proposal->credit_manager_id = ProcessAssignmentService::creditManagerOnCreate(
                User::find($creatorId)
            );
            $proposal->stage = 'Novo';
            $proposal->priority = $validated['priority'] ?? 'media';
            $proposal->pending_side = 'Cliente';

            // Set proposal status (required field)
            $proposalStatus = ProposalStatus::where('business_sector_id', 2)
                ->where('slug', 'funding-pending-validation')
                ->first();
            $proposal->proposal_status_id = $proposalStatus->id;

            $proposal->save();

            // Create status history record
            $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id' => $creatorId,
                'description' => 'Processo criado manualmente'
            ]));

            // Create funding proposal
            $requestedCapital = (float) $validated['requested_capital'];
            $downPayment = isset($validated['down_payment']) && $validated['down_payment'] !== '' ? (float) $validated['down_payment'] : 0;

            $acquisitionValue = isset($validated['acquisition_value']) && $validated['acquisition_value'] !== ''
                ? (float) $validated['acquisition_value'] : null;

            $fundingProposal = new FundingProposal();
            $fundingProposal->requested_capital = $requestedCapital;
            // LF-1588: o «Capital requisitado» é o empréstimo; a entrada não se subtrai.
            $fundingProposal->loan_capital = $requestedCapital;
            $fundingProposal->financing_type = !empty($validated['financing_type']) ? $validated['financing_type'] : null;
            $fundingProposal->notes = $validated['notes'] ?? null;
            $fundingProposal->down_payment = $downPayment > 0 ? $downPayment : null;
            // Valor de Aquisição — keep the consultant's submitted value both as the
            // current value and as the immutable "submitted" record.
            $fundingProposal->acquisition_value = $acquisitionValue;
            $fundingProposal->acquisition_value_submitted = $acquisitionValue;
            if ($isCompany) {
                $fundingProposal->company_name = trim($validated['company_name']);
                $fundingProposal->company_nif = $validated['company_nif'];
                $fundingProposal->company_email = $validated['company_email'];
            }
            $proposal->proposalDetails()->save($fundingProposal);

            // Create first account holder
            $accountHolder = new AccountHolder();
            $accountHolder->name = $validated['client_name'];
            $accountHolder->email = $validated['client_email'];
            $accountHolder->phone_number = $validated['client_phone'];
            $accountHolder->birth_date = $validated['client_birth_date'];
            $accountHolder->first_holder = true;
            $fundingProposal->accountHolders()->save($accountHolder);

            // Create second account holder if has_second_holder is true
            if (!empty($validated['has_second_holder']) && isset($validated['second_holder_name'])) {
                $secondHolder = new AccountHolder();
                $secondHolder->name = $validated['second_holder_name'];
                $secondHolder->email = $validated['second_holder_email'];
                $secondHolder->phone_number = $validated['second_holder_phone'];
                $secondHolder->birth_date = $validated['second_holder_birth_date'];
                $secondHolder->first_holder = false;
                $fundingProposal->accountHolders()->save($secondHolder);
            }

            // LF-1494: the other managing partners, in the order given. Each is
            // an account holder, so each gets their own RGPD consent below.
            if ($isCompany) {
                foreach ($validated['partners'] ?? [] as $partner) {
                    $holder = new AccountHolder();
                    $holder->name = $partner['name'];
                    $holder->email = $partner['email'];
                    $holder->phone_number = $partner['phone'];
                    $holder->birth_date = $partner['birth_date'];
                    $holder->first_holder = false;
                    $fundingProposal->accountHolders()->save($holder);
                }
            }

            DB::commit();

            // Send email notification
            try {
                \App\Services\EmailNotificationService::send('new_funding_proposal', [
                    'client_name' => $validated['client_name'],
                    'client_email' => $validated['client_email'],
                    'client_phone' => $validated['client_phone'],
                    'requested_capital' => $validated['requested_capital'],
                    'priority' => $validated['priority'] ?? 'media',
                    'proposal_id' => $proposal->id,
                    'proposal_number' => $proposal->number,
                    // Name of whoever submitted the process (may be a consultant or
                    // any other role, e.g. a coordinator creating on someone's behalf).
                    'submitted_by' => $proposal->creator?->name ?? 'N/A',
                ], $proposal);

                // Nobody was assigned on creation → tell everyone who can assign one:
                // CEO, Super Gestor(a) and the DDJ of this structure. Recipients that
                // do not resolve (e.g. no DDJ above it) are simply skipped.
                if (!$proposal->credit_manager_id) {
                    \App\Services\EmailNotificationService::send('gc_process_unassigned', [
                        'proposal_id' => $proposal->id,
                        'proposal_number' => $proposal->number,
                        'client_name' => $validated['client_name'],
                        'submitted_by_name' => $proposal->creator?->name,
                        'detail_url' => url("/processos/detalhe/{$proposal->detailKey()}"),
                    ], $proposal->fresh(), null, Auth::id());
                }
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send new funding proposal notification: ' . $e->getMessage());
            }

            // Assigned on creation through the creator's default-GC field →
            // audit it and tell the GC. No-op when unassigned or self-kept.
            ProcessAssignmentService::recordDefaultGcAssignment($proposal, $validated['client_name'] ?? null);

            // Dispatch RGPD consent request to every holder + advance stage.
            // Best-effort: a failure here must never block the creation flow.
            // Não bloqueia a criação, mas também não passa em silêncio: um
            // dispatch que não envia nada é registado pelo próprio
            // dispatchForProposal, com o motivo — o processo fica bloqueado nos
            // portões RGPD até o gestor(a) o mover para «RGPD enviado».
            try {
                \App\Models\ProposalRgpdConsent::dispatchForProposal($proposal, 'staff create');
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Failed to dispatch RGPD consent requests on staff create: ' . $e->getMessage(), [
                    'proposal_id' => $proposal->id,
                ]);
            }

            // Redirect to the detail page
            return redirect()->route('process.detail', ['processId' => $proposal->detailKey()])
                ->with('success', 'Processo criado com sucesso!');
        } catch (\Exception $e) {
            DB::rollBack();
            $message = $e->getMessage();
            $userMessage = 'Ocorreu um erro ao criar o processo. Por favor, tente novamente.';
            if (str_contains($message, 'Out of range') || str_contains($message, '22003') || str_contains($message, 'out of range')) {
                $userMessage = 'Um dos valores numéricos (capital requisitado ou valor de entrada) excede o limite permitido. Por favor, utilize valores até 999.999.999.999,99 €.';
            } elseif (str_contains($message, 'down_payment') || str_contains($message, 'requested_capital') || str_contains($message, 'loan_capital')) {
                $userMessage = 'Os valores de capital ou valor de entrada estão fora dos limites. Utilize valores até 999.999.999.999,99 €.';
            }
            \Illuminate\Support\Facades\Log::error('ProcessManagementController store error: ' . $message, ['exception' => $e]);
            return redirect()->back()->withErrors(['error' => $userMessage]);
        }
    }

    /**
     * Handle mock process creation (session-based, no database)
     */
    private function handleMockProcessCreation(Request $request, array $validated)
    {
        $user = Auth::user();

        // Build mock process structure
        $requestedCapital = (float) ($validated['requested_capital'] ?? 0);
        $downPayment = isset($validated['down_payment']) && $validated['down_payment'] !== '' ? (float) $validated['down_payment'] : 0;
        $loanCapital = $requestedCapital; // LF-1588: sem subtrair a entrada

        $mockProcess = [
            'business_sector_id' => 2, // Funding
            'creator_id' => $user->id,
            'stage' => 'Novo',
            'priority' => $validated['priority'] ?? 'media',
            'pending_side' => 'Cliente',
            'proposal_status_id' => ProposalStatus::where('business_sector_id', 2)
                ->where('slug', 'funding-pending-validation')
                ->first()?->id ?? 1,
            'proposal_details' => [
                'requested_capital' => $requestedCapital,
                'financing_type' => !empty($validated['financing_type']) ? $validated['financing_type'] : null,
                'down_payment' => $downPayment > 0 ? $downPayment : null,
                'loan_capital' => $loanCapital,
                'account_holders' => [
                    [
                        'name' => $validated['client_name'],
                        'email' => $validated['client_email'],
                        'phone_number' => $validated['client_phone'],
                        'first_holder' => true,
                    ]
                ],
            ],
        ];

        // Store in session
        $mockId = MockModeService::storeMockProcess($mockProcess);

        // Redirect to the stage page to show the new mock process
        return redirect()->route('process.stage', ['stage' => urlencode('Novo')])
            ->with('success', 'Processo (Modo de Treino) criado com sucesso!')
            ->with('is_mock', true);
    }

    /**
     * Update process assignment (reassign to another user)
     * Only coordinators/directors can reassign processes
     */
    public function updateAssignment(Request $request, $id)
    {
        $this->checkAccess();

        $user = Auth::user();

        // Check permission using service
        if (!ProcessAssignmentService::canReassign($user, ProcessAssignmentService::SECTOR_CREDIT)) {
            abort(403, 'Não tem permissão para reatribuir processos.');
        }

        $validated = $request->validate([
            'assigned_id' => 'required|exists:users,id',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        // Check if user can edit this proposal
        if (!$this->canEditProposal($proposal)) {
            abort(403, 'Não tem permissão para editar este processo.');
        }

        // Check if already assigned to the same user (only if already assigned)
        $currentAssignedId = $proposal->assigned_id;
        if ($currentAssignedId && ProcessAssignmentService::isSameAssignment($currentAssignedId, (int) $validated['assigned_id'])) {
            if ($request->header('X-Inertia')) {
                return redirect()->back()->with('info', 'O processo já está atribuído a este utilizador');
            }
            return response()->json([
                'success' => true,
                'message' => 'Process is already assigned to this user',
            ]);
        }

        // Re-validate assignee is still valid (fixes race condition)
        if (!ProcessAssignmentService::isValidAssignee($user, (int) $validated['assigned_id'], ProcessAssignmentService::SECTOR_CREDIT)) {
            abort(403, 'Não pode atribuir a este utilizador.');
        }

        // Update the assigned_id and track assignment timestamp (creator_id stays as original submitter)
        $proposal->assigned_id = $validated['assigned_id'];
        $proposal->assigned_at = now();
        $proposal->save();

        // Notify the new responsible + CEO + their direct supervisor (best-effort,
        // excludes whoever performed the assignment).
        try {
            $proposal->loadProposalDetails();
            $holders = $proposal->proposalDetails?->accountHolders;
            $firstHolder = $holders?->firstWhere('first_holder', true) ?? $holders?->first();

            \App\Services\EmailNotificationService::send('process_assigned', [
                'proposal_id' => $proposal->id,
                'proposal_number' => $proposal->number,
                'client_name' => $firstHolder?->name,
                'assigned_to_name' => User::find($proposal->assigned_id)?->name,
                'assigned_by_name' => $user->name,
                'detail_url' => url("/processos/detalhe/{$proposal->detailKey()}"),
            ], $proposal, null, $user->id);
        } catch (\Throwable $e) {
            Log::warning('Failed to send process assigned notification: ' . $e->getMessage());
        }

        // If this is an Inertia request, redirect back to reload the page
        if ($request->header('X-Inertia')) {
            return redirect()->back()
                ->with('success', 'Processo reatribuído com sucesso');
        }

        // Otherwise return JSON (for API calls)
        return response()->json([
            'success' => true,
            'message' => 'Process reassigned successfully',
        ]);
    }

    /**
     * Whether the current user may (re)assign the Gestor(a) de Crédito of
     * this proposal (LF-148). CEO and CreditManager anywhere; the DDJ only
     * when the process originates inside his own structure (creator or
     * responsible in his getTeamMembers subtree). Everyone else: no.
     */
    private function canAssignGc($proposal): bool
    {
        $user = Auth::user();
        if (!$user) {
            return false;
        }
        $role = $user->getRoleNames()->first();

        if (in_array($role, ['CreditManager', 'CEO'], true)) {
            return true;
        }

        if ($role === 'JuniorDistrictDirector') {
            $teamIds = $user->getTeamMembers()->pluck('id')->push($user->id);
            return $teamIds->contains($proposal->creator_id)
                || ($proposal->assigned_id && $teamIds->contains($proposal->assigned_id));
        }

        return false;
    }

    /**
     * Who may associate / change / clear the Parceiro(a) de Negócio of a credit
     * process. The credit team decides anywhere; the consultant decides on his
     * OWN process (LF-100085).
     *
     * The consultant is the one who knows the partner — it is his introduction —
     * and until he can associate one the partner cannot be picked as a recipient
     * of process notes, since that checkbox is gated on the process having a
     * partner at all. Widening this gate is what makes the notes half work; the
     * notes path itself needed no change.
     *
     * Scoped with the same ownership test used everywhere else in this
     * controller (creator or assignee). Called without a proposal — as the route
     * middleware effectively is — a consultant gets no blanket permission.
     */
    private function canAssignBusinessPartner(?Proposal $proposal = null): bool
    {
        $user = Auth::user();
        $role = $user?->getRoleNames()->first();

        if (in_array($role, ['CreditTeamManager', 'CreditManager', 'CEO'], true)) {
            return true;
        }

        if ($role === 'Consultant' && $proposal) {
            return $proposal->creator_id === $user->id || $proposal->assigned_id === $user->id;
        }

        // LF-1124 (Francisco, 28/08): o DONO do processo — quem o submeteu —
        // associa o Parceiro seja qual for o papel (ex.: um Diretor de Equipa
        // no seu próprio processo). Só o criador conta aqui; o atribuído que
        // não é consultor continua sem permissão.
        if ($proposal && $user && $proposal->creator_id !== null && $proposal->creator_id === $user->id) {
            return true;
        }

        return false;
    }

    /**
     * Associate / change / clear the Parceiro(a) de Negócio of a credit process.
     * The partner is a reusable CONTACT (business_partners — decisão de 13/08),
     * not a user: the caller either picks an existing contact
     * (business_partner_id) or supplies a new one inline (new_partner.*), which
     * is updateOrCreate'd by email — como os bank_contacts — so the same partner
     * is reused across processes. Mirrors updateCreditManager: audited via
     * ProposalStatusHistory. Clearing (empty value) is allowed — a process may
     * legitimately have no partner.
     */
    public function updateBusinessPartner(Request $request, $id)
    {
        $this->checkAccess();
        MockModeService::ensureNotMockMode();

        $validated = $request->validate([
            'business_partner_id' => 'nullable|integer|exists:business_partners,id',
            'new_partner'         => 'nullable|array',
            'new_partner.name'    => 'required_with:new_partner|string|max:255',
            'new_partner.email'   => 'required_with:new_partner|email|max:255',
            'new_partner.phone'   => 'nullable|string|max:32',
            'new_partner.nif'     => 'nullable|string|max:20',
        ], [
            'business_partner_id.exists' => 'O contacto selecionado não existe.',
            'new_partner.name.required_with' => 'Indique o nome do Parceiro de Negócio.',
            'new_partner.email.required_with' => 'Indique o email do Parceiro de Negócio.',
            'new_partner.email.email' => 'O email do Parceiro de Negócio é inválido.',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        if (!$this->canAssignBusinessPartner($proposal)) {
            abort(403, 'Não tens permissão para associar o Parceiro de Negócio neste processo.');
        }

        // LF-100480: «Recusado RGPD» é terminal — nada se grava.
        if ($refusal = $proposal->rgpdRefusedWriteRefusal()) {
            abort(403, $refusal, self::REFUSAL_REASON_HEADER);
        }

        $newPartner = null;
        if (!empty($validated['new_partner']['email'])) {
            // Memória de contactos: o email é a chave natural — associar "o
            // mesmo" parceiro reutiliza o contacto (e atualiza os dados
            // preenchidos) em vez de o duplicar.
            // LF-1106 — só entre os contactos que quem associa vê: o de outra
            // GC com o mesmo email nunca é lido nem alterado; ela fica com um
            // contacto seu, com o que escreveu, e a resposta é a mesma de um
            // email novo (sem oráculo).
            $email = mb_strtolower(trim($validated['new_partner']['email']));
            $values = ['name' => trim($validated['new_partner']['name'])];
            if (!empty($validated['new_partner']['phone'])) {
                $values['phone'] = trim($validated['new_partner']['phone']);
            }
            if (!empty($validated['new_partner']['nif'])) {
                $values['nif'] = trim($validated['new_partner']['nif']);
            }
            $newPartner = \App\Models\BusinessPartner::query()
                ->visibleTo(Auth::user())
                ->where('email', $email)
                ->orderBy('id')
                ->first();
            if ($newPartner) {
                $newPartner->update($values);
            } else {
                $newPartner = \App\Models\BusinessPartner::create(['email' => $email] + $values);
            }
        } elseif (!empty($validated['business_partner_id'])) {
            $newPartner = \App\Models\BusinessPartner::find($validated['business_partner_id']);
            // LF-1106 — only a contact this user has (or the one already on
            // this process). Same message as a contact that does not exist, so
            // the id cannot be used to probe other GCs' contacts.
            if ($newPartner
                && (int) $newPartner->id !== (int) $proposal->business_partner_id
                && !$newPartner->isVisibleTo(Auth::user())) {
                return back()->withErrors(['business_partner_id' => 'O contacto selecionado não existe.']);
            }
        }

        $oldPartner = $proposal->businessPartner;

        if (($oldPartner?->id ?? null) === ($newPartner?->id ?? null)) {
            return back()->with('info', 'O processo já tem este Parceiro de Negócio associado.');
        }

        $actor = Auth::user();

        $proposal->business_partner_id = $newPartner?->id;
        $proposal->save();

        // LF-1106 — the contact becomes one of the actor's (she created or
        // associated it) and of the process's Gestora de Crédito.
        $newPartner?->grantTo($actor->id, $proposal->credit_manager_id);

        try {
            ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $actor->id,
                'description'        => 'Parceiro de Negócio alterado de «'
                    . ($oldPartner?->name ?: 'Sem parceiro')
                    . '» para «' . ($newPartner?->name ?: 'Sem parceiro')
                    . '» por ' . $actor->name . '.',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to write business partner assignment history', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        return back()->with(
            'success',
            $newPartner
                ? 'Parceiro de Negócio associado: ' . $newPartner->name . '.'
                : 'Parceiro de Negócio removido do processo.'
        );
    }

    /**
     * Set / change / clear the Gestor(a) de Crédito assigned to a credit
     * process (LF-148). Audited via ProposalStatusHistory (same pattern as
     * the financing-type change history) and notifies the assigned GC (and
     * optionally the Super Gestor(a)) through the configurable email types
     * gc_process_assigned / gc_process_assigned_cm_copy.
     */
    public function updateCreditManager(Request $request, $id)
    {
        $this->checkAccess();
        MockModeService::ensureNotMockMode();

        $validated = $request->validate([
            'credit_manager_id' => 'nullable|integer|exists:users,id',
        ], [
            'credit_manager_id.exists' => 'O utilizador selecionado não existe.',
        ]);

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($id);

        if (!$this->canAssignGc($proposal)) {
            abort(403, 'Não tens permissão para atribuir a Gestor(a) de Crédito neste processo.');
        }

        // LF-100480: «Recusado RGPD» é terminal — nada se grava.
        if ($refusal = $proposal->rgpdRefusedWriteRefusal()) {
            abort(403, $refusal, self::REFUSAL_REASON_HEADER);
        }

        // Assignable targets are the Super Gestor(a) de Crédito and every Gestor(a)
        // de Crédito — role-driven, so it works for any future holder with zero code
        // changes. An empty value means "hand it back to the Super Gestor(a)", not
        // "leave it ownerless": inside the app every process has someone.
        $newGc = null;
        if (!empty($validated['credit_manager_id'])) {
            $newGc = User::find($validated['credit_manager_id']);
            if (!$newGc || !ProcessAssignmentService::isValidCreditManagerTarget($newGc)) {
                return back()->withErrors([
                    'credit_manager_id' => 'O utilizador selecionado não pode ser Gestor(a) de Crédito deste processo.',
                ]);
            }
        } else {
            $newGc = ProcessAssignmentService::superCreditManager();
        }

        $oldGc = $proposal->credit_manager_id ? User::find($proposal->credit_manager_id) : null;

        if (($oldGc?->id ?? null) === ($newGc?->id ?? null)) {
            return back()->with('info', 'O processo já está atribuído a esta Gestor(a) de Crédito.');
        }

        $actor = Auth::user();

        $proposal->credit_manager_id = $newGc?->id;
        $proposal->save();

        // LF-1106 — the process's partner becomes one of the new GC's contacts.
        $proposal->businessPartner?->grantTo($newGc?->id);

        // Audit trail — who assigned, old GC, new GC, when. Rendered in the
        // GC card's history on the detail page (parsed by gcAssignmentHistory).
        try {
            ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $actor->id,
                'description'        => 'Gestor(a) de Crédito alterada de «'
                    . ($oldGc?->name ?: 'Por atribuir')
                    . '» para «' . ($newGc?->name ?: 'Por atribuir')
                    . '» por ' . $actor->name . '.',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to write GC assignment history', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        // Best-effort notifications — never block the assignment itself.
        if ($newGc) {
            try {
                $proposal->loadProposalDetails();
                $holders = $proposal->proposalDetails?->accountHolders;
                $firstHolder = $holders?->firstWhere('first_holder', true) ?? $holders?->first();

                $emailData = [
                    'proposal_id'      => $proposal->id,
                    'proposal_number'  => $proposal->number,
                    'client_name'      => $firstHolder?->name,
                    'gc_name'          => $newGc->name,
                    'previous_gc_name' => $oldGc?->name,
                    'assigned_by_name' => $actor->name,
                    'detail_url'       => url("/processos/detalhe/{$proposal->detailKey()}"),
                ];

                // To the assigned GC (recipient resolved from credit_manager_id).
                \App\Services\EmailNotificationService::send(
                    'gc_process_assigned', $emailData, $proposal->fresh(), null, $actor->id
                );
                // Optional copy to the Super Gestor(a) de Crédito (CreditManager).
                \App\Services\EmailNotificationService::send(
                    'gc_process_assigned_cm_copy', $emailData, $proposal->fresh(), null, $actor->id
                );
                // To the agent associated with the process (creator_id): his process
                // sat in the "Por Atribuir" queue and he had no way of learning who
                // picked it up, or that the handler changed. excludeUserId still
                // applies, so an agent assigning his own process gets no self-email.
                \App\Services\EmailNotificationService::send(
                    'gc_process_assigned_agent', $emailData, $proposal->fresh(), null, $actor->id
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to send GC assignment notification: ' . $e->getMessage());
            }
        }

        return back()->with('success', $newGc
            ? 'Gestor(a) de Crédito atribuída: ' . $newGc->name . '.'
            : 'Atribuição de Gestor(a) de Crédito removida.');
    }

    /**
     * Get list of users that can be assigned to a process
     * Used by the frontend to populate the assignment dropdown
     */
    public function getAssignableUsers()
    {
        $this->checkAccess();

        $user = Auth::user();
        $users = ProcessAssignmentService::getAssignableUsers($user, ProcessAssignmentService::SECTOR_CREDIT);

        return response()->json(['users' => $users]);
    }

    /**
     * Delete credit process (funding proposal) - CEO only
     */
    public function delete($id)
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();

        // Only CEO and CreditManager can delete
        if (!in_array($user_role, ['CEO', 'CreditManager'])) {
            abort(403, 'Não tem permissão para eliminar processos de crédito.');
        }

        return \App\Models\EmailAiSummary::withProcessLocks([(int) $id], function () use ($id, $user) {
            $started = false;
            try {
                $proposal = Proposal::findOrFail($id);

                // Validate that the proposal is actually a funding proposal (credit process)
                if ($proposal->business_sector_id != 2) {
                    abort(404, 'This is not a credit process');
                }

                // Withdrawal callbacks must commit before opening a new erasure lifecycle.
                \App\Services\RgpdConsentWithdrawalService::reconcileWithdrawal((int) $proposal->id);
                \App\Models\EmailAiSummary::purgeProposal((int) $proposal->id);
                DB::beginTransaction();
                $started = true;
                $erasure = \App\Services\ProcessErasureService::collectFor((int) $proposal->id);

                // Load proposal details (don't use with() as proposalDetails() can return null)
                $proposal->loadProposalDetails();
                $fundingProposal = $proposal->proposalDetails;

                // Delete associated funding if exists (cascade)
                $funding = Funding::where('proposal_id', $proposal->id)->first();
                if ($funding) {
                    $funding->delete();
                }

                // Delete all documents related to the proposal
                // LF-100657 (#66): também os ligados só a um titular deste processo.
                // LF-100657: um ficheiro que o disco recusa apagar desfaz tudo
                // (o processo fica inteiro; tentar de novo continua daqui).
                DocumentStorageService::deleteDocumentsOrFail(Document::ofProcess($proposal)->get());

                // Delete funding proposal details and related data
                if ($fundingProposal) {
                    // Delete account holders
                    $accountHolders = $fundingProposal->accountHolders()->get();
                    foreach ($accountHolders as $accountHolder) {
                        $accountHolder->delete();
                    }

                    // Delete funding proposal
                    $fundingProposal->delete();
                }

                // Delete process notes
                \App\Models\ProcessNote::where('proposal_id', $proposal->id)->delete();

                // Delete simulation maps
                FundingSimulationMap::where('proposal_id', $proposal->id)->delete();

                // Delete proposal status history
                ProposalStatusHistory::where('proposal_id', $proposal->id)->delete();

                // Delete the WhatsApp ledger (LF-152). The foreign key is
                // nullOnDelete, so without this the rows SURVIVE the process with
                // proposal_id nulled — orphaned, unreachable through any screen
                // (every reader keys on proposal_id) and never pruned, while still
                // holding the client's phone number and a body snapshot carrying
                // their name and a live tokenised signing/upload URL. This method
                // exists to erase the process's data; the table was simply missed.
                \App\Models\WhatsAppMessage::where('proposal_id', $proposal->id)->delete();

                // The process emails (LF-100372): same reason, no foreign key.
                \App\Services\ProcessEmail\AttachmentStore::deleteRowsFor((int) $proposal->id);
                // Os emails ao cliente (LF-1459): também sem chave estrangeira.
                \App\Services\ProcessClientEmailService::deleteRowsFor((int) $proposal->id);

                // Log de emails, consentimentos RGPD, FINEs, relatórios, bancos (LF-100163,
                // LF-100405): sem FK que apague em MyISAM. Ids e caminhos das FINEs lidos
                // ANTES do delete do processo (com FKs ligadas ele anula/apaga as ligações);
                // as linhas saem DEPOIS dele, para que um erro nele não deixe o processo
                // reposto mas sem os seus dados.
                // Delete the proposal
                $proposal->delete();

                \App\Services\ProcessErasureService::deleteRowsFor($erasure);

                DB::commit();

                // E os ficheiros da conversa (LF-100371), depois do commit: sem as
                // linhas e sem o processo, nenhuma retirada os voltaria a alcançar.
                \App\Services\WhatsAppMediaService::purgeFilesFor((int) $proposal->id);
                \App\Services\ProcessEmail\AttachmentStore::purgeFilesFor((int) $proposal->id);
                \App\Services\ProcessClientEmailService::deleteFilesFor((int) $proposal->id);
                \App\Services\ProcessErasureService::deleteFolderFor((int) $proposal->id, $erasure);

                Log::info('Credit process deleted by CEO', [
                    'proposal_id' => $id,
                    'deleted_by' => $user->id,
                ]);

                if (request()->header('X-Inertia')) {
                    return redirect()->route('processes')->with('success', 'Processo eliminado com sucesso.');
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Credit process deleted successfully',
                ]);

            } catch (\Exception $e) {
                if ($started) {
                    DB::rollBack();
                }
                Log::error('Error deleting credit process', [
                    'exception' => $e::class,
                    'proposal_id' => $id,
                    'user_id' => $user->id,
                ]);

                $message = $e instanceof \App\Exceptions\DocumentFileNotDeletedException
                    ? $e->getMessage()
                    : 'Ocorreu um erro ao eliminar o processo. Por favor, tente novamente.';

                if (request()->header('X-Inertia')) {
                    return redirect()->back()->withErrors(['error' => $message]);
                }

                return response()->json([
                    'success' => false,
                    'message' => $e instanceof \App\Exceptions\DocumentFileNotDeletedException
                        ? $message
                        : 'Failed to delete credit process. Please retry.',
                ], 500);
            }
        });
    }

    /**
     * Generate mock CC documents for a mock process
     * Returns placeholder CC documents (2 per person: front and back) for all account holders
     */
    private function getMockCCDocumentsForProcess(string $processId, array $proposalDetails): array
    {
        $ccDocuments = [];
        $accountHolders = $proposalDetails['account_holders'] ?? [];

        foreach ($accountHolders as $index => $holder) {
            if (isset($holder['name']) || isset($holder['holderName'])) {
                $holderName = $holder['name'] ?? $holder['holderName'] ?? 'N/A';

                $ccDocuments[] = [
                    'titular_name' => $holderName,
                    'titular_type' => 'account_holder',
                    'documents' => [
                        [
                            'id' => 'mock_cc_' . $processId . '_holder_' . $index . '_front',
                            'name' => 'Cartão de Cidadão - Frente (Modo de Treino).pdf',
                            'size' => 1024,
                            'cc_side' => 'front',
                            'document_side' => 'front',
                            'identity_document_type' => 'cc',
                            'view_url' => route('documents.cc.view', ['id' => 'mock_cc_' . $processId . '_holder_' . $index . '_front']),
                            'download_url' => route('documents.cc.download', ['id' => 'mock_cc_' . $processId . '_holder_' . $index . '_front']),
                            'is_mock' => true,
                        ],
                        [
                            'id' => 'mock_cc_' . $processId . '_holder_' . $index . '_back',
                            'name' => 'Cartão de Cidadão - Verso (Modo de Treino).pdf',
                            'size' => 1024,
                            'cc_side' => 'back',
                            'document_side' => 'back',
                            'identity_document_type' => 'cc',
                            'view_url' => route('documents.cc.view', ['id' => 'mock_cc_' . $processId . '_holder_' . $index . '_back']),
                            'download_url' => route('documents.cc.download', ['id' => 'mock_cc_' . $processId . '_holder_' . $index . '_back']),
                            'is_mock' => true,
                        ],
                    ],
                ];
            }
        }

        return $ccDocuments;
    }

    /**
     * LF-1101 — «Outros documentos»: a gestora acrescenta ao processo um ou
     * mais pedidos de documentos opcionais com o título que escreve e, se
     * pedir, o cliente recebe UM email com a lista (funding_additional_docs_request).
     */
    public function storeExtraDocRequests(Request $request, $proposalId)
    {
        $this->checkAccess();
        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (! $this->canManageDocsValidation($proposal) || ! $this->canEditProposal($proposal, 'upload_document')) {
            abort(403, 'Apenas a gestão de crédito pode pedir documentos ao cliente.');
        }

        $validated = $request->validate([
            'titles'   => ['required', 'array', 'min:1', 'max:' . \App\Services\FundingExtraDocumentRequestService::MAX_PER_PROCESS],
            // Linhas em branco do formulário caem abaixo, não são erro.
            'titles.*' => ['nullable', 'string', 'max:' . \App\Services\FundingExtraDocumentRequestService::TITLE_MAX],
            'notify'   => ['sometimes', 'boolean'],
            // LF-1792 — o formulário opcional de cada título, pela mesma posição.
            'templates'   => ['sometimes', 'array'],
            'templates.*' => ['nullable', 'file', 'max:' . \App\Services\FundingExtraDocumentRequestService::TEMPLATE_MAX_KB],
        ], [
            'titles.required'   => 'Escreve o título do documento a pedir.',
            'titles.*.max'      => 'O título tem no máximo ' . \App\Services\FundingExtraDocumentRequestService::TITLE_MAX . ' caracteres.',
            'templates.*.max'   => 'O formulário tem no máximo ' . intdiv(\App\Services\FundingExtraDocumentRequestService::TEMPLATE_MAX_KB, 1024) . ' MB.',
            'templates.*.file'  => \App\Services\FundingExtraDocumentRequestService::TEMPLATE_INVALID_MESSAGE,
        ]);

        // Os títulos limpos, sem vazios nem repetidos; o formulário segue o
        // título da mesma linha do formulário.
        $titles = [];
        $templates = [];
        $seen = [];
        foreach ($validated['titles'] as $i => $raw) {
            $title = \App\Services\FundingExtraDocumentRequestService::cleanTitle($raw);
            $file = $request->file("templates.{$i}");
            if ($title === '') {
                if ($file) {
                    return back()->withErrors(['extra_requests' => 'Escreve o título do documento do formulário anexado.']);
                }
                continue;
            }
            if (isset($seen[mb_strtolower($title)])) {
                continue;
            }
            $seen[mb_strtolower($title)] = true;
            if ($file) {
                $extension = \App\Services\FundingExtraDocumentRequestService::templateExtension($file);
                if ($extension === null) {
                    return back()->withErrors(["templates.{$i}" => \App\Services\FundingExtraDocumentRequestService::TEMPLATE_INVALID_MESSAGE]);
                }
                $templates[count($titles)] = ['file' => $file, 'extension' => $extension];
            }
            $titles[] = $title;
        }
        if ($titles === []) {
            return back()->withErrors(['extra_requests' => 'Escreve o título do documento a pedir.']);
        }

        // Debaixo do bloqueio do processo (a retirada do RGPD e a aprovação
        // relidas aí); o email sai depois, fora da transação.
        $result = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $titles, $templates) {
            $locked = Proposal::whereKey($proposal->id)->first();
            if ($refusal = \App\Services\FundingExtraDocumentRequestService::manageRefusal($locked)) {
                return ['error' => $refusal];
            }
            $existing = \App\Services\FundingExtraDocumentRequestService::requests($locked);
            if ($existing->count() + count($titles) > \App\Services\FundingExtraDocumentRequestService::MAX_PER_PROCESS) {
                return ['error' => 'Um processo tem no máximo ' . \App\Services\FundingExtraDocumentRequestService::MAX_PER_PROCESS . ' pedidos de outros documentos.'];
            }

            return ['proposal' => $locked] + \App\Services\FundingExtraDocumentRequestService::create($locked, $titles, Auth::user(), false, $templates);
        });
        if (isset($result['error'])) {
            return back()->withErrors(['extra_requests' => $result['error']]);
        }
        $outcome = $result;
        if ((bool) ($validated['notify'] ?? false)) {
            $outcome['emailed'] = \App\Services\FundingExtraDocumentRequestService::notifyClient($result['proposal'], $result['created'], Auth::user());
        }

        $count = $outcome['created']->count();
        $saved = $count === 1 ? 'Pedido guardado.' : "{$count} pedidos guardados.";

        return match ($outcome['emailed']) {
            true    => back()->with('success', $saved . ' O cliente foi avisado por email.'),
            false   => back()->with('warning', $saved . ' O email ao cliente NÃO saiu (desligado em Definições de Email, ou o 1.º titular sem email válido).'),
            default => back()->with('success', $saved),
        };
    }

    /** LF-1101 — mudar o título de um pedido «Outros documentos». Não avisa o cliente. */
    public function updateExtraDocRequest(Request $request, $proposalId, $requestId)
    {
        $this->checkAccess();
        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (! $this->canManageDocsValidation($proposal) || ! $this->canEditProposal($proposal, 'upload_document')) {
            abort(403, 'Apenas a gestão de crédito pode pedir documentos ao cliente.');
        }
        $extra = FundingRequiredDocument::query()->extrasFor($proposal->id)->findOrFail($requestId);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:' . \App\Services\FundingExtraDocumentRequestService::TITLE_MAX],
        ], [
            'title.required' => 'Escreve o título do documento a pedir.',
            'title.max'      => 'O título tem no máximo ' . \App\Services\FundingExtraDocumentRequestService::TITLE_MAX . ' caracteres.',
        ]);
        $title = \App\Services\FundingExtraDocumentRequestService::cleanTitle($validated['title']);
        if ($title === '') {
            return back()->withErrors(['extra_requests' => 'Escreve o título do documento a pedir.']);
        }
        $refusal = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $extra, $title) {
            $locked = Proposal::whereKey($proposal->id)->first();
            if ($refusal = \App\Services\FundingExtraDocumentRequestService::manageRefusal($locked)) {
                return $refusal;
            }
            \App\Services\FundingExtraDocumentRequestService::rename($locked, $extra, $title, Auth::user());

            return null;
        });

        return $refusal
            ? back()->withErrors(['extra_requests' => $refusal])
            : back()->with('success', 'Título alterado.');
    }

    /** LF-1101 — remover um pedido «Outros documentos» que ainda não tem ficheiros. */
    public function destroyExtraDocRequest($proposalId, $requestId)
    {
        $this->checkAccess();
        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (! $this->canManageDocsValidation($proposal) || ! $this->canEditProposal($proposal, 'upload_document')) {
            abort(403, 'Apenas a gestão de crédito pode pedir documentos ao cliente.');
        }

        $error = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $requestId) {
            $locked = Proposal::whereKey($proposal->id)->first();
            $extra = FundingRequiredDocument::query()->extrasFor($locked->id)->lockForUpdate()->find($requestId);
            if (! $extra) {
                return 'Pedido não encontrado.';
            }
            if ($refusal = \App\Services\FundingExtraDocumentRequestService::manageRefusal($locked)) {
                return $refusal;
            }
            // Debaixo do bloqueio do processo, o mesmo que o upload do cliente toma.
            if ($refusal = \App\Services\FundingExtraDocumentRequestService::removeRefusal($extra)) {
                return $refusal;
            }
            \App\Services\FundingExtraDocumentRequestService::remove($locked, $extra, Auth::user());

            return null;
        });

        return $error
            ? back()->withErrors(['extra_requests' => $error])
            : back()->with('success', 'Pedido removido.');
    }

    /**
     * LF-1792 — anexar (ou substituir) o formulário de um pedido «Outros
     * documentos». As mesmas guardas de mudar o título; não avisa o cliente.
     */
    public function storeExtraDocRequestTemplate(Request $request, $proposalId, $requestId)
    {
        $this->checkAccess();
        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (! $this->canManageDocsValidation($proposal) || ! $this->canEditProposal($proposal, 'upload_document')) {
            abort(403, 'Apenas a gestão de crédito pode pedir documentos ao cliente.');
        }
        FundingRequiredDocument::query()->extrasFor($proposal->id)->findOrFail($requestId);

        $request->validate([
            'template' => ['required', 'file', 'max:' . \App\Services\FundingExtraDocumentRequestService::TEMPLATE_MAX_KB],
        ], [
            'template.required' => 'Escolhe o ficheiro do formulário.',
            'template.file'     => \App\Services\FundingExtraDocumentRequestService::TEMPLATE_INVALID_MESSAGE,
            'template.max'      => 'O formulário tem no máximo ' . intdiv(\App\Services\FundingExtraDocumentRequestService::TEMPLATE_MAX_KB, 1024) . ' MB.',
        ]);
        $file = $request->file('template');
        $extension = \App\Services\FundingExtraDocumentRequestService::templateExtension($file);
        if ($extension === null) {
            return back()->withErrors(['template' => \App\Services\FundingExtraDocumentRequestService::TEMPLATE_INVALID_MESSAGE]);
        }

        $error = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $requestId, $file, $extension) {
            $locked = Proposal::whereKey($proposal->id)->first();
            $extra = FundingRequiredDocument::query()->extrasFor($locked->id)->lockForUpdate()->find($requestId);
            if (! $extra) {
                return 'Pedido não encontrado.';
            }
            if ($refusal = \App\Services\FundingExtraDocumentRequestService::manageRefusal($locked)) {
                return $refusal;
            }
            \App\Services\FundingExtraDocumentRequestService::attachTemplate($locked, $extra, $file, $extension, Auth::user());

            return null;
        });

        return $error
            ? back()->withErrors(['extra_requests' => $error])
            : back()->with('success', 'Formulário anexado.');
    }

    /** LF-1792 — tirar o formulário de um pedido (o pedido fica). */
    public function destroyExtraDocRequestTemplate($proposalId, $requestId)
    {
        $this->checkAccess();
        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (! $this->canManageDocsValidation($proposal) || ! $this->canEditProposal($proposal, 'upload_document')) {
            abort(403, 'Apenas a gestão de crédito pode pedir documentos ao cliente.');
        }

        $error = $this->writeUnlessRgpdWithdrawn($proposal, function () use ($proposal, $requestId) {
            $locked = Proposal::whereKey($proposal->id)->first();
            $extra = FundingRequiredDocument::query()->extrasFor($locked->id)->lockForUpdate()->find($requestId);
            if (! $extra) {
                return 'Pedido não encontrado.';
            }
            if ($refusal = \App\Services\FundingExtraDocumentRequestService::manageRefusal($locked)) {
                return $refusal;
            }
            \App\Services\FundingExtraDocumentRequestService::detachTemplate($locked, $extra, Auth::user());

            return null;
        });

        return $error
            ? back()->withErrors(['extra_requests' => $error])
            : back()->with('success', 'Formulário retirado.');
    }

    /**
     * LF-1792 — a equipa descarrega o formulário de um pedido: a mesma regra
     * dos documentos do processo (canViewProposalDocuments), e o pedido tem de
     * ser DESTE processo (o de outro é um 404).
     */
    public function showExtraDocRequestTemplate($proposalId, $requestId)
    {
        $this->checkAccess();
        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (! $this->canViewProposalDocuments($proposal)) {
            abort(403, 'Não tem permissão para ver os documentos deste processo.');
        }
        $extra = FundingRequiredDocument::query()->extrasFor($proposal->id)->findOrFail($requestId);

        return \App\Services\FundingExtraDocumentRequestService::templateDownload($extra);
    }
}

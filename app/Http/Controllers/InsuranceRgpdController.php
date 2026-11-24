<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\InsuranceRgpdConsent;
use App\Models\InsuredPerson;
use App\Models\Policy;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Services\CitizenCard\CitizenCardExtractionService;
use App\Services\DocumentStorageService;
use App\Support\CitizenCardHolderReview;
use App\Support\IdentityDocumentAccess;
use App\Support\InsuranceProposalViewAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * LF-1113 fase 1b — as ações do detalhe de uma proposta de SEGURO sobre as
 * pessoas dela: reenviar o pedido de consentimento RGPD, corrigir o nome / a
 * data de nascimento depois de submetida, e ler o CC (#691) com o
 * consentimento assinado.
 *
 * O acesso é verificado AQUI, com as mesmas regras do ecrã (o detalhe em
 * ProposalsController::reviewInsuranceProposal): quem vê a proposta
 * (InsuranceProposalViewAccess) e, para escrever, o grupo que hoje gere os CCs
 * (criador, CEO, CreditManager, AdministrativeCoordinator; P2), sem apólice.
 */
class InsuranceRgpdController extends Controller
{
    /** LF-1773 — the proposal was cancelled and its data erased after an RGPD refusal. */
    private const ERASED = 'Os dados desta proposta foram apagados porque uma pessoa recusou ou retirou o consentimento RGPD.';

    private const ERASURE_PENDING = 'Esta proposta foi cancelada porque uma pessoa recusou ou retirou o consentimento RGPD: os dados estão por apagar.';

    /** O grupo que gere os CCs hoje (ProposalsController::reviewInsuranceProposal → canEditCC). */
    private const MANAGE_ROLES = ['CEO', 'CreditManager', 'AdministrativeCoordinator'];

    private const TYPES = [InsuranceRgpdConsent::PERSON_POLICYHOLDER, InsuranceRgpdConsent::PERSON_INSURED];

    /** Quem vê a proposta de seguro: 404/403 como o detalhe. */
    private function viewableProposal($id): Proposal
    {
        $user = Auth::user();
        abort_unless($user, 403);
        $proposal = Proposal::where('business_sector_id', 1)->findOrFail($id);
        if ($refusal = InsuranceProposalViewAccess::refusal($user, $proposal)) {
            $refusal[1] === '' ? abort($refusal[0]) : abort($refusal[0], $refusal[1]);
        }

        return $proposal;
    }

    /** Guarda do «Reenviar pedido»: vê a proposta e é o criador, o responsável, a AdministrativeCoordinator ou o CEO. */
    protected function insuranceRgpdResendAccess($id): Proposal
    {
        $proposal = $this->viewableProposal($id);
        $user = Auth::user();
        abort_unless(
            \App\Support\InsuranceRgpdResendAccess::roleAllows($user, $proposal),
            403,
            'Não tem permissão para reenviar este pedido.'
        );

        return $proposal;
    }

    /** Guarda das escritas sobre as pessoas (corrigir, ler o CC): o grupo dos CCs, sem apólice (P2). */
    protected function insuranceRgpdManageAccess($id): Proposal
    {
        $proposal = $this->viewableProposal($id);
        $user = Auth::user();
        abort_unless(
            in_array($user->getRoleNames()->first(), self::MANAGE_ROLES, true) || (int) $proposal->creator_id === (int) $user->id,
            403,
            'Não tem permissão para alterar as pessoas desta proposta.'
        );
        abort_if(Policy::where('proposal_id', $proposal->id)->exists(), 403, 'A proposta já tem apólice: não é possível corrigir os dados.');
        // LF-1773 — nothing to correct or read once the RGPD refusal erased the data.
        abort_if(\App\Services\Insurance\InsuranceRgpdErasure::erased($proposal), 403, self::ERASED);
        abort_if(\App\Services\Insurance\InsuranceRgpdErasure::pending($proposal), 403, self::ERASURE_PENDING);

        return $proposal;
    }

    /**
     * LF-1773 (A) — who confirms the erasure on the card: the same people who
     * manage the proposal's people (MANAGE_ROLES or the creator, the
     * insuranceRgpdManageAccess rule) and the assigned user (as the resend
     * rule), on a proposal without a policy.
     */
    protected function insuranceRgpdErasureAccess($id): Proposal
    {
        $proposal = $this->viewableProposal($id);
        abort_unless(self::canConfirmErasure(Auth::user(), $proposal), 403, 'Não tem permissão para apagar os dados desta proposta.');

        return $proposal;
    }

    private static function canConfirmErasure($user, Proposal $proposal): bool
    {
        return $user !== null
            && (in_array($user->getRoleNames()->first(), self::MANAGE_ROLES, true)
                || (int) $proposal->creator_id === (int) $user->id
                // The assigned user too, as the resend rule (they get the 7-day reminder).
                || (int) $proposal->assigned_id === (int) $user->id)
            && ! Policy::where('proposal_id', $proposal->id)->exists();
    }

    /** LF-1773 (A) — «Não foi enviada à Real Vida» / «A Real Vida retirou a proposta»: the erasure runs. */
    public function confirmErasure(Request $request, $id)
    {
        abort_unless(InsuranceRgpdConsent::enabled(), 404);
        $proposal = $this->insuranceRgpdErasureAccess($id);
        $validated = $request->validate(['choice' => ['required', 'in:'.implode(',', array_keys(\App\Services\Insurance\InsuranceRgpdErasure::CHOICES))]]);

        return match (\App\Services\Insurance\InsuranceRgpdErasure::confirm($proposal, Auth::user(), $validated['choice'])) {
            'erased' => $this->reply($request, 'Dados apagados.'),
            'already' => $this->reply($request, 'Os dados desta proposta já foram apagados.'),
            'busy' => $this->reply($request, 'Os dados desta proposta estão a ser apagados. Tente de novo dentro de momentos.', 409),
            'failed' => $this->reply($request, 'Não foi possível apagar todos os dados. Tente de novo; se o erro continuar, contacte o suporte.', 500),
        };
    }

    /** A pessoa canónica da proposta (o 404 de uma que não lhe pertence). @return array{key: string, type: string, id: int, name: ?string, email: ?string, role: string, covers_insured_id: ?int} */
    private function personOrAbort(Proposal $proposal, string $type, $personId): array
    {
        abort_unless(in_array($type, self::TYPES, true) && is_numeric($personId), 404);
        $canonical = InsuranceRgpdConsent::canonicalPerson($proposal, $type, (int) $personId);
        abort_if($canonical === null, 404);

        return InsuranceRgpdConsent::peopleFor($proposal)->first(
            fn ($p) => $p['type'] === $canonical[0] && $p['id'] === $canonical[1]
        );
    }

    private function reply(Request $request, string $message, int $status = 200, array $extra = [])
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message] + $extra, $status);
        }

        return $status >= 400
            ? back()->withErrors(['general' => $message])
            : back()->with('success', $message);
    }

    /**
     * O cartão «Consentimento RGPD» / «Corrigir» do detalhe da proposta, por
     * pessoa. null com as duas flags desligadas (o detalhe fica como hoje). O
     * Coordenador (dados do cliente anonimizados) vê só o estado, sem nome,
     * email nem datas.
     *
     * @return array<string, mixed>|null
     */
    public static function detailPayload(Proposal $proposal, $user, bool $anonymised, bool $hasPolicy): ?array
    {
        $consentOn = InsuranceRgpdConsent::enabled();
        $editOn = self::personEditEnabled();
        if (! $consentOn && ! $editOn) {
            return null;
        }

        $role = $user->getRoleNames()->first();
        $isCreator = (int) $proposal->creator_id === (int) $user->id;
        // LF-1773 (W3): nothing to resend or correct once the RGPD erasure is pending or done.
        $erasureBlocks = $consentOn && (\App\Services\Insurance\InsuranceRgpdErasure::pending($proposal) || \App\Services\Insurance\InsuranceRgpdErasure::erased($proposal));
        $canManage = ! $hasPolicy && ! $anonymised && ! $erasureBlocks
            && (in_array($role, self::MANAGE_ROLES, true) || $isCreator);
        $canResendRole = \App\Support\InsuranceRgpdResendAccess::roleAllows($user, $proposal);
        $ocrReady = $consentOn && $editOn && $canManage && CitizenCardExtractionService::enabled();

        $proposal->unsetRelations();
        $people = [];
        foreach (InsuranceRgpdConsent::peopleFor($proposal) as $person) {
            $consent = $consentOn ? InsuranceRgpdConsent::activeFor($proposal, $person['type'], $person['id']) : null;
            $state = $consentOn ? ($consent?->state() ?? 'none') : 'none';

            $row = [
                'type' => $person['type'],
                'id' => $person['id'],
                'role' => $person['role'],
                'state' => $state,
                // LF-101093: why the last send failed (the relay's message, which
                // may quote the address): never to the anonymised view.
                'send_failure' => $anonymised ? null : $consent?->sendFailureReason(),
                'sent_at' => $anonymised ? null : $consent?->sent_at?->format('d/m/Y, H:i'),
                'signed_at' => $anonymised ? null : $consent?->signed_at?->format('d/m/Y, H:i'),
                'rejected_at' => $anonymised ? null : $consent?->rejected_at?->format('d/m/Y, H:i'),
                'name' => $anonymised ? null : $person['name'],
                'email' => $anonymised ? null : $person['email'],
                'birth_date' => null,
                // LF-1773: the emission wizard read this person's CC; the
                // coordinator (anonymised) sees only that it happened.
                'emission_cc_read' => ($read = $consent?->emissionCcRead()) === null ? null
                    : ($anonymised ? ['date' => null, 'consultant' => null] : $read),
                // U2: the emission reading (confirmed / contested).
                'emission_read' => $consentOn && $consent?->isSigned() && $consent->emission_cc_read_at !== null
                    ? ($consent->emission_cc_read_contested_at !== null ? 'contested' : 'confirmed') : null,
                'cc_reading_block' => $consentOn ? $consent?->ownCcReadingRefusal() : null,
                // LF-1773 (D): the red alert when the person contested the emission reading.
                'cc_read_contested_alert' => $consentOn && $consent?->emission_cc_read_contested_at !== null
                    ? InsuranceRgpdConsent::contestAlert(
                        $anonymised ? $person['role'] : ($person['name'] ?: $person['role']),
                        $anonymised ? null : $consent->emissionCcRead()['consultant'] ?? null,
                        $anonymised ? null : $consent->emissionCcRead()['date'] ?? null,
                        $consent->contestCopyState(),
                    ) : null,
                'can_resend' => $consentOn && $canResendRole && ! $anonymised && ! $erasureBlocks && in_array($state, ['none', 'pending', 'sent', 'send_failed', 'type_off'], true),
                'can_edit' => $editOn && $canManage,
                'cc_document_id' => null,
                'can_read_cc' => false,
            ];

            if (! $anonymised) {
                $model = $person['type'] === InsuranceRgpdConsent::PERSON_POLICYHOLDER
                    ? Policyholder::find($person['id'])
                    : InsuredPerson::find($person['id']);
                $row['birth_date'] = $model?->getRawOriginal('birth_date');
            }

            if ($ocrReady) {
                $document = Document::where('proposal_id', $proposal->id)
                    ->where($person['type'] === InsuranceRgpdConsent::PERSON_POLICYHOLDER ? 'policyholder_id' : 'insured_person_id', $person['id'])
                    ->whereNull('purged_at')
                    ->where(fn ($q) => $q->where('identity_document_type', 'cc')->orWhere(fn ($q2) => $q2->where('document_type', 'cc')->whereNull('identity_document_type')))
                    ->orderByRaw("CASE WHEN document_side IN ('front','single') OR cc_side = 'front' THEN 0 ELSE 1 END")
                    ->orderBy('id')
                    ->first();
                $row['cc_document_id'] = $document?->id;
                $row['can_read_cc'] = $document !== null
                    && InsuranceRgpdConsent::ocrRefusal($proposal, $person['type'], $person['id']) === null;
            }

            $people[] = $row;
        }

        // LF-1773 (A): the erasure waiting for the team's confirmation.
        $erasure = $consentOn ? \App\Services\Insurance\InsuranceRgpdErasure::pendingSummary($proposal) : null;
        if ($erasure !== null) {
            $erasure['can_confirm'] = ! $anonymised && self::canConfirmErasure($user, $proposal);
        }

        // U4: once the erasure is done, one summary line instead of the people.
        $erasedOn = $consentOn && \App\Services\Insurance\InsuranceRgpdErasure::erased($proposal)
            ? \Carbon\Carbon::parse(\Illuminate\Support\Facades\DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('rgpd_erasure_completed_at'))->timezone('Europe/Lisbon')->format('d/m/Y')
            : null;

        return [
            'consent_enabled' => $consentOn,
            // LF-100389 (R2): what THIS viewer has to do here, from the same
            // rule as the buttons (can_resend / can_edit / can_confirm). The
            // page's tab number and Resumo line only render it.
            'pending_actions' => self::pendingActions($people, $erasure, $erasedOn !== null),
            'erasure' => $erasure,
            'erased_on' => $erasedOn,
            'edit_enabled' => $editOn,
            'any_rejected' => collect($people)->contains(fn ($p) => in_array($p['state'], ['rejected', 'withdrawn'], true)),
            'people' => $people,
        ];
    }

    /** Requests that never went out, for who may send them (or fix the email); an erasure for who confirms it. */
    private const UNSENT_STATES = ['none', 'pending', 'send_failed', 'type_off'];

    /**
     * @param  array<int, array<string, mixed>>  $people
     * @return array{unsent: int, erasure: bool, erasure_to_confirm: bool, count: int}
     */
    private static function pendingActions(array $people, ?array $erasure, bool $erased): array
    {
        $unsent = $erased ? 0 : collect($people)->filter(fn (array $p) => (in_array($p['state'], self::UNSENT_STATES, true) && $p['can_resend'])
            || ($p['state'] === 'email_invalid' && $p['can_edit']))->count();
        $toConfirm = $erasure !== null && ! empty($erasure['can_confirm']);

        return ['unsent' => $unsent, 'erasure' => $erasure !== null, 'erasure_to_confirm' => $toConfirm, 'count' => $unsent + ($toConfirm ? 1 : 0)];
    }

    // ------------------------------------------------------------------ S3

    /**
     * LF-100389: the states in which no request went out yet — the same rule
     * as the page's button (rgpdSendLabel in resources/js/lib/insuranceRgpd.js).
     */
    public const NEVER_SENT_STATES = ['none', 'pending'];

    /** Reenvia o pedido (só pendente / por enviar: nunca a quem assinou ou recusou). */
    public function resend(Request $request, $id, string $type, $personId)
    {
        abort_unless(InsuranceRgpdConsent::enabled(), 404);
        $proposal = $this->insuranceRgpdResendAccess($id);
        $person = $this->personOrAbort($proposal, $type, $personId);
        if (\App\Services\Insurance\InsuranceRgpdErasure::erased($proposal)) {
            return $this->reply($request, self::ERASED, 422);
        }
        if (\App\Services\Insurance\InsuranceRgpdErasure::pending($proposal)) {
            return $this->reply($request, self::ERASURE_PENDING, 422);
        }

        $active = InsuranceRgpdConsent::activeFor($proposal, $person['type'], $person['id']);
        if ($active && ($active->signed_at !== null || $active->rejected_at !== null)) {
            return $this->reply($request, 'Esta pessoa já respondeu ao pedido de consentimento: não é possível reenviar.', 422);
        }

        // The button's rule (rgpdSendLabel, U25): «Enviar pedido» while the
        // request never went out, «Reenviar» once it did or was tried.
        $firstSend = in_array($active?->state() ?? 'none', self::NEVER_SENT_STATES, true);

        $consent = InsuranceRgpdConsent::dispatchForPerson($proposal, $person, Auth::id());
        // Review #1: the person answered while this resend ran: nothing was sent.
        if ($consent->signed_at !== null || $consent->rejected_at !== null) {
            return $this->reply($request, 'Esta pessoa já respondeu ao pedido de consentimento: não é possível reenviar.', 422);
        }
        if ($consent->sent_at === null) {
            // LF-101093: the real case, not always «confirme as Configurações».
            return $this->reply($request, match ($consent->state()) {
                'email_invalid' => 'O pedido não saiu: o email da pessoa é inválido. Corrija o email da pessoa e reenvie.',
                'type_off' => 'O pedido não saiu: '.lcfirst((string) ($consent->sendFailureRow()->context['error'] ?? 'o tipo de email está desligado em Admin → Definições de Email.')),
                // Review #3: the relay's text may quote the client's address — never to an anonymised profile.
                'send_failed' => \App\Support\InsuranceRgpdResendAccess::anonymised(Auth::user())
                    ? 'O pedido não saiu. Peça a quem acompanha a proposta para confirmar o motivo.'
                    : 'O pedido não saiu. Motivo: '.$consent->sendFailureReason(),
                default => 'O pedido não saiu: confirme as Configurações de Email.',
            }, 422);
        }
        $verb = $firstSend ? 'enviado' : 'reenviado';
        InsuranceRgpdConsent::logHistory($proposal, Auth::id(), 'Pedido de consentimento RGPD '.$verb.': '.($person['role'] ?? 'uma pessoa'));

        return $this->reply($request, 'Pedido de consentimento '.$verb.'.');
    }

    // ------------------------------------------------------------------ S4

    public static function personEditEnabled(): bool
    {
        return filter_var(config('services.insurance_rgpd.person_edit_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /** Corrige o nome e/ou a data de nascimento (manual), com motivo e auditoria. */
    public function editPerson(Request $request, $id, string $type, $personId)
    {
        abort_unless(self::personEditEnabled(), 404);
        $proposal = $this->insuranceRgpdManageAccess($id);
        $person = $this->personOrAbort($proposal, $type, $personId);

        // As mesmas regras do assistente (PersonRequest) para estes dois campos.
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'birth_date' => ['sometimes', 'required', 'date', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ], [
            'reason.required' => 'Indique o motivo da correção.',
            'reason.min' => 'Indique o motivo da correção.',
        ]);

        $fields = array_intersect_key($validated, array_flip(['name', 'birth_date']));
        if ($fields === []) {
            return $this->reply($request, 'Indique o nome ou a data de nascimento a corrigir.', 422);
        }

        $changed = $this->applyEdit($proposal, $person, $fields, $validated['reason'], 'manual');
        if ($changed === []) {
            return $this->reply($request, 'Nada a corrigir: os valores indicados são iguais aos atuais.', 422);
        }

        return $this->reply($request, 'Correção registada.', 200, [
            'changed' => $changed,
            // P1: permitido enquanto não há apólice, com o aviso para a seguradora.
            'warning' => 'Se a proposta já foi passada à seguradora, comunique a correção à Real Vida.',
        ]);
    }

    /**
     * Grava a correção na pessoa (e na linha gémea quando o tomador é a 1.ª
     * pessoa segura), uma linha de auditoria por campo mudado e uma linha no
     * histórico SEM os valores. Tudo numa transação, com a proposta bloqueada e
     * a apólice relida (uma apólice criada entretanto recusa).
     *
     * @param  array{type: string, id: int, name: ?string, covers_insured_id: ?int}  $person
     * @param  array<string, string>  $fields  name e/ou birth_date
     * @return list<string> os campos que mudaram
     */
    private function applyEdit(Proposal $proposal, array $person, array $fields, string $reason, string $source): array
    {
        return DB::transaction(function () use ($proposal, $person, $fields, $reason, $source) {
            Proposal::whereKey($proposal->id)->lockForUpdate()->first();
            abort_if(Policy::where('proposal_id', $proposal->id)->exists(), 403, 'A proposta já tem apólice: não é possível corrigir os dados.');

            $primary = $person['type'] === InsuranceRgpdConsent::PERSON_POLICYHOLDER
                ? Policyholder::whereKey($person['id'])->lockForUpdate()->firstOrFail()
                : InsuredPerson::whereKey($person['id'])->lockForUpdate()->firstOrFail();
            $twin = $person['covers_insured_id']
                ? InsuredPerson::whereKey($person['covers_insured_id'])->lockForUpdate()->first()
                : null;

            $changed = [];
            foreach (['name', 'birth_date'] as $field) {
                if (! array_key_exists($field, $fields)) {
                    continue;
                }
                $new = $field === 'name'
                    ? trim(preg_replace('/\s+/u', ' ', (string) $fields[$field]))
                    : \Carbon\Carbon::parse($fields[$field])->format('Y-m-d');
                $old = $primary->getRawOriginal($field);
                // A correction compares the name exactly (after the whitespace
                // collapse above): fixing only the capitals is a real change.
                // sameValue() is case-insensitive and stays as it is for its
                // other callers; the date keeps it.
                $same = $field === 'name'
                    ? trim(preg_replace('/\s+/u', ' ', (string) $old)) === $new
                    : CitizenCardHolderReview::sameValue($field, $old, $new);
                if ($same) {
                    continue;
                }

                $primary->{$field} = $new;
                if ($twin) {
                    $twin->{$field} = $new;
                }
                DB::table('insurance_person_edits')->insert([
                    'proposal_id' => $proposal->id,
                    'person_type' => $person['type'],
                    'person_id' => $person['id'],
                    'user_id' => Auth::id(),
                    'field' => $field,
                    'old_value' => $old,
                    'new_value' => $new,
                    'source' => $source,
                    'reason' => mb_substr($reason, 0, 255),
                    'created_at' => now(),
                ]);
                InsuranceRgpdConsent::logHistory(
                    $proposal,
                    Auth::id(),
                    ($field === 'name' ? 'Nome corrigido' : 'Data de nascimento corrigida').' por '.(Auth::user()?->name ?? 'utilizador').': '.$reason
                );
                $changed[] = $field;
            }

            if ($changed !== []) {
                $primary->save();
                $twin?->save();

                // The link a still-pending person received shows (and asks to
                // sign with) client_name: it follows the correction. A signed or
                // refused row is proof of what was answered and stays as it was.
                if (in_array('name', $changed, true) && InsuranceRgpdConsent::enabled()) {
                    $column = $person['type'] === InsuranceRgpdConsent::PERSON_POLICYHOLDER ? 'policyholder_id' : 'insured_person_id';
                    InsuranceRgpdConsent::where('proposal_id', $proposal->id)
                        ->where($column, $person['id'])
                        ->whereNull('superseded_at')
                        ->whereNull('signed_at')
                        ->whereNull('rejected_at')
                        ->update(['client_name' => $primary->name, 'updated_at' => now()]);
                }
            }

            return $changed;
        });
    }

    // ------------------------------------------------------------------ S5

    /**
     * Lê o CC (#691) de uma pessoa da proposta: só devolve sugestões de nome e
     * data de nascimento, nada fica guardado. Com a flag, o leitor ligado e o
     * consentimento ASSINADO dessa pessoa (InsuranceRgpdConsent::ocrRefusal).
     */
    public function extractCitizenCard(Request $request, $id, string $type, $personId, $documentId)
    {
        return $this->citizenCardResponse(function () use ($id, $type, $personId, $documentId) {
            $expires = time() + 600;
            $before = DB::transaction(fn () => $this->insuranceCitizenCardContext($id, $type, $personId, $documentId, $expires));
            abort_unless(CitizenCardExtractionService::enabled(), 503);
            $bytes = DocumentStorageService::getDecryptedContents($before['document']);
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'application/pdf'], true), 422);
            $suggestions = app(CitizenCardExtractionService::class)->extract($bytes, $mime ?: '');
            unset($bytes);

            // Nenhuma chamada de rede segura o bloqueio da proposta: reautoriza e
            // recusa uma troca, retirada ou alteração que tenha acontecido entretanto.
            return DB::transaction(function () use ($id, $type, $personId, $documentId, $expires, $before, $suggestions) {
                $after = $this->insuranceCitizenCardContext($id, $type, $personId, $documentId, $expires);
                abort_unless(CitizenCardExtractionService::enabled(), 503);
                abort_unless(hash_equals($before['revision'], $after['revision']), 409);

                return $this->citizenCardPayload($after) + ['suggestions' => $suggestions];
            });
        });
    }

    /** Aplica os campos que o consultor escolheu das sugestões: é a correção da secção 7, com origem `cc`. */
    public function confirmCitizenCard(Request $request, $id, string $type, $personId, $documentId)
    {
        return $this->citizenCardResponse(function () use ($request, $id, $type, $personId, $documentId) {
            // Nunca guardar o que foi lido na sessão se a validação falhar.
            $validator = Validator::make($request->all(), [
                'confirmed' => 'required|accepted',
                'revision' => 'required|string|max:100',
                'document_revision' => 'required|string|size:64',
                'reason' => 'required|string|min:3|max:255',
                'fields' => 'required|array:name,birth_date|min:1',
                'fields.name' => 'sometimes|required|string|max:255',
                'fields.birth_date' => 'sometimes|required|date|before_or_equal:today',
            ]);
            if ($validator->fails()) {
                return response()->json(['message' => 'Verifique os campos selecionados e o motivo.'], 422);
            }
            $data = $validator->validated();
            $expires = (int) explode('.', $data['revision'])[0];
            abort_unless($expires >= time() && $expires <= time() + 600, 409);

            return DB::transaction(function () use ($id, $type, $personId, $documentId, $expires, $data) {
                $context = $this->insuranceCitizenCardContext($id, $type, $personId, $documentId, $expires);
                abort_unless(CitizenCardExtractionService::enabled(), 503);
                abort_unless(hash_equals($context['revision'], $data['revision'])
                    && hash_equals($context['document_revision'], $data['document_revision']), 409);

                $changed = $this->applyEdit($context['proposal'], $context['person'], $data['fields'], $data['reason'], 'cc');

                return ['changed' => $changed, 'current' => $this->currentValues($context['person'])];
            });
        });
    }

    /** O contexto autorizado de uma leitura (dentro de uma transação, com bloqueios). */
    private function insuranceCitizenCardContext($id, string $type, $personId, $documentId, int $expires): array
    {
        abort_unless(InsuranceRgpdConsent::enabled(), 404);
        // Uma conta arquivada ou com o cargo mudado durante uma chamada longa não reutiliza relações em cache.
        $actor = Auth::user()?->refresh();
        abort_unless($actor && ! $actor->hasRole(\App\Http\Middleware\EnsureUserIsActive::INACTIVE_ROLE), 403);

        $proposal = $this->insuranceRgpdManageAccess($id);
        // A leitura aplica-se através da edição: ambas as flags (spec §8).
        abort_unless(self::personEditEnabled(), 404);
        abort_if(IdentityDocumentAccess::refusal($actor, $proposal) !== null, 403);
        Proposal::whereKey($proposal->id)->lockForUpdate()->first();

        $person = $this->personOrAbort($proposal, $type, $personId);

        // Gate positivo desta pessoa, relido em cada chamada: um consentimento
        // retirado enquanto o fornecedor lia descarta o resultado (409).
        $reason = InsuranceRgpdConsent::ocrRefusal($proposal, $person['type'], $person['id'], lock: true);
        if ($reason !== null) {
            throw new \App\Exceptions\CitizenCardConsentRefused($reason);
        }

        $document = Document::where('proposal_id', $proposal->id)
            ->where($person['type'] === InsuranceRgpdConsent::PERSON_POLICYHOLDER ? 'policyholder_id' : 'insured_person_id', $person['id'])
            ->whereNull('purged_at')->lockForUpdate()->findOrFail($documentId);
        abort_unless($document->identity_document_type === 'cc'
            || ($document->document_type === 'cc' && ! $document->identity_document_type), 404);
        abort_if((int) $document->size > 16 * 1024 * 1024, 422);
        $disk = DocumentStorageService::diskFor($document->path);
        abort_unless($disk, 404);
        abort_if(Storage::disk($disk)->size($document->path) > 24 * 1024 * 1024, 422);
        $stream = Storage::disk($disk)->readStream($document->path);
        abort_unless(is_resource($stream), 404);
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            $digest = hash_final($hash);
        } finally {
            fclose($stream);
        }

        $current = $this->currentValues($person);
        $docRevision = hash_hmac('sha256', json_encode([
            $document->id, $proposal->id, $person['type'], $person['id'], Auth::id(), $document->path,
            $document->updated_at?->toJSON(), $digest,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
        $revision = $expires.'.'.hash_hmac('sha256', json_encode([$docRevision, $expires, $current], JSON_THROW_ON_ERROR), (string) config('app.key'));

        return ['proposal' => $proposal, 'person' => $person, 'document' => $document,
            'revision' => $revision, 'document_revision' => $docRevision];
    }

    /** @return array{name: ?string, birth_date: ?string} */
    private function currentValues(array $person): array
    {
        $row = $person['type'] === InsuranceRgpdConsent::PERSON_POLICYHOLDER
            ? Policyholder::find($person['id'])
            : InsuredPerson::find($person['id']);

        return ['name' => $row?->getRawOriginal('name'), 'birth_date' => $row?->getRawOriginal('birth_date')];
    }

    private function citizenCardPayload(array $context): array
    {
        return [
            'proposal_id' => $context['proposal']->id,
            'person_type' => $context['person']['type'],
            'person_id' => $context['person']['id'],
            'document_id' => $context['document']->id,
            'current' => $this->currentValues($context['person']),
            'revision' => $context['revision'],
            'document_revision' => $context['document_revision'],
        ];
    }

    private function citizenCardResponse(callable $work): JsonResponse
    {
        try {
            $result = $work();
            $response = $result instanceof JsonResponse ? $result : response()->json($result);
        } catch (\App\Exceptions\CitizenCardConsentRefused $refusal) {
            // Uma razão fixa, sem dados, em pt-PT (o gate do consentimento).
            $response = response()->json(['message' => $refusal->getMessage(), 'reason' => 'rgpd_consent'], 409);
        } catch (Throwable $error) {
            // Corpos do fornecedor, bindings SQL e bytes não chegam ao erro nem ao browser.
            $status = $error instanceof HttpExceptionInterface ? $error->getStatusCode() : 503;
            if ($error instanceof \Illuminate\Database\QueryException
                && in_array((int) ($error->errorInfo[1] ?? 0), [1020, 1213], true)) {
                $status = 409;
            }
            if ($error instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                $status = 404;
            }
            $response = response()->json(['message' => match ($status) {
                409 => 'O documento ou os dados mudaram. Repita a leitura.',
                403, 404 => 'Não é possível aceder a este documento ou pessoa.',
                422 => 'O documento não pode ser processado.',
                default => 'A leitura está indisponível. Pode corrigir os dados manualmente.',
            }], $status);
        }

        return $response->header('Cache-Control', 'private, no-store')->header('Pragma', 'no-cache');
    }
}

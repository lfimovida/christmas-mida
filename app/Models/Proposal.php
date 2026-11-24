<?php

namespace App\Models;

use App\Services\ProcessAssignmentService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class Proposal extends Model
{
    use HasFactory;
    protected $guarded = [];

    protected $casts = [
        'assigned_at' => 'datetime',
        'creator_id' => 'integer',
        'assigned_id' => 'integer',
        'credit_manager_id' => 'integer',
        'business_partner_id' => 'integer',
        'business_sector_id' => 'integer',
        'proposal_status_id' => 'integer',
        'docs_request_sent_at' => 'datetime',
        'docs_submitted_at' => 'datetime',
        'docs_approved_at' => 'datetime',
        'docs_last_rejection_at' => 'datetime',
        'docs_request_send_failed' => 'boolean',
        'pending_side_manual' => 'boolean',
        'escriturado_at' => 'datetime',
        'banks_responded_at' => 'datetime',
        'banks_daily_reminder_last_sent_on' => 'date',
        'banks_reminder_interval_business_days' => 'integer',
        'banks_auto_reminders_enabled' => 'boolean',
        'banks_first_sent_at' => 'datetime',
        'bank_choice_sent_at' => 'datetime',
        'bank_selected_at' => 'datetime',
        'banks_responded_by' => 'integer',
        'rgpd_consent_flow_exempt' => 'boolean',
        // LF-1460 — o pedido dos documentos do imóvel (separado do ciclo docs_*).
        'property_docs_requested_at' => 'datetime',
        'property_docs_request_send_failed' => 'boolean',
        'property_docs_submitted_at' => 'datetime',
        'property_valuation_requested_at' => 'datetime',
        'property_valuation_requested_by' => 'integer',
    ];

    /**
     * Maps each workflow stage to the side responsible for the next action
     * (Cliente, GC = gestão de crédito, Banco, C = consultor). Terminal stages
     * map to null — the pending_side is frozen at whatever it was when the
     * process closed, since there's no further pending action.
     */
    public const STAGE_TO_PENDING_SIDE = [
        'Novo'                          => 'C',
        'RGPD enviado'                  => 'Cliente',
        'RGPD Submetido'                => 'GC',
        'Documentos requisitados'       => 'Cliente',
        'Documentos em validação'       => 'GC',
        'Documentos Aprovados'          => 'GC',
        'Simulação banco'               => 'Banco',
        'Simulação de Bancos Enviada'   => 'Cliente',
        'Banco Selecionado'             => 'Banco',
        // Client decision 18/08 (LF-346): after the bank approves the credit the
        // next move is the GC's, not the client's.
        'Crédito Aprovado'              => 'GC',
        'Escrituras Agendada'           => 'Banco',
        'Escriturado'                   => null,
        'Cancelado'                     => null,
        'Descontinuado'                 => null,
        'Recusado RGPD'                 => null,
    ];

    /**
     * Stages where the process is still inside the RGPD consent phase. The
     * consent clock (reminders + auto-refusal) only applies here: a process
     * that moved past RGPD (manual override, consent collected offline) or
     * already ended must never be flipped to 'Recusado RGPD' by the cron —
     * client decision 2026-07-23 after the first live run refused
     * advanced/closed processes.
     */
    public const RGPD_PENDING_STAGES = ['Novo', 'RGPD enviado', 'RGPD Submetido'];

    /**
     * Terminal stages — a process that reached one of these is closed and is no
     * longer waiting on the client for anything. Single source of truth reused by
     * ProcessManagementController::COMPLETED_STAGES, the docs-refresh window
     * (LF-299) and the validated-document-removed notice (LF-100101), so a
     * cancelled process never emails the client "reenvie este documento".
     */
    public const COMPLETED_STAGES = ['Escriturado', 'Cancelado', 'Descontinuado', ...self::WRITE_LOCKED_STAGES];

    /**
     * LF-100480: etapas em que NENHUMA escrita é aceite (nem ao cliente) — fonte
     * única de rgpdRefusedWriteRefusal, de canEditProposal e (via
     * COMPLETED_STAGES, que as contém) de outgoingSendRefusal. As etapas
     * fechadas continuam a ser as mesmas; as notas internas são a exceção, em
     * canEditProposal('add_note').
     */
    public const WRITE_LOCKED_STAGES = ['Recusado RGPD'];

    /**
     * LF-100483: etapas finais de que só se sai com confirmação explícita
     * (kanban e detalhe) — as fechadas menos as de recusa.
     *
     * @return array<int, string>
     */
    public static function finalStagesRequiringExitConfirmation(): array
    {
        return array_values(array_diff(self::COMPLETED_STAGES, self::WRITE_LOCKED_STAGES));
    }

    /**
     * The documental window (LF-100081, L&F decision 20/08). The client has 30
     * days from the document request to deliver a COMPLETE set; after that the
     * process is cancelled automatically. This replaces the 90-day / 18-reminder
     * calendar, which exempted partial submissions from the cancellation.
     */
    public const DOCS_WINDOW_DAYS = 30;

    /**
     * The deadline is the client's, so it is counted in his calendar days, not
     * the server's. APP_TIMEZONE is UTC in every environment, and a document
     * request sent at 00:30 Lisbon lands on the previous UTC date — counting in
     * UTC would age the process by a day and cancel it early.
     */
    public const DOCS_WINDOW_TIMEZONE = 'Europe/Lisbon';

    /**
     * Stages where the documental clock still runs — the client owes documents,
     * or the team is validating what he sent. Anything past these has left the
     * documentation phase and must never be cancelled by docs:check-expired.
     */
    public const DOCS_WINDOW_STAGES = ['Documentos requisitados', 'Documentos em validação'];

    /**
     * LF-100450: etapas anteriores ao pedido de documentos. Só um envio feito
     * a partir delas faz avançar o processo para «Documentos requisitados»;
     * qualquer outro envio é um reenvio e não mexe na etapa.
     */
    public const BEFORE_DOCS_REQUEST_STAGES = ['Novo', 'RGPD enviado', 'RGPD Submetido'];

    /**
     * Etapas terminais: nunca se «devolve» um processo daqui a Documentos
     * requisitados (reanimaria um processo fechado).
     */
    public const CLOSED_STAGES = self::COMPLETED_STAGES;

    /**
     * LF-100450: o processo está para lá de «Documentos requisitados» (e ainda
     * aberto) — o reenvio do pedido de documentos pergunta à gestora se quer
     * deixar a etapa como está ou devolvê-lo.
     */
    public static function stageIsPastDocsRequested(?string $stage): bool
    {
        return $stage !== null
            && $stage !== 'Documentos requisitados'
            && !in_array($stage, self::BEFORE_DOCS_REQUEST_STAGES, true)
            && !in_array($stage, self::CLOSED_STAGES, true);
    }

    /**
     * LF-1460 (revisão A do #535): a fase documental da análise já acabou para
     * este processo — está para lá de «Documentos em validação» e ainda aberto
     * (Documentos Aprovados, simulações, Banco Selecionado, Crédito Aprovado…),
     * mesmo que a gestora o tenha avançado à mão sem a documentação aprovada.
     * A página por token deixa então a secção da análise só de leitura: um
     * «Submeter» dali puxava a etapa para trás, para «Documentos em validação»
     * (#514 — a etapa nunca recua a partir da página do cliente). Para voltar a
     * pedir documentos a gestora devolve o processo a «Documentos requisitados».
     */
    public const ANALYSIS_CLOSED_RESEND_REFUSAL = 'A fase de documentos deste processo já terminou: um reenvio sem devolver o processo mandava ao cliente um link fechado. Usa «Reenviar e devolver o processo a Documentos requisitados».';

    public function analysisDocsClosedByStage(): bool
    {
        return self::stageIsPastDocsRequested($this->stage)
            && !in_array($this->stage, self::DOCS_WINDOW_STAGES, true);
    }

    /** LF-1460: a etapa vem depois de $reference na ordem do funil (fechadas excluídas). */
    public static function stageIsAfter(?string $stage, string $reference): bool
    {
        $order = array_keys(self::STAGE_TO_PENDING_SIDE);
        $at = array_search($stage, $order, true);
        $ref = array_search($reference, $order, true);

        return $at !== false && $ref !== false && $at > $ref && !in_array($stage, self::CLOSED_STAGES, true);
    }

    public static function pendingSideForStage(?string $stage): ?string
    {
        return self::STAGE_TO_PENDING_SIDE[$stage] ?? null;
    }

    /**
     * The effective pending side to REPORT — the single source of truth shared by
     * the lateral "De que lado estão as pendências?" card and Mida.
     *
     * It mirrors, in PHP, exactly what Detail.jsx derives from the
     * `stagePendingSideMap` prop: an automatic (non-manual) process in a
     * non-terminal stage follows the stage mapping; a manual pin or a terminal
     * stage (mapping to null, side frozen) defers to the stored pending_side.
     *
     * Why not just read the pending_side column? The booted() saving() hook keeps
     * the column aligned with the stage, but only for saves that go through
     * Eloquent. A raw-SQL stage advance (the documented prod practice — no
     * terminal, edits land via phpMyAdmin) bypasses the hook and leaves the
     * column stale. Deriving here means the card and Mida agree regardless of how
     * the stage was last changed.
     */
    public function effectivePendingSide(): ?string
    {
        if (! $this->pending_side_manual) {
            $auto = self::pendingSideForStage($this->stage);
            if ($auto !== null) {
                return $auto;
            }
        }

        return $this->pending_side;
    }

    /**
     * Keep pending_side in sync with stage. Whenever the stage column changes
     * (via service, controller or any other path), the side flips automatically
     * to whoever owns the next action — without anyone having to click on the
     * cartão "De que lado estão as pendências?". Terminal stages leave the
     * existing pending_side untouched.
     */
    protected static function booted(): void
    {
        static::saving(function (Proposal $proposal) {
            // Manual override always wins: when the pending_side was set by hand
            // (pending_side_manual = true) the stage-driven auto-sync is skipped.
            if ($proposal->isDirty('stage') && !$proposal->pending_side_manual) {
                $side = self::pendingSideForStage($proposal->stage);
                if ($side !== null) {
                    $proposal->pending_side = $side;
                }
            }

            // A credit process is numbered from the moment it exists, not when
            // it starts moving. Client request 2026-07-29: the number is what
            // the client is told to quote when following up, so it has to be
            // there before the deed — before anything, in fact.
            //
            // This lives on saving() rather than creating() on purpose: it also
            // catches any legacy row saved without a number, so nothing can
            // travel the funnel as "N/A" again. Once every credit proposal is
            // numbered the extra query only ever runs on creation.
            //
            // Credit only. Insurance proposals (sector 1) have never carried an
            // LFS number and none of the 91 in the database has one; numbering
            // them now would be a change nobody asked for.
            if (!$proposal->number
                && (int) $proposal->business_sector_id === ProcessAssignmentService::SECTOR_CREDIT
            ) {
                $proposal->number = self::generateNumber();
            }
        });

        // LF-100571: a deleted process keeps its number forever. Without this,
        // deleting the highest-numbered process handed its number to the next
        // one, and every link issued by number for the deleted process (emails,
        // notifications) opened somebody else's.
        static::deleting(function (Proposal $proposal) {
            // LF-100389: the WhatsApp of the proposal (rows of every sector,
            // the conversation files after the commit, an insurance proposal's
            // meetings and recording consent), in one place for every delete.
            \App\Services\WhatsAppLedgerCleanup::proposal($proposal);

            $number = (string) $proposal->number;
            if ($proposal->isCredit()
                && ctype_digit($number)
            ) {
                self::raiseNumberHighWater((int) $number);
            }
        });
    }

    /** Scope of the credit row in process_number_sequences. */
    private const NUMBER_SEQUENCE_SCOPE = 'credit';

    /**
     * LF-100571. Records $number as given, so generateNumber() never hands it
     * out again even once no row carries it.
     */
    private static function raiseNumberHighWater(int $number): void
    {
        if (! Schema::hasTable('process_number_sequences')) {
            return;
        }

        // The migration seeds the row; insertOrIgnore only covers a table
        // restored without it. Then a single UPDATE: it takes the row lock
        // that generateNumber() also takes first, so a create overlapping
        // this delete waits for it and sees the raised value.
        DB::table('process_number_sequences')->insertOrIgnore([
            'scope'       => self::NUMBER_SEQUENCE_SCOPE,
            'last_number' => 0,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
        DB::table('process_number_sequences')
            ->where('scope', self::NUMBER_SEQUENCE_SCOPE)
            ->update([
                'last_number' => DB::raw('GREATEST(last_number, ' . $number . ')'),
                'updated_at'  => now(),
            ]);
    }

    /**
     * The continuous sequence starts above this value. Client request
     * 2026-08-10: numbers should convey scale, so the first one is 5001
     * rather than 001. Legacy per-month numbers never went past 3 digits,
     * so the two ranges cannot collide.
     */
    private const NUMBER_SEQUENCE_FLOOR = 5000;

    /**
     * LF-100373. The one identifier a process carries in its detail URL
     * (/processos/detalhe/{key}): the number, which is what the lists and the
     * emails quote, and the id only for a process that has no number yet.
     */
    public function detailKey(): string
    {
        return (string) ($this->number !== null && $this->number !== '' ? $this->number : $this->id);
    }

    /**
     * Resolve a detail URL key inside $scope. The number wins; the id is only
     * a fallback for links issued before LF-100373 (emails, notifications),
     * and those ids are all far below the first number (5001), so a fallback
     * hit can never be a different process than the link meant. A key that is
     * also somebody's id therefore never overrides that somebody's number.
     */
    public static function findByDetailKey($scope, $key): ?self
    {
        $key = (string) $key;

        // A number that exists but is outside $scope is a 404, never a fall
        // through to the process whose id happens to equal it.
        if (self::where('number', $key)->exists()) {
            return (clone $scope)->where('number', $key)->first();
        }

        return ctype_digit($key) ? (clone $scope)->where('id', (int) $key)->first() : null;
    }

    /**
     * Next process number: a bare sequence number ("5001", "5002", …).
     *
     * Was duplicated verbatim as a private method in ProcessManagementController
     * and FinancialEscrituradosController; both now call this. The
     * generate-proposal-number endpoint that also called it is gone (LF-349):
     * every credit process is numbered on creation and the backfill closed the
     * historic gaps, so there was nothing left for the "Gerar número" button to
     * generate.
     *
     * The sequence is GLOBAL and CONTINUOUS — it never resets, not monthly,
     * not yearly. Client decision 2026-08-10 (second iteration, same day):
     * the LFS prefix and the month are dropped entirely; the reference is
     * only the number.
     *
     * Legacy numbers (LFS.{mm}.{001..N}, per-month sequences up to 3 digits)
     * are left untouched; the max is computed across every existing number —
     * SUBSTRING_INDEX handles both formats, returning the whole value when
     * there is no dot — and lifted to the 5000 floor, so the first number
     * under this scheme is 5001.
     *
     * Concurrency: inside a transaction the max row is locked, so two callers
     * cannot read the same max. Outside one the read and the insert are not
     * atomic, so two processes created in the same instant can compute the same
     * number. Since LF-349/LF-100095 the column carries a UNIQUE index — the
     * `[LF-n]` token in a bank's subject line has to resolve to exactly one
     * process — so that race is no longer a silent duplicate that stalls the
     * sequence: it is a 1062 on the second insert. `performInsert()` below
     * catches it and regenerates, so the collision costs a retry instead of a
     * 500 in front of whoever was creating the process.
     */
    public static function generateNumber(): string
    {
        // LF-100571: numbers of deleted processes still count as given. The
        // sequence row is locked BEFORE the proposals scan, in the same order
        // as a delete (deleting hook, then the row), so a create overlapping
        // the deletion of the highest process waits and reads the raised
        // value instead of an older snapshot. The table may not exist yet
        // while older migrations (the LF-349 backfill) number processes.
        $deletedHigh = 0;
        if (Schema::hasTable('process_number_sequences')) {
            $sequence = DB::table('process_number_sequences')
                ->where('scope', self::NUMBER_SEQUENCE_SCOPE);
            if (DB::transactionLevel() > 0) {
                $sequence->lockForUpdate();
            }
            $deletedHigh = (int) $sequence->value('last_number');
        }

        $query = self::whereNotNull('number')
            ->where('number', '!=', '')
            ->orderByRaw("CAST(SUBSTRING_INDEX(number, '.', -1) AS UNSIGNED) DESC");

        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        $last = $query->first();

        $lastSeq = $last ? (int) Str::afterLast($last->number, '.') : 0;

        return (string) (max($lastSeq, $deletedHigh, self::NUMBER_SEQUENCE_FLOOR) + 1);
    }

    /**
     * LF-349. Give a number to every credit process that has none.
     *
     * Numbering only happens on save (the hook above), so the 34 processes that
     * existed before it was introduced — and were never touched since — carry a
     * NULL number. The detail header falls back to the row id when the number is
     * missing, which means those processes announce a database id as if it were
     * their official reference: "N° GC 202" sitting next to a real "N° GC 5001".
     * Two numbers from different universes, one of them made up.
     *
     * Oldest first, so the backfill order matches the order the processes were
     * opened. Legacy LFS.mm.nnn numbers are deliberately left alone: they have
     * been quoted to clients in emails and documents for a year.
     *
     * @return array<int, array{id: int, number: string}> what was (or would be) assigned
     */
    public static function backfillMissingNumbers(bool $dryRun = false): array
    {
        $assigned = [];

        $pending = self::where('business_sector_id', ProcessAssignmentService::SECTOR_CREDIT)
            ->where(fn ($q) => $q->whereNull('number')->orWhere('number', ''))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // The sequence is read once and then advanced in memory, so a dry run
        // previews exactly the numbers a real run would write.
        $next = (int) self::generateNumber();

        foreach ($pending as $proposal) {
            $number = (string) $next++;

            if (!$dryRun) {
                // Straight to the database: saving the model would re-enter the
                // saving() hook and re-sync pending_side off the stage, which is
                // not this backfill's business.
                //
                // updated_at is pinned to itself so the backfill does not make
                // every affected process look freshly modified the morning after
                // the deploy — the GC sorts and scans by that column.
                self::where('id', $proposal->id)->update([
                    'number'     => $number,
                    'updated_at' => DB::raw('updated_at'),
                ]);
            }

            $assigned[] = ['id' => $proposal->id, 'number' => $number];
        }

        return $assigned;
    }

    /**
     * How many times a colliding process number is regenerated before giving up.
     *
     * Three is plenty: each retry re-reads the current maximum, so the only way
     * to burn one is another insert landing in the microseconds between the
     * read and ours. Losing that race three times running would mean a level of
     * concurrent process creation this business does not have.
     */
    private const NUMBER_COLLISION_RETRIES = 3;

    /**
     * Retry the insert when the process number collided.
     *
     * `generateNumber()` reads the current maximum and the insert happens after
     * — a gap two simultaneous creations can both fit through. Before the UNIQUE
     * index that produced two processes quietly sharing a number, which is
     * exactly what makes a bank's `[LF-n]` reply ambiguous. With the index it
     * would instead be an unhandled QueryException: a 500, and no process
     * created, for a collision the user had nothing to do with.
     *
     * So: catch that specific violation, mint a fresh number, try again. Any
     * other database error is rethrown untouched — this must never turn an
     * unrelated failure into a silent retry loop.
     */
    protected function performInsert(\Illuminate\Database\Eloquent\Builder $query)
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return parent::performInsert($query);
            } catch (\Illuminate\Database\QueryException $e) {
                if ($attempt >= self::NUMBER_COLLISION_RETRIES
                    || !$this->isProcessNumberCollision($e)
                ) {
                    throw $e;
                }

                \Illuminate\Support\Facades\Log::warning(
                    'Número de processo colidiu — a gerar outro',
                    ['numero' => $this->number, 'tentativa' => $attempt + 1]
                );

                $this->number = self::generateNumber();
                // The failed attempt marked the model as existing on some
                // driver paths; make sure the retry is still an INSERT.
                $this->exists = false;
            }
        }
    }

    /** A duplicate-key violation on `proposals.number`, and nothing else. */
    private function isProcessNumberCollision(\Illuminate\Database\QueryException $e): bool
    {
        if ((string) ($e->errorInfo[1] ?? '') !== '1062') {
            return false;
        }

        return str_contains($e->getMessage(), 'proposals_number_unique');
    }

    public function businessSector()
    {
        return $this->belongsTo(BusinessSector::class);
    }

    public function status()
    {
        return $this->belongsTo(ProposalStatus::class,  'proposal_status_id');
    }

    public function proposalStatusHistory()
    {
        return $this->hasMany(ProposalStatusHistory::class);
    }

    public function creator() {
        return $this->belongsTo(User::class,  'creator_id');
    }

    public function assignee() {
        return $this->belongsTo(User::class, 'assigned_id');
    }

    /**
     * Gestor(a) de Crédito assigned to this credit process (LF-148). NULL means
     * nobody is assigned yet — NOT that the Super Gestor(a) de Crédito owns it.
     * Those processes sit in the "Por Atribuir" triage queue until someone
     * assigns them explicitly.
     */
    public function creditManager() {
        return $this->belongsTo(User::class, 'credit_manager_id');
    }

    /**
     * A Gestor(a) de Crédito ATRIBUÍDA a este processo de crédito, se ainda for
     * GC. NULL quando o processo não é de crédito, não tem GC, ou a GC
     * entretanto perdeu o papel — re-verificação no momento do uso (mesmo
     * padrão de creditManagerOnCreate): trocada para Inactive na desativação,
     * deixa de assinar e de dar contactos em nome do processo.
     *
     * Query explícita (não acesso lazy) porque preventLazyLoading está ativo
     * fora de produção e o BaseNotification faz unsetRelations() antes da queue.
     */
    public function activeCreditManager(): ?User
    {
        $gc = (int) $this->business_sector_id === ProcessAssignmentService::SECTOR_CREDIT
            ? $this->creditManager()->first()
            : null;

        return $gc && ProcessAssignmentService::isValidCreditManagerTarget($gc) ? $gc : null;
    }

    /**
     * Remetente (From + Reply-To) dos emails que saem EM NOME da GC deste
     * processo: aos bancos (decisão de 18/08) e ao cliente (decisão do André
     * de 30/09, revendo a LF-308). É a GC atribuída quando tem um email
     * válido; NULL = cada chamador cai no seu remetente de recurso (bancos: o
     * default da app; cliente: config mail.credit_from).
     */
    public function creditManagerSender(): ?User
    {
        $gc = $this->activeCreditManager();
        if (!$gc) {
            return null;
        }

        // Aparado como no footerContact(): um espaço à volta do endereço não
        // pode pôr o From nos financiamentos e o Reply-To/rodapé na GC.
        $gc->email = trim((string) $gc->email);

        return filter_var($gc->email, FILTER_VALIDATE_EMAIL) ? $gc : null;
    }

    /**
     * Remetente dos emails de CLIENTE do processo de crédito: a GC atribuída
     * (creditManagerSender) ou, sem ela, o endereço dos financiamentos
     * (config mail.credit_from). NULL só quando nem esse está configurado — o
     * email sai então do remetente default (mail.from).
     *
     * @return array{address: string, name: ?string, is_gc: bool}|null
     */
    public function clientCreditSender(): ?array
    {
        $gc = $this->creditManagerSender();
        if ($gc) {
            return ['address' => $gc->email, 'name' => $gc->name, 'is_gc' => true];
        }

        return self::creditFromFallback();
    }

    /**
     * O remetente de recurso dos emails de cliente do crédito (LF-308):
     * config mail.credit_from. NULL quando o endereço está vazio.
     *
     * @return array{address: string, name: ?string, is_gc: bool}|null
     */
    public static function creditFromFallback(): ?array
    {
        $creditFrom = config('mail.credit_from');
        if (empty($creditFrom['address'])) {
            return null;
        }

        return ['address' => $creditFrom['address'], 'name' => $creditFrom['name'] ?? null, 'is_gc' => false];
    }

    /**
     * Contactos (telefone + email) a mostrar nos emails de CLIENTE deste
     * processo de crédito (LF-100134): os da Gestor(a) de Crédito ATRIBUÍDA
     * (credit_manager_id — nunca o lookup estrutural legado), com fallback POR
     * CAMPO para os contactos genéricos da empresa (config mail.footer_contacts)
     * quando a GC não tem o campo preenchido, não há GC atribuída, ou o processo
     * não é de crédito.
     *
     * Query explícita (não acesso lazy) porque preventLazyLoading está ativo
     * fora de produção e o BaseNotification faz unsetRelations() antes da queue.
     *
     * @return array{phone: string, email: string}
     */
    public function footerContact(): array
    {
        $defaults = config('mail.footer_contacts');

        $gc = $this->activeCreditManager();

        $phone = trim((string) ($gc?->phone_number ?? ''));
        $email = trim((string) ($gc?->email ?? ''));

        return [
            'phone' => $phone !== '' ? $phone : $defaults['phone'],
            'email' => $email !== '' ? $email : $defaults['email'],
        ];
    }

    /**
     * Parceiro(a) de Negócio associado a este processo de crédito — um CONTACTO
     * reutilizável (business_partners), não um utilizador (decisão da reunião
     * de 13/08: o parceiro não tem login). NULL = sem parceiro. Serve de
     * destinatário (email) das mensagens do canal do processo; o mesmo contacto
     * pode estar associado a vários processos.
     */
    public function businessPartner() {
        return $this->belongsTo(BusinessPartner::class, 'business_partner_id');
    }

    /**
     * Consultor responsável pelo processo: o atribuído (assigned_id) se existir,
     * senão o criador. Usa queries explícitas em vez de acesso lazy porque
     * preventLazyLoading está ativo fora de produção e o BaseNotification faz
     * unsetRelations() antes de serializar para a queue.
     */
    public function responsibleConsultant(): ?User
    {
        return $this->assignee()->first() ?? $this->creator()->first();
    }

    /**
     * LEGACY structure-based lookup, predating LF-148: climbs the responsible
     * consultant's supervisor chain until it finds a CreditTeamManager (the GC
     * of that consultant's structure), falling back to the CreditManager
     * ("Super Gestor(a) de Crédito") when there is no team.
     *
     * NOT the same thing as creditManager() / credit_manager_id, which is the
     * explicit assignment LF-148 introduced and the source of truth everywhere
     * else. Only the funding-deeded-client email still uses this — it was left
     * on the old model deliberately, so the two can disagree on a process whose
     * assignment does not match its structure.
     *
     * loadMissing/explicit queries because preventLazyLoading is on outside
     * production.
     */
    public function responsibleCreditManager(): ?User
    {
        $node = $this->responsibleConsultant();
        for ($i = 0; $node && $i < 10; $i++) {
            $node->loadMissing('roles');
            if ($node->hasRole('CreditTeamManager')) {
                return $node;
            }
            $node = $node->supervisor()->first();
        }

        return User::whereHas('roles', fn ($q) => $q->where('name', 'CreditManager'))
            ->orderBy('id')->first();
    }

    /**
     * Id of the Diretor(a) de Distrito Júnior whose structure this process
     * belongs to, or NULL when there is none (LF-148).
     *
     * Exists as an accessor so EmailNotificationService can target him with the
     * ordinary `user_related` recipient type — that resolver does a plain
     * property read on the model, so no changes to the notification plumbing
     * are needed, and the recipient resolves to a User, which means the notice
     * goes out by email AND in-app like every other one.
     *
     * Climbs the same supervisor chain that decides what the DDJ may assign
     * (User::getTeamMembers on JuniorDistrictDirector), so the notified person
     * is always the one who can act on it. Website submissions have no creator,
     * so they climb nothing and resolve to NULL — the send is then skipped.
     *
     * Bounded loop + loadMissing for the same reasons as
     * responsibleCreditManager() above: cycles in supervisor_id must not hang
     * the request, and preventLazyLoading is on outside production.
     */
    /**
     * LF-1773 (D) — Email Settings recipient field: the consultant who declared
     * the emission wizard's CC reading that a person of this insurance
     * proposal said they did not authorise (the latest such contest).
     */
    public function getEmissionCcReadDeclarerIdAttribute(): ?int
    {
        $id = InsuranceRgpdConsent::where('proposal_id', $this->id)
            ->whereNotNull('emission_cc_read_contested_at')
            ->orderByDesc('emission_cc_read_contested_at')
            ->value('emission_cc_read_by');

        return $id === null ? null : (int) $id;
    }

    public function getStructureDdjIdAttribute(): ?int
    {
        $node = $this->responsibleConsultant();
        for ($i = 0; $node && $i < 10; $i++) {
            $node->loadMissing('roles');
            if ($node->hasRole('JuniorDistrictDirector')) {
                return $node->id;
            }
            $node = $node->supervisor()->first();
        }

        return null;
    }

    public function funding()
    {
        return $this->hasOne(Funding::class);
    }

    public function proposalRgpdConsents()
    {
        return $this->hasMany(ProposalRgpdConsent::class);
    }

    /**
     * Whether this process PREDATES the RGPD consent flow and therefore has no
     * consent to wait for.
     *
     * This is the one place that answers "legacy or broken?", and it answers it
     * from an explicit column, never from the absence of consent rows. Absence
     * covers two opposite cases — a process older than the flow, and a process
     * whose consent dispatch silently no-opped (see
     * ProposalRgpdConsent::dispatchForProposal(), which returns false and
     * creates nothing when the proposal has no details or no holders) — and
     * reading absence as "legacy" opened every RGPD gate for the second case.
     *
     * proposals.rgpd_consent_flow_exempt is set once, by the backfill in
     * 2026_08_30_090000_add_rgpd_consent_flow_exempt_to_proposals: true for the
     * processes created before the flow was wired into all three creation paths
     * AND actually without consents. Nothing created afterwards can become
     * legacy, so a missing consent now fails CLOSED — same default as
     * rgpdFullyAccepted(), which always got this right.
     */
    public function predatesRgpdConsentFlow(): bool
    {
        return (bool) $this->rgpd_consent_flow_exempt;
    }

    /**
     * Whether this funding process is managed by the online RGPD/docs flow.
     * Everything is, except the explicitly-marked legacy processes that predate
     * it — those are managed manually, including the docs stages that are
     * otherwise system-owned, so the auto-managed-stage lock is relaxed for
     * them. A post-flow process still missing its consents is NOT legacy: it is
     * broken, and must stay inside the flow (and inside its gates).
     */
    public function isManagedByOnlineDocsFlow(): bool
    {
        return !$this->predatesRgpdConsentFlow();
    }

    /**
     * Names of the titulares who do NOT currently have a signed, live RGPD
     * consent — the ones blocking anything that needs consent from everyone.
     * Empty means the process is clear to proceed.
     *
     * The unit is the TITULAR, not the consent row: each holder is judged by
     * his own most recent non-superseded consent. Reading "the latest consent
     * on the proposal" instead let a two-titular process through whenever the
     * 1st titular signed after the 2nd was invited — which is the normal
     * ordering once a 2.º titular is added mid-process (LF-100084).
     *
     * A holder with no live consent (his only row was superseded when his
     * email was corrected) counts as pending: nothing signed is on file for
     * him, so a fresh request has to go out before the process moves.
     *
     * A holder with NO consent row at all counts as pending too (LF-100147).
     * Walking the rows alone made such a titular invisible: nothing on file
     * represented him, so nothing could report him as pending, and a process
     * whose 2.º titular was never contacted passed the gate that exists to
     * stop exactly that. The kanban move to «RGPD enviado» used to create a
     * consent for the 1st titular only, so this was the ordinary shape of a
     * two-titular process moved by hand — and the detail page has always
     * rendered that titular's pill as 'missing' (rgpdConsentsByHolder), which
     * is the disagreement this closes. See holderNamesWithoutConsentRow() for
     * the pre-22/05/2026 processes that legitimately have fewer rows.
     *
     * Zero consent rows is NOT "nobody is pending". It used to be read that
     * way, and that was the bug: dispatchForProposal() creates nothing and
     * returns false whenever the proposal has no details or no holders, so a
     * process could reach production life with no consent on file and be
     * treated exactly like a pre-flow legacy one — advanceable to «Escriturado»
     * by staff, and open to the public upload page for the client's CC, payslips
     * and bank statements, with no RGPD ever recorded.
     *
     * Only processes explicitly marked as predating the flow
     * (predatesRgpdConsentFlow(), backed by proposals.rgpd_consent_flow_exempt)
     * return empty on no rows. For every other process the absence of consents
     * means EVERY titular is pending — the same fail-closed default
     * rgpdFullyAccepted() has always used on identical input.
     *
     * The single source of truth behind the stage gate, the public documents
     * page and the detail page, so the three cannot disagree about whether
     * consent is complete.
     */
    public function pendingRgpdHolderNames(): array
    {
        $consents = $this->proposalRgpdConsents()->get();

        if ($consents->isEmpty()) {
            if ($this->predatesRgpdConsentFlow()) {
                return [];
            }

            return $this->holderNamesWithoutConsentRow($consents);
        }

        $pendingWithARow = $consents
            ->groupBy('account_holder_id')
            ->filter(function ($holderConsents) {
                $active = $holderConsents->whereNull('superseded_at')->sortByDesc('id')->first();

                return $active === null || $active->signed_at === null;
            })
            ->map(fn ($holderConsents) => $holderConsents->sortByDesc('id')->first()?->client_name)
            ->filter()
            ->values()
            ->all();

        return array_values(array_merge(
            $pendingWithARow,
            $this->holderNamesWithoutConsentRow($consents)
        ));
    }

    /**
     * The titulares of this process for whom no consent row exists at all —
     * pending by definition, since nothing was ever asked of them.
     *
     * WHY THIS NEEDS A DATE. Between 06/05/2026 (when proposal_rgpd_consents
     * was created) and 22/05/2026 17:51 WEST (5a47935f6, per-holder consent)
     * the flow created ONE consent, for the 1st titular, and never intended
     * to create more. A two-titular process from that window therefore has a
     * single row on purpose, and demanding one per titular would block it —
     * even though its 1st titular signed and the process legitimately ran to
     * the end. That shape is byte-identical to the shape the LF-100147 defect
     * produces today, so nothing structural can tell the two apart: only when
     * the rows were written can. Hence the cutoff, read from
     * config('lf.rgpd_per_holder_consent_live_at').
     *
     * The check is "were ALL of this proposal's consents written before the
     * cutoff", not "was the proposal created before it": a process that got a
     * post-cutoff consent (a 2.º titular added through SecondHolderService, a
     * resend) is inside the per-holder regime and is judged by it.
     *
     * No backfilled column is needed here — unlike #202's
     * proposals.rgpd_consent_flow_exempt, which had to invent a timestamp
     * because ZERO rows carry no date. Here the rows exist and date themselves.
     *
     * A row whose account_holder_id is NULL covers nobody. In practice none
     * exist: every creation path in the history of this table has written a
     * real holder id, and the column is nullable only for the FK's
     * nullOnDelete — which fires when the whole proposal (and with it
     * proposal_id) goes. Treating such a row as covering no titular is the
     * fail-closed reading, and costs nothing given the date guard above.
     */
    private function holderNamesWithoutConsentRow($consents): array
    {
        // Zero rows carry no date, so the regime cutoff cannot speak for them
        // (every() over nothing is true); the PR #202 marker already decided.
        $noRowsAtAll = $consents->isEmpty();

        if (!$noRowsAtAll && $this->consentsPredatePerHolderRgpd($consents)) {
            return [];
        }

        $this->loadProposalDetails();
        $details = $this->proposalDetails;

        $covered = $consents
            ->pluck('account_holder_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();

        $names = $details instanceof FundingProposal
            ? $details->accountHolders()
                ->get()
                ->reject(fn ($holder) => in_array((int) $holder->id, $covered, true))
                ->map(fn ($holder) => $holder->name ?: 'titular sem nome')
                ->values()
                ->all()
            : [];

        // No rows AND no holders is the very shape that makes
        // dispatchForProposal() no-op; callers read [] as "clear to proceed",
        // and such a process must never be clear (PR #202).
        if ($noRowsAtAll && $names === []) {
            return ['titular sem consentimento registado'];
        }

        return $names;
    }

    /**
     * Whether every consent on this proposal was written under the old
     * one-consent-per-process regime, i.e. before per-holder consent went
     * live. Such a process is never asked for the rows that regime never
     * created.
     */
    private function consentsPredatePerHolderRgpd($consents): bool
    {
        $liveAt = config('lf.rgpd_per_holder_consent_live_at');

        if (!$liveAt) {
            return false;
        }

        $cutoff = Carbon::parse($liveAt);

        return $consents->every(
            fn ($consent) => $consent->created_at !== null && $consent->created_at->lt($cutoff)
        );
    }

    /**
     * Whether the client's documents flow has to stay shut because a titular
     * has not consented yet. Scoped to processes actually managed by the online
     * flow — a legacy process has no consent to wait for and must keep working.
     */
    public function documentsBlockedByPendingRgpd(): bool
    {
        return $this->isManagedByOnlineDocsFlow()
            && $this->pendingRgpdHolderNames() !== [];
    }

    /**
     * O consentimento foi RETIRADO (ou recusado) neste processo.
     *
     * Distinto de `rgpdFullyAccepted()`: esse é false enquanto um titular ainda
     * não assinou — estado normal, em que a página pública dos documentos ainda
     * tem de abrir para explicar o que falta. Aqui a pergunta é outra: o titular
     * já esteve dentro e saiu, o processo foi expurgado e o estado é terminal.
     * Nada que venha do link público pode voltar a entrar (LF-100200): o
     * `withdraw()` responde `already_withdrawn` a uma segunda passagem, por isso
     * um ficheiro que entrasse agora não teria expurgo nenhum à frente.
     */
    public const RGPD_WRITE_REFUSAL_WITHDRAWN = 'O titular retirou o consentimento RGPD (Recusado RGPD): o processo está fechado e já não aceita alterações nem notas.';
    public const RGPD_WRITE_REFUSAL_NOT_GIVEN = 'O consentimento RGPD deste processo expirou ou não foi dado (Recusado RGPD): o processo está fechado e já não aceita alterações nem notas.';
    public const RGPD_CLOSED_REFUSAL_WITHDRAWN = 'O titular retirou o consentimento RGPD: este processo já não aceita dados novos do cliente.';
    public const RGPD_CLOSED_REFUSAL_NOT_GIVEN = 'O consentimento RGPD deste processo expirou ou não foi dado: este processo já não aceita dados novos do cliente.';

    /**
     * LF-100600: o texto de um processo fechado pelo RGPD. «Retirou» só quando
     * o titular assinou e depois saiu (assinada + rejeitada); uma recusa ou
     * expiração nunca teve assinatura.
     */
    public static function rgpdClosedRefusalFor(int $proposalId): string
    {
        $withdrawn = ProposalRgpdConsent::where('proposal_id', $proposalId)
            ->whereNotNull('signed_at')
            ->whereNotNull('rejected_at')
            ->exists();

        return $withdrawn ? self::RGPD_CLOSED_REFUSAL_WITHDRAWN : self::RGPD_CLOSED_REFUSAL_NOT_GIVEN;
    }

    public function rgpdWithdrawn(): bool
    {
        if ($this->stage === 'Recusado RGPD') {
            return true;
        }

        // Retirada = assinou e depois saiu. Uma recusa SEM assinatura de um
        // titular acrescentado a meio (LF-100084) também tem `rejected_at`, mas
        // o processo continua vivo de propósito (RgpdConsentController::reject)
        // e os links públicos do 1.º titular têm de continuar a abrir.
        return $this->proposalRgpdConsents()
            ->whereNull('superseded_at')
            ->whereNotNull('signed_at')
            ->whereNotNull('rejected_at')
            ->exists();
    }

    /**
     * Porque é que NADA pode sair deste processo para o cliente nem para um
     * banco (LF-100464): o processo já terminou, ou o consentimento RGPD não
     * está vivo em TODOS os titulares. null = pode seguir.
     *
     * Serve os envios que levam dados do cliente a terceiros (dossier aos
     * bancos, imediato ou agendado, e relatório ao cliente). Os processos
     * anteriores ao fluxo de consentimento (`rgpd_consent_flow_exempt`, sem
     * linhas de consentimento) continuam a poder enviar, como no resto da
     * plataforma; uma retirada/recusa num deles bloqueia na mesma.
     */
    /**
     * LF-100472: «Recusado RGPD» é terminal e o processo foi expurgado — as
     * escritas que ainda lhe mexiam (notas, que podem seguir ao cliente, e o
     * gestor do banco) recusam com esta frase. null = pode seguir.
     */
    public function rgpdRefusedWriteRefusal(): ?string
    {
        if (! in_array($this->stage, self::WRITE_LOCKED_STAGES, true)) {
            return null;
        }

        // LF-100600: «retirou» só se assinou e saiu; senão expirou ou não foi dado.
        return self::rgpdClosedRefusalFor((int) $this->id) === self::RGPD_CLOSED_REFUSAL_WITHDRAWN
            ? self::RGPD_WRITE_REFUSAL_WITHDRAWN
            : self::RGPD_WRITE_REFUSAL_NOT_GIVEN;
    }

    /**
     * #691 F4: the ONE rule that decides whether staff may run (and confirm)
     * the OCR of a titular's Cartão de Cidadão. null = allowed; otherwise the
     * pt-PT reason shown to the user. Change the policy here and nowhere else:
     * the extract/confirm endpoints (ExtractsCitizenCard, before AND after the
     * provider call) and the detail page's «Extrair dados do CC» controls all
     * read this method.
     *
     * Positive gate, fail closed: THAT titular must have a live consent on this
     * process — his most recent non-superseded row, signed and neither refused
     * nor withdrawn. Pending, missing (no row ever, including pre-flow legacy
     * processes and the pre-22/05/2026 single-consent shape), superseded,
     * refused or withdrawn all refuse. A withdrawal by any titular of the
     * process also refuses (the process is being purged), and so does the
     * terminal «Recusado RGPD» stage. Manual entry of the same fields is not
     * affected: only the automated processing of the document is.
     */
    public function citizenCardOcrConsentRefusal(int $accountHolderId, bool $lock = false): ?string
    {
        // One read of the live consents for both questions below. With $lock
        // (the OCR endpoints, inside their transaction) it is a locking, current
        // read: a supersede/withdrawal committed after the transaction's read
        // view opened is seen, or MariaDB's snapshot isolation refuses it with
        // 1020, which the endpoint answers as 409 — never a stale "signed".
        $live = $this->proposalRgpdConsents()
            ->whereNull('superseded_at')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->orderByDesc('id')
            ->get();

        // rgpdWithdrawn(), from the same rows: the terminal stage, or a titular
        // who signed and then left.
        $withdrawn = $this->stage === 'Recusado RGPD'
            || $live->contains(fn ($c) => $c->signed_at !== null && $c->rejected_at !== null);
        if ($this->rgpdRefusedWriteRefusal() !== null || $withdrawn) {
            return 'O consentimento RGPD foi recusado ou retirado neste processo: a leitura automática do CC não está disponível.';
        }

        $consent = $live->first(fn ($c) => (int) $c->account_holder_id === $accountHolderId);

        if ($consent === null || $consent->signed_at === null) {
            if ($consent?->rejected_at !== null) {
                return 'Este titular recusou o consentimento RGPD: a leitura automática do CC não está disponível.';
            }

            return 'Este titular ainda não assinou o consentimento RGPD: a leitura automática do CC só fica disponível depois da assinatura.';
        }

        if ($consent->rejected_at !== null) {
            return 'Este titular retirou o consentimento RGPD: a leitura automática do CC não está disponível.';
        }

        return null;
    }

    public function outgoingSendRefusal(): ?string
    {
        if (in_array($this->stage, self::COMPLETED_STAGES, true)) {
            return 'O processo está fechado (' . $this->stage . '): não é possível enviar emails a partir dele.';
        }

        if ($this->rgpdWithdrawn() || $this->documentsBlockedByPendingRgpd()) {
            return 'O consentimento RGPD não está aceite por todos os titulares: não é possível enviar dados do processo.';
        }

        return null;
    }

    /**
     * Whether RGPD is CURRENTLY fully accepted for this proposal: there is at
     * least one active (non-superseded) consent, every active consent is signed,
     * and none is rejected/withdrawn. Mirrors the "pendingCount === 0" check in
     * RgpdConsentController::accept(), but also fails when a previously-signed
     * consent was later withdrawn (rejected_at set) — so it can gate any action
     * that must never run without a live consent (e.g. (re)sending the documents
     * request). Returns false the moment consent lapses, even if docs_request_token
     * lingers from an earlier acceptance.
     *
     * (Este docblock estava órfão no topo do bloco RGPD, colado a
     * isManagedByOnlineDocsFlow(); volta para o método que descreve.)
     */
    public function rgpdFullyAccepted(): bool
    {
        $consents = $this->proposalRgpdConsents()->whereNull('superseded_at')->get();
        if ($consents->isEmpty()) {
            return false;
        }
        foreach ($consents as $consent) {
            if ($consent->signed_at === null || $consent->rejected_at !== null) {
                return false;
            }
        }

        // Every existing row being signed is not enough: a titular with no row
        // at all (LF-100147) is invisible to the loop above, and "accepted by
        // everyone" must mean every TITULAR. Judged by the same holder-counting
        // source the stage gate and the public docs page use, so the docs
        // request can never go out to a process whose upload page is shut.
        // Only ever tightens: pre-cutoff legacy processes report [] here.
        return $this->pendingRgpdHolderNames() === [];
    }

    public function uploadedRequiredDocumentsQuery()
    {
        $details = $this->proposalDetails;
        if (!$details || !($details instanceof FundingProposal)) {
            return Document::query()->whereRaw('1 = 0');
        }

        return Document::whereIn('account_holder_id', $details->accountHolders()->pluck('id'))
            ->whereNotNull('funding_required_document_id');
    }

    /**
     * $slotSummary lets a caller that has just built the submitted-only summary
     * hand it over instead of paying for it twice — the slot traversal is three
     * queries. It must be a fundingDocumentSlotSummary(true) result.
     */
    public function documentsSubmissionComplete(?array $slotSummary = null): bool
    {
        $summary = $slotSummary ?? $this->fundingDocumentSlotSummary(true);

        return $summary['total'] > 0 && $summary['filled'] === $summary['total'];
    }

    /**
     * Which day of the 30-day documental window this process is on, counted in
     * the client's calendar (Europe/Lisbon). Day 0 is the day the request went
     * out; null when no request was ever sent.
     */
    public function docsWindowDay(): ?int
    {
        if (!$this->docs_request_sent_at) {
            return null;
        }

        $tz = self::DOCS_WINDOW_TIMEZONE;

        return (int) $this->docs_request_sent_at->copy()->setTimezone($tz)->startOfDay()
            ->diffInDays(Carbon::now($tz)->startOfDay());
    }

    /** The last day of the window, as the client is told it in every email. */
    public function docsWindowDeadline(): ?Carbon
    {
        if (!$this->docs_request_sent_at) {
            return null;
        }

        return $this->docs_request_sent_at->copy()
            ->setTimezone(self::DOCS_WINDOW_TIMEZONE)
            ->startOfDay()
            ->addDays(self::DOCS_WINDOW_DAYS);
    }

    /**
     * Whether this process is on the track that ends in an automatic
     * cancellation — the single condition docs:check-expired acts on and the
     * reminder emails quote the deadline from, so the threat is never a bluff
     * and never a surprise.
     *
     * A partial submission is INCLUDED (L&F decision 20/08 / PDF #13): sending
     * four documents out of twelve does not buy more time. What stops the clock
     * is a COMPLETE set of documentation sitting with the credit team — at that
     * point nothing is owed and cancelling would punish the client for the
     * team's own queue. Complete, note, however it got there: since the 19/08
     * decision the GC files documents the client emailed her, and a process she
     * completed on his behalf must not be cancelled for his silence.
     *
     * The exception to "complete stops the clock" is the devolution. A returned
     * process has every slot full — a rejected upload is still a file in its
     * slot — while the client owes corrections and the reminders are already
     * warning him the process will be cancelled. Counting it as done would
     * exempt exactly the processes those emails are threatening.
     *
     * A segunda exceção é o pedido que nunca chegou a sair (LF-100145).
     * docs_request_send_failed marca precisamente isso, e o relógio de 30 dias
     * arranca de docs_request_sent_at, que é gravado ANTES do envio. Sem esta
     * condição o processo é cancelado automaticamente por o cliente não
     * responder a um pedido que nunca recebeu — a surpresa que este método
     * existe para evitar. Um reenvio bem-sucedido limpa a flag e o prazo volta
     * a correr.
     *
     * The third exception is the post-approval invalidation (LF-1097). When a
     * GC invalidates a validated document on a process that had already LEFT
     * the documentation phase, the cycle reopens in "Documentos requisitados"
     * with a fresh 30-day window — but this is not a client who never
     * delivered: the bank may already have approved the credit. Cancelling it
     * over one late correction would close a live deal by cron, so a process
     * carrying docs_stage_before_invalidation is off the track entirely. It
     * still receives the reminder ladder; only the deadline threat is dropped,
     * because this predicate is also what makes that copy truthful.
     *
     * Requires proposalDetails to be loaded (the slot count reads them).
     *
     * $slotSummary is passed through to documentsSubmissionComplete() by callers
     * that already hold a fundingDocumentSlotSummary(true).
     */
    public function docsWindowExpires(?array $slotSummary = null): bool
    {
        $nothingOwed = $this->documentsSubmissionComplete($slotSummary) && !$this->docsReturnedToClient();

        return in_array($this->stage, self::DOCS_WINDOW_STAGES, true)
            && $this->docs_request_sent_at !== null
            && !$this->docs_request_send_failed
            && $this->docs_approved_at === null
            && $this->docs_stage_before_invalidation === null
            && !$nothingOwed;
    }

    /**
     * Whether the documentation is currently back with the client for
     * correction: it was returned and he has not submitted again since.
     * reject() nulls docs_submitted_at, so any later submission is necessarily
     * more recent than the devolution.
     */
    public function docsReturnedToClient(): bool
    {
        return $this->docs_last_rejection_at !== null
            && ($this->docs_submitted_at === null
                || $this->docs_submitted_at->lt($this->docs_last_rejection_at));
    }

    /**
     * Whether there are slot uploads that haven't been published to the credit
     * team yet (uploaded after the last submission). Drives the "Submeter"
     * button: it only makes sense to (re)submit when there's something new.
     */
    public function hasPendingFundingUploads(): bool
    {
        return Document::where('proposal_id', $this->id)
            ->whereNotNull('funding_required_document_id')
            // LF-1460: o imóvel é outro pedido, não se submete por aqui.
            ->outsidePropertySlots()
            ->whereNull('submitted_at')
            ->exists();
    }

    /**
     * The Cartão de Cidadão is the one mandatory identity document on the public
     * docs link: every holder must have a CC, either provided at creation or
     * uploaded into the CC slot (pending counts — the client is about to submit
     * it). Blocks submission.
     *
     * LF-1104: the document comes from the holder (identity_document_type,
     * null = Cartão de Cidadão, see HolderIdentity). A holder registered with
     * a passport / título de residência / other meets it with one file of
     * that type; a CC holder still needs the frente and the verso. A complete
     * CC meets it for every holder (it was the only way before LF-1104, and a
     * process that passed then must not block now). A document of another
     * type than the holder's does not count.
     */
    public function ccRequirementMet(): bool
    {
        $details = $this->proposalDetails;
        if (!$details || !($details instanceof FundingProposal)) {
            return false;
        }

        $financingType = $details->financing_type;
        $ccReq = \App\Support\FundingDocumentsMode::rowsQuery($financingType)->ccSlot()->first();
        if (!$ccReq) {
            return true; // financing type doesn't request a CC — nothing to enforce
        }

        $holders = $details->accountHolders()->get(['id', 'identity_document_type']);
        $holderIds = $holders->pluck('id');
        if ($holderIds->isEmpty()) {
            return false;
        }

        // Every identity document for these holders, with its side and type —
        // both the identity document given at creation (cc_side) and the one
        // uploaded into the slot, pending or submitted (document_side). A slot
        // upload without a type is a CC (every upload before LF-1104).
        $ccDocs = Document::whereIn('account_holder_id', $holderIds)
            ->where('is_sensitive', true)
            ->where(function ($q) use ($ccReq) {
                $q->where('document_type', 'cc')
                  ->orWhere('funding_required_document_id', $ccReq->id);
            })
            ->get(['account_holder_id', 'document_side', 'cc_side', 'identity_document_type']);

        foreach ($holders as $holder) {
            $docs = $ccDocs->where('account_holder_id', $holder->id);
            $type = \App\Support\HolderIdentity::type($holder->identity_document_type);
            if (!\App\Support\HolderIdentity::isCc($type)
                && $docs->contains(fn ($d) => \App\Support\HolderIdentity::documentType($d) === $type)) {
                continue;
            }
            $sides = $docs->filter(fn ($d) => \App\Support\HolderIdentity::isCc($d->identity_document_type))
                ->map(fn ($d) => $d->document_side ?? $d->cc_side)
                ->filter()
                ->unique();
            if (!$sides->contains('front') || !$sides->contains('back')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Count of required-document slots filled vs the total expected for this
     * proposal's financing type. A "slot" is one upload target: per-holder docs
     * contribute one slot per holder, shared docs one slot. Used to drive
     * partial-submission gating (≥1 to submit) and the "X/Y submetidos" badge,
     * while documentsSubmissionComplete() is just filled === total.
     *
     * When $submittedOnly is true, only uploads already published to the credit
     * team (submitted_at NOT NULL) count — that's what the staff sees. The CC
     * given at creation always counts (it predates the slot upload flow).
     *
     * Returns ['filled' => int, 'total' => int].
     */
    public function fundingDocumentSlotSummary(bool $submittedOnly = false): array
    {
        $filled = 0;
        $total = 0;

        foreach ($this->fundingDocumentSlotStates($submittedOnly) as $slot) {
            $total++;
            $filled += $slot['filled'] ? 1 : 0;
        }

        return ['filled' => $filled, 'total' => $total];
    }

    /** Published checklist metadata, using the panel's category and staff-upload rules. */
    public function fundingDocumentReview(): array
    {
        $details = $this->proposalDetails;
        if (!($details instanceof FundingProposal)) {
            return ['checklist' => [], 'other_documents_count' => 0];
        }
        $requirements = \App\Support\FundingDocumentsMode::rowsForProposal($details->financing_type, $this->id);
        $holders = $details->accountHolders()->orderByDesc('first_holder')->orderBy('id')->get();
        $holderIds = $holders->pluck('id');
        // One batch also covers legacy holder-bound attachments/identification.
        $documents = Document::whereNull('purged_at')->where(function ($q) use ($holderIds) {
            $q->where('proposal_id', $this->id)->orWhereIn('account_holder_id', $holderIds);
        })->get();
        $slots = $documents->filter(fn ($doc) => (int) $doc->proposal_id === (int) $this->id
            && $doc->funding_required_document_id !== null && $doc->submitted_at !== null)
            ->groupBy(fn ($doc) => $doc->funding_required_document_id . ':' . ($doc->account_holder_id ?? 'null'));
        // LF-1104: the identity document of each holder's own type.
        $holderTypes = $holders->mapWithKeys(fn ($h) => [$h->id => \App\Support\HolderIdentity::type($h->identity_document_type)]);
        $identities = $documents->filter(fn ($doc) => $holderIds->contains($doc->account_holder_id)
            && $doc->document_type === 'cc' && $doc->is_sensitive
            && \App\Support\HolderIdentity::documentType($doc) === $holderTypes[$doc->account_holder_id])->groupBy('account_holder_id');
        $rows = [];
        $staffIds = [];
        foreach ($requirements as $req) {
            foreach ($req->is_per_holder ? $holders : [null] as $holder) {
                $holderId = $holder?->id;
                $files = [];
                if ($req->isCcSlot() && $holderId) {
                    foreach ($identities->get($holderId, collect()) as $doc) {
                        $files[] = ['id' => $doc->id, 'label' => $doc->identityLabel(),
                            'review_status' => $doc->review_status ?: 'pending', 'outside_cycle' => false];
                    }
                }
                foreach ($slots->get($req->id . ':' . ($holderId ?? 'null'), collect()) as $doc) {
                    $doc->setRelation('fundingRequiredDocument', $req);
                    $files[] = ['id' => $doc->id, 'label' => $doc->fieldLabel() ?: $doc->name,
                        'review_status' => $doc->review_status ?: 'pending', 'outside_cycle' => $doc->created_by !== null];
                    if ($doc->created_by !== null) {
                        $staffIds[$doc->id] = true;
                    }
                }
                $rows[] = [
                    'required_document_id' => $req->id, 'title' => $req->title,
                    'account_holder_id' => $holderId, 'holder_name' => $holder?->name,
                    'is_required' => (bool) $req->is_required,
                    'category_status' => Document::checklistCategoryStatus($files),
                    // Aggregate both panel entries before deduplicating a legacy CC linked to a slot.
                    'files' => collect($files)->unique('id')->map(fn ($file) => [
                        'id' => $file['id'], 'label' => $file['label'],
                        'status' => Document::checklistFileStatus($file),
                        'status_origin' => $file['outside_cycle'] ? 'internal_upload' : 'platform_review',
                    ])->values()->all(),
                ];
            }
        }
        // Same list as Detail.jsx: holder attachments + staff files in checklist slots, deduplicated.
        $requirementIds = $requirements->pluck('id');
        foreach ($documents as $doc) {
            if ($holderIds->contains($doc->account_holder_id) && $doc->document_type !== 'cc'
                && ($doc->funding_required_document_id === null
                    || ($this->docs_submitted_at !== null && $doc->submitted_at !== null
                        && !$requirementIds->contains($doc->funding_required_document_id)))) {
                $staffIds[$doc->id] = true;
            }
        }

        return ['checklist' => $rows, 'other_documents_count' => count($staffIds)];
    }

    public function showsOtherDocuments(): bool
    {
        return array_key_exists($this->stage, self::STAGE_TO_PENDING_SIDE)
            && !in_array($this->stage, self::RGPD_PENDING_STAGES, true);
    }

    /** Same visibility window as the platform's simulation map / submitted FINEs card. */
    public function showsSimulationMap(): bool
    {
        $order = array_keys(self::STAGE_TO_PENDING_SIDE);
        $index = array_search($this->stage, $order, true);
        if ($index !== false && self::STAGE_TO_PENDING_SIDE[$this->stage] !== null) {
            return $index >= array_search('Documentos Aprovados', $order, true);
        }

        return FundingSimulationMap::where('proposal_id', $this->id)->where(function ($q) {
            foreach (['mensalidade', 'prestacao', 'spread', 'duracao', 'euribor'] as $column) {
                $q->orWhereNotNull($column);
            }
        })->exists();
    }

    /**
     * The required-document slots still empty, in the order the checklist shows
     * them. Same traversal as fundingDocumentSlotSummary() — see
     * fundingDocumentSlotStates() — so the list can never disagree with the
     * counter. Each row carries a `label` ready for the client: the document
     * title, suffixed with the holder when the proposal has more than one.
     *
     * LF-1816: a slot that serves TWO portal documents (Não Dívida AT + SS;
     * IRS + nota de liquidação) and holds only the robot's file for one of them
     * is still owed the other: it comes back as that document, by name, with
     * `half` set, exactly like the team's «Ainda em falta» line (LF-100660,
     * PortalRobotImportService::missingSharedHalves). The counter is unchanged
     * (the slot does hold a file); only what the client is asked for grows.
     * $withHalves false leaves those rows out: the team's stage-advance gate
     * (FundingDocumentRequestService::staffAdvanceState) keeps counting whole
     * slots, so a robot-only half never blocks the advance (#1409 review).
     */
    public function fundingMissingDocumentSlots(bool $submittedOnly = true, bool $withHalves = true): array
    {
        $slots = $this->fundingDocumentSlotStates($submittedOnly);
        $multiHolder = collect($slots)->pluck('account_holder_id')->filter()->unique()->count() > 1;
        $sharedTitles = \App\Services\PortalRobot\PortalRobotImportService::sharedSlotTitles();

        return collect($slots)
            ->flatMap(function ($slot) use ($submittedOnly, $sharedTitles, $withHalves) {
                if (! $slot['filled']) {
                    return [$slot];
                }
                if (! $withHalves || ! in_array(trim((string) $slot['title']), $sharedTitles, true)) {
                    return [];
                }

                return array_map(fn ($label) => ['title' => $label, 'half' => true] + $slot,
                    \App\Services\PortalRobot\PortalRobotImportService::missingSharedHalves(
                        $this, (int) $slot['required_document_id'], $slot['account_holder_id'], $submittedOnly));
            })
            ->map(function ($slot) use ($multiHolder) {
                $slot['label'] = $slot['title']
                    . ($multiHolder && $slot['holder_name'] ? ' — ' . $slot['holder_name'] : '');
                return $slot;
            })
            ->values()
            ->all();
    }

    /**
     * Per-slot state of the funding checklist: one row per upload target, with
     * whether it already holds a file. The single source of truth behind both
     * fundingDocumentSlotSummary() (counts) and fundingMissingDocumentSlots()
     * (what to ask the client for), so the two can never drift apart.
     *
     * Returns [['required_document_id','title','account_holder_id','holder_name','filled'], ...].
     */
    private function fundingDocumentSlotStates(bool $submittedOnly = false): array
    {
        $details = $this->proposalDetails;
        if (!$details || !($details instanceof FundingProposal)) {
            return [];
        }

        $financingType = $details->financing_type;

        // The same list as the controller/service (Documentos Exigidos mode) —
        // keep the count in sync so the submit button enables exactly when the
        // page shows slots filled.
        $requiredDocs = \App\Support\FundingDocumentsMode::rowsQuery($financingType)
            ->where('is_required', true)
            ->get();
        if ($requiredDocs->isEmpty()) {
            return [];
        }

        // Ordered so the slots come out in the order the panel and the client's
        // page render them — the unordered pluck() this replaced was harmless
        // for counting but would shuffle the labels in the reminder email.
        $holders = $details->accountHolders()
            ->orderByDesc('first_holder')
            ->orderBy('id')
            ->get(['id', 'name', 'first_holder', 'identity_document_type']);
        $holderIds = $holders->pluck('id');
        $holderLabels = $this->fundingHolderLabels($holders);
        $holderTypes = $holders->mapWithKeys(fn ($h) => [$h->id => \App\Support\HolderIdentity::type($h->identity_document_type)]);

        // All funding-required uploads for this proposal (a slot may now hold
        // several files), grouped by required-doc id. Includes shared docs,
        // which carry a null account_holder_id. When counting what the staff
        // sees, restrict to already-submitted uploads.
        $uploaded = Document::where('proposal_id', $this->id)
            ->whereNotNull('funding_required_document_id')
            ->when($submittedOnly, fn ($q) => $q->whereNotNull('submitted_at'))
            ->get()
            ->groupBy('funding_required_document_id');

        // Holders that already provided their identity document at creation
        // satisfy the identity requirement without a second upload. LF-1104:
        // the document of the holder's own type (passport for a passport
        // holder); one of another type does NOT count. (Legacy docs predate
        // identity_document_type → null = cc.)
        $identityHolderIds = \App\Support\HolderIdentity::onFileQuery($holders)
            ->pluck('account_holder_id')
            ->unique();

        $slots = [];

        foreach ($requiredDocs as $req) {
            $uploadedForReq = $uploaded->get($req->id) ?? collect();
            $isCC = $req->isCcSlot();

            // Staff uploads (created_by set, filed through "Outros Documentos")
            // count as filled — the document IS delivered, so reminders stop
            // asking for it — but must not read as the client's own work:
            // client_filled drives the public page's submit button, which only
            // the client's files (or the CC given at creation) may enable.
            $clientUploads = $uploadedForReq->filter(fn ($d) => $d->created_by === null);

            if ($isCC || $req->is_per_holder) {
                // One slot per holder. The CC is satisfied by a slot upload OR
                // by a CC given at creation; every other per-holder document
                // needs at least one file in the slot.
                foreach ($holderIds as $hid) {
                    $slots[] = [
                        'required_document_id' => $req->id,
                        // LF-1104: the reminder asks for the holder's own document.
                        'title'                => $isCC && !\App\Support\HolderIdentity::isCc($holderTypes[$hid] ?? null)
                            ? \App\Support\HolderIdentity::label($holderTypes[$hid])
                            : $req->title,
                        'account_holder_id'    => $hid,
                        'holder_name'          => $holderLabels[$hid] ?? null,
                        'filled'               => $uploadedForReq->contains('account_holder_id', $hid)
                            || ($isCC && $identityHolderIds->contains($hid)),
                        'client_filled'        => $clientUploads->contains('account_holder_id', $hid)
                            || ($isCC && $identityHolderIds->contains($hid)),
                    ];
                }
                continue;
            }

            // Shared document — single slot, satisfied by at least one file.
            $slots[] = [
                'required_document_id' => $req->id,
                'title'                => $req->title,
                'account_holder_id'    => null,
                'holder_name'          => null,
                'filled'               => $uploadedForReq->isNotEmpty(),
                'client_filled'        => $clientUploads->isNotEmpty(),
            ];
        }

        return $slots;
    }

    /**
     * How many required slots hold something the CLIENT provided (his own
     * uploads, published or pending, or the Cartão de Cidadão given at
     * creation). Staff files added through "Outros Documentos" are excluded:
     * they fill the slot for reminder purposes, but they must never enable the
     * public page's "Submeter" button on a process where the client uploaded
     * nothing.
     */
    public function fundingClientFilledSlotCount(): int
    {
        return collect($this->fundingDocumentSlotStates())
            ->filter(fn ($slot) => $slot['client_filled'])
            ->count();
    }

    /**
     * How each holder is named when a per-holder document has to be
     * disambiguated. The client reads these in the reminder email, so the
     * holder's own name beats "2º Titular" — it is instantly recognisable.
     * Falls back to the ordinal when the name is missing.
     */
    private function fundingHolderLabels($holders): array
    {
        // «Sócio-gerente N» on a company process (LF-1494), «Nº Titular» otherwise.
        $ordinals = \App\Support\HolderLabel::forHolders(
            collect($holders),
            \App\Support\FinancingType::isCompany($this->proposalDetails?->financing_type),
            'title'
        );

        return $holders->values()->mapWithKeys(fn ($holder, $idx) => [
            $holder->id => trim((string) $holder->name) ?: ($ordinals[$holder->id] ?? (($idx + 1) . 'º Titular')),
        ])->all();
    }

    /**
     * State of the validation cycle for the "Documentos Submetidos pelo Cliente"
     * panel: how many of the documents the credit team can act on already carry
     * a verdict, and whether the cycle can be closed.
     *
     * The file set MIRRORS $buildChecklistRow in ProcessManagementController —
     * submitted slot uploads whose slot still belongs to the current financing
     * type, plus the Cartão de Cidadão given at creation. Anything the panel does
     * not render must not be counted here, or the cycle could never be closed.
     *
     * 'ready' is the verdict the cycle is waiting for:
     *   'reject'  — at least one document was rejected;
     *   'approve' — everything has a verdict, none rejected, no required slot left;
     *   null      — nothing to close yet.
     *
     * The asymmetry between the two is deliberate (LF-352). Returning only
     * needs ONE rejected document: what the client is told is "corrige isto",
     * and a document nobody has looked at yet does not change that message. The
     * old rule required a verdict on every file, so rejecting the documents of
     * a single holder while the other holder's were still pending left the
     * cycle unclosable — the GC saw "ainda há N documento(s) por validar" and
     * the client never got the email with the reasons.
     *
     * Approving stays strict: closing the documentation as good while a file
     * sits unjudged would approve documentation nobody read.
     */
    public function fundingValidationSummary(): array
    {
        $empty = [
            'total' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0,
            'missing_slots' => 0, 'ready' => null, 'rejected_items' => [],
        ];

        $details = $this->proposalDetails;
        if (!$details || !($details instanceof FundingProposal)) {
            return $empty;
        }

        // LF-1101: os pedidos «Outros documentos» entram no ciclo de validação.
        $requiredDocs = \App\Support\FundingDocumentsMode::rowsForProposal($details->financing_type, $this->id);
        if ($requiredDocs->isEmpty()) {
            return $empty;
        }

        // Ordered so the rejection note lists the 1st holder first. With more
        // than one holder every document has to say WHOSE it is: the same
        // category exists once per holder, and without the name the client
        // cannot tell which of the two he has to correct.
        $holders = $details->accountHolders()
            ->orderByDesc('first_holder')
            ->orderBy('id')
            ->get(['id', 'name', 'first_holder', 'identity_document_type']);
        $holderIds = $holders->pluck('id');
        $holderLabels = $this->fundingHolderLabels($holders);
        $holderOrder = $holderIds->values()->flip()->all();
        $multiHolder = $holders->count() > 1;
        $titleById = $requiredDocs->pluck('title', 'id');

        // The slot keys the panel actually renders a row for. An upload that
        // matches no row (e.g. the financing type changed after it was sent)
        // lives in "Outros Documentos" and is outside the validation cycle.
        $renderedKeys = [];
        foreach ($requiredDocs as $req) {
            if ($req->is_per_holder) {
                foreach ($holderIds as $hid) {
                    $renderedKeys[] = $req->id . ':' . $hid;
                }
            } else {
                $renderedKeys[] = $req->id . ':null';
            }
        }
        $renderedKeys = array_flip($renderedKeys);

        $files = [];

        foreach (Document::where('proposal_id', $this->id)
            ->whereNotNull('funding_required_document_id')
            ->whereNotNull('submitted_at')
            ->whereNull('purged_at')
            // Staff uploads (created_by set, filed through "Outros Documentos")
            // never enter the validation cycle: the client emailed them to the
            // GC, so they are implicitly validated (client decision 19/08). A
            // pending verdict on one of them must not keep the cycle open.
            ->whereNull('created_by')
            ->get() as $doc) {
            $key = $doc->funding_required_document_id . ':' . ($doc->account_holder_id ?? 'null');
            if (!isset($renderedKeys[$key])) {
                continue;
            }
            $files[$doc->id] = [
                // LF-1104: a passport in the identity slot is named «Passaporte».
                'label'  => self::composeDocumentLabel(
                    $doc->identity_document_type && !\App\Support\HolderIdentity::isCc($doc->identity_document_type)
                        ? \App\Support\HolderIdentity::label($doc->identity_document_type)
                        : ($titleById[$doc->funding_required_document_id] ?? 'Documento'),
                    $doc->fieldLabel() ?: $doc->name
                ),
                'holder' => $multiHolder ? ($holderLabels[$doc->account_holder_id] ?? null) : null,
                'holder_order' => $holderOrder[$doc->account_holder_id] ?? PHP_INT_MAX,
                'status' => $doc->review_status ?: 'pending',
                'note'   => $doc->review_note,
            ];
        }

        // Identity document given at creation shows in the CC slot, so it is
        // validated there too. Same condition as the checklist: a per-holder CC
        // slot, and (LF-1104) the document of the holder's own type.
        $ccReq = $requiredDocs->first(fn ($r) => $r->isCcSlot());
        if ($ccReq && $ccReq->is_per_holder && $holderIds->isNotEmpty()) {
            foreach (\App\Support\HolderIdentity::onFileQuery($holders)
                ->whereNull('purged_at')
                ->get() as $doc) {
                $files[$doc->id] = [
                    'label'  => self::composeDocumentLabel(
                        \App\Support\HolderIdentity::isCc($doc->identity_document_type)
                            ? $ccReq->title
                            : \App\Support\HolderIdentity::label($doc->identity_document_type),
                        $doc->identityLabel()
                    ),
                    'holder' => $multiHolder ? ($holderLabels[$doc->account_holder_id] ?? null) : null,
                    'holder_order' => $holderOrder[$doc->account_holder_id] ?? PHP_INT_MAX,
                    'status' => $doc->review_status ?: 'pending',
                    'note'   => $doc->review_note,
                ];
            }
        }

        $pending = 0;
        $approved = 0;
        $rejectedItems = [];
        foreach ($files as $f) {
            if ($f['status'] === 'approved') {
                $approved++;
            } elseif ($f['status'] === 'rejected') {
                $rejectedItems[] = [
                    'label'        => $f['label'],
                    'holder'       => $f['holder'],
                    'holder_order' => $f['holder_order'],
                    'note'         => $f['note'],
                ];
            } else {
                $pending++;
            }
        }

        $slots = $this->fundingDocumentSlotSummary(true);
        $missingSlots = max(0, $slots['total'] - $slots['filled']);

        $ready = null;
        if ($this->docs_submitted_at && !$this->docs_approved_at && count($files) > 0) {
            if (count($rejectedItems) > 0) {
                $ready = 'reject';
            } elseif ($pending === 0 && $missingSlots === 0) {
                $ready = 'approve';
            }
        }

        return [
            'total'          => count($files),
            'pending'        => $pending,
            'approved'       => $approved,
            'rejected'       => count($rejectedItems),
            'missing_slots'  => $missingSlots,
            'ready'          => $ready,
            'rejected_items' => $rejectedItems,
        ];
    }

    /**
     * LF-299: client-submitted documentation must be refreshed every 3 months.
     * A funding proposal whose documents were submitted (or approved) more than
     * 3 months ago is stale — the bank analysis needs current recibos, extratos
     * and responsabilidades. This returns the date the current submission falls
     * due for a refresh, anchored on the approval (preferred, it is the moment
     * the set was accepted) or, before approval, the submission. Null when there
     * is nothing submitted, or once the process is closed/cancelled.
     */
    public function fundingDocsRefreshDueAt(): ?\Carbon\Carbon
    {
        // A closed process is not waiting on fresh documents.
        if (in_array($this->stage, self::COMPLETED_STAGES, true)) {
            return null;
        }
        $anchor = $this->docs_approved_at ?? $this->docs_submitted_at;
        return $anchor ? $anchor->copy()->addMonths(3) : null;
    }

    /**
     * True when the client-submitted documentation is older than 3 months and
     * has to be re-collected (LF-299).
     */
    public function fundingDocsNeedRefresh(): bool
    {
        $due = $this->fundingDocsRefreshDueAt();
        return $due !== null && $due->isPast();
    }

    /**
     * Name a document for the client: the category plus the file, unless the
     * file label already carries the category ("Cartão de Cidadão (frente)"),
     * which would otherwise read "Cartão de Cidadão — Cartão de Cidadão (frente)".
     */
    private static function composeDocumentLabel(string $title, ?string $fileLabel): string
    {
        $fileLabel = trim((string) $fileLabel);
        if ($fileLabel === '') {
            return $title;
        }

        return str_starts_with($fileLabel, $title) ? $fileLabel : $title . ' — ' . $fileLabel;
    }

    public function proposalDetails()
    {
        $mapping = [
            1 => InsuranceProposal::class,
            2 => FundingProposal::class,
        ];

        return isset($mapping[$this->business_sector_id])
            ? $this->hasOne($mapping[$this->business_sector_id])
            : null;
    }

    /**
     * Static counterpart to proposalDetails() for insurance proposals.
     * proposalDetails() resolves dynamically from business_sector_id, so it
     * returns null in a query context and can't be used with whereHas(); this
     * relationship can (e.g. searching by the policyholder/client name).
     */
    public function insuranceProposal()
    {
        return $this->hasOne(InsuranceProposal::class);
    }

    /**
     * LF-100646 — o titular a quem vão os documentos e a escolha do banco: o
     * 1.º titular, com o mesmo critério do envio.
     */
    public function isLinkAddressee(AccountHolder $holder): bool
    {
        $holders = AccountHolder::where('funding_proposal_id', $holder->funding_proposal_id);
        $addressee = (clone $holders)->where('first_holder', true)->first() ?? $holders->first();

        return $addressee?->id === $holder->id;
    }

    /**
     * LF-100646 — o email de um titular foi corrigido: os links já entregues
     * ficaram na caixa antiga. Só roda o que existe: um link que nunca saiu não
     * passa a existir. A resposta ao email roda-se em vez de se fechar, porque o
     * estado fechado ainda mostra os nomes dos ficheiros.
     *
     * Um consentimento assinado não se pode reenviar, por isso o link de retirada
     * novo vai para o endereço novo, depois do commit. Quem chama detém o lock
     * do processo e a transação; devolve o consentimento a notificar.
     */
    public function rotateClientLinksFor(AccountHolder $holder): ?ProposalRgpdConsent
    {
        $signed = ProposalRgpdConsent::where('proposal_id', $this->id)
            ->where('account_holder_id', $holder->id)
            ->whereNotNull('signed_at')
            ->whereNull('rejected_at')
            ->whereNull('superseded_at')
            ->orderBy('id')
            ->get();
        $signed->each(fn (ProposalRgpdConsent $consent) => $consent->update(['token' => ProposalRgpdConsent::generateUniqueToken()]));

        ProcessClientEmailLink::where('proposal_id', $this->id)
            ->where('account_holder_id', $holder->id)
            ->where('status', ProcessClientEmailLink::STATUS_SENT)
            ->get()
            ->each(fn (ProcessClientEmailLink $link) => $link->update(['token' => ProcessClientEmailLink::generateUniqueToken()]));

        if ($this->isLinkAddressee($holder)) {
            if (! empty($this->docs_request_token)) {
                $this->docs_request_token = \App\Services\FundingDocumentRequestService::generateUniqueToken();
            }
            if (! empty($this->bank_choice_token)) {
                do {
                    $token = Str::random(64);
                } while (self::where('bank_choice_token', $token)->exists());
                $this->bank_choice_token = $token;
            }
            $this->save();
        }

        $consent = $signed->last();

        return $consent && ! $consent->withdrawalAlreadyRecorded() ? $consent : null;
    }

    public function loadProposalDetails()
    {
        $mapping = [
            1 => InsuranceProposal::class,
            2 => FundingProposal::class,
        ];

        if (isset($mapping[$this->business_sector_id])) {
            $query = $mapping[$this->business_sector_id]::where('proposal_id', $this->id);

            // If the proposal is an InsuranceProposal, load related data
            if ($this->business_sector_id == 1) {
                // Load basic relationships first
                $query->with([
                    'insuranceType',
                    'paymentSplitting',
                    'insuranceCoverages',
                    'insuredPeople',
                    'insuredPeople.gender',
                    'insuredPeople.familyRelationship',
                    'policyHolder',
                ]);
                
                // Get the proposal details first
                $proposalDetails = $query->first();
                
                // Load policyHolder.gender separately to avoid null relationship errors
                // Only load if policyHolder exists
                if ($proposalDetails && $proposalDetails->relationLoaded('policyHolder') && $proposalDetails->policyHolder) {
                    $proposalDetails->load('policyHolder.gender');
                }
                
                $this->setRelation('proposalDetails', $proposalDetails);
                return;
            }

            // If the proposal is a FundingProposal, load its relationships
            if ($this->business_sector_id == 2) {
                $query->with(['accountHolders']);
            }

            $this->setRelation('proposalDetails', $query->first());
        }
    }


    /**
     * LF-100389 — «is it an insurance proposal?», one answer: the business
     * sector's slug. The merge migration of whatsapp_messages keeps its own
     * literal (migrations do not depend on app code); it must match this.
     */
    public const INSURANCE_SECTOR_SLUG = 'insurances';

    public function scopeInsurance($query)
    {
        return $query->byBusinessSectorSlug(self::INSURANCE_SECTOR_SLUG);
    }

    /**
     * LF-100389 — «is it a credit process?», one answer beside isInsurance():
     * the credit sector id the app has always keyed credit on
     * (ProcessAssignmentService::SECTOR_CREDIT, numbering, assignment).
     */
    public function isCredit(): bool
    {
        return (int) $this->business_sector_id === ProcessAssignmentService::SECTOR_CREDIT;
    }

    public function isInsurance(): bool
    {
        $slug = $this->relationLoaded('businessSector')
            ? $this->businessSector?->slug
            : BusinessSector::whereKey($this->business_sector_id)->value('slug');

        return $slug === self::INSURANCE_SECTOR_SLUG;
    }

    public function scopeByBusinessSectorSlug($query, $slug)
    {
        return $query->whereHas('businessSector', function ($subQuery) use ($slug) {
            $subQuery->where('slug', $slug);
        });
    }

    public static function getInsurancesProposals()
    {
        return self::byBusinessSectorSlug('insurances')->get();
    }

    public static function getFundingsProposals()
    {
        return self::byBusinessSectorSlug('fundings')->get();
    }

    public function scopeWithStatusLike($query, $statusSlug)
    {
        return $query->whereHas('status', function ($subQuery) use ($statusSlug) {
            $subQuery->where('slug', 'like', "{$statusSlug}%");
        });
    }

    public static function getInsurancesProposalsWithPendingStatus()
    {
        return self::query()
            ->byBusinessSectorSlug('insurances')
            ->withStatusLike('insurance-pending')
            ->get();
    }

    public static function getFundingProposalsWithPendingStatus()
    {
        return self::query()
            ->byBusinessSectorSlug('fundings')
            ->withStatusLike('funding-pending')
            ->get();
    }
}

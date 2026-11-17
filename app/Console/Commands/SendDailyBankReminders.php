<?php

namespace App\Console\Commands;

use App\Http\Controllers\ProcessManagementController;
use App\Services\BankEmailCorrelation;
use App\Mail\BankRemindersEscalationMail;
use App\Mail\ProcessDocumentsToBanksMail;
use App\Models\BankContact;
use App\Models\ProposalBankManager;
use App\Support\BankContactLayers;
use App\Models\Proposal;
use App\Models\ProposalBankResponse;
use App\Support\BankIdentity;
use App\Models\ProposalEmailLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Support\GcSenderFallback;
use Illuminate\Support\Facades\Mail;

/**
 * Daily reminder to the banks that were sent a process's documents and have
 * not replied yet (LF-118/LF-355): one email per outstanding bank, every
 * WORKING day at the hour stored on the proposal, until the bank is marked as
 * responded or the cadence is switched off.
 *
 *  - NOTHING goes out unless the GC armed the automation on that process
 *    (banks_auto_reminders_enabled). This is the gate the André set on 23/08 to
 *    hold together two irreconcilable briefs: the Margarida specified a daily
 *    chase, the Liliana refused any automated mail towards a bank ("gestores
 *    humanos não reagem bem a lembretes repetidos"). The cadence is built as
 *    specified and stays dark until a human asks for it, process by process.
 *  - the first reminder cannot go out before the DAY AFTER the documents were
 *    sent (banks_first_sent_at). Without that anchor the command fired within
 *    the minute — a bank got the documentation and a "reforçamos o pedido
 *    enviado anteriormente" one minute apart, and the history showed two rows
 *    for one action of the GC (LF-1084).
 *  - weekdays only — banks don't read on weekends;
 *  - every N working days, N picked per process (LF-1098; default 1 = every
 *    working day) and counted from the last evaluated day;
 *  - NO attachment — the bank already has the documents;
 *  - sender/reply-to is the process's credit manager, so the bank's reply
 *    lands in her inbox and she can mark it (falls back to the global sender
 *    when the process has no GC assigned);
 *  - only while the process sits in the bank-negotiation stages — a process
 *    that moved elsewhere (regression or selection) stops reminding;
 *  - every 5th day without a single reply marked, the GC gets a "check your
 *    inbox" email. The cadence itself no longer stops on its own: the L&F
 *    asked for "todos os dias até que ela retire da seleção", and with the
 *    opt-in above there is no longer a runaway to protect against.
 *
 * Runs every minute via the scheduler; banks_daily_reminder_last_sent_on is
 * the one-per-day dedupe.
 */
class SendDailyBankReminders extends Command
{
    protected $signature = 'banks:send-daily-reminders';

    protected $description = 'Envia o lembrete diário aos bancos que ainda não responderam.';

    /** Same wording the box's "Disparar Lembrete Automático" tab sends. */
    public const REMINDER_TEXT =
        'Reforçamos o pedido de simulação enviado anteriormente para este processo. '
        . 'Agradecemos que nos enviem a vossa proposta logo que possível.';

    /** Stages where chasing the banks for simulations still makes sense. */
    public const ELIGIBLE_STAGES = ['Simulação banco', 'Simulação de Bancos Enviada'];

    /** Every Nth silent day the GC is asked to check her inbox. */
    public const ALERT_DAY = 5;

    /**
     * LF-1098 (Francisco, 28/08): the frequencies the GC can pick, stored as an
     * interval in WORKING days (`banks_reminder_interval_business_days`). 1 is
     * what every process did before the selector existed, and stays the default.
     */
    public const REMINDER_INTERVALS = [
        1 => 'Todos os dias úteis',
        2 => 'De 2 em 2 dias úteis',
        3 => '2× por semana',
        5 => 'Semanal',
    ];

    /** The process's interval, read defensively: anything off the list is 1. */
    public static function intervalFor(Proposal $proposal): int
    {
        $interval = (int) ($proposal->banks_reminder_interval_business_days ?? 1);

        return array_key_exists($interval, self::REMINDER_INTERVALS) ? $interval : 1;
    }

    /**
     * The first Lisbon day the interval allows another reminder on: the last
     * evaluated day plus N working days. Null when the cadence has no anchor
     * yet. Both handle() and nextReminderDateFor() read this, so the preview
     * and the send cannot disagree (the card's acceptance criterion).
     *
     * With N = 1 it is "the next working day after the last one", which is
     * exactly the old `last_sent_on < today` + weekday rule.
     */
    public static function earliestByInterval(Proposal $proposal): ?\Carbon\CarbonInterface
    {
        if (!$proposal->banks_daily_reminder_last_sent_on) {
            return null;
        }

        $day = \Illuminate\Support\Carbon::parse(
            $proposal->banks_daily_reminder_last_sent_on->toDateString(),
            ProcessManagementController::OFFICE_TIMEZONE
        )->startOfDay();

        for ($i = self::intervalFor($proposal); $i > 0; $i--) {
            do {
                $day->addDay();
            } while ($day->isWeekend());
        }

        return $day;
    }

    /**
     * The date the next reminder would actually leave on, by the same rules
     * handle() selects with — kept beside them so the two cannot drift.
     *
     * The box used to make the GC derive this herself, from the first-send
     * anchor: "a partir do dia seguinte ao primeiro envio (19-08-2026 08:40)".
     * That put two unrelated times in one sentence (09:00 is the reminder hour,
     * 08:40 is when the documents went out) and, worse, it went stale — arming
     * the cadence stamps `banks_daily_reminder_last_sent_on` with TODAY, so a
     * process first sent days ago starts tomorrow, not the day after that first
     * send. The toast said "a partir de amanhã" while the box still pointed at
     * an anchor from the week before, and the two contradicted each other.
     *
     * Returns null when nothing is scheduled: cadence off, documents never
     * sent, the process is closed to the banks, or it left the eligible stages.
     */
    public static function nextReminderDateFor(Proposal $proposal): ?\Carbon\CarbonInterface
    {
        if (!$proposal->banks_auto_reminders_enabled
            || !$proposal->banks_daily_reminder_time
            || $proposal->banks_responded_at
            || !$proposal->banks_first_sent_at
            || !in_array($proposal->stage, self::ELIGIBLE_STAGES, true)
        ) {
            return null;
        }

        $lisbonNow = ProcessManagementController::lisbonNow();
        $candidate = $lisbonNow->copy()->startOfDay();

        // Today only counts while its slot is still ahead of us, and only if
        // today has not already been used — both mirror handle()'s filters.
        $usedToday = $proposal->banks_daily_reminder_last_sent_on
            && $proposal->banks_daily_reminder_last_sent_on->toDateString() >= $lisbonNow->toDateString();
        $slotStillAhead = $proposal->banks_daily_reminder_time > $lisbonNow->format('H:i');

        // "a partir do segundo dia": the documents must have gone out before
        // today started, so a same-day send pushes the first reminder on.
        $sentToday = $proposal->banks_first_sent_at->copy()
            ->setTimezone($lisbonNow->getTimezone())
            ->isSameDay($lisbonNow);

        if ($usedToday || !$slotStillAhead || $sentToday) {
            $candidate->addDay();
        }

        // Weekdays only — banks don't read on weekends.
        while ($candidate->isWeekend()) {
            $candidate->addDay();
        }

        // LF-1098: the chosen frequency can only push the date further out
        // (the result is already a working day).
        $byInterval = self::earliestByInterval($proposal);
        if ($byInterval && $byInterval->toDateString() > $candidate->toDateString()) {
            $candidate = $byInterval;
        }

        return $candidate;
    }

    public function handle(): int
    {
        // Everything here is reckoned on the office clock, not the server's.
        // APP_TIMEZONE is UTC while "sai todos os dias às 09:00" means 09:00 in
        // Lisbon — an hour apart all summer, which was enough to send a 09:00
        // cadence at 10:00 and to let a 23:30 send be "reminded" on what the
        // office still calls the same evening.
        $lisbonNow = ProcessManagementController::lisbonNow();

        // Weekdays only — a reminder landing on Saturday is read by nobody
        // and reads as spam on Monday.
        if ($lisbonNow->isWeekend()) {
            return self::SUCCESS;
        }

        // Admin → Definições de Email holds the master switch, like every other
        // email the application sends.
        if (!\App\Services\EmailNotificationService::isEnabled('bank_daily_reminder')) {
            return self::SUCCESS;
        }

        $today = $lisbonNow->toDateString();
        $nowHm = $lisbonNow->format('H:i');
        // Midnight in Lisbon, expressed in the timezone the column is stored in,
        // so "an earlier day than today" means an earlier day HERE.
        $startOfToday = $lisbonNow->copy()->startOfDay()->utc();

        $due = Proposal::where('banks_auto_reminders_enabled', true)
            ->whereNotNull('banks_daily_reminder_time')
            ->whereNull('banks_responded_at')
            ->whereIn('stage', self::ELIGIBLE_STAGES)
            // "a partir do segundo dia": the documents have to have gone out
            // before today started.
            ->whereNotNull('banks_first_sent_at')
            ->where('banks_first_sent_at', '<', $startOfToday)
            ->where(function ($q) use ($today) {
                $q->whereNull('banks_daily_reminder_last_sent_on')
                    ->orWhere('banks_daily_reminder_last_sent_on', '<', $today);
            })
            ->get()
            ->filter(fn ($p) => $p->banks_daily_reminder_time <= $nowHm)
            // LF-1098: "de N em N dias úteis" — the SQL above already keeps
            // one evaluation per day; this holds back the days in between.
            ->filter(function ($p) use ($today) {
                $earliest = self::earliestByInterval($p);

                return $earliest === null || $earliest->toDateString() <= $today;
            });

        $postponed = [];
        foreach ($due as $proposal) {
            // LF-100464: com o consentimento retirado/por assinar (a etapa pode
            // não ter mudado) nem os lembretes seguem para os bancos.
            if ($proposal->outgoingSendRefusal()) {
                continue;
            }

            // LF-100506: servidor de email em baixo — o dia NÃO é carimbado
            // (remind() carimba antes de enviar), por isso a próxima corrida
            // volta a tentar este processo.
            if (\App\Support\MailCircuitBreaker::shouldPostpone()) {
                $postponed[] = $proposal->id;
                continue;
            }

            try {
                $sent = $this->remind($proposal);
                if ($sent > 0) {
                    $this->info("Processo {$proposal->id}: lembrete diário enviado a {$sent} banco(s).");
                }
            } catch (\Throwable $e) {
                Log::error('Falha no lembrete diário aos bancos', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        if ($postponed !== []) {
            Log::warning('Lembretes diários aos bancos adiados para a próxima corrida: ' . \App\Support\MailCircuitBreaker::reason() . '.', [
                'proposal_ids' => $postponed,
            ]);
        }

        return self::SUCCESS;
    }

    /** @return int how many banks were reminded */
    private function remind(Proposal $proposal): int
    {
        // Banks that were actually contacted on this process, minus the ones the
        // GC has taken out of the cadence — either because they replied, or
        // because she simply pulled them from the selection (LF-355: "todos os
        // dias até que ela retire da seleção"). Only the first of those two was
        // implemented before, so quietening one bank meant recording a reply
        // that never happened.
        //
        // Every name below goes through BankIdentity (LF-100133): a bank renamed
        // in Bancos Mutuantes is the same bank, so its reply or mute (recorded
        // under either name) still silences it, and it is reminded under the
        // name the registry gives it today.
        $identity = BankIdentity::forProposal($proposal->id);
        $bankOf = fn ($log) => $identity->currentName($log->recipient_name, $log->bank_contact_id);

        $contacted = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->orderByDesc('sent_at')
            ->get()
            ->each(function ($log) use ($bankOf, $identity) {
                $log->bank_name = $bankOf($log);
                $log->bank_id = $log->bank_contact_id ?? $identity->idFor($log->recipient_name);
            })
            ->unique(fn ($log) => BankIdentity::normalise($log->bank_name));
        $excluded = ProposalBankResponse::where('proposal_id', $proposal->id)
            ->where(function ($q) {
                $q->whereNotNull('responded_at')->orWhereNotNull('reminders_muted_at');
            })
            ->pluck('bank_name')
            ->map(fn ($name) => BankIdentity::normalise($identity->currentName($name)))
            ->all();

        // The day-after rule has to hold per BANK, not only per process.
        // `banks_first_sent_at` records the first send on the PROCESS, and it
        // is stamped once and never again — but partial sends are the normal
        // way to work now (LF-353: four papers to the BPI today, two to the CGD
        // tomorrow). Without this, a bank contacted for the first time at 08:20
        // is told at 09:00 that we are "reforçando o pedido enviado
        // anteriormente" — a request it has had for forty minutes. That is the
        // LF-1084 double email, surviving for every bank after the first.
        // Compared in SQL, against the same bound value the proposal-level
        // `banks_first_sent_at < $startOfToday` filter uses in handle(), so both
        // halves of the day-after rule read the clock the same way. Doing the
        // comparison in PHP would reinterpret the stored string in the app
        // timezone and shift it by the Lisbon offset.
        $startOfToday = ProcessManagementController::lisbonNow()->startOfDay()->utc();

        // A bank is "first contacted today" when none of its rows — under any
        // of its names — is older than today; so it is the banks with an older
        // row that may be reminded.
        $contactedBefore = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->where('sent_at', '<', $startOfToday)
            ->get()
            ->map(fn ($log) => BankIdentity::normalise($bankOf($log)))
            ->unique()
            ->all();

        $outstanding = $contacted
            ->reject(fn ($log) => in_array(BankIdentity::normalise($log->bank_name), $excluded, true))
            ->filter(fn ($log) => in_array(BankIdentity::normalise($log->bank_name), $contactedBefore, true));

        // Stamp the dedupe day even when there is nothing to send, so the
        // command does not re-evaluate this proposal every minute all day.
        $proposal->banks_daily_reminder_last_sent_on = ProcessManagementController::lisbonToday();
        $proposal->save();

        if ($outstanding->isEmpty()) {
            return 0;
        }

        // Sender: the process's credit manager, so bank replies land in her
        // inbox (falls back to the app-wide sender when unassigned).
        $gc = $proposal->creditManagerSender();
        $senderEmail = $gc?->email;

        $proposal->loadProposalDetails();
        $holders = $proposal->proposalDetails?->accountHolders;
        $firstHolder = $holders?->firstWhere('first_holder', true) ?? $holders?->first();
        $processNumber = $proposal->number ?: ('GC ' . $proposal->id);

        // Same correlation contract as any other email to a bank: the token,
        // the holders' name and NIF, and a Message-ID of our own (LF-100095).
        // LF-1755: built per bank below, with L&F's own number at that bank.
        $subjectFor = fn (?string $bankInternalNumber) => BankEmailCorrelation::subject($proposal, 'Lembrete — pedido de simulação', null, $bankInternalNumber);

        $layers = BankContactLayers::forProposal($proposal);

        $sent = 0;
        foreach ($outstanding as $log) {
            // The contact this process resolves for the bank (LF-1102: this
            // process's own > the assigned GC's default > the company default);
            // a bank no longer in the registry falls back to the process row by
            // name, then to the address the documents were sent to.
            $bank = ($log->bank_id ? BankContact::find($log->bank_id) : null)
                ?: BankContact::where('bank_name', $log->bank_name)->first();
            $email = ($bank ? $layers->resolve($bank)['email'] : null)
                ?: ProposalBankManager::where('proposal_id', $proposal->id)
                    ->whereIn('bank_name', array_unique([$log->bank_name, $log->recipient_name]))
                    ->orderByRaw('bank_name = ? desc', [$log->bank_name])->value('email')
                ?: $log->recipient_email;
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $bankInternalNumber = \App\Support\BankInternalNumber::for($bank?->id, $log->bank_name, $proposal->id);
            $subject = $subjectFor($bankInternalNumber);
            // LF-1100: the CC this process set for this bank goes along.
            $cc = \App\Support\BankProcessCc::for($proposal->id, [$log->bank_name, $log->recipient_name], $email, $log->bank_id ? (int) $log->bank_id : null);

            try {
                $messageId = BankEmailCorrelation::messageId($proposal);

                // One Mailable per attempt — see GcSenderFallback: a sender
                // rejection of the GC's own address is retried once from the
                // financing mailbox.
                $buildReminder = function (?array $from, ?string $messageId) use ($log, $processNumber, $firstHolder, $subject, $bankInternalNumber) {
                    $mail = new ProcessDocumentsToBanksMail(
                        bankName: $log->bank_name,
                        noteText: self::REMINDER_TEXT,
                        processNumber: $processNumber,
                        clientName: $firstHolder?->name,
                        zipPath: null,
                        zipName: null,
                        isReminder: true,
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
                $sendReminder = function (?array $from) use ($buildReminder, $messageId, $email, $cc) {
                    $pending = Mail::to($email);
                    ($cc !== [] ? $pending->cc($cc) : $pending)->send($buildReminder($from, $messageId));
                };
                GcSenderFallback::send(
                    $senderEmail ? ['address' => $senderEmail, 'name' => $gc->name] : null,
                    $sendReminder,
                    ['proposal_id' => $proposal->id, 'email' => 'bank_daily_reminder', 'bank' => $log->bank_name],
                );
                $sent++;

                // Shared writer: never blocks a send that already happened,
                // never swallows the failure either — this table is what the
                // cadence reads to know who was contacted.
                ProcessManagementController::logBankEmail($proposal, [
                    'recipient_email' => $email,
                    'recipient_name'  => $log->bank_name,
                    'bank_contact_id' => $log->bank_id,
                    'subject'         => $subject,
                    'context'         => [
                        'bank_name' => $log->bank_name,
                        'daily_reminder' => true,
                        'cc' => $cc,
                        // So the history line says what this reminder said,
                        // not merely that one went out (LF-1085).
                        'body_preview' => ProcessManagementController::emailBodyPreview(self::REMINDER_TEXT),
                    ],
                ], $messageId);

                // LF-100188: cópias internas configuradas para o lembrete —
                // depois do registo, pela mesma razão que no envio manual.
                ProcessManagementController::sendBankEmailCopies(
                    $proposal,
                    'bank_daily_reminder',
                    $email,
                    fn () => $buildReminder(null, null),
                    ['bank' => $log->recipient_name],
                    $cc
                );
            } catch (\Throwable $e) {
                Log::error('Falha ao enviar lembrete diário ao banco', [
                    'proposal_id' => $proposal->id,
                    'bank'        => $log->bank_name,
                    'error'       => $e->getMessage(),
                ]);

                // A reminder fires with nobody at the screen, so a failure
                // that lives only in the server log is a failure the GC never
                // learns about — process 240 collected four silent 550s that
                // way. Write it into the process's email history as a FAILED
                // row, with the actionable reason when the relay rejected her
                // own address (LF-1118). Own type key: nothing that reads
                // 'documents_sent_to_bank' may count this as a contact.
                $reason = ProcessManagementController::bankSenderRejectionMessage($e, $senderEmail);
                ProcessManagementController::logBankEmail($proposal, [
                    'recipient_email' => $email,
                    'recipient_name'  => $log->bank_name,
                    'bank_contact_id' => $log->bank_id,
                    'subject'         => $subject,
                    'context'         => [
                        'bank_name'      => $log->bank_name,
                        'daily_reminder' => true,
                        'cc'             => $cc,
                        'failed'         => true,
                        'failure_reason' => $reason ?: \Illuminate\Support\Str::limit($e->getMessage(), 300),
                        'body_preview'   => ProcessManagementController::emailBodyPreview(self::REMINDER_TEXT),
                    ],
                ], null, ProcessManagementController::BANK_EMAIL_FAILED_TYPE);
            }
        }

        if ($sent > 0) {
            $this->escalate($proposal, $processNumber, $outstanding->pluck('bank_name')->values()->all(), $gc);
        }

        return $sent;
    }

    /**
     * Nudge to the GC every ALERT_DAY silent days: "check your inbox and mark
     * whoever answered", so a bank that already replied stops being chased.
     * Days are the distinct calendar days a daily reminder actually went out
     * (including today's), so the threshold survives restarts with no extra
     * state.
     *
     * The cadence itself is never switched off here any more. It used to stop
     * on the 10th day, which contradicts the cadence the L&F asked for on 19/08
     * ("todos os dias até que ela retire da seleção") — and with the automation
     * now opt-in per process there is no unattended cadence to rein in.
     */
    private function escalate(Proposal $proposal, string $processNumber, array $outstandingBanks, $gc): void
    {
        $days = (int) ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->where('context', 'like', '%"daily_reminder":true%')
            ->selectRaw('COUNT(DISTINCT DATE(sent_at)) as d')
            ->value('d');

        if ($days < self::ALERT_DAY || $days % self::ALERT_DAY !== 0) {
            return;
        }

        if (!$gc || !filter_var($gc->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        // LF-100653 — gestora arquivada não recebe a escalada.
        if (\App\Http\Middleware\EnsureUserIsActive::isInactive($gc)) {
            return;
        }

        try {
            Mail::to($gc->email)->send(new BankRemindersEscalationMail(
                mode: 'check',
                processNumber: $processNumber,
                processId: $proposal->detailKey(),
                outstandingBanks: $outstandingBanks,
                daysSent: $days,
            ));
        } catch (\Throwable $e) {
            Log::error('Falha no email de escalada dos lembretes aos bancos', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }
}

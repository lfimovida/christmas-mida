<?php

namespace App\Console\Commands;

use App\Mail\BankRemindersEscalationMail;
use App\Mail\ProcessDocumentsToBanksMail;
use App\Models\BankContact;
use App\Models\Proposal;
use App\Models\ProposalBankResponse;
use App\Models\ProposalEmailLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Daily reminder to the banks that were sent a process's documents and have
 * not replied yet (LF-118): one email per outstanding bank, every WORKING day
 * at the hour stored on the proposal, until the bank is marked as responded or
 * the channel closes. Decisions (user, 18/08):
 *
 *  - fixed daily cadence, weekdays only — banks don't read on weekends;
 *  - NO attachment — the bank already has the documents;
 *  - sender/reply-to is the process's credit manager, so the bank's reply
 *    lands in her inbox and she can mark it (falls back to the global sender
 *    when the process has no GC assigned);
 *  - only while the process sits in the bank-negotiation stages — a process
 *    that moved elsewhere (regression or selection) stops reminding;
 *  - anti-spam escalation: on the 5th day with no reply marked the GC gets a
 *    "check your inbox" email; on the 10th the daily reminder switches itself
 *    off and tells her (re-enable in the box if the silence is real).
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

    public const ALERT_DAY = 5;
    public const STOP_DAY  = 10;

    public function handle(): int
    {
        // Weekdays only — a reminder landing on Saturday is read by nobody
        // and reads as spam on Monday.
        if (now()->isWeekend()) {
            return self::SUCCESS;
        }

        $today = now()->toDateString();
        $nowHm = now()->format('H:i');

        $due = Proposal::whereNotNull('banks_daily_reminder_time')
            ->whereNull('banks_responded_at')
            ->whereIn('stage', self::ELIGIBLE_STAGES)
            ->where(function ($q) use ($today) {
                $q->whereNull('banks_daily_reminder_last_sent_on')
                    ->orWhere('banks_daily_reminder_last_sent_on', '<', $today);
            })
            ->get()
            ->filter(fn ($p) => $p->banks_daily_reminder_time <= $nowHm);

        foreach ($due as $proposal) {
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

        return self::SUCCESS;
    }

    /** @return int how many banks were reminded */
    private function remind(Proposal $proposal): int
    {
        // Banks that were actually contacted on this process, minus the ones
        // already marked as having replied.
        $contacted = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->orderByDesc('sent_at')
            ->get(['recipient_name', 'recipient_email'])
            ->unique('recipient_name');
        $responded = ProposalBankResponse::where('proposal_id', $proposal->id)
            ->pluck('bank_name')->all();

        $outstanding = $contacted->reject(fn ($log) => in_array($log->recipient_name, $responded, true));

        // Stamp the dedupe day even when there is nothing to send, so the
        // command does not re-evaluate this proposal every minute all day.
        $proposal->banks_daily_reminder_last_sent_on = now()->toDateString();
        $proposal->save();

        if ($outstanding->isEmpty()) {
            return 0;
        }

        // Sender: the process's credit manager, so bank replies land in her
        // inbox (falls back to the app-wide sender when unassigned).
        $gc = $proposal->creditManager;

        $proposal->loadProposalDetails();
        $holders = $proposal->proposalDetails?->accountHolders;
        $firstHolder = $holders?->firstWhere('first_holder', true) ?? $holders?->first();
        $processNumber = $proposal->number ?: ('GC ' . $proposal->id);

        $sent = 0;
        foreach ($outstanding as $log) {
            // Prefer the bank's current registered email; fall back to the
            // address the documents were originally sent to.
            $email = BankContact::where('bank_name', $log->recipient_name)->value('email')
                ?: $log->recipient_email;
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            try {
                $mail = new ProcessDocumentsToBanksMail(
                    bankName: $log->recipient_name,
                    noteText: self::REMINDER_TEXT,
                    processNumber: $processNumber,
                    clientName: $firstHolder?->name,
                    zipPath: null,
                    zipName: null,
                    isReminder: true,
                );
                if ($gc && filter_var($gc->email, FILTER_VALIDATE_EMAIL)) {
                    $mail->from($gc->email, $gc->name)->replyTo($gc->email, $gc->name);
                }
                Mail::to($email)->send($mail);
                $sent++;

                try {
                    DB::table('proposal_email_logs')->insert([
                        'proposal_id'     => $proposal->id,
                        'email_type_key'  => 'documents_sent_to_bank',
                        'recipient_email' => $email,
                        'recipient_name'  => $log->recipient_name,
                        'subject'         => "Lembrete: Processo de crédito {$processNumber} — pedido de simulação",
                        'context'         => json_encode(['bank_name' => $log->recipient_name, 'daily_reminder' => true]),
                        'sent_at'         => now(),
                        'created_at'      => now(),
                        'updated_at'      => now(),
                    ]);
                } catch (\Throwable $e) {
                    // Never let the log table shape block the send.
                }
            } catch (\Throwable $e) {
                Log::error('Falha ao enviar lembrete diário ao banco', [
                    'proposal_id' => $proposal->id,
                    'bank'        => $log->recipient_name,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        if ($sent > 0) {
            $this->escalate($proposal, $processNumber, $outstanding->pluck('recipient_name')->values()->all(), $gc);
        }

        return $sent;
    }

    /**
     * Anti-spam escalation to the GC: on day 5 a "check your inbox" email; on
     * day 10 the daily reminder switches itself off and says so. Days are the
     * distinct calendar days a daily reminder actually went out (including
     * today's), so the thresholds survive restarts with no extra state.
     */
    private function escalate(Proposal $proposal, string $processNumber, array $outstandingBanks, $gc): void
    {
        $days = (int) ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->where('context', 'like', '%"daily_reminder":true%')
            ->selectRaw('COUNT(DISTINCT DATE(sent_at)) as d')
            ->value('d');

        $mode = null;
        if ($days >= self::STOP_DAY) {
            $proposal->banks_daily_reminder_time = null;
            $proposal->save();
            $mode = 'stopped';
        } elseif ($days === self::ALERT_DAY) {
            $mode = 'check';
        }

        if (!$mode || !$gc || !filter_var($gc->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            Mail::to($gc->email)->send(new BankRemindersEscalationMail(
                mode: $mode,
                processNumber: $processNumber,
                processId: $proposal->id,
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

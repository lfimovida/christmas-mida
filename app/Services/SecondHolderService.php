<?php

namespace App\Services;

use App\Models\AccountHolder;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Adding a 2.º titular to a credit process that is already running (LF-100084).
 *
 * A second titular is not a new field: he brings his own RGPD consent, his own
 * per-holder document categories, and he lands on a process whose 1st titular
 * may already have signed the RGPD and had documents approved. So the process
 * has to go back for HIM without undoing anything that was done for the other.
 *
 * The rule this implements — see the PR body, the team can veto it:
 *
 *  1. The new titular gets his own RGPD consent request immediately. The 1st
 *     titular is never asked to sign again.
 *  2. The PROCESS stage rewinds to "RGPD enviado", because that is genuinely
 *     the earliest step still pending on it. Where it came from is recorded in
 *     ProposalStatusHistory and shown on the detail page.
 *  3. `docs_approved_at` is cleared when it was set: the documentation is no
 *     longer complete, so "Documentos Aprovados" stopped being true the moment
 *     a titular with no documents joined.
 *  4. NOTHING else is undone. `docs_submitted_at`, the upload token, every
 *     uploaded file and every per-document verdict (approved ones included)
 *     stay exactly as they were — the 1st titular never re-uploads or
 *     re-validates anything, which is the whole point of LF-298's
 *     "recomposição sem apagar".
 *  5. When the new titular signs, the ordinary RGPD→documentos machinery takes
 *     over: RgpdConsentController::accept() sees every consent signed on a
 *     process at "RGPD enviado" and re-dispatches the documents request with
 *     the updated list. That re-stamps `docs_request_sent_at`, so the 30-day
 *     documentation window restarts from the date the new titular's documents
 *     were actually asked for.
 */
class SecondHolderService
{
    /**
     * Stages where a titular can no longer be added: the process is closed, or
     * (Escriturado) the credit is already signed at the notary and rewinding
     * would be a lie. Matches "em qualquer etapa antes da escritura" from the
     * feature request.
     */
    public const CLOSED_STAGES = ['Escriturado', 'Cancelado', 'Descontinuado', 'Recusado RGPD'];

    /**
     * A credit process carries at most two titulares — the creation form, the
     * documents panel, the public upload page and the simulation map are all
     * built around 1º/2º. Adding a third is a much larger change than this.
     */
    public const MAX_HOLDERS = 2;

    /**
     * Add a titular to a running process, dispatch his RGPD request and rewind
     * the process to the step he still owes.
     *
     * Returns ['holder' => AccountHolder, 'email_sent' => bool,
     * 'rewound_from' => ?string] — `rewound_from` is the stage the process left,
     * or null when it was already inside the RGPD phase.
     *
     * @throws ValidationException when the process cannot take another titular.
     */
    public static function add(Proposal $proposal, array $data, User $actor): array
    {
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;

        if (!$details instanceof FundingProposal) {
            throw ValidationException::withMessages([
                'titular' => 'Só é possível adicionar um titular a um processo de crédito.',
            ]);
        }

        if (in_array($proposal->stage, self::CLOSED_STAGES, true)) {
            throw ValidationException::withMessages([
                'titular' => 'Este processo já está fechado (' . $proposal->stage . '). Não é possível adicionar um titular.',
            ]);
        }

        if ($details->accountHolders()->count() >= self::MAX_HOLDERS) {
            throw ValidationException::withMessages([
                'titular' => 'Este processo já tem dois titulares.',
            ]);
        }

        $oldStage = $proposal->stage;
        // Inside the RGPD phase there is nothing to rewind — the process is
        // already waiting on signatures, the new titular just joins the queue.
        $needsRewind = !in_array($oldStage, ['Novo', 'RGPD enviado'], true);

        $holder = DB::transaction(function () use ($proposal, $details, $data, $actor, $oldStage, $needsRewind) {
            // AccountHolder guards mass assignment (no $fillable), so the FK and
            // the tracking columns are written explicitly.
            $holder = (new AccountHolder())->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => $data['name'],
                'email'               => $data['email'],
                'phone_number'        => $data['phone'],
                'birth_date'          => $data['birth_date'],
                'nif'                 => $data['nif'] ?? null,
                'first_holder'        => false,
                'added_at'            => now(),
                'added_by_user_id'    => $actor->id,
            ]);
            $holder->save();

            // The documentation can no longer be complete: the new titular's
            // per-holder slots are empty by definition. Everything the 1st
            // titular submitted — and every verdict already given on it —
            // is left untouched.
            $proposal->docs_approved_at = null;
            if ($needsRewind) {
                $proposal->stage = 'RGPD enviado';
            }
            $proposal->save();

            ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $actor->id,
                'description'        => self::historyDescription($holder, $oldStage, $needsRewind),
            ]);

            return $holder;
        });

        // Outside the transaction: an email failure must not roll back the
        // titular. A consent with sent_at null surfaces on the detail page as
        // "Enviar novo pedido", the same as any other failed send.
        $emailSent = false;
        try {
            $consent = ProposalRgpdConsent::dispatchForHolder($proposal, $holder, $actor->id);
            $emailSent = $consent->sent_at !== null;
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch RGPD consent for the added titular', [
                'proposal_id' => $proposal->id,
                'holder_id'   => $holder->id,
                'error'       => $e->getMessage(),
            ]);
        }

        // A process still at "Novo" only claims "RGPD enviado" once a request
        // actually left the system — same convention as dispatchForProposal().
        if ($oldStage === 'Novo' && $emailSent) {
            $proposal->stage = 'RGPD enviado';
            $proposal->save();
        }

        // Tell the staff side the process moved back, through the same channel
        // every other stage change uses (respects the admin toggle).
        if ($needsRewind) {
            try {
                EmailNotificationService::send('funding_stage_changed', [
                    'old_stage'       => $oldStage,
                    'new_stage'       => 'RGPD enviado',
                    'proposal_id'     => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'client_name'     => $details->accountHolders()->where('first_holder', true)->first()?->name,
                ], $proposal);
            } catch (\Throwable $e) {
                Log::warning('Failed to notify stage rewind after adding a titular', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return [
            'holder'       => $holder,
            'email_sent'   => $emailSent,
            'rewound_from' => $needsRewind ? $oldStage : null,
        ];
    }

    /**
     * The audit line. Says who joined and, when the process moved back, exactly
     * what was and was not undone — that sentence is what the gestor(a) reads
     * months later to understand why an approved process was at "RGPD enviado".
     */
    private static function historyDescription(AccountHolder $holder, string $oldStage, bool $rewound): string
    {
        $base = '2.º titular adicionado: ' . $holder->name . ' (' . $holder->email . ').'
            . ' Pedido de RGPD enviado ao novo titular.';

        if (!$rewound) {
            return $base;
        }

        return $base
            . ' Processo recuado de «' . $oldStage . '» para «RGPD enviado»'
            . ' — a documentação já submetida e as validações do 1.º titular mantêm-se.';
    }
}

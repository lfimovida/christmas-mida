<?php

namespace App\Services;

use App\Models\Proposal;
use Illuminate\Support\Facades\Log;

/**
 * Notifies the co-holders who DID sign the RGPD consent that the funding
 * process was closed because it could not proceed — covering the three
 * cancellation paths (day-8 expiry, explicit refusal, post-acceptance
 * withdrawal). Reuses the generic client-facing 'funding_cancelled_client'
 * email so the message never names or exposes the holder who failed/refused.
 *
 * Callers are responsible for building the recipient list (the actor must
 * already be excluded). For the withdrawal path the list must be captured
 * BEFORE anonymisation, since the consent rows are wiped inside the tx.
 */
class RgpdCancellationNotifier
{
    /**
     * @param array<int, array{email: ?string, name: ?string}> $coHolders
     *        Signed co-holders to notify (actor already excluded).
     * @param ?string $oldStage
     *        The stage the process was in before this cancellation, captured by
     *        the caller BEFORE it wrote 'Recusado RGPD'. All three paths stamp
     *        the new stage before they get here, so $proposal->stage can no
     *        longer answer this question — reading it would make the email say
     *        the process went from "Recusado RGPD" to "Recusado RGPD".
     *        This used to be hardcoded to 'RGPD enviado', which is only true on
     *        the expiry/refusal paths; a post-acceptance withdrawal can just as
     *        easily come from "Documentos em validação" or "Documentos
     *        Aprovados". Null falls back to the proposal's current stage.
     */
    public static function notify(Proposal $proposal, array $coHolders, ?string $oldStage = null): void
    {
        foreach ($coHolders as $holder) {
            $email = $holder['email'] ?? null;

            // Skips missing/invalid addresses and the anonymisation placeholder
            // 'removido@removido.local' (not a routable address anyway).
            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            try {
                EmailNotificationService::send(
                    'funding_cancelled_client',
                    [
                        'proposal_id'     => $proposal->id,
                        'proposal_number' => $proposal->number,
                        'old_stage'       => $oldStage ?: $proposal->stage,
                        // Espelha a etapa real do processo: o template mapeia
                        // "Recusado*" para a pill "Recusado" (design XD).
                        'new_stage'       => 'Recusado RGPD',
                        'client_name'     => $holder['name'] ?? null,
                        // Motivo mostrado no email sem nunca identificar o
                        // titular que recusou/retirou o consentimento.
                        'cancel_reason'   => 'não ter sido possível obter o consentimento RGPD de todos os titulares',
                    ],
                    $proposal,
                    $email
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to notify signed co-holder of RGPD cancellation', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }
    }
}

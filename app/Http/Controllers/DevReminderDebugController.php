<?php

namespace App\Http\Controllers;

use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

/**
 * DEV-ONLY helper to test the credit-process reminder emails without waiting
 * real days. It backdates the real anchor timestamps (consent sent_at /
 * docs_request_sent_at) to simulate "day N" of the window and then runs the
 * actual scheduled commands scoped to the proposal — so the exact production
 * code path is exercised, not a parallel test-only one.
 *
 * Hard-gated out of production: the route 404s when APP_ENV=production,
 * regardless of what the frontend shows.
 *
 * LF-100159 — o portão de ambiente era a autorização TODA. Fora de produção,
 * qualquer utilizador autenticado podia nomear qualquer processo por id e
 * correr contra ele o pipeline real de lembretes/expiração: simular um dia
 * para lá da janela expira e CANCELA mesmo o processo. Isso vale em todos os
 * stagings e na instância de dev, que correm com dados derivados de produção.
 * Passou a exigir os mesmos cargos que as ações vizinhas do grupo `processos`
 * (declarado também na rota) e, para a Gestor(a) de Crédito, o mesmo âmbito por
 * processo que `ProcessManagementController::assertBankManagerProcessScope`.
 */
class DevReminderDebugController extends Controller
{
    /**
     * Cargos que podem correr o simulador — os mesmos de
     * ProcessManagementController::checkBankManagerAccess().
     */
    private const ALLOWED_ROLES = ['CreditManager', 'CreditTeamManager', 'CEO'];

    public function simulateReminderDay(Request $request, $proposalId)
    {
        abort_if(app()->environment('production'), 404);

        $validated = $request->validate([
            'window' => 'required|in:rgpd,docs',
            // Past the 30-day window on purpose, so the automatic cancellation
            // at the far end can be simulated too (LF-100081).
            'day'    => 'required|integer|min:0|max:120',
            'reset'  => 'sometimes|boolean',
        ]);

        // business_sector_id = 2 (crédito): o simulador só faz sentido — e só
        // pode tocar — em processos de crédito.
        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        $this->assertCanSimulateFor($proposal);

        $day = (int) $validated['day'];
        $window = $validated['window'];

        // Optionally wipe this window's reminder ledger so a day can be
        // re-simulated (the dedupe keys would otherwise block the re-send).
        if (!empty($validated['reset'])) {
            ProposalEmailLog::where('proposal_id', $proposal->id)
                ->where('dedupe_key', 'like', ($window === 'rgpd' ? 'rgpd_reminder:%' : 'docs_reminder:%'))
                ->delete();
        }

        $anchored = 0;
        if ($window === 'rgpd') {
            // Backdate every active pending consent of the proposal.
            $anchored = $proposal->proposalRgpdConsents()
                ->whereNull('signed_at')
                ->whereNull('rejected_at')
                ->whereNull('superseded_at')
                ->whereNotNull('sent_at')
                ->update(['sent_at' => now()->subDays($day)]);

            if ($anchored === 0) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Este processo não tem consentimentos RGPD pendentes para simular.',
                ], 422);
            }
        } else {
            if (!$proposal->docs_request_sent_at || !$proposal->docs_request_token) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Este processo ainda não tem pedido de documentos enviado.',
                ], 422);
            }
            $proposal->docs_request_sent_at = now()->subDays($day);
            $proposal->save();
            $anchored = 1;
        }

        // Run the real daily pipeline, scoped to this proposal, in the same
        // order as the scheduler (expiry first, then reminders). Simulating a
        // day past the window therefore really expires/cancels the process,
        // exactly like the nightly cron would.
        $output = '';
        if ($window === 'rgpd') {
            Artisan::call('rgpd:check-expired', ['--proposal' => $proposal->id]);
        } else {
            // --grace-days: the simulator just backdated the request to day N,
            // so at day 60 the process is 30 days past its deadline and the
            // command's legacy guard would hold it. That guard is there to
            // spare processes that predate the rule, and this one was anchored
            // a second ago; handing it the simulated day always clears it,
            // which is what "simulate the far end of the window" asks for.
            Artisan::call('docs:check-expired', [
                '--proposal'   => $proposal->id,
                '--grace-days' => $day,
            ]);
        }
        $output .= trim(Artisan::output()) . "\n";
        Artisan::call('reminders:credit-process', ['--proposal' => $proposal->id]);
        $output .= trim(Artisan::output());

        return response()->json([
            'ok' => true,
            'window' => $window,
            'day' => $day,
            'anchored' => $anchored,
            'output' => trim($output),
        ]);
    }

    /**
     * Deny-by-default, na forma de StaffController::assertCanManageRoleFor:
     * cada ramo que autoriza faz `return` explícito e a função acaba em
     * `abort()`. Um cargo que não caia em nenhum ramo sai por baixo RECUSADO.
     *
     * hasAnyRole()/hasRole(), nunca `getRoleNames()->first()` (LF-100140): a
     * isenção do CreditManager/CEO tem de valer para quem acumule cargos.
     */
    private function assertCanSimulateFor(Proposal $proposal): void
    {
        if (!self::canSimulateFor(Auth::user(), $proposal)) {
            abort(403, 'Não tem permissão para simular lembretes neste processo.');
        }
    }

    /**
     * A regra única de quem pode simular lembretes NESTE processo: é a que a
     * rota aplica e a que decide se o cartão aparece na página do processo
     * (ProcessManagementController, `devDebug.remindersEnabled`, LF-100382) —
     * um botão que a rota recusa não deve ser desenhado.
     */
    public static function canSimulateFor(?User $user, Proposal $proposal): bool
    {
        if (!$user || !$user->hasAnyRole(self::ALLOWED_ROLES)) {
            return false;
        }

        // A Super Gestor(a) de Crédito e o CEO gerem todos os processos.
        if ($user->hasAnyRole(['CreditManager', 'CEO'])) {
            return true;
        }

        // Gestor(a) de Crédito: apenas os processos que são seus — mesmo teste
        // de ProcessManagementController::proposalAssignedToGc().
        return (bool) ((int) $proposal->credit_manager_id === (int) $user->id
            || (int) $proposal->creator_id === (int) $user->id
            || ($proposal->assigned_id && (int) $proposal->assigned_id === (int) $user->id));
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/**
 * DEV-ONLY helper to test the credit-process reminder emails without waiting
 * real days. It backdates the real anchor timestamps (consent sent_at /
 * docs_request_sent_at) to simulate "day N" of the window and then runs the
 * actual scheduled commands scoped to the proposal — so the exact production
 * code path is exercised, not a parallel test-only one.
 *
 * Hard-gated out of production: the route 404s when APP_ENV=production,
 * regardless of what the frontend shows.
 */
class DevReminderDebugController extends Controller
{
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

        $proposal = Proposal::findOrFail($proposalId);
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
}

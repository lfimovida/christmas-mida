<?php

namespace App\Http\Controllers;

use App\Support\ExecutionTime;
use App\Models\RvsSync;
use App\Services\Rvs\RvsSnapshotSync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

/**
 * "Sincronização RVS" — refresh the Real Vida dashboard mirror at any time.
 *
 * This page writes ONLY to rvs_snapshot_receipts. It never touches
 * policy_payments, cancel_date or cancellation cycles, so it cannot influence a
 * commission close no matter which reports are dropped on it. Commission
 * generation keeps its own, untouched pipeline in CommissionController.
 */
class RvsSyncController extends Controller
{
    public function index()
    {
        return Inertia::render('Rvs/Sync', [
            'recentSyncs' => RvsSync::with('user:id,name')
                ->latest()
                ->limit(15)
                ->get()
                ->map(fn (RvsSync $s) => [
                    'id' => $s->id,
                    'user_name' => $s->user->name ?? 'N/A',
                    'origin' => RvsSnapshotSync::ORIGIN_LABELS[$s->origin] ?? $s->origin,
                    'files' => $s->files,
                    'policies_matched' => $s->policies_matched,
                    'payments_written' => $s->payments_written,
                    'unmatched_count' => $s->unmatched_count,
                    'created_at' => $s->created_at?->toIso8601String(),
                ]),
        ]);
    }

    public function store(Request $request, RvsSnapshotSync $snapshot)
    {
        ExecutionTime::extend(600);

        $request->validate([
            'files'   => 'required|array|min:1',
            'files.*' => 'file|mimes:csv,xls,xlsx|max:16384',
        ]);

        // There is no month/year field on purpose. These reports are a live
        // position, not a period — the "atraso" export alone spans a full year
        // of receipt periods, so filtering to one month would discard most of
        // it. Each file is ingested whole and replaces its previous snapshot.
        try {
            $result = $snapshot->fromUploadedFiles(
                $request->file('files'),
                RvsSnapshotSync::ORIGIN_SYNC,
                Auth::id(),
            );
        } catch (\Throwable $e) {
            Log::error('RVS sync failed: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            // No technical detail: this message is read by a manager, and the full
            // trace is already in the log above.
            return response()->json([
                'success' => false,
                'message' => 'Não foi possível processar os ficheiros. Nada foi alterado — '
                    . 'os dados da sincronização anterior mantêm-se. '
                    . ($e instanceof \RuntimeException ? $e->getMessage() : 'Se o problema persistir, contacte o suporte.'),
            ], 422);
        }

        if (! $result['imported']) {
            return response()->json([
                'success' => false,
                'message' => $result['unknown']
                    ? 'Não foi possível identificar: ' . implode(', ', $result['unknown'])
                        . '. Confirme que são exportações de recibos da Real Vida.'
                    : 'Nenhum dos ficheiros enviados corresponde a um relatório de recibos da Real Vida.',
                'unknown' => $result['unknown'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $snapshot->summarise($result),
            'sync_id' => $result['sync']?->id,
            'imported' => $result['imported'],
            'unknown' => $result['unknown'],
            'superseded' => $result['superseded'],
            'unmatched' => $result['unmatched'],
        ]);
    }
}

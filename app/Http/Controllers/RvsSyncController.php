<?php

namespace App\Http\Controllers;

use App\Models\RvsSync;
use App\Services\Rvs\RvsFileDetector;
use App\Services\Rvs\RvsSnapshotImporter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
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
                    'files' => $s->files,
                    'policies_matched' => $s->policies_matched,
                    'payments_written' => $s->payments_written,
                    'unmatched_count' => $s->unmatched_count,
                    'created_at' => $s->created_at?->toIso8601String(),
                ]),
        ]);
    }

    public function store(Request $request, RvsFileDetector $detector, RvsSnapshotImporter $snapshot)
    {
        set_time_limit(600);

        $request->validate([
            'files'   => 'required|array|min:1',
            'files.*' => 'file|mimes:csv,xls,xlsx|max:16384',
        ]);

        // There is no month/year field on purpose. These reports are a live
        // position, not a period — the "atraso" export alone spans a full year
        // of receipt periods, so filtering to one month would discard most of
        // it. Each file is ingested whole and replaces its previous snapshot.
        $now = now();

        // Files are moved to a temp location KEEPING their extension: the raw
        // upload path has none, and PhpSpreadsheet cannot pick a reader without
        // one ("No ReaderType or WriterType could be detected").
        $tempPaths = [];
        $detected = [];
        $unknown = [];
        $superseded = [];

        try {
            foreach ($request->file('files') as $file) {
                $ext = $file->getClientOriginalExtension() ?: ($file->guessExtension() ?: 'xls');
                $stored = $file->storeAs('rvs-sync-tmp', uniqid('rvs_', true) . '.' . $ext);
                $tempPaths[] = $stored;

                // RVS exports every report as "ListaDeRecibos.xls", so the file
                // name carries no information — the columns and Situacao do.
                $path = Storage::path($stored);
                $match = $detector->detect($path);

                if ($match === null) {
                    $unknown[] = $file->getClientOriginalName();
                    continue;
                }

                // Two files of the same report: keep the last, but say so. All RVS
                // exports share a file name, so this is an easy mistake, and silently
                // dropping one would leave a card stale for a month.
                if (isset($detected[$match['key']])) {
                    $superseded[] = $match['label'];
                }

                $detected[$match['key']] = ['path' => $path, 'label' => $match['label']];
            }

            if (! $detected) {
                return response()->json([
                    'success' => false,
                    'message' => $unknown
                        ? 'Não foi possível identificar: ' . implode(', ', $unknown)
                            . '. Confirme que são exportações de recibos da Real Vida.'
                        : 'Nenhum dos ficheiros enviados corresponde a um relatório de recibos da Real Vida.',
                    'unknown' => $unknown,
                ], 422);
            }

            $imported = [];
            $unmatched = [];
            $receipts = 0;
            $allPolicies = [];

            // All or nothing. Without this, a failure on the third file left the
            // first two already replaced beside three stale ones — a snapshot half
            // new and half old, while the user was shown an error.
            $sync = DB::transaction(function () use ($detected, $snapshot, $now, &$imported, &$unmatched, &$receipts, &$allPolicies) {
                $sync = RvsSync::create([
                    'user_id' => Auth::id(),
                    'month' => $now->month,
                    'year' => $now->year,
                    'files' => array_values(array_map(fn ($d) => $d['label'], $detected)),
                ]);

                foreach ($detected as $key => $info) {
                    $result = $snapshot->import($info['path'], $key, $sync->id);
                    $imported[] = [
                        'label'    => $info['label'],
                        'receipts' => $result['receipts'],
                        'policies' => $result['policies'],
                    ];
                    // Distinct across reports: a policy present in several reports
                    // was counted once per report, inflating the totals against what
                    // the dashboard shows.
                    $unmatched = array_unique(array_merge($unmatched, $result['unmatched']));
                    $allPolicies = array_unique(array_merge($allPolicies, $result['policy_numbers']));
                    $receipts += $result['receipts'];
                }

                $sync->update([
                    'policies_matched' => count($allPolicies),
                    'payments_written' => $receipts,
                    'unmatched_count' => count($unmatched),
                    'stats' => $imported,
                ]);

                return $sync;
            });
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
        } finally {
            foreach ($tempPaths as $stored) {
                Storage::delete($stored);
            }
        }

        $n = count($imported);
        $policyCount = count($allPolicies);

        return response()->json([
            'success' => true,
            'message' => ($n === 1 ? '1 relatório sincronizado' : "{$n} relatórios sincronizados")
                . ": {$receipts} " . ($receipts === 1 ? 'recibo' : 'recibos')
                . ' em ' . $policyCount . ' ' . ($policyCount === 1 ? 'apólice' : 'apólices') . '.',
            'sync_id' => $sync->id,
            'imported' => $imported,
            'unknown' => $unknown,
            'superseded' => $superseded,
            'unmatched' => $unmatched,
        ]);
    }
}

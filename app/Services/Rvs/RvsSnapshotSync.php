<?php

namespace App\Services\Rvs;

use App\Models\RvsSync;
use App\Services\Reminders\AtRiskAlertService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Refreshes the Real Vida dashboard mirror from a set of uploaded exports.
 *
 * Extracted from RvsSyncController so the monthly commission close can reuse it:
 * both pages receive the same five reports, and there is no reason for the close
 * to leave the dashboard a month behind. Writes ONLY rvs_snapshot_receipts and
 * rvs_syncs — never policy_payments — so calling it from the commission flow
 * cannot influence any commission figure.
 */
class RvsSnapshotSync
{
    /** Where a refresh came from, stored on rvs_syncs.origin. */
    public const ORIGIN_SYNC = 'sync';
    public const ORIGIN_COMMISSION = 'commission';

    public const ORIGIN_LABELS = [
        self::ORIGIN_SYNC       => 'Sincronização RVS',
        self::ORIGIN_COMMISSION => 'Geração de comissões',
    ];

    public function __construct(
        private readonly RvsFileDetector $detector,
        private readonly RvsSnapshotImporter $importer,
        private readonly AtRiskAlertService $alerts,
    ) {
    }

    /**
     * Identify each upload by content and replace the snapshot of every report
     * recognised. All or nothing: a failure on the third file must not leave the
     * first two replaced beside three stale ones.
     *
     * @param UploadedFile[] $files
     * @return array{
     *   imported: array<int,array{label: string, receipts: int, policies: int}>,
     *   unknown: string[], superseded: string[], unmatched: string[],
     *   receipts: int, policies: int, sync: RvsSync|null, risk_alerts: array|null
     * }
     */
    public function fromUploadedFiles(array $files, string $origin, ?int $userId): array
    {
        $now = now();
        $tempPaths = [];
        $detected = [];
        $unknown = [];
        $superseded = [];

        try {
            foreach ($files as $file) {
                // Kept with its extension: the raw upload path has none, and
                // PhpSpreadsheet cannot pick a reader without one ("No ReaderType
                // or WriterType could be detected").
                $ext = $file->getClientOriginalExtension() ?: ($file->guessExtension() ?: 'xls');
                $stored = $file->storeAs('rvs-sync-tmp', uniqid('rvs_', true) . '.' . $ext);
                $tempPaths[] = $stored;

                // RVS exports every report as "ListaDeRecibos.xls", so the file
                // name carries no information — the columns and Situacao do.
                $match = $this->detector->detect(Storage::path($stored));

                if ($match === null) {
                    $unknown[] = $file->getClientOriginalName();
                    continue;
                }

                // Two files of the same report: keep the last, but say so.
                if (isset($detected[$match['key']])) {
                    $superseded[] = $match['label'];
                }

                $detected[$match['key']] = ['path' => Storage::path($stored), 'label' => $match['label']];
            }

            if (! $detected) {
                return [
                    'imported' => [], 'unknown' => $unknown, 'superseded' => $superseded,
                    'unmatched' => [], 'receipts' => 0, 'policies' => 0, 'sync' => null,
                    'risk_alerts' => null,
                ];
            }

            $imported = [];
            $unmatched = [];
            $receipts = 0;
            $allPolicies = [];

            $sync = DB::transaction(function () use ($detected, $origin, $userId, $now, &$imported, &$unmatched, &$receipts, &$allPolicies) {
                $sync = RvsSync::create([
                    'user_id' => $userId,
                    'origin'  => $origin,
                    'month'   => $now->month,
                    'year'    => $now->year,
                    'files'   => array_values(array_map(fn ($d) => $d['label'], $detected)),
                ]);

                foreach ($detected as $key => $info) {
                    $result = $this->importer->import($info['path'], $key, $sync->id);
                    $imported[] = [
                        'label'    => $info['label'],
                        'receipts' => $result['receipts'],
                        'policies' => $result['policies'],
                    ];
                    // Distinct across reports: a policy present in several reports
                    // was counted once per report, inflating the totals.
                    $unmatched = array_unique(array_merge($unmatched, $result['unmatched']));
                    $allPolicies = array_unique(array_merge($allPolicies, $result['policy_numbers']));
                    $receipts += $result['receipts'];
                }

                $sync->update([
                    'policies_matched' => count($allPolicies),
                    'payments_written' => $receipts,
                    'unmatched_count'  => count($unmatched),
                    'stats'            => $imported,
                ]);

                return $sync;
            });

            // LF-100307: depois do commit, nunca dentro da transação — um aviso
            // não pode desfazer uma sincronização, e uma sincronização desfeita
            // não pode ter avisado ninguém. Melhor esforço: uma falha aqui
            // deixa o snapshot novo e fica no log.
            try {
                $riskAlerts = $this->alerts->notifyNewlyAtRisk($sync->id);
            } catch (\Throwable $e) {
                $riskAlerts = null;
                \Illuminate\Support\Facades\Log::error('LF-100307: avisos de apólices em risco falharam: ' . $e->getMessage());
            }
        } finally {
            foreach ($tempPaths as $stored) {
                Storage::delete($stored);
            }
        }

        return [
            'imported'   => $imported,
            'unknown'    => $unknown,
            'superseded' => $superseded,
            'unmatched'  => array_values($unmatched),
            'receipts'   => $receipts,
            'policies'   => count($allPolicies),
            'sync'       => $sync,
            'risk_alerts' => $riskAlerts,
        ];
    }

    /** "3 relatórios sincronizados: 3000 recibos em 1265 apólices." */
    public function summarise(array $result): string
    {
        $n = count($result['imported']);
        $receipts = $result['receipts'];
        $policies = $result['policies'];

        return ($n === 1 ? '1 relatório sincronizado' : "{$n} relatórios sincronizados")
            . ": {$receipts} " . ($receipts === 1 ? 'recibo' : 'recibos')
            . " em {$policies} " . ($policies === 1 ? 'apólice' : 'apólices') . '.';
    }
}

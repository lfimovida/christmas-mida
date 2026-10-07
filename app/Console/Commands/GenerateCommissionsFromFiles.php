<?php

namespace App\Console\Commands;

use App\Exceptions\CommissionMonthPaidException;
use App\Imports\PaidReceiptsImport;
use App\Imports\OverduePaymentsImport;
use App\Imports\InCollectionPaymentsImport;
use App\Imports\CancellationProcessImport;
use App\Imports\CancelledReceiptsImport;
use App\Imports\RealVidaPdfImport;
use App\Models\GeneralSetting;
use App\Models\ImportConflict;
use App\Models\User;
use App\Services\Commissions\CommissionGenerator;
use App\Support\CommissionMonthLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

class GenerateCommissionsFromFiles extends Command
{
    protected $signature = 'commission:generate-from-files {month} {year}
        {--paid-receipts= : Path to Recibos cobrados file}
        {--overdue= : Path to Apólices com atraso file}
        {--in-collection= : Path to Apólices em cobrança file}
        {--cancellation-process= : Path to Apólices em anulação file}
        {--cancelled-receipts= : Path to Recibos anulados file}
        {--extract-pdf= : Path to RVS Extrato Conta Efectiva PDF (used when commission_source is pdf|hybrid)}
        {--dry-run : Import files but skip commission generation}';

    protected $description = 'Generate commissions from RVS Excel files (CLI equivalent of the web form)';

    public function handle(CommissionGenerator $commissionGenerator): int
    {
        set_time_limit(600);

        $month = (int) $this->argument('month');
        $year  = (int) $this->argument('year');
        $dryRun = $this->option('dry-run');

        $this->info("Commission generation for {$month}/{$year}" . ($dryRun ? ' [DRY RUN]' : ''));

        // LF-100421 — um mês pago nunca é regenerado. Antes das importações
        // (também escrevem no mês), e sem --force: não há saída.
        try {
            CommissionMonthLock::assertUnlocked($year, $month, ['entry' => 'artisan:commission:generate-from-files', 'dry_run' => (bool) $dryRun]);
        } catch (CommissionMonthPaidException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        // LF-100434 — a mesma recusa de «publicado» que a página e a API
        // (CommissionController::generateCommissionsPost): regenerar um mês
        // publicado mudava valores que a equipa já está a ver. A saída é
        // despublicar primeiro. Antes das importações, também em --dry-run.
        if (GeneralSetting::isCommissionMonthPublished($year, $month)) {
            Log::warning('Refused to regenerate published commissions', ['year' => $year, 'month' => $month, 'entry' => 'artisan:commission:generate-from-files', 'dry_run' => (bool) $dryRun]);
            $this->error('Não é possível regenerar comissões já publicadas. Despublique o mês primeiro em "Comissões geradas".');

            return 1;
        }

        $importers = [];
        $allUnmatched = [];
        $hasConflicts = false;

        // PDF dispatch — mirrors CommissionController::generateCommissionsPost.
        // commission_source gates whether the Extrato PDF drives generation:
        //   xls    -> ignore PDF, run all 5 xls importers (legacy)
        //   pdf    -> PDF (if provided) replaces Recibos cobrados; anulados xls still runs
        //   hybrid -> PDF if provided, else fall back to xls
        $commissionSource = GeneralSetting::getCommissionSource();
        $pdfPath = $this->option('extract-pdf');
        $usePdf = $pdfPath && in_array($commissionSource, ['pdf', 'hybrid'], true);

        if ($pdfPath && ! $usePdf) {
            $this->warn("Extrato PDF fornecido mas commission_source='{$commissionSource}' — PDF ignorado.");
        }

        if ($usePdf) {
            if (! file_exists($pdfPath)) {
                $this->error("PDF não encontrado: {$pdfPath}");

                return 1;
            }
            $this->info("Importing: Extrato RVS (PDF) ({$pdfPath})");
            $pdfImporter = new RealVidaPdfImport();
            $pdfImporter->setTargetMonth($month, $year);
            $pdfImporter->import($pdfPath);
            $importers[] = $pdfImporter;
            $allUnmatched = array_merge($allUnmatched, $pdfImporter->getUnmatched());
            if ($pdfImporter->hasConflicts()) {
                $hasConflicts = true;
            }
            $stats = $pdfImporter->getStats();
            $this->info("  Matched: " . ($stats['policies_matched'] ?? 0) . " | Payments created: " . ($stats['payments_created'] ?? 0) . " | Updated: " . ($stats['payments_updated'] ?? 0) . " | Unmatched: " . ($stats['unmatched'] ?? 0));
        }

        // Map options to importer instances. When the PDF is used it covers the
        // Recibos cobrados section, so the paid-receipts xls is dropped.
        $fileMap = [
            'paid-receipts'       => ['class' => PaidReceiptsImport::class,       'label' => 'Recibos cobrados'],
            'overdue'             => ['class' => OverduePaymentsImport::class,    'label' => 'Apólices com atraso'],
            'in-collection'       => ['class' => InCollectionPaymentsImport::class,'label' => 'Apólices em cobrança'],
            'cancellation-process'=> ['class' => CancellationProcessImport::class, 'label' => 'Apólices em anulação'],
            'cancelled-receipts'  => ['class' => CancelledReceiptsImport::class,   'label' => 'Recibos anulados'],
        ];
        if ($usePdf) {
            unset($fileMap['paid-receipts']);
        }

        foreach ($fileMap as $optionKey => $config) {
            $path = $this->option($optionKey);
            if (!$path) continue;

            if (!file_exists($path)) {
                $this->error("File not found: {$path}");
                return 1;
            }

            $this->info("Importing: {$config['label']} ({$path})");

            $importer = new $config['class']();
            $importer->setTargetMonth($month, $year);

            // Suppress PhpSpreadsheet warnings (binary XLS format quirks)
            set_error_handler(function ($errno, $errstr) {
                if ($errno === E_WARNING || $errno === E_NOTICE || $errno === E_DEPRECATED) return true;
                return false;
            });
            try {
                Excel::import($importer, $path);
            } finally {
                restore_error_handler();
            }

            $stats = $importer->getStats();
            $importers[] = $importer;
            $allUnmatched = array_merge($allUnmatched, $importer->getUnmatched());

            if ($importer->hasConflicts()) {
                $hasConflicts = true;
            }

            $this->info("  Matched: " . ($stats['policies_matched'] ?? 0) . " | Payments created: " . ($stats['payments_created'] ?? 0) . " | Updated: " . ($stats['payments_updated'] ?? 0) . " | Unmatched: " . ($stats['unmatched'] ?? 0) . " | Skipped: " . ($stats['skipped'] ?? 0));
        }

        if (empty($importers)) {
            $this->warn("No RVS files provided. Will generate for all eligible users.");
        }

        // Report unmatched policies
        if (!empty($allUnmatched)) {
            $this->warn(count($allUnmatched) . " unmatched policies:");
            foreach (array_slice($allUnmatched, 0, 20) as $u) {
                $this->line("  {$u['number']} - {$u['tomador']} ({$u['source']})");
            }
            if (count($allUnmatched) > 20) {
                $this->line("  ... and " . (count($allUnmatched) - 20) . " more");
            }
        }

        if ($hasConflicts) {
            $conflictCount = ImportConflict::where('resolved', false)->count();
            $this->error("{$conflictCount} unresolved import conflicts detected. Review before continuing.");
            return 1;
        }

        if ($dryRun) {
            $this->info("Dry run complete. No commissions generated.");
            return 0;
        }

        // Collect matched user IDs
        $matchedPolicyUserIds = [];
        foreach ($importers as $importer) {
            $matchedPolicyUserIds = array_merge($matchedPolicyUserIds, $importer->getMatchedUserIds());
        }
        $matchedPolicyUserIds = array_unique($matchedPolicyUserIds);

        $commissionRoles = [
            'Consultant',
            'TeamDirector',
            'JuniorDistrictDirector',
            'Coordinator',
            'NationalCoordinator',
            'OperationsDirector',
        ];

        if (!empty($matchedPolicyUserIds)) {
            // Also include owners of wallet policies cancelled in this cycle — they may
            // not be in the RVS files if the cancellation came from a different source
            // (e.g. a manual fix like 07/121344 in March 2026).
            $walletCancelUserIds = \App\Models\Policy::where('cancellation_cycle_year', $year)
                ->where('cancellation_cycle_month', $month)
                ->whereNotNull('user_id')
                ->pluck('user_id')
                ->unique()
                ->toArray();
            $matchedPolicyUserIds = array_unique(array_merge($matchedPolicyUserIds, $walletCancelUserIds));

            // Expand to supervisors (up to 5 levels)
            $affectedUserIds = $matchedPolicyUserIds;
            $currentIds = $matchedPolicyUserIds;
            for ($depth = 0; $depth < 5; $depth++) {
                $supervisorIds = User::whereIn('id', $currentIds)
                    ->whereNotNull('supervisor_id')
                    ->pluck('supervisor_id')
                    ->toArray();
                $newIds = array_values(array_diff($supervisorIds, $affectedUserIds));
                if (empty($newIds)) break;
                $affectedUserIds = array_merge($affectedUserIds, $newIds);
                $currentIds = $newIds;
            }

            // LF-1470: a base do Coordenador Nacional é a produção da empresa
            // inteira — qualquer apólice mexida no ficheiro muda o seu extrato.
            $affectedUserIds = array_values(array_unique(array_merge(
                $affectedUserIds,
                User::whereHas('roles', fn ($q) => $q->where('name', 'NationalCoordinator'))->pluck('id')->all()
            )));

            $users = User::whereIn('id', $affectedUserIds)
                ->whereHas('roles', function ($query) use ($commissionRoles) {
                    $query->whereIn('name', $commissionRoles);
                })->get();

            $this->info("RVS matched " . count($matchedPolicyUserIds) . " policy owners (incl. wallet cancels) → generating for {$users->count()} users (incl. supervisors)");
        } else {
            $users = User::whereHas('roles', function ($query) use ($commissionRoles) {
                $query->whereIn('name', $commissionRoles);
            })->get();

            $this->info("No RVS files → generating for all {$users->count()} eligible users");
        }

        $generatedCount = 0;
        $errors = [];
        $bar = $this->output->createProgressBar($users->count());

        foreach ($users as $user) {
            try {
                $commissionGenerator->generateCommission($user, $month, $year);
                $generatedCount++;
            } catch (CommissionMonthPaidException $e) {
                // Um recibo chegou a meio da geração: o mês fechou, pára aqui.
                $this->newLine();
                $this->error("Geração interrompida depois de {$generatedCount} utilizador(es): " . $e->getMessage());

                return 1;
            } catch (\Exception $e) {
                $errors[] = "{$user->name} (ID:{$user->id}): {$e->getMessage()}";
                Log::error("Commission generation error for user {$user->id}: " . $e->getMessage(), [
                    'trace' => $e->getTraceAsString()
                ]);
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->info("Commissions generated: {$generatedCount}/{$users->count()}");

        if (!empty($errors)) {
            $this->error(count($errors) . " errors:");
            foreach ($errors as $err) {
                $this->line("  ✗ {$err}");
            }
        }

        return empty($errors) ? 0 : 1;
    }
}

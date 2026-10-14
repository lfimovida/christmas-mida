<?php

namespace App\Console\Commands;

use App\Models\MidaMeeting;
use App\Services\MidaMeet\Finance\FinancialReconciliation;
use App\Services\MidaMeet\Finance\FinancialSummary;
use App\Services\MidaMeet\Finance\SyntheticBillingImport;
use App\Services\MidaMeet\Finance\RecallBillingImportSource;
use App\Services\MidaMeet\Finance\FinancialAlertDelivery;
use App\Services\MidaMeet\Finance\Tariff;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ReconcileMidaFinance extends Command
{
    protected $signature = 'mida-finance:offline {--file= : Synthetic JSON document} {--from= : Inclusive UTC bound} {--until= : Exclusive UTC bound}';

    protected $description = 'Importar e reconciliar dados financeiros sintéticos e avaliar limites sem enviar notificações';

    public function handle(SyntheticBillingImport $importer, FinancialSummary $summary, FinancialReconciliation $reconciliation): int
    {
        try {
            // Validate bounds before persisting any import.
            $from = Tariff::date((string) $this->option('from'));
            $until = Tariff::date((string) $this->option('until'));
            if ($until <= $from) {
                throw new \InvalidArgumentException('Invalid period');
            }
            if ($file = $this->option('file')) {
                if (! is_file($file) || ! is_readable($file) || filesize($file) > 10 * 1024 * 1024) {
                    throw new \InvalidArgumentException('Expected a readable local synthetic JSON file under 10 MB');
                }
                $raw = file_get_contents($file);
                $document = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
                $importer->import(isset($document['contract_version']) ? new RecallBillingImportSource($document) : $raw);
            }
            $local = $summary->aggregate($summary->range(MidaMeeting::query(), $from->format('Y-m-d\TH:i:s\Z'), $until->format('Y-m-d\TH:i:s\Z')));
            $result = $reconciliation->reconcile($local);
            foreach (DB::table('mida_finance_alerts')->where('from', $local['from'])->where('until', $local['until'])->orderBy('id')->cursor() as $alert) {
                app(FinancialAlertDelivery::class)->deliver(['event_hash' => $alert->event_hash, 'request_id' => $alert->event_hash]);
            }
            $this->info('Reconciliação sintética: '.$result['status'].'; alertas offline: '.$result['alerts']['count'].'; envio desativado.');

            return self::SUCCESS;
        } catch (\Throwable) {
            // Do not expose imported payloads, paths or credentials in command output.
            $this->error('Reconciliação não concluída. Verifique o documento sintético, as versões e o período.');

            return self::FAILURE;
        }
    }
}

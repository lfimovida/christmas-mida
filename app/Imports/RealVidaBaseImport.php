<?php

namespace App\Imports;

use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyPriceHistory;
use Maatwebsite\Excel\Concerns\ToCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Carbon\Carbon;

abstract class RealVidaBaseImport implements ToCollection
{
    protected $headers = [];
    protected int $targetMonth;
    protected int $targetYear;

    protected $stats = [
        'policies_matched' => 0,
        'payments_created' => 0,
        'payments_updated' => 0,
        'unmatched'        => 0,
        'skipped'          => 0,
    ];

    // Unmatched rows: [['number' => ..., 'tomador' => ..., 'produto' => ..., 'premio' => ..., 'source' => ...], ...]
    protected array $unmatched = [];

    // User IDs whose policies were matched during this import
    protected array $matchedUserIds = [];

    abstract protected function getPaymentStatus(): string;
    abstract protected function getSourceFileName(): string;

    public function setTargetMonth(int $month, int $year): void
    {
        $this->targetMonth = $month;
        $this->targetYear  = $year;
    }

    public function collection(Collection $rows)
    {
        if ($rows->isEmpty()) {
            Log::warning("Excel file is empty or unreadable.");
            return;
        }

        Log::info("Processing Real Vida file: " . $this->getSourceFileName() . " for {$this->targetMonth}/{$this->targetYear}");

        $this->mapHeaders($rows->first());

        foreach ($rows->skip(1) as $index => $row) {
            try {
                $situacao = $this->getValue($row, 'Situacao');
                if (empty($situacao)) {
                    continue;
                }
                $this->processRow($row, $index);
            } catch (\Exception $e) {
                Log::error("Error processing row {$index}: " . $e->getMessage());
                $this->stats['skipped']++;
            }
        }

        $this->logStats();
    }

    protected function processRow($row, $index): void
    {
        $modalidade = $this->getValue($row, 'Modalidade');
        $apolice    = $this->getValue($row, 'Apolice');

        // Build policy number, avoid double-prefix
        if (str_starts_with((string) $apolice, "{$modalidade}/")) {
            $policyNumber = $apolice;
        } else {
            $policyNumber = "{$modalidade}/{$apolice}";
        }

        // Only process payments that fall within the target commission month
        $periodFrom = $this->getFormattedDate($row, 'Data Periodo De');
        $periodTo   = $this->getFormattedDate($row, 'Data Periodo Ate');
        if (!$this->isInTargetMonth($periodFrom, $periodTo)) {
            $this->stats['skipped']++;
            return;
        }

        $policy = $this->findPolicy($policyNumber);

        if (!$policy) {
            $this->recordUnmatched($row, $policyNumber);
            return;
        }

        $this->stats['policies_matched']++;
        $this->matchedUserIds[] = $policy->user_id;
        $this->updatePolicyData($policy, $row);
        $this->processPayment($policy, $row);
    }

    /**
     * Find an existing system policy by number, trying zero-padded variants.
     * Never creates new policies — only matches what already exists.
     */
    protected function findPolicy(string $policyNumber): ?Policy
    {
        // Fix double-prefix pattern (e.g. "91/91/078039" -> "91/078039")
        if (preg_match('/^(\d+)\/\1\/(\d+)$/', $policyNumber, $dupMatch)) {
            $policyNumber = $dupMatch[1] . '/' . $dupMatch[2];
        }

        $policy = Policy::where('number', $policyNumber)->first();
        if ($policy) return $policy;

        if (preg_match('/^(\d+)\/(.+)$/', $policyNumber, $m)) {
            $prefix = $m[1];
            $apolice = $m[2];
            $paddedPrefix = str_pad($prefix, 2, '0', STR_PAD_LEFT);

            // Try zero-padding the modalidade prefix (e.g. "7/xxx" -> "07/xxx")
            $padded = $paddedPrefix . '/' . $apolice;
            if ($padded !== $policyNumber) {
                $policy = Policy::where('number', $padded)->first();
                if ($policy) return $policy;
            }

            // Try zero-padding the apolice number (e.g. "07/93996" -> "07/093996")
            $paddedApolice = str_pad($apolice, 6, '0', STR_PAD_LEFT);
            $fullPadded = $paddedPrefix . '/' . $paddedApolice;
            if ($fullPadded !== $policyNumber && $fullPadded !== $padded) {
                $policy = Policy::where('number', $fullPadded)->first();
                if ($policy) return $policy;
            }

            // Try stripping leading zeros from apolice (e.g. "07/093996" -> "07/93996")
            $strippedApolice = ltrim($apolice, '0');
            $stripped = $paddedPrefix . '/' . $strippedApolice;
            if ($stripped !== $policyNumber && $stripped !== $padded) {
                $policy = Policy::where('number', $stripped)->first();
                if ($policy) return $policy;
            }
        }

        return null;
    }

    protected function updatePolicyData(Policy $policy, $row): void
    {
        $premioComercial = $this->parseDecimal($this->getValue($row, 'Premio Comercial'));
        if ($premioComercial === null || $premioComercial <= 0) return;

        // Annualize the per-receipt premium based on the real billing periodicity.
        // The RVS files carry no "Fraccionamento" column — only the receipt period
        // (Data Periodo De/Ate) — so we derive the periodicity from the period span
        // and realign the policy's payment_splitting. This self-corrects policies
        // whose stored splitting is stale/wrong (e.g. a quarterly policy marked
        // "Mensal" was being annualized x12 instead of x4).
        $multiplier = $this->resolveAnnualizationMultiplier($policy, $row);

        $annualizedApi = round($premioComercial * $multiplier, 2);

        // RVS Premio Comercial includes base + complementary combined.
        // Split proportionally using the existing base/comp ratio from carteira import.
        $currentTotal = (float) $policy->base_api + (float) $policy->complementary_api;
        if ($currentTotal > 0 && (float) $policy->complementary_api > 0) {
            $baseRatio = (float) $policy->base_api / $currentTotal;
            $newBase = round($annualizedApi * $baseRatio, 2);
            $newComp = round($annualizedApi - $newBase, 2);
        } else {
            $newBase = $annualizedApi;
            $newComp = 0;
        }

        if ((float) $policy->base_api !== $newBase || (float) $policy->complementary_api !== $newComp) {
            $emissionDate = $this->getFormattedDate($row, 'Data Emissao');
            PolicyPriceHistory::recordIfChanged(
                $policy, $newBase, $newComp, 'rvs_import',
                $emissionDate ? Carbon::parse($emissionDate) : now()
            );
            $policy->base_api = $newBase;
            $policy->complementary_api = $newComp;
            $policy->save();
        }
    }

    /**
     * Annualization multiplier (periods per year) derived from the receipt's billing
     * period span. The RVS files carry no fraccionamento column, so the period
     * (Data Periodo De/Ate) is the only reliable signal. This corrects policies whose
     * stored payment_splitting is wrong (e.g. a quarterly receipt was being x12'd to a
     * 3x-inflated annualized API). Falls back to the stored splitting when the span is
     * missing or irregular (e.g. a one-off catch-up receipt), preserving old behaviour.
     *
     * NOTE: we intentionally do NOT mutate the policy's payment_splitting here — the
     * renewal-month filter in the commission engine is date-based and changing the
     * splitting could wrongly drop a policy from a month it was actually charged in.
     * Only the annualized API value is corrected.
     */
    protected function resolveAnnualizationMultiplier(Policy $policy, $row): int
    {
        $from = $this->getFormattedDate($row, 'Data Periodo De');
        $to   = $this->getFormattedDate($row, 'Data Periodo Ate');

        if ($from && $to) {
            $days = Carbon::parse($from)->diffInDays(Carbon::parse($to));
            $byPeriod = match (true) {
                $days >= 25  && $days <= 45  => 12, // Mensal
                $days >= 75  && $days <= 105 => 4,  // Trimestral
                $days >= 160 && $days <= 200 => 2,  // Semestral
                $days >= 330 && $days <= 400 => 1,  // Anual
                default => null,
            };
            if ($byPeriod !== null) {
                return $byPeriod;
            }
        }

        // Irregular / unknown span: keep the historical behaviour (trust stored splitting).
        return match ($policy->paymentSplitting?->name) {
            'Trimestral' => 4,
            'Semestral'  => 2,
            'Anual'      => 1,
            default      => 12,
        };
    }

    protected function recordUnmatched($row, string $policyNumber): void
    {
        $this->stats['unmatched']++;
        $this->unmatched[] = [
            'number'  => $policyNumber,
            'tomador' => $this->getValue($row, 'Tomador'),
            'produto' => $this->getValue($row, 'Produto'),
            'premio'  => $this->getValue($row, 'Premio Comercial'),
            'source'  => $this->getSourceFileName(),
        ];
    }

    /**
     * Check whether the payment period overlaps with the target commission month.
     */
    protected function isInTargetMonth(?string $periodFrom, ?string $periodTo): bool
    {
        $monthStart = Carbon::create($this->targetYear, $this->targetMonth, 1)->startOfMonth();
        $monthEnd   = $monthStart->copy()->endOfMonth();

        $from = $periodFrom ? Carbon::parse($periodFrom) : null;
        $to   = $periodTo   ? Carbon::parse($periodTo)   : null;

        if ($from && $from->between($monthStart, $monthEnd)) return true;
        if ($to   && $to->between($monthStart, $monthEnd))   return true;

        // period spans the entire month
        if ($from && $to && $from->lte($monthStart) && $to->gte($monthEnd)) return true;

        return false;
    }

    protected function processPayment(Policy $policy, $row): void
    {
        $receiptNumber   = $this->getValue($row, 'Recibo');
        $existingPayment = PolicyPayment::where('receipt_number', $receiptNumber)->first();
        $paymentData     = $this->extractPaymentData($row, $policy);

        if ($existingPayment) {
            if ($this->detectConflicts($existingPayment, $paymentData)) {
                $this->stats['conflicts'] = ($this->stats['conflicts'] ?? 0) + 1;
                return;
            }
            $existingPayment->update($paymentData);
            $this->stats['payments_updated']++;
        } else {
            PolicyPayment::create($paymentData);
            $this->stats['payments_created']++;
        }

        $policy->updatePaymentStatus();
    }

    protected function extractPaymentData($row, Policy $policy): array
    {
        return [
            'policy_id'          => $policy->id,
            'receipt_number'     => $this->getValue($row, 'Recibo'),
            'premium_total'      => $this->parseDecimal($this->getValue($row, 'Prémio Total')),
            'premium_commercial' => $this->parseDecimal($this->getValue($row, 'Premio Comercial')),
            'commission_amount'  => $this->parseDecimal($this->getValue($row, 'Comissao')),
            'emission_date'      => $this->getFormattedDate($row, 'Data Emissao'),
            'period_from'        => $this->getFormattedDate($row, 'Data Periodo De'),
            'period_to'          => $this->getFormattedDate($row, 'Data Periodo Ate'),
            'due_date'           => $this->getFormattedDate($row, 'Data Vencimento'),
            'payment_date'       => $this->getPaymentStatus() === 'paid'
                ? ($this->getFormattedDate($row, 'Data Periodo De') ?? now())
                : null,
            'payment_status'     => $this->getPaymentStatus(),
            'collection_status'  => $this->getValue($row, 'Situacao'),
            'cobranca_type'      => $this->getValue($row, 'Cobrança'),
            'posicao_sdd'        => $this->getValue($row, 'Posicao SDD'),
            'days_overdue'       => intval($this->getValue($row, 'Dias Em Atraso') ?? 0),
            'policy_type'        => $this->getValue($row, 'Espécie'),
            'source_file'        => $this->getSourceFileName(),
            'import_date'        => now(),
        ];
    }

    /**
     * RVS is the authoritative source of truth for receipts: when a value
     * differs between what we have stored and what the RVS file now says,
     * we trust RVS and update.
     *
     * - `payment_status` legitimately moves between cycles in any direction:
     *   `in_collection` → `paid` (customer paid), `cancelled` → `paid`
     *   (policy revived), `paid` → `cancelled` (refund). All apply.
     * - `premium_commercial` / `commission_amount` can change when RVS
     *   reissues a receipt with a new price.
     *
     * So this check now never blocks. We still log an informational note
     * whenever a tracked field changes, so there's an audit trail in
     * `laravel.log` for "RVS restated this receipt".
     */
    protected function detectConflicts(PolicyPayment $existingPayment, array $newData): bool
    {
        $tracked = ['payment_status', 'premium_commercial', 'commission_amount'];
        $changes = [];
        foreach ($tracked as $field) {
            if (isset($newData[$field]) && $existingPayment->$field != $newData[$field]) {
                $changes[$field] = ['previous' => $existingPayment->$field, 'new' => $newData[$field]];
            }
        }
        if ($changes) {
            Log::info("Receipt {$existingPayment->receipt_number}: applying RVS update", [
                'policy'  => $existingPayment->policy->number,
                'changes' => $changes,
            ]);
        }
        return false;
    }

    protected function mapHeaders($headerRow): void
    {
        foreach ($headerRow as $index => $columnName) {
            $this->headers[strtolower(trim((string) $columnName))] = $index;
        }
    }

    protected function getValue($row, string $columnName)
    {
        $index = $this->headers[strtolower(trim($columnName))] ?? null;
        return $index !== null ? ($row[$index] ?? null) : null;
    }

    protected function getFormattedDate($row, string $columnName): ?string
    {
        $value = $this->getValue($row, $columnName);
        if (empty($value)) return null;

        if (is_numeric($value)) {
            try {
                return Date::excelToDateTimeObject($value)->format('Y-m-d');
            } catch (\Exception $e) {
                return null;
            }
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Exception $e) {
            return null;
        }
    }

    protected function parseDecimal($value): ?float
    {
        if (empty($value)) return null;
        return floatval(str_replace([' ', ','], ['', '.'], $value));
    }

    public function hasConflicts(): bool
    {
        return ($this->stats['conflicts'] ?? 0) > 0;
    }

    public function getStats(): array
    {
        return $this->stats;
    }

    public function getUnmatched(): array
    {
        return $this->unmatched;
    }

    public function getMatchedUserIds(): array
    {
        return array_unique($this->matchedUserIds);
    }

    protected function logStats(): void
    {
        Log::info("Import completed for {$this->getSourceFileName()}:", $this->stats);
        if (!empty($this->unmatched)) {
            Log::info("  Unmatched policies: " . count($this->unmatched));
        }
    }
}

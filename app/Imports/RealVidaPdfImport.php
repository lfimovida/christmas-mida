<?php

namespace App\Imports;

use App\Models\Policy;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

/**
 * Parser for the RVS PDF extract ("Extrato_Conta_Efectiva_Ag_XXXXX.pdf").
 *
 * This is an alternative to the 5 xls importers — it covers paid receipts
 * (lançadas no mês) and cancellations from both Ramo Vida and Ramo Não Vida
 * in a single file. Antecipações (new-policy upfront commissions) are also
 * captured and represented as synthetic receipts so they show up as paid
 * activity for the calculator.
 *
 * The parser shells out to `pdftotext -layout` (Poppler), which gives us a
 * column-aligned text dump that's straightforward to regex per section.
 * Smalot/pdfparser produced misaligned output for this exact PDF layout
 * (column data scrambled across rows), so we chose Poppler instead.
 *
 * Public interface mirrors RealVidaBaseImport so the controller can plug it
 * in alongside the xls importers.
 */
class RealVidaPdfImport
{
    private int $targetMonth;
    private int $targetYear;

    private array $stats = [
        'policies_matched' => 0,
        'payments_created' => 0,
        'payments_updated' => 0,
        'unmatched'        => 0,
        'skipped'          => 0,
        'rappel_rows'      => 0,      // informational
        'antecipated'      => 0,
        'cancelled'        => 0,
        'wallet_rows'      => 0,
        // Sections we deliberately do NOT write to policy_payments because the
        // xls path does not expose them either (the xls is the source-of-truth
        // benchmark — see PR #59 alignment plan). We still count rows here so
        // Liliana can see in the import-stats modal what was in the PDF but
        // not carried into LF's DB.
        'acertos_skipped'  => 0,      // Acertos por apuramento final de rappel (year-end RVS reconciliation)
        'ar_skipped'       => 0,      // Comissões AR (RVS internal sub-wallet)
        'bare_skipped'     => 0,      // bare "Comissões"/"Rappel" balance-card summaries (page-1 style roll-forwards)
        'unknown_skipped'  => 0,      // anything else that looked like a "Ramo X -" header but we don't know
    ];

    private array $unmatched = [];
    private array $matchedUserIds = [];

    public function setTargetMonth(int $month, int $year): void
    {
        $this->targetMonth = $month;
        $this->targetYear  = $year;
    }

    public function import(string $pdfPath): void
    {
        if (!is_file($pdfPath)) {
            throw new RuntimeException("PDF file not found: {$pdfPath}");
        }

        $text   = $this->extractText($pdfPath);
        $lines  = preg_split('/\R/', $text);
        $writer = new RealVidaPaymentWriter($this->targetMonth, $this->targetYear);

        $section = null;

        foreach ($lines as $line) {
            $newSection = $this->detectSection($line);
            if ($newSection !== null) {
                $section = $newSection;
                continue;
            }

            if ($section === null) {
                continue;
            }

            // Sections we recognise but do NOT ingest into policy_payments.
            // Count rows so reconciliation tools see what was in the PDF but
            // intentionally not carried over (xls path doesn't expose this data).
            if (str_starts_with($section, 'ignore_')) {
                if (trim($line) !== '' && $this->looksLikeDataRow($line)) {
                    $bucket = match ($section) {
                        'ignore_acertos' => 'acertos_skipped',
                        'ignore_ar'      => 'ar_skipped',
                        'ignore_bare'    => 'bare_skipped',
                        'ignore_unknown' => 'unknown_skipped',
                        default          => 'skipped',
                    };
                    $this->stats[$bucket]++;
                }
                continue;
            }

            if ($section === 'ignore') {
                continue;
            }

            try {
                match ($section) {
                    'vida_antec',
                    'nvida_antec'    => $this->handleAntecipationRow($line, $writer),
                    'vida_rappel',
                    'nvida_rappel'   => $this->handleRappelRow($line),
                    'vida_lancadas',
                    'nvida_lancadas' => $this->handleWalletRow($line, $writer),
                    default          => null,
                };
            } catch (\Throwable $e) {
                Log::warning("RealVidaPdfImport row failed: " . $e->getMessage(), ['line' => $line]);
                $this->stats['skipped']++;
            }
        }

        Log::info('RealVidaPdfImport finished', $this->stats);
    }

    /**
     * Heuristic to decide whether a line under an `ignore_*` section is a
     * data row (so we can count it) vs. a header/blank/page-marker line.
     * Data rows always begin with a policy number `NN-NNNNNN`.
     */
    private function looksLikeDataRow(string $line): bool
    {
        return (bool) preg_match('/^\s*\d{2}-\d{6}/', $line);
    }

    private function extractText(string $pdfPath): string
    {
        // Pass an explicit PATH to the subprocess. Symfony Process derives the
        // child environment from $_SERVER/$_ENV, which under `php artisan serve`
        // (and many php-fpm setups) does NOT carry PATH — so `pdftotext` fails
        // with exit 127 "command not found" even when it is installed. We seed
        // PATH from getenv() plus the usual binary locations as a fallback.
        $path = getenv('PATH') ?: '';
        $path = trim($path . ':/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin', ':');
        $process = new Process(['pdftotext', '-layout', $pdfPath, '-'], null, ['PATH' => $path]);
        $process->setTimeout(60);
        try {
            $process->mustRun();
        } catch (ProcessFailedException $e) {
            throw new RuntimeException(
                'Falha a executar `pdftotext`. Verifique que o Poppler está instalado no servidor (apt install poppler-utils).',
                0,
                $e,
            );
        }
        return $process->getOutput();
    }

    /**
     * Watch for the section-title lines. Returns one of:
     *   vida_antec   / vida_rappel   / vida_lancadas
     *   nvida_antec  / nvida_rappel  / nvida_lancadas
     *   ignore       (Pagamentos / Saldo / Conta Corrente blocks)
     * or null if the line is not a header.
     */
    private function detectSection(string $line): ?string
    {
        $trim = trim($line);

        // Sections we ingest (writes policy_payments rows).
        if ($trim === 'Ramo Vida - Comissões antecipadas/a deduzir no mês')   return 'vida_antec';
        if ($trim === 'Ramo Vida - Rappel antecipado/a deduzir no mês')       return 'vida_rappel';
        if ($trim === 'Ramo Vida - Comissões lançadas/a deduzir no mês')      return 'vida_lancadas';
        if ($trim === 'Ramo Não Vida - Comissões antecipadas/a deduzir no mês') return 'nvida_antec';
        if ($trim === 'Ramo Não Vida - Rappel antecipado/a deduzir no mês')     return 'nvida_rappel';
        if ($trim === 'Ramo Não Vida - Comissões lançadas/a deduzir no mês')    return 'nvida_lancadas';

        // Sections we never need: payments to bank, balance summaries.
        if ($trim === 'Ramo Vida - Pagamentos no mês')      return 'ignore';
        if ($trim === 'Ramo Não Vida - Pagamentos no mês')  return 'ignore';
        if (str_starts_with($trim, 'Conta Corrente'))       return 'ignore';

        // Sections RVS emits that the xls path does NOT expose. We deliberately
        // do not write these to policy_payments — the xls importers are the
        // benchmark for what LF stores per receipt. Counted in stats for
        // reconciliation visibility (see PR #59 source-of-truth alignment).
        if ($trim === 'Ramo Vida - Acertos por apuramento final de rappel')     return 'ignore_acertos';
        if ($trim === 'Ramo Não Vida - Acertos por apuramento final de rappel') return 'ignore_acertos';
        if ($trim === 'Ramo Vida - Comissões AR')                                return 'ignore_ar';
        if ($trim === 'Ramo Não Vida - Comissões AR')                            return 'ignore_ar';
        // Bare "Comissões"/"Rappel" headers introduce balance-card summaries
        // (Saldo transitado / Saldo final), not per-receipt rows.
        if ($trim === 'Ramo Vida - Comissões')                                   return 'ignore_bare';
        if ($trim === 'Ramo Não Vida - Comissões')                               return 'ignore_bare';
        if ($trim === 'Ramo Vida - Rappel')                                      return 'ignore_bare';
        if ($trim === 'Ramo Não Vida - Rappel')                                  return 'ignore_bare';

        // Anything else that looks like a "Ramo Vida -" / "Ramo Não Vida -"
        // section header is an RVS format change we have not yet vetted.
        // Log loudly so it does not silently swallow rows the parser would
        // otherwise have tried to interpret with the *previous* section's
        // regex (the legacy `return null` behaviour).
        if (preg_match('/^Ramo (Não )?Vida\s*-\s*/u', $trim)) {
            Log::warning('RealVidaPdfImport: unknown RVS section header — rows will be skipped', ['header' => $trim]);
            return 'ignore_unknown';
        }

        return null;
    }

    /**
     * "Comissões antecipadas/a deduzir no mês" rows.
     *
     * Layout examples:
     *   07-192448  Comissão                       2026/04/08      424,08 €    144,12 €
     *   07-173031  Comissão - Anulação apólice    2026/04/11      198,96 €    -38,64 €
     */
    private function handleAntecipationRow(string $line, RealVidaPaymentWriter $writer): void
    {
        if (!preg_match(
            '/^\s*(\d{2}-\d{6})\s+(Comissão(?:\s*-\s*Anulação apólice)?)\s+(\d{4}\/\d{2}\/\d{2})\s+([\d.,]+)\s*€\s+(-?[\d.,]+)\s*€\s*$/u',
            $line,
            $m,
        )) {
            return;
        }

        $policyNumber      = $this->normalisePolicyNumber($m[1]);
        $motivo            = trim($m[2]);
        $date              = $this->formatDate($m[3]);
        $premiumCommercial = $this->parseAmount($m[4]);
        $valor             = $this->parseAmount($m[5]);
        $isCancellation    = str_contains($motivo, 'Anulação');

        $policy = $this->findPolicy($policyNumber);
        if (!$policy) {
            $this->recordUnmatched($policyNumber, $motivo, $premiumCommercial, 'antecipações');
            return;
        }

        $this->stats['policies_matched']++;
        $this->matchedUserIds[] = $policy->user_id;

        $receiptNumber = $isCancellation
            ? sprintf('ANT-CANCEL-%s-%04d%02d', str_replace('/', '-', $policy->number), $this->targetYear, $this->targetMonth)
            : sprintf('ANT-%s-%04d%02d',       str_replace('/', '-', $policy->number), $this->targetYear, $this->targetMonth);

        $paymentData = [
            'policy_id'          => $policy->id,
            'receipt_number'     => $receiptNumber,
            'premium_total'      => null,
            'premium_commercial' => $premiumCommercial,
            'commission_amount'  => $valor,
            'emission_date'      => null,
            'period_from'        => $date,
            'period_to'          => $date,
            'due_date'           => $date,
            'payment_date'       => $isCancellation ? null : $date,
            'payment_status'     => $isCancellation ? 'cancelled' : 'paid',
            'collection_status'  => null,
            'cobranca_type'      => null,
            'posicao_sdd'        => null,
            'days_overdue'       => 0,
            'policy_type'        => null,
            'source_file'        => 'Extrato RVS (PDF) - antecipações',
            'import_date'        => now(),
        ];

        $writer->applyPayment($policy, $paymentData, $isCancellation, $this->stats);

        if ($isCancellation) {
            $this->stats['cancelled']++;
        } else {
            $this->stats['antecipated']++;
        }
    }

    /**
     * Rappel rows are informational only — the calculator computes rappel
     * from active production. We log the cross-check and move on.
     *
     * Two row shapes are emitted by RVS:
     *   07-189808  Rappel                       2026/03/03  152,04 €  15,20 €
     *   07-159060  Rappel - Anulação apólice    2026/03/11  717,00 €  -172,08 €
     */
    private function handleRappelRow(string $line): void
    {
        if (!preg_match(
            '/^\s*(\d{2}-\d{6})\s+Rappel(?:\s*-\s*Anulação apólice)?\s+(\d{4}\/\d{2}\/\d{2})\s+([\d.,]+)\s*€\s+(-?[\d.,]+)\s*€\s*$/u',
            $line,
            $m,
        )) {
            return;
        }
        $this->stats['rappel_rows']++;
    }

    /**
     * "Comissões lançadas/a deduzir no mês" rows (wallet receipts).
     *
     *   07-162612   29-03-05932   00   12   1   2026/04/09   30,02 €   -9,92 €   9,92 €
     */
    private function handleWalletRow(string $line, RealVidaPaymentWriter $writer): void
    {
        if (!preg_match(
            '/^\s*(\d{2}-\d{6})\s+(\S+)\s+(\d{2})\s+(\d{2})\s+(\d+)\s+(\d{4}\/\d{2}\/\d{2})\s+([\d.,]+)\s*€\s+(-?[\d.,]+)\s*€\s+(-?[\d.,]+)\s*€\s*$/u',
            $line,
            $m,
        )) {
            return;
        }

        $policyNumber      = $this->normalisePolicyNumber($m[1]);
        $receiptNumber     = $m[2];
        $dataCobr          = $this->formatDate($m[6]);
        $premiumCommercial = $this->parseAmount($m[7]);
        $deducao           = $this->parseAmount($m[8]);
        $comissao          = $this->parseAmount($m[9]);

        $policy = $this->findPolicy($policyNumber);
        if (!$policy) {
            $this->recordUnmatched($policyNumber, 'Comissão lançada', $premiumCommercial, 'lançadas');
            return;
        }

        $this->stats['policies_matched']++;
        $this->matchedUserIds[] = $policy->user_id;

        $paymentData = [
            'policy_id'          => $policy->id,
            'receipt_number'     => $receiptNumber,
            'premium_total'      => null,
            'premium_commercial' => $premiumCommercial,
            'commission_amount'  => $comissao,
            'emission_date'      => null,
            'period_from'        => $dataCobr,
            'period_to'          => $dataCobr,
            'due_date'           => $dataCobr,
            'payment_date'       => $dataCobr,
            'payment_status'     => 'paid',
            'collection_status'  => null,
            'cobranca_type'      => null,
            'posicao_sdd'        => null,
            'days_overdue'       => 0,
            'policy_type'        => null,
            'source_file'        => 'Extrato RVS (PDF) - lançadas',
            'import_date'        => now(),
        ];

        $writer->applyPayment($policy, $paymentData, false, $this->stats);
        $this->stats['wallet_rows']++;

        // Note: the "Dedução" column on this row is the IS/IRS tax breakdown,
        // not a commission clawback. It nets out inside the Comissão column.
        // Earlier parity tests against the xls path confirmed treating it as
        // a refund produced ~2k€ of spurious clawbacks. Leave the value
        // informational (kept on the parent payment row as ledger context).
        unset($deducao);
    }

    private function findPolicy(string $policyNumber): ?Policy
    {
        return Policy::where('number', $policyNumber)->first();
    }

    private function normalisePolicyNumber(string $pdfNumber): string
    {
        // PDF uses 07-162612, DB stores 07/162612.
        return str_replace('-', '/', $pdfNumber);
    }

    private function recordUnmatched(string $policyNumber, string $motivo, ?float $premium, string $section): void
    {
        $this->stats['unmatched']++;
        $this->unmatched[] = [
            'number'  => $policyNumber,
            'tomador' => null,
            'produto' => $motivo,
            'premio'  => $premium,
            'source'  => "Extrato RVS (PDF) - {$section}",
        ];
    }

    private function formatDate(string $pdfDate): string
    {
        // PDF dates are 2026/04/09 → ISO 2026-04-09.
        return Carbon::createFromFormat('Y/m/d', $pdfDate)->format('Y-m-d');
    }

    private function parseAmount(string $value): float
    {
        // PT format: 1.274,16 → 1274.16. Strip thousands `.`, swap `,` for `.`.
        $clean = str_replace([' ', '€'], '', $value);
        $clean = str_replace('.', '', $clean);
        $clean = str_replace(',', '.', $clean);
        return (float) $clean;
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
        return array_values(array_unique($this->matchedUserIds));
    }

    public function hasConflicts(): bool
    {
        // RealVidaPaymentWriter logs RVS updates but never blocks. Mirrors
        // the xls importers' "never blocks" behaviour.
        return false;
    }
}

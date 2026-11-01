<?php

namespace App\Services\Rvs;

use App\Models\Policy;
use App\Models\RvsSnapshotReceipt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as XlsDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Parses a Real Vida receipts export into the dashboard snapshot table.
 *
 * Deliberately shares NO code with App\Imports\* : those importers write the
 * accounting ledger (policy_payments, cancel_date, cancellation cycles) and
 * feed the commission close. This one only ever touches
 * rvs_snapshot_receipts, so no change here can move money.
 */
class RvsSnapshotImporter
{
    /** Detector key => the report value stored on each row. */
    public const REPORTS = [
        'in-collection'        => 'in_collection',
        'overdue'              => 'overdue',
        'cancellation-process' => 'pending_cancellation',
        'paid-receipts'        => 'paid',
        'cancelled-receipts'   => 'cancelled',
    ];

    /** Rows per INSERT — the "em cobrança" export alone is ~1900 rows. */
    private const CHUNK = 500;

    /** Receipts whose Multibanco columns were filled but malformed (LF-1140). */
    private array $mbInvalid = [];

    /**
     * Replace the stored snapshot of one report with the contents of $path.
     *
     * @return array{report: string, receipts: int, policies: int, unmatched: string[], policy_numbers: string[], mb_invalid: string[]}
     */
    public function import(string $path, string $detectorKey, ?int $syncId = null): array
    {
        $this->mbInvalid = [];

        $report = self::REPORTS[$detectorKey] ?? throw new \InvalidArgumentException("Unknown report: {$detectorKey}");

        $rows = $this->parse($path);

        // Never let an empty parse wipe a card. A header-only export, a renamed
        // "Recibo" column, or a banner row above the header all produce zero
        // rows — and since importing replaces the report, committing that would
        // silently drop the card to zero while reporting a successful sync.
        if (! $rows) {
            throw new \RuntimeException(
                'O ficheiro não tem linhas de recibos legíveis. Os dados anteriores deste relatório foram mantidos.'
            );
        }

        $policyMap = $this->matchPolicies($rows);

        $records = [];
        $unmatched = [];
        $now = now();

        foreach ($rows as $row) {
            $policy = $policyMap[$row['policy_number']] ?? null;
            if (! $policy) {
                $unmatched[$row['policy_number']] = true;
            }

            $records[] = $row + [
                'rvs_sync_id'   => $syncId,
                'report'        => $report,
                'policy_id'     => $policy?->id,
                'owner_user_id' => $policy?->user_id,
                'created_at'    => $now,
                'updated_at'    => $now,
            ];
        }

        // A snapshot replaces its predecessor — that is the whole point. Wrapped
        // so a failure mid-insert cannot leave the dashboard with an empty card.
        DB::transaction(function () use ($report, $records) {
            RvsSnapshotReceipt::where('report', $report)->delete();
            foreach (array_chunk($records, self::CHUNK) as $chunk) {
                RvsSnapshotReceipt::insert($chunk);
            }
        });

        $policyNumbers = array_values(array_unique(array_column($records, 'policy_number')));

        return [
            'report'         => $report,
            'receipts'       => count($records),
            'policies'       => count($policyNumbers),
            'unmatched'      => array_keys($unmatched),
            // Returned so the caller can count policies distinctly across reports,
            // instead of summing each report's own count.
            'policy_numbers' => $policyNumbers,
            // LF-1140 — receipts whose Multibanco columns came in a shape that
            // is not a reference: nothing was stored for them (the screens say
            // «sem referência MB»), and the sync names them so they can be checked.
            'mb_invalid'     => array_values(array_unique($this->mbInvalid)),
        ];
    }

    /**
     * Read every row of the export into the snapshot column shape.
     *
     * @return array<int,array<string,mixed>>
     */
    private function parse(string $path): array
    {
        // PhpSpreadsheet's binary XLS reader emits E_WARNING on RVS quirks.
        set_error_handler(fn ($errno) => in_array($errno, [E_WARNING, E_NOTICE, E_DEPRECATED], true));

        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($path);
            $raw = $this->cellValues($spreadsheet->getActiveSheet());
            // The Spreadsheet holds one object per cell (~38k for the biggest
            // export). Release it before building the row array, so the two
            // full copies never coexist.
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        } finally {
            restore_error_handler();
        }

        $header = array_map(fn ($c) => trim(Str::lower(Str::ascii((string) $c))), $raw[0] ?? []);
        $index = array_flip($header);

        $get = function (array $row, string $column) use ($index) {
            $key = trim(Str::lower(Str::ascii($column)));
            return isset($index[$key]) ? ($row[$index[$key]] ?? null) : null;
        };

        $rows = [];
        foreach (array_slice($raw, 1) as $row) {
            $receipt = trim((string) $get($row, 'Recibo'));
            $policyNumber = $this->policyNumber($get($row, 'Modalidade'), $get($row, 'Apolice'));

            // A row without a receipt or without a policy number is a total,
            // a blank, or a banner — never a receipt. Keeping them would put a
            // bogus "/" policy in the table, grouped as if it were one client.
            if ($receipt === '' || trim($policyNumber, '/') === '') {
                continue;
            }

            $rows[] = [
                'receipt_number'     => $receipt,
                'policy_number'      => $policyNumber,
                'holder_name'        => $this->text($get($row, 'Tomador')),
                'taxpayer_number'    => $this->text($get($row, 'NIF')),
                'product'            => $this->text($get($row, 'Produto')),
                'policy_type'        => $this->text($get($row, 'Especie')),
                'premium_total'      => $this->decimal($get($row, 'Premio Total')),
                'premium_commercial' => $this->decimal($get($row, 'Premio Comercial')),
                'commission_amount'  => $this->decimal($get($row, 'Comissao')),
                'emission_date'      => $this->date($get($row, 'Data Emissao')),
                'period_from'        => $this->date($get($row, 'Data Periodo De')),
                'period_to'          => $this->date($get($row, 'Data Periodo Ate')),
                'due_date'           => $this->date($get($row, 'Data Vencimento')),
                'collection_date'    => $this->date($get($row, 'Data Cobranca')),
                'cancellation_date'  => $this->date($get($row, 'Data Anulacao')),
                'days_overdue'       => (int) ($get($row, 'Dias Em Atraso') ?? 0),
                'situacao'           => $this->text($get($row, 'Situacao')),
                'cobranca_type'      => $this->text($get($row, 'Cobranca')),
                'posicao_sdd'        => $this->text($get($row, 'Posicao SDD')),
            ]
                // A referência Multibanco que o cliente usa para regularizar.
                // Vem em todos os cinco relatórios; era descartada (LF-100229).
                + $this->mbPair($receipt, $get($row, 'Entidade MB'), $get($row, 'Referencia MB'));
        }

        return $rows;
    }

    /**
     * Resolve every policy number in one pass, trying the same zero-padding
     * variants the ledger importers use (RVS is inconsistent about padding both
     * the modalidade prefix and the policy number).
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<string,Policy>  keyed by the number as it appears in the file
     */
    private function matchPolicies(array $rows): array
    {
        $numbers = array_values(array_unique(array_filter(array_column($rows, 'policy_number'))));
        if (! $numbers) {
            return [];
        }

        // Build every spelling we are willing to accept, then fetch in batches.
        $variants = [];
        foreach ($numbers as $number) {
            foreach ($this->variants($number) as $variant) {
                $variants[$variant][] = $number;
            }
        }

        // Chunked because each number yields up to 4 spellings: a single
        // whereIn would pass MySQL's 65535-placeholder ceiling once the book
        // reaches ~16k policies, and fail the whole sync outright.
        $found = collect(array_chunk(array_keys($variants), 1000))
            ->flatMap(fn (array $chunk) => Policy::whereIn('number', $chunk)->get(['id', 'number', 'user_id']))
            ->keyBy('number');

        $map = [];
        foreach ($variants as $variant => $originals) {
            $policy = $found->get($variant);
            if (! $policy) {
                continue;
            }
            foreach ($originals as $original) {
                $map[$original] ??= $policy;
            }
        }

        return $map;
    }

    /** @return string[] */
    private function variants(string $number): array
    {
        $out = [$number];

        if (preg_match('/^(\d+)\/(.+)$/', $number, $m)) {
            $prefix = str_pad($m[1], 2, '0', STR_PAD_LEFT);
            $policy = $m[2];

            $out[] = "{$prefix}/{$policy}";
            $out[] = $prefix . '/' . str_pad($policy, 6, '0', STR_PAD_LEFT);
            $out[] = $prefix . '/' . ltrim($policy, '0');
        }

        return array_values(array_unique($out));
    }

    private function policyNumber($modalidade, $apolice): string
    {
        $modalidade = trim((string) $modalidade);
        $apolice = trim((string) $apolice);

        // Avoid the "8/8/67112" double prefix RVS sometimes produces.
        return str_starts_with($apolice, "{$modalidade}/") ? $apolice : "{$modalidade}/{$apolice}";
    }

    /**
     * Every cell of the sheet as the file stored it — formulas NEVER evaluated.
     *
     * LF-1140 — toArray(calculateFormulas: true) ran PhpSpreadsheet's
     * calculation engine on every formula cell, and the CSV reader turns any
     * text cell that starts with "=" into a formula. That engine implements
     * WEBSERVICE(), so an uploaded file could make the server fetch a URL. A
     * formula cell is read here as the value Excel saved with it (its cached
     * result); a formula with no saved result — every CSV one — reads as null.
     *
     * @return array<int,array<int,mixed>>
     */
    private function cellValues(Worksheet $sheet): array
    {
        $raw = $sheet->toArray(null, false, false, false);

        foreach ($sheet->getCoordinates(false) as $coordinate) {
            $cell = $sheet->getCell($coordinate);
            if (! $cell->isFormula()) {
                continue;
            }
            [$column, $row] = Coordinate::coordinateFromString($coordinate);
            $cached = $cell->getOldCalculatedValue();
            $raw[(int) $row - 1][Coordinate::columnIndexFromString($column) - 1] =
                (is_string($cached) && str_starts_with($cached, '=')) ? null : $cached;
        }

        return $raw;
    }

    /**
     * Entidade + referência Multibanco: both, or neither.
     *
     * A Real Vida escreve "0" / "000000000" nos recibos de débito direto (2046
     * dos 2048 recibos em cobrança da semana 39) e deixa as duas vazias noutros
     * relatórios: nada disso se marca num multibanco (LF-100229, LF-1140). Um
     * pagamento precisa dos DOIS números — entidade de 5 dígitos, referência de
     * 9 — por isso metade de um par, ou um valor fora do formato, guarda-se
     * como nada e o ecrã diz «sem referência MB» em vez de mostrar dígitos que
     * não pagam. Os mal formados (não os vazios nem os zeros) ficam registados
     * para a sincronização dizer quais foram.
     *
     * @return array{entity_mb: ?string, reference_mb: ?string}
     */
    private function mbPair(string $receipt, $entity, $reference): array
    {
        $none = ['entity_mb' => null, 'reference_mb' => null];

        $entity = $this->mbDigits($entity);
        $reference = $this->mbDigits($reference);

        // Empty, or all zeros, on either side: no Multibanco reference issued.
        if ($entity === null || $reference === null || trim($entity, '0') === '' || trim($reference, '0') === '') {
            return $none;
        }

        // A numeric cell drops leading zeros: pad back to the fixed width, but
        // only when shorter — a longer value is not a reference at all.
        if (ctype_digit($entity) && strlen($entity) < 5) {
            $entity = str_pad($entity, 5, '0', STR_PAD_LEFT);
        }
        if (ctype_digit($reference) && strlen($reference) < 9) {
            $reference = str_pad($reference, 9, '0', STR_PAD_LEFT);
        }

        if (! preg_match('/^\d{5}$/', $entity) || ! preg_match('/^\d{9}$/', $reference)) {
            $this->mbInvalid[] = $receipt;

            return $none;
        }

        return ['entity_mb' => $entity, 'reference_mb' => $reference];
    }

    /**
     * The cell as a run of digits when it can be one: spaces dropped
     * ("739 990 779"), a whole number stored as a float read as its integer.
     * Anything else comes back as text for mbPair() to reject.
     */
    private function mbDigits($value): ?string
    {
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            $value = sprintf('%.0f', $value);
        }

        $text = $this->text($value);

        return $text === null ? null : preg_replace('/\s+/u', '', $text);
    }

    private function text($value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    private function decimal($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        // Portuguese formatting fallback: "1.234,56".
        $clean = str_replace([' ', '.', ','], ['', '', '.'], (string) $value);
        return is_numeric($clean) ? (float) $clean : null;
    }

    /**
     * RVS writes dates as Excel serials, and uses a sentinel (a large negative
     * serial) for "not collected yet" — those must land as null, not 1900.
     */
    private function date($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $serial = (float) $value;
            if ($serial <= 0) {
                return null;
            }
            return XlsDate::excelToDateTimeObject($serial)->format('Y-m-d');
        }

        // CSV exports carry text dates, and RVS writes them dd/mm/yyyy. Plain
        // Carbon::parse reads "05/07/2026" as 5 May (US order), so the day/month
        // formats are tried explicitly before falling back.
        $text = trim((string) $value);
        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d'] as $format) {
            $parsed = \DateTime::createFromFormat('!' . $format, $text);
            if ($parsed && $parsed->format($format) === $text) {
                return $parsed->format('Y-m-d');
            }
        }

        try {
            return \Carbon\Carbon::parse($text)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}

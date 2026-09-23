<?php

namespace App\Services;

use App\Models\RealEstateOffer;
use App\Models\RealEstateOfferChoiceRequest;
use App\Models\RealEstateProcess;
use App\Support\CsvValue;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * O «registo de propostas» descarregável — LF-100244.
 *
 * A Margarida pediu-o na página do proprietário (09/09, Q5). O mesmo gerador
 * serve os dois lados, de propósito: **o que o proprietário descarrega tem de
 * ser o que o consultor vê**, e duas implementações acabariam por divergir.
 *
 * CSV e não PDF porque não há gerador de PDF do lado do servidor nesta casa, e
 * fingir que há seria pior do que dizer o que é. Abre no Excel com acentos
 * (BOM UTF-8) e passa por [[CsvValue]] — o nome do comprador entra por um
 * formulário público e anónimo, que é exactamente o par de pontas da injeção
 * de fórmulas em CSV.
 *
 * ## O que entra, e o que não entra
 *
 * Só propostas **registadas** (ou já fechadas: aceites, recusadas, retiradas).
 * Uma proposta que chegou pelo link e ainda ninguém confirmou não é uma
 * proposta do processo, e um registo que a incluísse estaria a dar-lhe um
 * estatuto que ela não tem.
 *
 * A versão do proprietário não leva NIF, email, telefone, notas internas nem
 * endereços: ele escolhe entre valores e condições, não precisa dos dados
 * pessoais de quem não ganhou.
 */
class RealEstateOfferRegister
{
    public const AUDIENCE_STAFF = 'staff';

    public const AUDIENCE_OWNER = 'owner';

    /**
     * As propostas que entram no registo, pela ordem em que chegaram.
     *
     * @return Collection<int, RealEstateOffer>
     */
    public static function offersFor(RealEstateProcess $process): Collection
    {
        return $process->offers()
            ->whereNotNull('registered_at')
            ->reorder('received_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * O ficheiro. `$audience` decide as colunas.
     */
    public static function download(RealEstateProcess $process, string $audience): StreamedResponse
    {
        $offers = self::offersFor($process);
        $house = $process->resolvedHouse();
        $asking = $house?->askingPrice();
        $chosenId = $process->activeOfferChoiceRequest()?->chosen_offer_id;

        $isStaff = $audience === self::AUDIENCE_STAFF;

        $columns = $isStaff
            ? ['#', 'Data e hora', 'Comprador', 'Email', 'Telefone', 'NIF', 'Origem', 'Valor (EUR)', 'Preço pedido (EUR)', 'Diferença (EUR)', 'Diferença (%)', 'Crédito connosco', 'Estado', 'Escolhida pelo proprietário', 'Mensagem do comprador', 'Notas internas']
            : ['#', 'Data e hora', 'Comprador', 'Valor (EUR)', 'Preço pedido (EUR)', 'Diferença (EUR)', 'Diferença (%)', 'Crédito connosco', 'Estado', 'Escolhida por ti'];

        $filename = 'registo-propostas-' . str_replace('.', '-', (string) $process->number) . '-' . now()->format('Ymd-Hi') . '.csv';

        return response()->streamDownload(function () use ($offers, $columns, $isStaff, $asking, $chosenId) {
            $handle = fopen('php://output', 'w');
            // BOM: o Excel em PT abre o ficheiro em UTF-8 e não parte os acentos.
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, CsvValue::row($columns), ';');

            $index = 0;
            foreach ($offers as $offer) {
                $index++;
                $diff = $offer->differenceAgainst($asking);

                $row = [
                    $index,
                    $offer->received_at?->format('d-m-Y H:i'),
                    $offer->buyer_name,
                ];

                if ($isStaff) {
                    $row[] = $offer->buyer_email;
                    $row[] = $offer->buyer_phone;
                    $row[] = $offer->buyer_nif;
                    $row[] = RealEstateOffer::SOURCE_LABELS[$offer->source] ?? $offer->source;
                }

                $row[] = self::number((float) $offer->amount);
                $row[] = $asking !== null ? self::number($asking) : null;
                $row[] = $diff ? self::number($diff['amount']) : null;
                $row[] = $diff && $diff['pct'] !== null ? self::number($diff['pct']) : null;
                $row[] = $offer->wants_our_credit === null ? 'Não indicado' : ($offer->wants_our_credit ? 'Sim' : 'Não');
                $row[] = $offer->statusLabel();
                $row[] = ((int) $chosenId === (int) $offer->id) ? 'Sim' : 'Não';

                if ($isStaff) {
                    $row[] = $offer->message;
                    $row[] = $offer->consultant_notes;
                }

                fputcsv($handle, CsvValue::row($row), ';');
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * O registo que o PROPRIETÁRIO descarrega da página pública.
     *
     * Parte do snapshot do pedido — o que lhe foi enviado — e não da lista
     * viva, pela mesma razão que a página parte: ele escolhe entre aquilo que
     * viu. O estado actual de cada linha vem da tabela, para o registo não
     * afirmar que continua disponível uma proposta que foi retirada.
     */
    public static function downloadForChoiceRequest(RealEstateOfferChoiceRequest $request): StreamedResponse
    {
        $process = $request->process;
        $snapshot = (array) ($request->offers_snapshot ?: []);
        // 0 = sem preço (regra da F4): célula vazia, não «0,00».
        $asking = (float) $request->asking_price_snapshot > 0 ? (float) $request->asking_price_snapshot : null;

        $live = RealEstateOffer::whereIn('id', array_column($snapshot, 'id'))->get()->keyBy('id');

        $filename = 'registo-propostas-' . str_replace('.', '-', (string) $process?->number) . '-' . now()->format('Ymd-Hi') . '.csv';

        return response()->streamDownload(function () use ($snapshot, $live, $asking, $request) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, CsvValue::row([
                '#', 'Data e hora', 'Comprador', 'Valor (EUR)', 'Preço pedido (EUR)',
                'Diferença (EUR)', 'Diferença (%)', 'Crédito connosco', 'Estado', 'Escolhida por ti',
            ]), ';');

            $index = 0;
            foreach ($snapshot as $row) {
                $index++;
                $offer = $live->get($row['id'] ?? null);
                $amount = (float) ($row['amount'] ?? 0);
                $diffAmount = $asking !== null && $asking > 0 ? round($amount - $asking, 2) : null;
                $diffPct = $asking !== null && $asking > 0 ? round((($amount - $asking) / $asking) * 100, 2) : null;
                $wants = $row['wants_our_credit'] ?? null;

                fputcsv($handle, CsvValue::row([
                    $index,
                    isset($row['received_at']) ? \Illuminate\Support\Carbon::parse($row['received_at'])->format('d-m-Y H:i') : null,
                    $row['buyer_name'] ?? null,
                    self::number($amount),
                    $asking !== null ? self::number($asking) : null,
                    $diffAmount !== null ? self::number($diffAmount) : null,
                    $diffPct !== null ? self::number($diffPct) : null,
                    $wants === null ? 'Não indicado' : ($wants ? 'Sim' : 'Não'),
                    // O estado de AGORA, não o do envio: se foi retirada, o
                    // registo tem de o dizer.
                    $offer ? $offer->statusLabel() : 'Já não disponível',
                    ((int) $request->chosen_offer_id === (int) ($row['id'] ?? 0)) ? 'Sim' : 'Não',
                ]), ';');
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Números com vírgula decimal (convenção PT do Excel), como no Centro de Leads. */
    private static function number(?float $value): ?string
    {
        return $value === null ? null : number_format($value, 2, ',', '');
    }
}

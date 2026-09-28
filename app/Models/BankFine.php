<?php

namespace App\Models;

use App\Support\BankNameMatcher;
use Illuminate\Database\Eloquent\Model;

/**
 * A FINE PDF submitted to a specific bank for a given credit process (proposal).
 * Part of Gestão dos Bancos Mutuantes — Fase 3.
 *
 * A FINE also belongs to ONE rate scenario (LF-100181): a bank offering three
 * scenarios sends three FINEs. `scenario_type` is one of
 * SimulationScenarioType::keys(), or NULL when the scenario was never
 * identified (every row predating LF-100181, and extractions that found none).
 *
 * LF-100380 — o mesmo banco pode apresentar mais do que uma OFERTA no mesmo
 * cenário (CGD «aquisição» e CGD «aquisição + obras», ambas em taxa mista).
 * `offer_label` distingue-as: NULL é a oferta principal do banco nesse cenário
 * (todas as linhas anteriores), um texto é uma oferta a mais, com a sua própria
 * coluna no Mapa de Simulações cujo cabeçalho é esse mesmo texto.
 */
class BankFine extends Model
{
    protected $guarded = [];

    public function bank()
    {
        return $this->belongsTo(BankContact::class, 'bank_contact_id');
    }

    /**
     * Narrow a query to one FINE identity: the bank (by contact when there is
     * one, else by the free-text column name) plus the scenario. This is the
     * de-duplication key — `submitAnalysedFine` replaces exactly this set, and
     * nothing else.
     */
    public function scopeForBankAndScenario($query, ?BankContact $bank, ?string $bankName, ?string $scenarioType)
    {
        return $query
            ->when(
                $bank,
                fn ($q) => $q->where('bank_contact_id', $bank->id),
                fn ($q) => $q->whereNull('bank_contact_id')->where('bank_name', $bankName)
            )
            ->when(
                $scenarioType !== null,
                fn ($q) => $q->where('scenario_type', $scenarioType),
                fn ($q) => $q->whereNull('scenario_type')
            );
    }

    /**
     * Tamanho máximo do nome de uma oferta (a coluna tem 120). 60 porque o
     * rascunho da Mida corta os nomes dos bancos a 60 (FineReportWriter::
     * sanitize) e o nome tem de chegar inteiro para as verificações do texto.
     */
    public const OFFER_LABEL_MAX = 60;

    /**
     * LF-100380 — o cabeçalho da coluna de uma oferta a mais do banco, a partir
     * do nome que a GC escreveu no diálogo. NULL quando o nome não serve.
     *
     * A coluna tem de continuar a ser do banco: o DPA, a elegibilidade do
     * produto, o seguro e a página do cliente reconhecem o banco pelo nome da
     * coluna. Um nome que não o designa («Aquisição + obras») ganha o banco à
     * frente («CGD – Aquisição + obras»). Um nome que é SÓ o banco («CGD»,
     * «Caixa Geral») não distingue nada da coluna principal, e o do empréstimo
     * atual («… ATUAL») é a situação do cliente, não uma oferta — os dois são
     * recusados.
     *
     * Espelho JS: fineOfferColumnName() em resources/js/lib/fineReview.js.
     */
    public static function offerColumnName(?string $bankName, ?string $label): ?string
    {
        $bankName = trim(preg_replace('/\s+/u', ' ', (string) $bankName));
        $label = trim(preg_replace('/\s+/u', ' ', (string) $label));
        if ($label === '' || $bankName === '') {
            return null;
        }

        $bankNorm = BankNameMatcher::normalize($bankName);
        $norm = BankNameMatcher::normalize($label);
        $labelCode = BankNameMatcher::canonical($label);
        $bankCode = BankNameMatcher::canonical($bankName);
        // O prefixo só vale se o nome não designar OUTRO banco conhecido
        // («Caixa Geral obras» numa coluna «Caixa» é a CGD) — revisão r12.
        $namesOther = $labelCode !== $bankCode && array_key_exists($labelCode, BankNameMatcher::ALIASES);
        $namesBank = $labelCode === $bankCode
            || ($bankNorm !== '' && str_starts_with($norm, $bankNorm . ' ') && ! $namesOther);
        if (! $namesBank) {
            $label = $bankName . ' – ' . $label;
            $norm = BankNameMatcher::normalize($label);
        }

        if ($norm === '' || $norm === $bankNorm || isset(BankNameMatcher::lookup()[$norm])) {
            return null;
        }
        if (BankNameMatcher::isCurrentLoan($label)) {
            return null;
        }

        return mb_substr($label, 0, self::OFFER_LABEL_MAX);
    }
}

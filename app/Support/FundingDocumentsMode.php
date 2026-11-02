<?php

namespace App\Support;

use App\Models\FundingRequiredDocument;
use App\Models\GeneralSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Which documents a credit process asks the client for, per financing type —
 * chosen on Administração → Documentos Exigidos (Ricardo, 15/10/2026).
 *
 *  - OWN:      the type's own list is requested (needs at least one row);
 *  - FALLBACK: the «Crédito Pessoal» list is requested instead;
 *  - PAUSED:   nothing is requested; the list can be prepared meanwhile, the
 *              process stays in «RGPD enviado» once every holder has signed and
 *              the credit team moves it straight to «Simulação banco».
 *
 * Before this the rule lived in code: a type with no rows silently borrowed the
 * «Crédito Pessoal» list, and «Crédito Empresarial» was paused by a constant.
 * The defaults below reproduce exactly that, so nothing changes until someone
 * picks another mode on the page. Types outside FinancingType::LABELS (legacy
 * free-text values) have no switch: their own rows when they have any,
 * otherwise «Crédito Pessoal», as before; an empty type always borrows.
 */
class FundingDocumentsMode
{
    public const OWN = 'own';
    public const FALLBACK = 'fallback';
    public const PAUSED = 'paused';

    public const MODES = [self::OWN, self::FALLBACK, self::PAUSED];

    /** The list every other type borrows. */
    public const FALLBACK_TYPE = 'Crédito Pessoal';

    public const SETTING_PREFIX = 'funding_docs_mode:';

    /** Types that start paused until published on the page. */
    private const DEFAULT_PAUSED = ['Crédito Empresarial'];

    /** Types that start on the «Crédito Pessoal» list (what they got before). */
    private const DEFAULT_FALLBACK = ['Crédito ao Consumo'];

    public static function mode(?string $type): string
    {
        $type = trim((string) $type);
        if ($type === '') {
            return self::FALLBACK;
        }
        // Legacy free-text types have no switch on the page: their own rows,
        // when they have any, otherwise «Crédito Pessoal» — as before.
        if (! array_key_exists($type, FinancingType::LABELS)) {
            return FundingRequiredDocument::forType($type)->exists() ? self::OWN : self::FALLBACK;
        }

        $stored = GeneralSetting::getValue(self::SETTING_PREFIX . $type);
        if (is_string($stored) && in_array($stored, self::MODES, true)) {
            return $stored;
        }

        return self::defaultMode($type);
    }

    public static function defaultMode(string $type): string
    {
        if (in_array($type, self::DEFAULT_PAUSED, true)) {
            return self::PAUSED;
        }
        if (in_array($type, self::DEFAULT_FALLBACK, true)) {
            return self::FALLBACK;
        }

        return self::OWN;
    }

    public static function setMode(string $type, string $mode): void
    {
        GeneralSetting::updateOrCreate(
            ['key' => self::SETTING_PREFIX . $type],
            [
                'value' => $mode,
                'type' => 'string',
                'description' => 'Documentos Exigidos: pedido de documentos do tipo «' . FinancingType::label($type) . '» (own | fallback | paused).',
            ]
        );
    }

    /**
     * Nothing is asked of the client: the mode says so, or the type's own list
     * is published but empty (every row was removed after publishing).
     */
    public static function paused(?string $type): bool
    {
        $mode = self::mode($type);
        if ($mode === self::PAUSED) {
            return true;
        }

        return $mode === self::OWN && ! FundingRequiredDocument::forType(trim((string) $type))->exists();
    }

    /** The analysis rows the type is served, as a query (empty when paused). */
    public static function rowsQuery(?string $type): Builder
    {
        $type = trim((string) $type);

        return match (self::mode($type)) {
            self::OWN => FundingRequiredDocument::forType($type),
            self::FALLBACK => FundingRequiredDocument::forType(self::FALLBACK_TYPE),
            default => FundingRequiredDocument::forType($type)->whereRaw('1 = 0'),
        };
    }

    /** @return Collection<int, FundingRequiredDocument> */
    public static function rows(?string $type): Collection
    {
        return self::rowsQuery($type)->get();
    }

    /**
     * LF-1101 — a lista do tipo e, a seguir, os pedidos «Outros documentos»
     * deste processo (opcionais, partilhados). Só para as leituras que mostram
     * ou recebem ficheiros: a página do cliente, o upload, o painel da gestora
     * e o ciclo de validação. Os lembretes e a submissão contam só as linhas
     * obrigatórias.
     *
     * @return Collection<int, FundingRequiredDocument>
     */
    public static function rowsForProposal(?string $type, ?int $proposalId): Collection
    {
        $rows = self::rows($type);
        if (! $proposalId) {
            return $rows;
        }

        return $rows->concat(FundingRequiredDocument::query()->extrasFor($proposalId)->get())->values();
    }
}

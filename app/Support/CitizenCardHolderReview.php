<?php

namespace App\Support;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use Carbon\Carbon;

/**
 * LF-1556 — no detalhe do processo de crédito, o botão «Extrair dados do CC»
 * só aparece quando ainda serve para alguma coisa: um campo do titular que o
 * CC preenche (nome, data de nascimento) está vazio, ou os dados do titular
 * não foram revistos contra o CC que chegou (o CC é mais recente do que a
 * última alteração do titular — no crédito o CC costuma chegar depois, pelo
 * link de pedido de documentos).
 *
 * Nada do que foi lido fica guardado para comparar mais tarde (#691: sem
 * cache). Por isso «revisto» é o titular ter sido alterado depois do CC: uma
 * confirmação dos campos grava-o, e uma extração em que tudo coincide marca-o
 * (touch) — o botão desaparece até chegar outro CC.
 */
final class CitizenCardHolderReview
{
    public const FIELDS = ['name', 'birth_date'];

    /**
     * Esta regra faz parte do LF-1556 e só vale com o interruptor da emissão
     * (CC_EXTRACTION_EMISSION_ENABLED). Desligado, o detalhe do processo
     * comporta-se como antes: o botão aparece sempre e nada toca no titular.
     * As três flags da #691 já estão ligadas em produção, por isso não chegam.
     */
    public static function enabled(): bool
    {
        return \App\Services\CitizenCard\CitizenCardExtractionService::enabled()
            && filter_var(config('services.citizen_card.emission_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    public static function needed(Proposal $proposal, AccountHolder $holder): bool
    {
        foreach (self::FIELDS as $field) {
            if (trim((string) $holder->getRawOriginal($field)) === '') {
                return true;
            }
        }

        $latest = self::latestCitizenCardAt($proposal, $holder);

        return $latest !== null && ($holder->updated_at === null || $latest->greaterThanOrEqualTo($holder->updated_at));
    }

    /**
     * Marca o titular como revisto contra o CC atual: só o updated_at muda
     * (nada lido é guardado). Os timestamps têm resolução de segundos, e um
     * CC carregado no mesmo segundo contaria como «ainda por rever»: o
     * titular fica pelo menos um segundo depois do CC mais recente.
     */
    public static function markChecked(Proposal $proposal, AccountHolder $holder): void
    {
        $latest = self::latestCitizenCardAt($proposal, $holder);
        $at = now()->startOfSecond();
        if ($latest !== null && $latest->greaterThanOrEqualTo($at)) {
            $at = $latest->copy()->startOfSecond()->addSecond();
        }
        $holder->forceFill(['updated_at' => $at])->save();
    }

    /** Quando chegou o CC mais recente deste titular neste processo (null: nenhum). */
    private static function latestCitizenCardAt(Proposal $proposal, AccountHolder $holder): ?Carbon
    {
        $ccSlots = FundingRequiredDocument::query()->ccSlot()->pluck('id');
        $value = Document::where('proposal_id', $proposal->id)
            ->where('account_holder_id', $holder->id)
            ->whereNull('purged_at')
            ->where(function ($q) use ($ccSlots) {
                $q->where('identity_document_type', 'cc')
                    ->orWhere(fn ($q) => $q->whereNull('identity_document_type')->where(function ($q) use ($ccSlots) {
                        $q->where('document_type', 'cc')->orWhereIn('funding_required_document_id', $ccSlots);
                    }));
            })
            ->max('created_at');

        return $value ? Carbon::parse($value) : null;
    }

    /** O valor lido coincide com o do titular (maiúsculas, espaços e acentos combinados à parte). */
    public static function sameValue(string $field, mixed $current, mixed $read): bool
    {
        if ($field === 'birth_date') {
            return $current !== null && $read !== null
                && substr((string) ($current instanceof \DateTimeInterface ? $current->format('Y-m-d') : $current), 0, 10) === substr((string) $read, 0, 10);
        }
        $norm = fn ($v) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', \Normalizer::normalize((string) $v, \Normalizer::FORM_C) ?: (string) $v)));

        return $norm($current) !== '' && $norm($current) === $norm($read);
    }
}

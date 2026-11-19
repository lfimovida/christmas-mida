<?php

namespace App\Services\Mida\Phone;

use App\Models\AccountHolder;
use App\Models\MidaPhoneCall;
use App\Models\Proposal;
use App\Support\PhoneNumber;

/**
 * LF-101089 — quem é o titular por trás de um número que liga.
 *
 * As mesmas regras do WhatsApp recebido (WhatsAppWebhookController::matchHolderByPhone):
 * um processo fechado nunca ganha a um vivo; o número em 2+ processos ABERTOS é
 * ambíguo (o telefone é declarado, não verificado). Diferente do WhatsApp: dois
 * titulares do MESMO processo no mesmo número não escolhem «o mais recente»; vão
 * os dois como candidatos e a verificação (últimos 4 do NIF) diz qual é.
 *
 * O resultado nunca sai para quem liga: o worker só recebe none|ambiguous|one.
 */
class MidaPhoneHolderMatcher
{
    /**
     * @return array{match: string, proposal: ?Proposal, holders: list<AccountHolder>}
     */
    public static function match(string $e164): array
    {
        $none = ['match' => MidaPhoneCall::MATCH_NONE, 'proposal' => null, 'holders' => []];
        if (PhoneNumber::toE164($e164) !== $e164) {
            return $none;
        }

        $only = self::allowedProcessIds();
        if ($only === []) {
            return $none;
        }
        $matches = [];
        AccountHolder::with('fundingProposal.proposal')
            ->whereNotNull('phone_number')
            ->where('phone_number', '!=', '')
            ->orderByDesc('id')
            ->chunk(500, function ($holders) use (&$matches, $e164, $only) {
                foreach ($holders as $holder) {
                    $proposal = $holder->fundingProposal?->proposal;
                    if ($proposal === null || PhoneNumber::toE164($holder->phone_number) !== $e164) {
                        continue;
                    }
                    if ($only !== null && ! in_array((int) $proposal->id, $only, true)) {
                        continue;
                    }
                    $matches[] = $holder;
                }
            });

        // Closed processes never answer for the caller: Mida talks only about a live one.
        $live = array_values(array_filter($matches, fn (AccountHolder $h) => self::isLive($h->fundingProposal->proposal)));
        if ($live === []) {
            return $none;
        }

        $processes = array_unique(array_map(fn (AccountHolder $h) => (int) $h->fundingProposal->proposal->id, $live));
        if (count($processes) > 1) {
            return ['match' => MidaPhoneCall::MATCH_AMBIGUOUS, 'proposal' => null, 'holders' => []];
        }

        return ['match' => MidaPhoneCall::MATCH_ONE, 'proposal' => $live[0]->fundingProposal->proposal, 'holders' => $live];
    }

    /** Same rule as WhatsAppWebhookController::isLiveProcess: a terminal stage maps to null. */
    public static function isLive(?Proposal $proposal): bool
    {
        $stage = $proposal?->stage;

        return $stage !== null
            && (! array_key_exists($stage, Proposal::STAGE_TO_PENDING_SIDE)
                || Proposal::STAGE_TO_PENDING_SIDE[$stage] !== null);
    }

    /**
     * MIDA_PHONE_CLIENT_PROCESS_IDS: which processes are recognised on the phone.
     * Empty (the default) = none; a list of ids = only those (LF-101089 decision 2:
     * synthetic DEV processes first); «*» = every process, set by a person once
     * real clients are signed off.
     *
     * @return list<int>|null null = every process
     */
    public static function allowedProcessIds(): ?array
    {
        $raw = trim((string) config('services.mida.phone_clients.process_ids', ''));
        if ($raw === '*') {
            return null;
        }

        return array_values(array_filter(array_map('intval', preg_split('/[\s,;]+/', $raw) ?: []), fn (int $id) => $id > 0));
    }

    /** The last 4 digits of a NIF (digits only), or null when it has fewer than 4. */
    public static function nifLast4(?string $nif): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $nif) ?? '';

        return strlen($digits) >= 4 ? substr($digits, -4) : null;
    }
}

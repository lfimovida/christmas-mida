<?php

namespace App\Support;

use App\Models\BankContact;
use App\Models\ProposalBankResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100133 — que banco é este, num processo, quando o nome mudou.
 *
 * O histórico de envios aos bancos (proposal_email_logs) guardava só o NOME do
 * banco tal como estava no cadastro (bank_contacts) no dia do envio, e tudo o
 * que pergunta «este banco já foi contactado?» comparava esse texto com o nome
 * ATUAL do cadastro: a grelha (pré-seleção e contador «X de Y»), o pedido de
 * simulações do primeiro envio (LF-354) e a cadência de lembretes. Renomear um
 * banco em Bancos Mutuantes partia as quatro coisas em silêncio.
 *
 * Desde o LF-100133 cada linha guarda também o bank_contact_id. Esta classe
 * resolve qualquer nome — de uma linha de histórico, de uma resposta
 * (proposal_bank_responses) ou do que a grelha envia — para o nome ATUAL do
 * banco no cadastro:
 *
 *   1. o nome é o de um banco do cadastro (sem distinguir maiúsculas nem
 *      espaços nas pontas) → esse banco;
 *   2. senão, uma linha de histórico DESTE processo com esse nome tem o id →
 *      o banco desse id (é o caso do nome antigo de um banco renomeado);
 *   3. senão, o próprio nome (um banco que já não está no cadastro continua a
 *      ser ele próprio, como antes).
 *
 * Uma instância por processo: lê o cadastro e o histórico uma vez.
 */
class BankIdentity
{
    /** @var array<int, string> id → nome atual */
    private array $registry = [];

    /** @var array<string, int> nome normalizado (atual) → id */
    private array $byName = [];

    /** @var array<string, int> nome normalizado (do histórico deste processo) → id */
    private array $byHistoricalName = [];

    public function __construct(?int $proposalId = null)
    {
        foreach (BankContact::query()->get(['id', 'bank_name']) as $bc) {
            $this->registry[(int) $bc->id] = (string) $bc->bank_name;
            $this->byName[self::normalise($bc->bank_name)] ??= (int) $bc->id;
        }

        if ($proposalId !== null && self::hasIdColumn()) {
            DB::table('proposal_email_logs')
                ->where('proposal_id', $proposalId)
                ->whereNotNull('bank_contact_id')
                ->orderBy('id')
                ->get(['recipient_name', 'bank_contact_id'])
                ->each(function ($row) {
                    $this->byHistoricalName[self::normalise($row->recipient_name)] ??= (int) $row->bank_contact_id;
                });
        }
    }

    public static function forProposal(int $proposalId): self
    {
        return new self($proposalId);
    }

    /** O id do banco no cadastro para um nome, ou null. */
    public function idFor(?string $name): ?int
    {
        $key = self::normalise($name);
        if ($key === '') {
            return null;
        }

        $id = $this->byName[$key] ?? $this->byHistoricalName[$key] ?? null;

        return $id !== null && isset($this->registry[$id]) ? $id : null;
    }

    /**
     * O nome atual do banco. Com $bankContactId (o que a linha guardou) manda
     * o id; sem ele, o nome passa pelas regras acima.
     */
    public function currentName(?string $name, ?int $bankContactId = null): ?string
    {
        if ($bankContactId !== null && isset($this->registry[$bankContactId])) {
            return $this->registry[$bankContactId];
        }

        $id = $this->idFor($name);

        return $id !== null ? $this->registry[$id] : $name;
    }

    /** Os dois nomes são o mesmo banco? */
    public function same(?string $a, ?string $b): bool
    {
        return self::normalise($this->currentName($a)) === self::normalise($this->currentName($b));
    }

    /**
     * A linha de proposal_bank_responses deste banco, mesmo que tenha sido
     * gravada com o nome antigo; null se não houver.
     */
    public function responseRow(int $proposalId, string $bankName): ?ProposalBankResponse
    {
        return ProposalBankResponse::where('proposal_id', $proposalId)
            ->orderBy('id')
            ->get()
            ->first(fn ($row) => $this->same($row->bank_name, $bankName));
    }

    /**
     * Grava (ou atualiza) a resposta de um banco. Se a linha existente ainda
     * tem o nome antigo, passa a ter o nome com que a grelha a marcou agora —
     * a mesma linha, não uma segunda.
     */
    public function saveResponse(int $proposalId, string $bankName, array $values): ProposalBankResponse
    {
        $row = $this->responseRow($proposalId, $bankName)
            ?? new ProposalBankResponse(['proposal_id' => $proposalId]);
        $row->bank_name = $bankName;
        $row->fill($values);
        $row->save();

        return $row;
    }

    /** O id de cadastro de um nome exatamente como o envio o leu do cadastro. */
    public static function registryIdFor(?string $name): ?int
    {
        if ($name === null || trim($name) === '') {
            return null;
        }

        $id = BankContact::where('bank_name', $name)->value('id');

        return $id !== null ? (int) $id : null;
    }

    public static function hasIdColumn(): bool
    {
        return Schema::hasColumn('proposal_email_logs', 'bank_contact_id');
    }

    public static function normalise(?string $name): string
    {
        return mb_strtolower(trim((string) $name));
    }
}

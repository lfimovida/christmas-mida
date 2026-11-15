<?php

namespace App\Support;

use App\Models\BankContact;
use App\Models\Proposal;
use App\Models\ProposalBankManager;
use App\Models\UserBankContact;

/**
 * LF-1102 — as três camadas de contacto dos bancos para UM processo, lidas de
 * uma vez. A regra de precedência vive em BankManagerPrecedence; isto só vai
 * buscar as linhas certas.
 *
 * O padrão da gestora é o da gestora ATRIBUÍDA ao processo (credit_manager_id),
 * não o de quem o está a ver: uma Super Gestora ou o CEO a atuar no processo de
 * outra usam os contactos dessa gestora, e o lembrete diário (cron, sem
 * utilizador) resolve igual. Sem gestora atribuída, cai na empresa.
 *
 * Todos os leitores do contacto de um banco num processo passam por aqui: a
 * matriz e a grelha de envio do detalhe, o envio imediato e agendado, o
 * «Enviar email» aos bancos, os lembretes diários e o emparelhamento dos emails
 * recebidos.
 */
final class BankContactLayers
{
    /**
     * @param  \Illuminate\Support\Collection<string, ProposalBankManager>  $process  por bank_name
     * @param  \Illuminate\Support\Collection<int, UserBankContact>  $gc  por bank_contact_id
     */
    private function __construct(
        private readonly \Illuminate\Support\Collection $process,
        private readonly \Illuminate\Support\Collection $gc,
        private readonly ?int $gcUserId,
    ) {
    }

    public static function forProposal(Proposal $proposal): self
    {
        $gcUserId = $proposal->credit_manager_id ? (int) $proposal->credit_manager_id : null;

        return new self(
            ProposalBankManager::where('proposal_id', $proposal->id)->get()->keyBy('bank_name'),
            $gcUserId
                ? UserBankContact::where('user_id', $gcUserId)->get()->keyBy('bank_contact_id')
                : collect(),
            $gcUserId,
        );
    }

    /** A gestora cujo padrão este processo usa (null = só a empresa). */
    public function gcUserId(): ?int
    {
        return $this->gcUserId;
    }

    public function processRow(string $bankName): ?ProposalBankManager
    {
        return $this->process[$bankName] ?? null;
    }

    public function gcRow(?BankContact $bank): ?UserBankContact
    {
        return $bank ? ($this->gc[$bank->id] ?? null) : null;
    }

    /** O contacto resolvido de um banco do cadastro neste processo. */
    public function resolve(BankContact $bank): array
    {
        return BankManagerPrecedence::resolve($bank, $this->gcRow($bank), $this->processRow((string) $bank->bank_name));
    }

    /**
     * O contacto em que este processo cai para um banco sem contacto próprio.
     * Um banco fora do cadastro (nome livre) não tem camada de baixo.
     *
     * @return array<string, string>
     */
    public function base(?BankContact $bank): array
    {
        if ($bank === null) {
            return BankManagerPrecedence::contactOf(null);
        }

        return BankManagerPrecedence::base($bank, $this->gcRow($bank))[0];
    }
}

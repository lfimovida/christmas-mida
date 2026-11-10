<?php

namespace App\Support;

use App\Models\BankContact;
use App\Models\ProposalBankManager;

/**
 * LF-1100 (Francisco, 28/08): um banco tem UM email no cadastro
 * (bank_contacts.email), mas num processo a GC pode acrescentar um ou mais
 * emails em CC — o colega do gestor, a caixa da agência. O CC vive na linha do
 * processo para esse banco (proposal_bank_managers.cc_emails) e segue em todos
 * os envios desse processo para esse banco: documentos, envios agendados (que
 * passam pelo mesmo dispatchBankDocuments) e lembretes automáticos.
 *
 * Fica fora do contacto do gestor (BankManagerPrecedence::FIELDS) de propósito:
 * não há CC no cadastro nem no padrão da gestora, por isso não há camada de
 * baixo a que voltar — e o que repõe o contacto não pode apagar os CC.
 *
 * Resolvido no momento do envio, não congelado no agendamento: um CC
 * acrescentado depois de agendar segue no envio agendado.
 */
class BankProcessCc
{
    /** Teto por banco — um CC é um colega, não uma lista de distribuição. */
    public const MAX = 10;

    /**
     * Separa o que a GC escreveu (vírgula, ponto e vírgula, espaço ou linha).
     *
     * @return array{0: list<string>, 1: list<string>} [válidos, inválidos], sem repetidos
     */
    public static function parse(?string $raw): array
    {
        $valid = [];
        $invalid = [];
        foreach (preg_split('/[\s,;]+/u', (string) $raw, -1, PREG_SPLIT_NO_EMPTY) as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $valid[mb_strtolower($email)] ??= $email;
            } else {
                $invalid[] = $email;
            }
        }

        return [array_values($valid), $invalid];
    }

    /**
     * Os CC deste processo para o banco, sem o endereço principal (`$to`) —
     * mandar o mesmo email em TO e CC é ruído. O primeiro nome manda quando o
     * banco tem linhas sob mais de um nome (banco renomeado, LF-100133).
     *
     * Com $bankContactId (o que o envio agendado guardou ao agendar) o banco é
     * procurado pelo NOME ATUAL do cadastro: renomear um banco leva a linha do
     * processo para o nome novo (BancoMutuanteController::carryProcessRowsToNewName),
     * mas o envio agendado ainda traz o nome de quando foi agendado. Com um id
     * válido só conta o nome atual: o nome antigo pode já ser de outro banco.
     *
     * @param  list<string|null>  $bankNames
     * @return list<string>
     */
    public static function for(int $proposalId, array $bankNames, ?string $to = null, ?int $bankContactId = null): array
    {
        if ($bankContactId !== null) {
            $current = BankContact::whereKey($bankContactId)->value('bank_name');
            if (is_string($current) && $current !== '') {
                $bankNames = [$current];
            }
        }
        $names = array_values(array_unique(array_filter($bankNames, fn ($n) => is_string($n) && $n !== '')));
        if ($names === []) {
            return [];
        }

        $stored = ProposalBankManager::where('proposal_id', $proposalId)
            ->whereIn('bank_name', $names)
            ->whereNotNull('cc_emails')
            ->orderByRaw('bank_name = ? desc', [$names[0]])
            ->value('cc_emails');

        $list = is_array($stored) ? $stored : (json_decode((string) $stored, true) ?: []);
        $skip = $to !== null ? mb_strtolower(trim($to)) : null;

        return array_values(array_filter(
            $list,
            fn ($email) => is_string($email)
                && filter_var($email, FILTER_VALIDATE_EMAIL)
                && mb_strtolower($email) !== $skip
        ));
    }
}

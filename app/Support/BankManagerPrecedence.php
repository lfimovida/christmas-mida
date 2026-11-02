<?php

namespace App\Support;

/**
 * Quem manda nos "Dados do Gestor Responsável" de um banco num processo.
 *
 * Três camadas, de cima para baixo (LF-1102, desenho do LF-100449 decidido
 * pelo André a 01/10):
 *
 *  1. o contacto definido NESTE processo (proposal_bank_managers);
 *  2. o padrão da gestora ATRIBUÍDA ao processo para esse banco
 *     (user_bank_contacts, credit_manager_id — não de quem abre o processo);
 *  3. as predefinições da empresa (bank_contacts, página Bancos Mutuantes).
 *
 * Ganha SEMPRE o contacto inteiro (nome + email + telefone) da primeira camada
 * que tem algum campo preenchido — nunca campo a campo, para não sair o nome do
 * gestor de uma agência com o email do gestor de outra. Uma camada sem nenhum
 * campo preenchido não existe e cai na de baixo.
 *
 * O horário (que o processo não tem) vem da gestora se ela o definiu, senão da
 * empresa.
 *
 * Antes (até ao LF-100449 passo 1) a mistura era campo a campo, com duas camadas.
 * A migração 2026_11_01_100000 completou as linhas de processo parciais com o que
 * já mostravam, por isso o ecrã e os envios não mudam com a troca.
 */
class BankManagerPrecedence
{
    /** Campos do contacto, iguais nas três camadas. */
    public const FIELDS = ['gestor_nome', 'email', 'gestor_contacto'];

    public const SOURCE_PROCESS = 'process';
    public const SOURCE_GC = 'gc';
    public const SOURCE_COMPANY = 'company';

    /** A camada tem contacto? (algum dos três campos preenchido) */
    public static function hasContact($layer): bool
    {
        if ($layer === null) {
            return false;
        }
        foreach (self::FIELDS as $field) {
            if ((string) (data_get($layer, $field) ?? '') !== '') {
                return true;
            }
        }

        return false;
    }

    /** Os três campos de uma camada, como strings ('' quando vazios). */
    public static function contactOf($layer): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            $out[$field] = (string) (data_get($layer, $field) ?? '');
        }

        return $out;
    }

    /**
     * O contacto em que um processo cai quando não tem o seu: o padrão da
     * gestora, ou a empresa.
     *
     * @return array{0: array<string,string>, 1: string}  [contacto, origem]
     */
    public static function base($company, $gc = null): array
    {
        if (self::hasContact($gc)) {
            return [self::contactOf($gc), self::SOURCE_GC];
        }

        return [self::contactOf($company), self::SOURCE_COMPANY];
    }

    /**
     * Resolve o contacto de um banco pelas três camadas.
     *
     * `source` diz de que camada veio o contacto. `overrides` diz que células
     * o PROCESSO mudou em relação à camada de baixo (é o que a matriz marca
     * como "definido neste processo" e deixa repor).
     *
     * @param  object       $company  BankContact
     * @param  object|null  $gc       UserBankContact da gestora do processo
     * @param  object|null  $process  ProposalBankManager do processo
     * @return array<string, mixed>
     */
    public static function resolve($company, $gc = null, $process = null): array
    {
        [$base, $baseSource] = self::base($company, $gc);

        $row = ['id' => data_get($company, 'id'), 'bank_name' => data_get($company, 'bank_name')];

        if (self::hasContact($process)) {
            $contact = self::contactOf($process);
            $source = self::SOURCE_PROCESS;
        } else {
            $contact = $base;
            $source = $baseSource;
        }

        $row['overrides'] = [];
        foreach (self::FIELDS as $field) {
            $row[$field] = $contact[$field];
            $row['overrides'][$field] = $source === self::SOURCE_PROCESS && $contact[$field] !== $base[$field];
        }

        $gcHorario = data_get($gc, 'horario');
        $row['horario'] = !empty($gcHorario) ? $gcHorario : data_get($company, 'horario');
        $row['source'] = $source;
        $row['base_source'] = $baseSource;

        return $row;
    }
}

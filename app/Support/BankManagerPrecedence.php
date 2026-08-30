<?php

namespace App\Support;

/**
 * Quem manda nos "Dados do Gestor Responsável" de um banco: o override DESTE
 * processo (proposal_bank_managers) ou o cadastro global do banco
 * (bank_contacts)?
 *
 * MANDA O OVERRIDE, campo a campo. Quem escreveu um gestor na matriz de um
 * processo fê-lo porque a agência/gestor deste cliente não é a do registo
 * global — é precisamente a informação que o registo global não tem. O global
 * só preenche os campos que o override deixou em branco.
 *
 * O #190 tinha invertido a ordem (global primeiro) porque nessa altura tirou a
 * matriz por processo da página: sem editor, um override antigo ficava por cima
 * do que a GC acabara de escrever na "Comunicação com os Bancos", sem o mostrar
 * em lado nenhum. A revisão (M-3) e a decisão do produto puseram a matriz de
 * volta, com a marca "definido neste processo" e um botão para repor o global —
 * por isso a precedência volta a ser esta.
 */
class BankManagerPrecedence
{
    /** Campos que existem nos dois lados. */
    public const FIELDS = ['gestor_nome', 'email', 'gestor_contacto'];

    /**
     * Junta o cadastro global de um banco com o override de um processo.
     *
     * `overrides` diz ao frontend que células mostrar como "definido neste
     * processo" (e, logo, quais dá para repor).
     *
     * @param  object       $global    BankContact
     * @param  object|null  $override  ProposalBankManager do processo, se existir
     * @return array<string, mixed>
     */
    public static function merge($global, $override = null): array
    {
        $row = ['id' => $global->id, 'bank_name' => $global->bank_name, 'overrides' => []];

        foreach (self::FIELDS as $field) {
            $own = $override->{$field} ?? null;
            $row[$field] = $own ?: ($global->{$field} ?? '');
            $row['overrides'][$field] = (bool) $own;
        }

        return $row;
    }
}

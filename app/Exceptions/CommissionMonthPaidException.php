<?php

namespace App\Exceptions;

/**
 * LF-100421 — tentativa de (re)gerar comissões de um mês que já tem
 * comissões pagas ou recibos carregados.
 *
 * A mensagem É o texto em pt-PT que o utilizador lê (toast da página «Gerar
 * comissões», resposta JSON da API e erro do comando artisan), para que as
 * três entradas digam exactamente o mesmo.
 */
class CommissionMonthPaidException extends \RuntimeException
{
    public function __construct(public readonly int $year, public readonly int $month)
    {
        parent::__construct(self::messageFor($year, $month));
    }

    public static function messageFor(int $year, int $month): string
    {
        return sprintf(
            'Não é possível gerar comissões de %02d/%d: o mês já tem comissões pagas ou recibos carregados. '
            . 'Um mês pago nunca é regenerado — a regeneração repunha as comissões em «Pendente de Recibo» e apagava os recibos.',
            $month,
            $year,
        );
    }
}

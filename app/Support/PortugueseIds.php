<?php

namespace App\Support;

/**
 * LF-1509 — formato e dígitos de controlo do n.º do Cartão de Cidadão e do NIF.
 *
 * Servem para recusar o que a leitura de uma imagem do CC devolva mal lido: um
 * valor que não passe aqui não chega à candidatura.
 */
final class PortugueseIds
{
    /**
     * O n.º do documento do Cartão de Cidadão normalizado como vem impresso
     * («12345678 9 ZZ4»), ou null se não tiver o formato ou o dígito de
     * controlo não bater.
     *
     * Formato: 8 algarismos do n.º de identificação civil, 1 dígito de
     * controlo, 2 caracteres da versão (letras ou algarismos) e 1 dígito de
     * controlo do conjunto. A verificação é a publicada pela AMA para o CC:
     * da direita para a esquerda, um carácter sim outro não é dobrado (letras
     * valem A=10 … Z=35, e um resultado acima de 9 perde 9), e a soma tem de
     * ser múltipla de 10.
     */
    public static function citizenCardNumber(?string $value): ?string
    {
        $compact = strtoupper(preg_replace('/[\s.\-]+/', '', (string) $value));
        if (! preg_match('/^(\d{8})(\d)([A-Z0-9]{2})(\d)$/', $compact, $m)) {
            return null;
        }

        $sum = 0;
        $double = false;
        for ($i = strlen($compact) - 1; $i >= 0; $i--) {
            $char = $compact[$i];
            $digit = ctype_digit($char) ? (int) $char : ord($char) - ord('A') + 10;
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
            $double = ! $double;
        }

        return $sum % 10 === 0 ? "{$m[1]} {$m[2]} {$m[3]}{$m[4]}" : null;
    }

    /**
     * O NIF com 9 algarismos, ou null se o primeiro algarismo não for de um
     * NIF ou o dígito de controlo (módulo 11) não bater.
     */
    public static function nif(?string $value): ?string
    {
        $nif = preg_replace('/\s+/', '', (string) $value);
        if (str_starts_with(strtoupper($nif), 'PT')) {
            $nif = substr($nif, 2);
        }
        if (! preg_match('/^[1235689]\d{8}$|^(45|7[0-9]|9[0189])\d{7}$/', $nif)) {
            return null;
        }

        $sum = 0;
        for ($i = 0; $i < 8; $i++) {
            $sum += (int) $nif[$i] * (9 - $i);
        }
        $rest = $sum % 11;
        $check = $rest < 2 ? 0 : 11 - $rest;

        return (int) $nif[8] === $check ? $nif : null;
    }
}

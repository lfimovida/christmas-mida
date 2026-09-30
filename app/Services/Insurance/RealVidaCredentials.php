<?php

namespace App\Services\Insurance;

use App\Exceptions\InsurerNotConfiguredException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * LF-100406 — as credenciais da Real Vida, ou a recusa de ir lá fora sem elas.
 *
 * Sem RV_* (stagings, ensaio do go-live) a app pedia um token com credenciais
 * vazias: um pedido para fora que só pode falhar, um HTTP 400 e um ERROR no
 * log por cada visita. Aqui, credenciais em falta = `InsurerNotConfiguredException`
 * ANTES de qualquer pedido, e um único WARNING por conjunto e por dia.
 *
 * Os valores vêm de config/services.php (config(), nunca env(): ver o bloco
 * `real_vida` desse ficheiro).
 */
final class RealVidaCredentials
{
    /** Um aviso por dia chega para quem lê o log; um por visita enterrava-o. */
    private const WARNING_TTL_HOURS = 24;

    /**
     * @param  string  $set  'vh' (Vida Habitação) ou 'vp' (Vida Pleno, Saúde e Acidentes Pessoais)
     * @return array{username: string, password: string}
     *
     * @throws InsurerNotConfiguredException
     */
    public static function for(string $set): array
    {
        $username = config("services.real_vida.{$set}.username");
        $password = config("services.real_vida.{$set}.password");

        if (blank($username) || blank($password)) {
            self::warnOnce($set, blank($username), blank($password));

            throw new InsurerNotConfiguredException();
        }

        return ['username' => (string) $username, 'password' => (string) $password];
    }

    private static function warnOnce(string $set, bool $missingUsername, bool $missingPassword): void
    {
        try {
            $first = Cache::add("real_vida:credentials-missing:{$set}", true, now()->addHours(self::WARNING_TTL_HOURS));
        } catch (\Throwable) {
            // Sem cache não sabemos se já avisámos: mais vale repetir o aviso
            // do que ficar calado.
            $first = true;
        }

        if ($first) {
            $var = strtoupper($set);
            Log::warning("Real Vida: credenciais em falta ({$set}) — as cotações não são pedidas até definir RV_USERNAME_{$var}/RV_PASSWORD_{$var} (ou RV_USERNAME/RV_PASSWORD)", [
                'username_missing' => $missingUsername,
                'password_missing' => $missingPassword,
            ]);
        }
    }
}

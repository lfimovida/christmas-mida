<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Illuminate\Log\LogManager;
use Monolog\Logger as Monolog;

/**
 * LF-100153 — o LogManager do Laravel com o RedactClientData em TODOS os
 * canais, incluindo os que não estão no config/logging.php (Log::build(), os
 * canais que um teste ou um comando acrescenta em runtime) e o `stack`, que
 * herda os processadores dos canais que junta.
 *
 * Porquê aqui e não um `tap` em cada canal do config/logging.php: um canal novo
 * sem a linha ficava sem proteção e ninguém dava por isso. `tap()` é o ponto
 * por onde o LogManager passa cada canal que resolve (get()), seja qual for o
 * driver.
 */
class RedactingLogManager extends LogManager
{
    /**
     * Toma o lugar de um LogManager que já exista, com os drivers que lhe
     * registaram (Log::extend — o `sentry` é um) e o contexto partilhado. Os
     * canais já resolvidos NÃO passam: foram criados sem o processador e são
     * recriados no primeiro uso.
     */
    public static function replacing(LogManager $manager, $app): self
    {
        $replacement = new self($app);
        $replacement->customCreators = $manager->customCreators;
        $replacement->sharedContext = $manager->sharedContext;

        return $replacement;
    }

    protected function tap($name, Logger $logger)
    {
        $logger = parent::tap($name, $logger);

        $monolog = $logger->getLogger();
        if ($monolog instanceof Monolog) {
            foreach ($monolog->getProcessors() as $processor) {
                // O `stack` já o traz dos canais que junta.
                if ($processor instanceof RedactClientData) {
                    return $logger;
                }
            }
            // pushProcessor põe-no à cabeça da lista, mas o Monolog corre-os
            // por ordem — este corre antes dos que o canal já tinha
            // (PsrLogMessageProcessor incluído, que assim já interpola o
            // contexto redigido). O de Context do Laravel é acrescentado
            // depois do tap e corre antes deste, por isso o `extra` também
            // passa por aqui.
            $monolog->pushProcessor(new RedactClientData());
        }

        return $logger;
    }
}

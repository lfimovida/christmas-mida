<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Illuminate\Log\LogManager;
use Monolog\Logger as Monolog;

/**
 * LF-100153 — Laravel's LogManager with RedactClientData on EVERY channel,
 * including those not in config/logging.php (Log::build(), channels a test or
 * a command adds at runtime) and the `stack`, which inherits the processors of
 * the channels it joins.
 *
 * Why here and not a `tap` on each channel in config/logging.php: a new channel
 * without that line would go unprotected and nobody would notice. `tap()` is
 * where the LogManager passes every channel it resolves (get()), whatever the
 * driver.
 */
class RedactingLogManager extends LogManager
{
    /**
     * Takes the place of an existing LogManager, with the drivers registered on
     * it (Log::extend — `sentry` is one) and the shared context. Channels
     * already resolved do NOT carry over: they were built without the
     * processor and are rebuilt on first use.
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
                // The `stack` already has it from the channels it joins.
                if ($processor instanceof RedactClientData) {
                    return $logger;
                }
            }
            // pushProcessor puts it at the head of the list and Monolog runs
            // them in order — this one runs before those the channel already
            // had (PsrLogMessageProcessor included, which then interpolates
            // the redacted context). Laravel's Context processor is added
            // after the tap and runs before this one, so `extra` goes through
            // here too.
            $monolog->pushProcessor(new RedactClientData());
        }

        return $logger;
    }
}

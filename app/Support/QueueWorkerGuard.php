<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Guards the undocumented production dependency on QUEUE_CONNECTION=sync (LF-100160).
 *
 * Every notification in the platform extends App\Notifications\BaseNotification,
 * which `implements ShouldQueue`. This deployment ships NO queue worker: the
 * Coolify stack in docker-compose.yml has only `app`, `scheduler` and `db`, and
 * there is no `queue:work` anywhere in the Dockerfile, docker/, deploy.sh or
 * routes/console.php. Mail therefore only leaves the building because the `sync`
 * driver runs a "queued" notification inline, at dispatch time.
 *
 * Point any real queue driver at the app and nothing throws, nothing 500s and
 * nothing is logged — notifications are simply written to a table (or Redis, or
 * SQS) that no process ever drains. Every email in the platform stops, silently.
 * That is the failure mode this class exists to make audible.
 *
 * It is deliberately NOT a hard failure. See ::check().
 */
class QueueWorkerGuard
{
    /**
     * Drivers that deliver a ShouldQueue notification inline, i.e. that need no
     * worker process. `sync` runs the job immediately in the current request.
     *
     * `null` is intentionally absent: it discards jobs, which is exactly the
     * silent mail loss described above.
     */
    public const INLINE_DRIVERS = ['sync'];

    /**
     * The env var a deployer sets once they have actually added a worker.
     * Read via config('queue.worker_present') so it survives config caching.
     */
    public const OPT_OUT_ENV = 'QUEUE_WORKER_RUNNING';

    /**
     * Set once the warning has been emitted, so a single process logs at most
     * one line even if boot() is exercised repeatedly (tests, Octane, workers).
     */
    protected static bool $reported = false;

    /**
     * The problem with this combination, or null if there is none.
     *
     * Pure and side-effect free so it can be asserted directly. `$driver` is the
     * resolved queue connection; `$workerPresent` is the deployer's explicit
     * "yes, I run a worker" opt-out.
     */
    public static function warningFor(?string $driver, bool $workerPresent = false): ?string
    {
        $driver = trim((string) $driver);

        // Empty means the env var is unset (or Coolify passed through an unset
        // var as ""). config/queue.php already coerces that to `sync`; treat it
        // as safe here too rather than crying wolf about a value nobody set.
        if ($driver === '' || in_array($driver, self::INLINE_DRIVERS, true)) {
            return null;
        }

        // Somebody deliberately added a worker. Their setup is legitimate and
        // this guard must stay out of the way.
        if ($workerPresent) {
            return null;
        }

        return sprintf(
            'QUEUE_CONNECTION="%s" mas esta instalação não tem nenhum worker de filas. '
            . 'Todas as notificações implementam ShouldQueue, por isso NENHUM email vai ser '
            . 'entregue: os jobs ficam à espera numa fila que nada consome, sem erro visível. '
            . 'Corrigir com QUEUE_CONNECTION=sync. Se este ambiente passou mesmo a ter um '
            . 'worker (php artisan queue:work), definir %s=true para silenciar este aviso.',
            $driver,
            self::OPT_OUT_ENV,
        );
    }

    /**
     * Inspect the live configuration and log loudly if mail is going nowhere.
     *
     * Level is `error` on purpose, and it is a log rather than an exception:
     *
     *  - `error` is the threshold that this deployment forwards to Sentry
     *    (LOG_STACK=single,sentry with LOG_LEVEL_SENTRY=error), so an `error`
     *    here is an alert somebody receives — it is not a line nobody reads.
     *  - Throwing would turn "no email is being sent" into "the whole site is
     *    down", a strictly larger outage than the bug being guarded against.
     *  - Worse, throwing from a service provider breaks every recovery path,
     *    including `php artisan config:clear`, `migrate` — and `queue:work`
     *    itself, which is precisely the command that makes a real driver legal.
     *
     * So: loud and detectable (Sentry alert + `php artisan about`), never
     * blocking. A future deployment that genuinely adds a worker sets
     * QUEUE_WORKER_RUNNING=true and the guard goes quiet.
     *
     * Caveat worth knowing: the Sentry half of "loud" is only real if
     * SENTRY_LARAVEL_DSN is actually set. An empty DSN leaves the `sentry` log
     * channel resolvable but inert, so the warning would reach nothing but
     * storage/logs/laravel.log. That is why ::aboutLine() exists as a second,
     * DSN-independent surface — and it is a finding in its own right (see the
     * LF-100160 PR description).
     */
    public static function check(): void
    {
        if (self::$reported) {
            return;
        }

        $driver = config('queue.default');
        $workerPresent = (bool) config('queue.worker_present', false);

        $warning = self::warningFor($driver, $workerPresent);
        if ($warning === null) {
            return;
        }

        self::$reported = true;

        Log::error($warning, [
            'queue_connection' => $driver,
            'opt_out_env' => self::OPT_OUT_ENV,
            'task' => 'LF-100160',
        ]);
    }

    /**
     * A one-line status for `php artisan about`, so the dependency is visible
     * on demand and not only when it is already broken.
     */
    public static function aboutLine(): string
    {
        $driver = trim((string) config('queue.default'));
        $workerPresent = (bool) config('queue.worker_present', false);

        if ($workerPresent) {
            return sprintf('%s (worker declarado via %s)', $driver, self::OPT_OUT_ENV);
        }

        return self::warningFor($driver, $workerPresent) === null
            ? sprintf('%s — sem worker, entrega inline (correto)', $driver === '' ? 'sync' : $driver)
            : sprintf('%s — SEM WORKER: nenhum email será entregue', $driver);
    }

    /**
     * Testing helper: forget that the warning has already been emitted.
     */
    public static function resetReported(): void
    {
        self::$reported = false;
    }
}

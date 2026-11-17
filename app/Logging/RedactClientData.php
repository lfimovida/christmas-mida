<?php

namespace App\Logging;

use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Utils;
use Monolog\Processor\ProcessorInterface;
use PDOException;
use Throwable;

/**
 * LF-100153 — strip client data from EVERYTHING that goes to the log, before it
 * is written.
 *
 * LF-100144 (PR #251) stopped the `Log::info(..., $request->all())` calls on the
 * public routes, but there was another way in: the `getMessage()` of a
 * QueryException carries the SQL with the bindings already filled in. When a
 * simulation failed to save — the operation where the NIF, date of birth and
 * health answers are in memory — all of it reached laravel.log through the
 * exception message, and a grep for `request->all()` never finds that. Laravel's
 * handler logs it twice: the message and the object in `context.exception`
 * (with its `previous` chain, where the PDOException says
 * «Duplicate entry '<value>'»).
 *
 * Hence a Monolog processor registered on EVERY channel (RedactingLogManager),
 * not a helper to call in each catch: it covers the places nobody remembered.
 *
 * What stays, for debugging: the message, the exception class, the SQLSTATE and
 * driver code, the connection, the SQL with `?` instead of values, file/line and
 * the stack trace (without arguments). What goes:
 *   - the bindings of a QueryException (and anywhere they reappear);
 *   - the literal values of already-interpolated SQL arriving as plain text
 *     (`"Error: " . $e->getMessage()`): backticked table/column names, keywords
 *     and punctuation stay, everything else becomes `?`;
 *   - the value the driver quotes in its messages («Duplicate entry '…'»,
 *     «Incorrect … value: '…'»);
 *   - in any text: emails, IBANs, +351 phones and 9-digit numbers (NIF/phone);
 *   - in the context: values under keys that can only hold client data (nif,
 *     holder name, date of birth, health answers, …), including inside plain
 *     objects and Stringables.
 *
 * Names, dates of birth and health answers in free text, outside SQL and outside
 * these keys, cannot be detected by pattern — that stays the responsibility of
 * whoever writes the Log:: call, as in LF-100144.
 */
class RedactClientData implements ProcessorInterface
{
    public const REDACTED = '[redacted]';

    /** How deep to walk into arrays and `previous` chains. */
    private const MAX_DEPTH = 8;

    /**
     * Context keys whose value is always client data. Compared after
     * normalising (camelCase → snake_case, lower case).
     */
    private const SENSITIVE_KEYS = [
        'nif', 'nipc', 'taxpayer_number', 'vat_number', 'policy_holder_nif', 'holder_nif',
        'email', 'client_email', 'secondary_email', 'policy_holder_email',
        'phone', 'phone_number', 'mobile', 'mobile_phone', 'telephone', 'telefone', 'telemovel',
        'client_phone', 'policy_holder_phone',
        'iban', 'bank_account',
        'birth_date', 'date_of_birth', 'birthdate', 'birthday', 'data_nascimento', 'dob',
        'holder_name', 'client_name', 'policy_holder_name', 'full_name', 'first_name', 'last_name',
        'insured_name', 'nome',
        'citizen_card', 'identification_document', 'address', 'morada',
        'health_issues', 'health_questionnaire', 'health_answers', 'quote_questions',
        'questionario', 'form_data', 'bindings',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->redactString($record->message),
            context: $this->redactArray($record->context, 0),
            extra: $this->redactArray($record->extra, 0),
        );
    }

    // ------------------------------------------------------------------
    // Context values
    // ------------------------------------------------------------------

    /** LF-100645 — extra/contexts de um evento Sentry: a mesma redação do contexto dos logs. */
    public function redactContext(array $values): array
    {
        return $this->redactArray($values, 0);
    }

    private function redactArray(array $values, int $depth): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key) && $value !== null && $value !== '') {
                $values[$key] = self::REDACTED;
                continue;
            }
            $values[$key] = $this->redactValue($value, $depth + 1);
        }

        return $values;
    }

    private function redactValue(mixed $value, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            return is_scalar($value) || $value === null ? $value : self::REDACTED;
        }

        return match (true) {
            is_string($value) => $this->redactString($value),
            is_array($value) => $this->redactArray($value, $depth),
            $value instanceof Throwable => $this->redactThrowable($value),
            // An Eloquent model in the context would be written with all its
            // attributes (the formatter uses jsonSerialize()); same filter.
            $value instanceof \JsonSerializable => $this->redactValue($value->jsonSerialize(), $depth + 1),
            // Dates, enums and closures carry no client data, and the
            // formatter has its own handling for them.
            $value instanceof \DateTimeInterface, $value instanceof \UnitEnum, $value instanceof \Closure => $value,
            // The formatter would write these as `{"<class>": <value>}`, from
            // __toString() or the public properties (a stdClass from
            // json_decode, e.g. an insurer's response): same shape, redacted.
            $value instanceof \Stringable => [Utils::getClass($value) => $this->redactString((string) $value)],
            is_object($value) => [Utils::getClass($value) => $this->redactArray(get_object_vars($value), $depth)],
            default => $value,
        };
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalised = strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $key));
        $normalised = trim((string) preg_replace('/[^a-z0-9]+/', '_', $normalised), '_');

        return in_array($normalised, self::SENSITIVE_KEYS, true);
    }

    // ------------------------------------------------------------------
    // Exceptions
    // ------------------------------------------------------------------

    /**
     * An exception whose chain has nothing to strip goes through untouched.
     * One that has (always, when a QueryException or PDOException is in the
     * chain) is swapped for a RedactedException: the same class name (in the
     * message), code, file, line and trace, with the message redacted. The
     * original Throwable can't be changed (other code still reads it) nor
     * cloned, and the formatter takes the message from it. Being a Throwable,
     * the stand-in keeps the `sentry` channel on captureException.
     */
    private function redactThrowable(Throwable $e): Throwable
    {
        $needsRedaction = false;
        $bindings = [];
        for ($link = $e, $i = 0; $link !== null && $i < self::MAX_DEPTH; $link = $link->getPrevious(), $i++) {
            if ($link instanceof QueryException) {
                $bindings = array_merge($bindings, $link->getBindings());
            }
            if ($link instanceof PDOException || $this->redactString($link->getMessage()) !== $link->getMessage()) {
                $needsRedaction = true;
            }
        }

        return $needsRedaction ? $this->replaceThrowable($e, $this->bindingNeedles($bindings), 0) : $e;
    }

    private function replaceThrowable(Throwable $e, array $needles, int $depth): RedactedException
    {
        $previous = $e->getPrevious() !== null && $depth < self::MAX_DEPTH
            ? $this->replaceThrowable($e->getPrevious(), $needles, $depth + 1)
            : null;

        return RedactedException::from($e, $this->redactThrowableMessage($e, $needles), $previous);
    }

    private function redactThrowableMessage(Throwable $e, array $needles): string
    {
        if ($e instanceof QueryException) {
            // Rebuilt from its parts instead of guessing where the values end
            // in the interpolated SQL: the driver's message, and the SQL with `?`.
            $driver = $e->getPrevious()?->getMessage() ?? '';

            return $this->redactString(
                $this->removeNeedles($driver, $needles)
                .' (Connection: '.$e->getConnectionName()
                .', SQL: '.$this->redactLiteralsInSql((string) $e->getSql()).')'
            );
        }

        return $this->redactString($this->removeNeedles($e->getMessage(), $needles));
    }

    /** The bindings as text, to remove them wherever they reappear. */
    private function bindingNeedles(array $bindings): array
    {
        $needles = [];
        array_walk_recursive($bindings, function ($binding) use (&$needles) {
            if ($binding instanceof \DateTimeInterface) {
                $binding = $binding->format('Y-m-d H:i:s');
            } elseif ($binding instanceof \Stringable) {
                $binding = (string) $binding;
            } elseif ($binding instanceof \BackedEnum) {
                $binding = (string) $binding->value;
            }
            if (is_bool($binding) || $binding === null || ! is_scalar($binding)) {
                return;
            }
            $binding = (string) $binding;
            // Short values (0, 1, «vp») are flags and ids: removing them would
            // wreck the whole message without protecting anyone.
            if (mb_strlen($binding) >= 4) {
                $needles[] = $binding;
            }
        });

        usort($needles, fn ($a, $b) => strlen($b) <=> strlen($a));

        return array_values(array_unique($needles));
    }

    private function removeNeedles(string $text, array $needles): string
    {
        return $needles === [] ? $text : str_replace($needles, self::REDACTED, $text);
    }

    // ------------------------------------------------------------------
    // Text
    // ------------------------------------------------------------------

    public function redactString(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        // Already-interpolated SQL (the QueryException format: «… (Connection:
        // x, SQL: …)»). Everything after «SQL: » goes through the tokenizer.
        if (preg_match('/\bSQL: /', $text, $m, PREG_OFFSET_CAPTURE)) {
            $offset = $m[0][1] + strlen('SQL: ');
            $text = substr($text, 0, $offset).$this->redactInterpolatedSql(substr($text, $offset));
        }

        // Values quoted by the MySQL/MariaDB driver.
        $text = (string) preg_replace(
            [
                "/(Duplicate entry )'(?:[^'\\\\]|\\\\.)*'/",
                "/(value: )'(?:[^'\\\\]|\\\\.)*'/i",
                "/(value for column `?\\w+`? at row \\d+: )'(?:[^'\\\\]|\\\\.)*'/i",
            ],
            "$1'".self::REDACTED."'",
            $text
        );

        return $this->redactPatterns($text);
    }

    /** Patterns that are client data in any text. */
    private function redactPatterns(string $text): string
    {
        return (string) preg_replace(
            [
                '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',          // email
                '/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){3,7}(?:[ ]?[A-Z0-9]{1,3})?\b/', // IBAN
                '/(?:\+|00)351[ ]?\d{3}[ ]?\d{3}[ ]?\d{3}\b/',          // +351 phone
                '/(?<![A-Za-z0-9])\d{3}[ ]\d{3}[ ]\d{3}(?![A-Za-z0-9])/', // 912 345 678
                '/(?<![A-Za-z0-9])\d{9}(?![A-Za-z0-9])/',               // NIF / phone
            ],
            [
                '[redacted:email]',
                '[redacted:iban]',
                '[redacted:phone]',
                '[redacted:9digits]',
                '[redacted:9digits]',
            ],
            $text
        );
    }

    /**
     * SQL with the values already inside and WITHOUT quotes (QueryException
     * uses Str::replaceArray, which pastes the value as is): there is no safe
     * way to tell where a value ends, so only what is known not to be data is
     * kept — backticked identifiers, SQL keywords, punctuation and `?` — and
     * every run of anything else becomes one `?`.
     */
    private function redactInterpolatedSql(string $sql): string
    {
        $tokens = preg_split('/(`[^`]*`|[(),=<>!*;]|\s+)/', $sql, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($tokens === false) {
            return '?';
        }

        $out = '';
        $pendingValue = false;
        foreach ($tokens as $token) {
            if (ctype_space($token)) {
                if (! $pendingValue) {
                    $out .= ' ';
                }
                continue;
            }
            $kept = $token[0] === '`'
                || preg_match('/^[(),=<>!*;]$/', $token)
                || $token === '?'
                || in_array(strtolower($token), self::SQL_KEYWORDS, true);
            // `db`.`table` — the dot between two identifiers.
            if (! $kept && preg_match('/^(`[^`]*`)?\.$/', $token)) {
                $kept = true;
            }

            if ($kept) {
                if ($pendingValue) {
                    $out .= '?';
                    if (! preg_match('/^[(),=<>!*;.]$/', $token)) {
                        $out .= ' ';
                    }
                    $pendingValue = false;
                }
                $out .= $token;
            } else {
                $pendingValue = true;
            }
        }
        if ($pendingValue) {
            $out .= '?';
        }

        return (string) preg_replace('/ {2,}/', ' ', $out);
    }

    /** In SQL with `?` (getSql()), only the literals written there by hand. */
    private function redactLiteralsInSql(string $sql): string
    {
        return (string) preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/", '?', $sql);
    }

    private const SQL_KEYWORDS = [
        'select', 'insert', 'into', 'values', 'value', 'update', 'set', 'delete', 'from', 'where',
        'and', 'or', 'not', 'null', 'is', 'in', 'like', 'between', 'join', 'left', 'right',
        'inner', 'outer', 'cross', 'on', 'as', 'order', 'by', 'group', 'having', 'limit',
        'offset', 'asc', 'desc', 'distinct', 'count', 'sum', 'max', 'min', 'avg', 'exists',
        'case', 'when', 'then', 'else', 'end', 'union', 'all', 'default', 'duplicate', 'key',
        'ignore', 'replace', 'for', 'lock', 'share', 'mode', 'true', 'false', 'returning',
        'with', 'any', 'escape', 'interval', 'connection', 'mysql', 'mariadb', 'sqlite',
    ];
}

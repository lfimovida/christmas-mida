<?php

namespace App\Logging;

use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PDOException;
use Throwable;

/**
 * LF-100153 — tirar os dados do cliente de TUDO o que vai para o log, antes de
 * ser escrito.
 *
 * O LF-100144 (PR #251) parou os `Log::info(..., $request->all())` das rotas
 * públicas, mas havia outra porta: o `getMessage()` de uma QueryException traz
 * o SQL com os bindings substituídos lá dentro. Numa falha ao gravar uma
 * simulação — a operação em que o NIF, a data de nascimento e as respostas de
 * saúde estão em memória — ia tudo para o laravel.log pela mensagem da exceção,
 * e um grep por `request->all()` nunca o encontra. O handler do Laravel regista
 * a mesma coisa duas vezes: a mensagem e o objeto em `context.exception` (com a
 * cadeia de `previous`, onde o PDOException diz «Duplicate entry '<valor>'»).
 *
 * Por isso isto é um processador do Monolog registado em TODOS os canais
 * (RedactingLogManager), e não um helper a chamar em cada catch: apanha os
 * sítios que ninguém se lembrou de corrigir.
 *
 * O que fica, para se poder depurar: a mensagem, a classe da exceção, o
 * SQLSTATE e o código do driver, a ligação, o SQL com `?` no lugar dos valores,
 * o ficheiro/linha e o stack trace (sem argumentos). O que sai:
 *   - os bindings de uma QueryException (e qualquer sítio onde reapareçam);
 *   - os valores literais do SQL já interpolado que vem em texto solto
 *     (`"Erro: " . $e->getMessage()`): ficam os nomes de tabelas/colunas
 *     entre acentos graves, as palavras-chave e a pontuação, o resto vira `?`;
 *   - o valor citado nas mensagens do driver («Duplicate entry '…'»,
 *     «Incorrect … value: '…'»);
 *   - em qualquer texto: emails, IBANs, telefones +351 e números de 9 dígitos
 *     (NIF/telefone);
 *   - no contexto: os valores debaixo de chaves que só podem ser do cliente
 *     (nif, nome do titular, data de nascimento, respostas de saúde, …).
 *
 * Nomes, datas de nascimento e respostas de saúde em texto livre, fora de SQL e
 * fora destas chaves, não são detetáveis por padrão — isso continua a ser
 * responsabilidade de quem escreve o Log::, como no LF-100144.
 */
class RedactClientData implements ProcessorInterface
{
    public const REDACTED = '[redacted]';

    /** Até onde se desce em arrays/cadeias de `previous`. */
    private const MAX_DEPTH = 8;

    /**
     * Chaves de contexto cujo valor é sempre do cliente. Comparadas depois de
     * normalizar (camelCase → snake_case, minúsculas).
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
    // Valores do contexto
    // ------------------------------------------------------------------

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
            // Um modelo Eloquent no contexto seria escrito com os atributos
            // todos (o formatter usa o jsonSerialize()); passa pelo mesmo crivo.
            $value instanceof \JsonSerializable => $this->redactValue($value->jsonSerialize(), $depth + 1),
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
    // Exceções
    // ------------------------------------------------------------------

    /**
     * Uma exceção cuja cadeia não leva nada a tirar segue tal e qual — o
     * formatter escreve-a como sempre, e o canal `sentry` continua a receber o
     * objeto. Uma que leva (sempre que há uma QueryException ou PDOException
     * na cadeia) é trocada por um array com o mesmo diagnóstico: o Throwable
     * original não pode ser alterado (outro código ainda o vai ler) nem
     * clonado, e o formatter tira a mensagem dele.
     */
    private function redactThrowable(Throwable $e): Throwable|array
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

        return $needsRedaction ? $this->describeThrowable($e, $this->bindingNeedles($bindings), 0) : $e;
    }

    private function describeThrowable(Throwable $e, array $needles, int $depth): array
    {
        $described = [
            'class' => $e::class,
            'message' => $this->redactThrowableMessage($e, $needles),
            'code' => $e->getCode(),
        ];

        if ($e instanceof QueryException) {
            $described['connection'] = $e->getConnectionName();
            $described['sql'] = $this->redactLiteralsInSql((string) $e->getSql());
        }
        if ($e instanceof PDOException && is_array($e->errorInfo ?? null)) {
            $described['sqlstate'] = $e->errorInfo[0] ?? null;
            $described['driver_code'] = $e->errorInfo[1] ?? null;
        }

        $described['file'] = $e->getFile().':'.$e->getLine();
        $described['trace'] = $this->traceWithoutArguments($e);

        if ($e->getPrevious() !== null && $depth < self::MAX_DEPTH) {
            $described['previous'] = $this->describeThrowable($e->getPrevious(), $needles, $depth + 1);
        }

        return $described;
    }

    private function redactThrowableMessage(Throwable $e, array $needles): string
    {
        if ($e instanceof QueryException) {
            // Reconstruída a partir das peças, em vez de adivinhar onde acabam
            // os valores no SQL interpolado: a do driver, e o SQL com `?`.
            $driver = $e->getPrevious()?->getMessage() ?? '';

            return $this->redactString(
                $this->removeNeedles($driver, $needles)
                .' (Connection: '.$e->getConnectionName()
                .', SQL: '.$this->redactLiteralsInSql((string) $e->getSql()).')'
            );
        }

        return $this->redactString($this->removeNeedles($e->getMessage(), $needles));
    }

    /** O mesmo que getTraceAsString(), sem os argumentos de cada chamada. */
    private function traceWithoutArguments(Throwable $e): string
    {
        $lines = [];
        foreach ($e->getTrace() as $i => $frame) {
            $where = isset($frame['file']) ? $frame['file'].'('.($frame['line'] ?? '?').')' : '[internal function]';
            $call = ($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? '');
            $lines[] = '#'.$i.' '.$where.': '.$call.'()';
        }
        $lines[] = '#'.count($lines).' {main}';

        return $this->redactString(implode("\n", $lines));
    }

    /** Os bindings como texto, para os apagar onde quer que reapareçam. */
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
            // Valores curtos (0, 1, «vp») são flags e ids: tirá-los daria cabo
            // da mensagem inteira sem proteger ninguém.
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
    // Texto
    // ------------------------------------------------------------------

    public function redactString(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        // SQL já interpolado (o formato da QueryException: «… (Connection: x,
        // SQL: …)»). Tudo o que vem a seguir a «SQL: » passa pelo tokenizador.
        if (preg_match('/\bSQL: /', $text, $m, PREG_OFFSET_CAPTURE)) {
            $offset = $m[0][1] + strlen('SQL: ');
            $text = substr($text, 0, $offset).$this->redactInterpolatedSql(substr($text, $offset));
        }

        // Valores citados pelo driver MySQL/MariaDB.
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

    /** Padrões que são do cliente em qualquer texto. */
    private function redactPatterns(string $text): string
    {
        return (string) preg_replace(
            [
                '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',          // email
                '/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){3,7}(?:[ ]?[A-Z0-9]{1,3})?\b/', // IBAN
                '/(?:\+|00)351[ ]?\d{3}[ ]?\d{3}[ ]?\d{3}\b/',          // telefone +351
                '/(?<![A-Za-z0-9])\d{3}[ ]\d{3}[ ]\d{3}(?![A-Za-z0-9])/', // 912 345 678
                '/(?<![A-Za-z0-9])\d{9}(?![A-Za-z0-9])/',               // NIF / telefone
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
     * SQL com os valores já lá dentro e SEM aspas (QueryException usa
     * Str::replaceArray, que cola o valor tal e qual): não há forma segura de
     * saber onde acaba um valor, por isso guarda-se só o que se sabe que não é
     * dado — identificadores entre acentos graves, palavras-chave SQL,
     * pontuação e `?` — e cada sequência de outra coisa vira um `?`.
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
            // `db`.`tabela` — o ponto entre dois identificadores.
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

    /** No SQL com `?` (getSql()), só os literais que lá estejam escritos à mão. */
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

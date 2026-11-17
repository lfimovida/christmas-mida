<?php

namespace Tests\Concerns;

trait ControlsMidaRetentionEnvironment
{
    private ?array $retentionFlagEnvironment = null;

    protected function setRetentionPurgeEnvironment(?string $value): void
    {
        $key = 'MIDA_RETENTION_PURGE_ENABLED';
        // Laravel's immutable Dotenv repository cannot overwrite an exported
        // false. Control every reader explicitly and restore the caller's state.
        $this->retentionFlagEnvironment ??= [
            'process' => getenv($key),
            'env_exists' => array_key_exists($key, $_ENV),
            'env' => $_ENV[$key] ?? null,
            'server_exists' => array_key_exists($key, $_SERVER),
            'server' => $_SERVER[$key] ?? null,
        ];
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        } else {
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    protected function restoreRetentionPurgeEnvironment(): void
    {
        if ($this->retentionFlagEnvironment === null) {
            return;
        }
        $key = 'MIDA_RETENTION_PURGE_ENABLED';
        $saved = $this->retentionFlagEnvironment;
        putenv($saved['process'] === false ? $key : $key.'='.$saved['process']);
        if ($saved['env_exists']) {
            $_ENV[$key] = $saved['env'];
        } else {
            unset($_ENV[$key]);
        }
        if ($saved['server_exists']) {
            $_SERVER[$key] = $saved['server'];
        } else {
            unset($_SERVER[$key]);
        }
        $this->retentionFlagEnvironment = null;
    }
}

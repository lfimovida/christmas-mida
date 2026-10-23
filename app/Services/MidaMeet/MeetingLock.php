<?php

namespace App\Services\MidaMeet;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Bounded per-meeting mutex that also works when mida_* uses MyISAM. */
final class MeetingLock
{
    private static array $held = [];

    private bool $released = false;

    private function __construct(private readonly string $name, private readonly int $pdoId) {}

    public static function acquire(int|string $meeting, int $seconds = 5): self
    {
        $name = 'lf:mida-meet:'.$meeting;
        $connection = DB::connection();
        $pdoId = spl_object_id($connection->getPdo());
        if (isset(self::$held[$name])) {
            if (self::$held[$name]['pdo'] !== $pdoId) {
                throw new RuntimeException('meeting lock connection changed');
            }
            self::$held[$name]['depth']++;

            return new self($name, $pdoId);
        }
        if (DB::getDriverName() !== 'mysql') {
            throw new RuntimeException('Mida meeting locking requires MySQL');
        }
        if (DB::getDriverName() === 'mysql') {
            $ok = DB::selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, max(0, $seconds)]);
            if ((int) ($ok->acquired ?? 0) !== 1) {
                throw new RuntimeException('meeting lock timeout');
            }
        }
        $property = new \ReflectionProperty($connection, 'reconnector');
        $property->setAccessible(true);
        $originalReconnector = $property->getValue($connection);
        $connection->setReconnector(function () use ($name): void {
            throw new RuntimeException('meeting lock connection lost: '.$name);
        });
        self::$held[$name] = ['depth' => 1, 'pdo' => $pdoId, 'connection' => $connection, 'reconnector' => $originalReconnector];

        return new self($name, $pdoId);
    }

    public static function run(int|string $meeting, callable $callback, int $seconds = 5): mixed
    {
        $lock = self::acquire($meeting, $seconds);
        try {
            $lock->assertConnection();
            $result = $callback();
            $lock->assertConnection();

            return $result;
        } finally {
            $lock->release();
        }
    }

    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        if (! isset(self::$held[$this->name])) {
            return;
        }
        if (spl_object_id(DB::connection()->getPdo()) !== $this->pdoId) {
            $held = self::$held[$this->name];
            unset(self::$held[$this->name]);
            try {
                $held['connection']->setReconnector($held['reconnector']);
            } catch (\Throwable) {
            }
            throw new RuntimeException('meeting lock connection changed');
        }
        if (--self::$held[$this->name]['depth'] > 0) {
            return;
        }
        $held = self::$held[$this->name];
        unset(self::$held[$this->name]);
        $held['connection']->setReconnector($held['reconnector']);
        if (DB::getDriverName() === 'mysql') {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$this->name]);
        }
    }

    public function assertConnection(): void
    {
        if (! isset(self::$held[$this->name]) || self::$held[$this->name]['pdo'] !== spl_object_id(DB::connection()->getPdo())) {
            throw new RuntimeException('meeting lock connection changed');
        }
    }

    public function __destruct()
    {
        try {
            $this->release();
        } catch (\Throwable) {
        }
    }
}

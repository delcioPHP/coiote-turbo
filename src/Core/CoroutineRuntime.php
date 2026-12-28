<?php
namespace Cabanga\CoioteTurbo\Core;

use Closure;
use Swoole\Coroutine;
use Swoole\Runtime;
use Throwable;

/**
 * A Swoole built with --enable-swoole-pgsql replaces the pdo_pgsql driver, and that
 * driver only works inside a coroutine with its hook enabled. Anywhere else it fails
 * with "could not send startup packet: Resource temporarily unavailable".
 */
class CoroutineRuntime
{
    public static function hasPgsqlHook(): bool
    {
        return defined('SWOOLE_HOOK_PDO_PGSQL');
    }

    /**
     * Turns the configured value (int, numeric string or "SWOOLE_HOOK_*" names
     * joined by "|") into hook flags, always including the PostgreSQL hook if present.
     */
    public static function hookFlags(mixed $configured): int
    {
        $flags = 0;

        if (is_numeric($configured)) {
            $flags = (int) $configured;
        } elseif (is_string($configured)) {
            foreach (explode('|', $configured) as $name) {
                $name = trim($name);
                if (str_starts_with($name, 'SWOOLE_HOOK_') && defined($name)) {
                    $flags |= constant($name);
                }
            }
        }

        return self::hasPgsqlHook() ? $flags | constant('SWOOLE_HOOK_PDO_PGSQL') : $flags;
    }

    /**
     * Runs the callback where PostgreSQL connections work (used by CLI processes).
     */
    public static function run(Closure $callback): mixed
    {
        if (! self::hasPgsqlHook() || Coroutine::getCid() > 0) {
            return $callback();
        }

        Runtime::enableCoroutine(constant('SWOOLE_HOOK_PDO_PGSQL'));

        $result = null;
        $error = null;

        Coroutine\run(function () use ($callback, &$result, &$error) {
            try {
                $result = $callback();
            } catch (Throwable $e) {
                $error = $e;
            }
        });

        if ($error !== null) {
            throw $error;
        }

        return $result;
    }
}

<?php
namespace Cabanga\CoioteTurbo\Core;

use Illuminate\Contracts\Foundation\Application;
use PDO;
use Throwable;

class DatabaseGuard
{
    /**
     * Rolls back anything a request left open, so the next request handled by this
     * worker never inherits a transaction. A connection that cannot roll back is purged.
     */
    public static function reset(Application $app): void
    {
        if (! $app->resolved('db')) {
            return;
        }

        $db = $app['db'];

        foreach ($db->getConnections() as $name => $connection) {
            try {
                if ($connection->transactionLevel() > 0) {
                    $connection->rollBack(0);
                }

                $pdo = $connection->getRawPdo();
                if ($pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (Throwable $e) {
                $db->purge($name);
                $app['log']->warning("Purged database connection '{$name}' after a failed rollback.", [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}

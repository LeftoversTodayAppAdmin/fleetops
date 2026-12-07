<?php

namespace Fleetbase\FleetOps\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;

/**
 * Retry and report write conflicts on hot rows (orders, drivers, vehicles).
 *
 * On a multi-writer database (MariaDB Galera, Percona XtraDB Cluster) two
 * app servers that update the same row at the same moment make the later
 * commit fail with a deadlock (1213, SQLSTATE 40001). MySQL's own deadlocks
 * look the same. Running the write again is safe and almost always succeeds,
 * so these paths retry it, and when it still fails the client gets a short
 * retryable 503 instead of a 500 with the SQL text.
 */
class WriteConflict
{
    use DetectsConcurrencyErrors;

    /**
     * How many times a conflicting write is tried in total.
     */
    public const ATTEMPTS = 3;

    /**
     * Run $callback in a transaction on the first model's connection and
     * retry it on a deadlock.
     *
     * Eloquent marks a model clean as soon as its UPDATE statement runs, so
     * when the commit then fails, a retried update() would see nothing dirty
     * and silently write nothing. Each attempt therefore starts from the
     * attributes the models had before the first one.
     *
     * @param Model[] $models the models the callback writes; the first one picks the connection
     */
    public static function transaction(array $models, \Closure $callback, int $attempts = self::ATTEMPTS): mixed
    {
        $snapshots = array_map(fn (Model $model) => [$model, $model->getAttributes(), $model->getRawOriginal()], $models);

        return $models[0]->getConnection()->transaction(function () use ($snapshots, $callback) {
            foreach ($snapshots as [$model, $attributes, $original]) {
                $model->setRawAttributes($original, true);
                $model->setRawAttributes($attributes);
            }

            return $callback();
        }, attempts: $attempts);
    }

    /**
     * Run $callback in a transaction that is committed here, and run it again
     * from a clean connection when the commit or a statement loses a write
     * conflict (dispatch-fleetbase #85).
     *
     * Laravel's own `transaction($callback, $attempts)` retries a failed
     * COMMIT without rolling back first. On a Galera node the failed COMMIT
     * can leave the PDO connection inside the transaction, and the next
     * attempt then dies with "There is already an active transaction". Here
     * every failed attempt is rolled back before the next one starts, a
     * transaction left open by an earlier failure is rolled back before the
     * first, and that "already an active transaction" error counts as a
     * conflict that one more attempt can fix.
     *
     * Inside a transaction the caller already owns, the callback runs once
     * and a conflict goes back to the caller, who owns the retry.
     *
     * The callback must have no side effects outside the database.
     */
    public static function retry(ConnectionInterface $connection, \Closure $callback, int $attempts = self::ATTEMPTS): mixed
    {
        if ($connection->transactionLevel() > 0) {
            return $connection->transaction($callback);
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                static::rollBackOpenTransaction($connection);
                $connection->beginTransaction();

                try {
                    $result = $callback();
                    $connection->commit();

                    return $result;
                } catch (\Throwable $e) {
                    static::rollBackOpenTransaction($connection);

                    throw $e;
                }
            } catch (\Throwable $e) {
                if ($attempt >= $attempts || !(static::isConflict($e) || static::isStaleTransaction($e))) {
                    throw $e;
                }

                // A short, uneven pause so two servers that just collided do
                // not collide again at the same instant.
                usleep(random_int(5_000, 25_000) * $attempt);
            }
        }
    }

    /**
     * Whether $exception is PDO refusing to begin a transaction because the
     * connection still believes one is open.
     */
    public static function isStaleTransaction(\Throwable $exception): bool
    {
        return str_contains($exception->getMessage(), 'There is already an active transaction');
    }

    /**
     * Roll back whatever transaction the connection or its PDO still holds
     * and reset Laravel's transaction counter. Never throws: a connection
     * that is gone has nothing left to roll back.
     */
    protected static function rollBackOpenTransaction(ConnectionInterface $connection): void
    {
        try {
            $connection->rollBack(0);
            $pdo = $connection->getPdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (\Throwable) {
            // nothing more can be done for this connection
        }
    }

    /**
     * Whether $exception is a deadlock or write conflict that a retry can fix.
     */
    public static function isConflict(\Throwable $exception): bool
    {
        return (new static())->causedByConcurrencyError($exception);
    }

    /**
     * The response for a write that still conflicted after every attempt:
     * 503 with Retry-After, which HTTP clients treat as
     * "try again", and no SQL in the body.
     */
    public static function response(string $resource = 'record'): JsonResponse
    {
        return new JsonResponse(
            ['error' => 'The ' . $resource . ' was being changed by another request. Please retry.'],
            503,
            ['Retry-After' => '1']
        );
    }
}

<?php

namespace Fleetbase\FleetOps\Support;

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

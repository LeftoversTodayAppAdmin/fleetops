<?php

use Fleetbase\FleetOps\Support\WriteConflict;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;

// A plain Eloquent model on a real sqlite table, so the retry runs real
// transactions and real UPDATE statements.
class WriteConflictTestRow extends Model
{
    protected $table    = 'write_conflict_rows';
    protected $guarded  = [];
    public $timestamps  = false;
}

function write_conflict_connection(): SQLiteConnection
{
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
    $resolver   = new ConnectionResolver(['default' => $connection, 'mysql' => $connection]);
    $resolver->setDefaultConnection('mysql');
    Model::setConnectionResolver($resolver);
    $connection->getSchemaBuilder()->create('write_conflict_rows', function ($table) {
        $table->increments('id');
        $table->string('status');
    });
    $connection->table('write_conflict_rows')->insert(['id' => 1, 'status' => 'created']);

    return $connection;
}

// What a Galera node throws when another node committed the same row first.
function write_conflict_exception(string $message = 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', string $code = '40001'): QueryException
{
    $pdo = new PDOException($message);
    (new ReflectionProperty(PDOException::class, 'code'))->setValue($pdo, $code);

    return new QueryException('mysql', 'update `write_conflict_rows` set `status` = ?', [], $pdo);
}

test('a conflict after the update statement ran is retried and the retry really writes the row', function () {
    $connection = write_conflict_connection();
    $row        = WriteConflictTestRow::find(1);
    $attempts   = 0;

    WriteConflict::transaction([$row], function () use ($row, &$attempts) {
        $attempts++;
        $row->update(['status' => 'dispatched']);
        if ($attempts === 1) {
            // The statement ran and Eloquent marked the model clean, then the
            // commit lost the conflict and the transaction was rolled back.
            throw write_conflict_exception();
        }
    });

    expect($attempts)->toBe(2)
        ->and($connection->table('write_conflict_rows')->value('status'))->toBe('dispatched')
        ->and($row->status)->toBe('dispatched')
        ->and($row->isDirty())->toBeFalse();
});

test('a conflict that persists is thrown after three attempts and nothing is written', function () {
    $connection = write_conflict_connection();
    $row        = WriteConflictTestRow::find(1);
    $attempts   = 0;

    expect(function () use ($row, &$attempts) {
        WriteConflict::transaction([$row], function () use ($row, &$attempts) {
            $attempts++;
            $row->update(['status' => 'dispatched']);

            throw write_conflict_exception();
        });
    })->toThrow(QueryException::class);

    expect($attempts)->toBe(WriteConflict::ATTEMPTS)
        ->and(WriteConflict::ATTEMPTS)->toBe(3)
        ->and($connection->table('write_conflict_rows')->value('status'))->toBe('created');
});

test('other database errors are not retried', function () {
    write_conflict_connection();
    $row      = WriteConflictTestRow::find(1);
    $attempts = 0;

    expect(function () use ($row, &$attempts) {
        WriteConflict::transaction([$row], function () use (&$attempts) {
            $attempts++;

            throw write_conflict_exception("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'x'", '42S22');
        });
    })->toThrow(QueryException::class);

    expect($attempts)->toBe(1);
});

test('write conflicts are recognised by sqlstate and by the galera message', function () {
    expect(WriteConflict::isConflict(write_conflict_exception()))->toBeTrue()
        ->and(WriteConflict::isConflict(write_conflict_exception('WSREP detected deadlock/conflict and aborted the transaction. Try restarting the transaction', 'HY000')))->toBeTrue()
        ->and(WriteConflict::isConflict(write_conflict_exception("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'x'", '42S22')))->toBeFalse()
        ->and(WriteConflict::isConflict(new RuntimeException('timeout')))->toBeFalse();
});

test('the conflict response is a short retryable 503', function () {
    $response = WriteConflict::response('driver');

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('1')
        ->and($response->getData(true))->toBe(['error' => 'The driver was being changed by another request. Please retry.']);
});

// A PDO whose COMMIT loses a write conflict, like a Galera node that fails
// certification (dispatch-fleetbase #85). With $commitRollsBack off the
// failed COMMIT leaves the transaction open, which is the state Laravel's own
// COMMIT-time retry then trips over with "There is already an active transaction".
class WriteConflictFlakyPdo extends PDO
{
    public int $commitConflicts    = 0;
    public bool $commitRollsBack   = false;

    public function commit(): bool
    {
        if ($this->commitConflicts > 0) {
            $this->commitConflicts--;
            if ($this->commitRollsBack) {
                parent::rollBack();
            }
            $e = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            (new ReflectionProperty(PDOException::class, 'code'))->setValue($e, '40001');

            throw $e;
        }

        return parent::commit();
    }
}

function write_conflict_flaky(int $commitConflicts, bool $commitRollsBack = false): array
{
    $pdo                  = new WriteConflictFlakyPdo('sqlite::memory:');
    $pdo->commitConflicts = $commitConflicts;
    $pdo->commitRollsBack = $commitRollsBack;
    $connection           = new SQLiteConnection($pdo);
    $connection->getSchemaBuilder()->create('write_conflict_log', function ($table) {
        $table->increments('id');
        $table->string('note')->nullable();
    });

    return [$connection, $pdo];
}

test('a commit that loses the conflict is rolled back and retried, whether or not the server already rolled it back', function (bool $commitRollsBack) {
    [$connection, $pdo] = write_conflict_flaky(1, $commitRollsBack);
    $attempts           = 0;

    $result = WriteConflict::retry($connection, function () use ($connection, &$attempts) {
        $attempts++;
        $connection->table('write_conflict_log')->insert(['note' => 'x']);

        return 'done';
    });

    // One row: the first attempt's insert was rolled back, not kept.
    expect($result)->toBe('done')
        ->and($attempts)->toBe(2)
        ->and($connection->table('write_conflict_log')->count())->toBe(1)
        ->and($pdo->inTransaction())->toBeFalse()
        ->and($connection->transactionLevel())->toBe(0);
})->with(['server left it open' => [false], 'server rolled it back' => [true]]);

test("laravel's own commit-time retry fails on the open transaction a lost commit leaves behind", function () {
    [$connection] = write_conflict_flaky(1);

    expect(fn () => $connection->transaction(fn () => $connection->table('write_conflict_log')->insert(['note' => 'x']), 3))
        ->toThrow(PDOException::class, 'There is already an active transaction');
});

test('a commit conflict that persists is thrown after three attempts with nothing written and no open transaction', function () {
    [$connection, $pdo] = write_conflict_flaky(10);
    $attempts           = 0;

    expect(function () use ($connection, &$attempts) {
        WriteConflict::retry($connection, function () use ($connection, &$attempts) {
            $attempts++;
            $connection->table('write_conflict_log')->insert(['note' => 'x']);
        });
    })->toThrow(PDOException::class, '1213');

    expect($attempts)->toBe(WriteConflict::ATTEMPTS)
        ->and($connection->table('write_conflict_log')->count())->toBe(0)
        ->and($pdo->inTransaction())->toBeFalse()
        ->and($connection->transactionLevel())->toBe(0);
});

test('a transaction left open by an earlier failure is rolled back and the write goes through', function () {
    [$connection, $pdo] = write_conflict_flaky(0);
    $pdo->beginTransaction();
    $attempts = 0;

    WriteConflict::retry($connection, function () use ($connection, &$attempts) {
        $attempts++;
        $connection->table('write_conflict_log')->insert(['note' => 'x']);
    });

    expect($attempts)->toBe(1)
        ->and($connection->table('write_conflict_log')->count())->toBe(1)
        ->and($pdo->inTransaction())->toBeFalse();
});

test('other errors are rolled back and not retried', function () {
    [$connection, $pdo] = write_conflict_flaky(0);
    $attempts           = 0;

    expect(function () use ($connection, &$attempts) {
        WriteConflict::retry($connection, function () use ($connection, &$attempts) {
            $attempts++;
            $connection->table('write_conflict_log')->insert(['note' => 'x']);

            throw new RuntimeException('not a conflict');
        });
    })->toThrow(RuntimeException::class, 'not a conflict');

    expect($attempts)->toBe(1)
        ->and($connection->table('write_conflict_log')->count())->toBe(0)
        ->and($pdo->inTransaction())->toBeFalse();
});

test('inside a caller transaction the write runs once and a conflict goes to the caller', function () {
    [$connection] = write_conflict_flaky(0);
    $attempts     = 0;

    $connection->beginTransaction();
    expect(function () use ($connection, &$attempts) {
        WriteConflict::retry($connection, function () use (&$attempts) {
            $attempts++;

            throw write_conflict_exception();
        });
    })->toThrow(Illuminate\Database\DeadlockException::class);

    expect($attempts)->toBe(1)
        ->and($connection->transactionLevel())->toBe(1);
    $connection->rollBack();
});

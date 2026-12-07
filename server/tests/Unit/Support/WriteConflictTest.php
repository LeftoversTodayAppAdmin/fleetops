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

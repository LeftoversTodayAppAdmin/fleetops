<?php

use Fleetbase\FleetOps\Events\DriverLocationChanged;
use Fleetbase\FleetOps\Events\VehicleLocationChanged;
use Fleetbase\FleetOps\Http\Controllers\Api\v1\PositionController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * POST /v1/positions/bulk against a real MySQL or MariaDB schema (spatial
 * columns, INSERT IGNORE, the grouped CASE update). Point the default
 * connection at a scratch database: every test drops and recreates the tables
 * it uses.
 */
uses(Tests\TestCase::class);

const BULK_ORG   = '00000000-0000-4000-8000-0000000000c1';
const BULK_OTHER = '00000000-0000-4000-8000-0000000000c2';

function bulkSchema(): void
{
    foreach (['positions', 'drivers', 'vehicles', 'users', 'orders'] as $table) {
        Schema::dropIfExists($table);
    }
    Schema::create('users', function (Blueprint $t) {
        $t->increments('id');
        $t->char('uuid', 36)->unique();
        $t->string('public_id')->nullable();
        $t->char('company_uuid', 36)->nullable();
        $t->string('name')->nullable();
        $t->string('phone')->nullable();
        $t->string('email')->nullable();
        // read by the User model's default select when a driver is loaded
        $t->char('avatar_uuid', 36)->nullable();
        $t->string('timezone')->nullable();
        $t->string('type')->nullable();
        $t->string('status')->nullable();
        $t->timestamp('last_login')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('vehicles', function (Blueprint $t) {
        $t->increments('id');
        $t->char('uuid', 36)->unique();
        $t->string('public_id')->nullable();
        $t->char('company_uuid', 36)->nullable();
        $t->point('location')->nullable();
        $t->string('heading')->nullable();
        $t->string('speed')->nullable();
        $t->string('altitude')->nullable();
        $t->boolean('online')->default(false);
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('drivers', function (Blueprint $t) {
        $t->increments('id');
        $t->char('uuid', 36)->unique();
        $t->string('public_id')->nullable();
        $t->char('company_uuid', 36)->nullable();
        $t->char('user_uuid', 36)->nullable();
        $t->char('vehicle_uuid', 36)->nullable();
        $t->point('location');
        $t->string('latitude')->nullable();
        $t->string('longitude')->nullable();
        $t->string('heading')->nullable();
        $t->string('speed')->nullable();
        $t->string('altitude')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('orders', function (Blueprint $t) {
        $t->increments('id');
        $t->char('uuid', 36)->unique();
        $t->string('public_id')->nullable();
        $t->char('company_uuid', 36)->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('positions', function (Blueprint $t) {
        $t->bigIncrements('id');
        $t->string('_key')->nullable();
        $t->char('uuid', 36)->unique();
        $t->char('company_uuid', 36)->nullable();
        $t->char('order_uuid', 36)->nullable();
        $t->char('destination_uuid', 36)->nullable();
        $t->char('subject_uuid', 36)->nullable();
        $t->string('subject_type')->nullable();
        $t->point('coordinates');
        $t->string('heading')->nullable();
        $t->string('bearing')->nullable();
        $t->string('speed')->nullable();
        $t->string('altitude')->nullable();
        $t->timestamps();
        $t->softDeletes();
        $t->index(['subject_uuid', 'created_at']);
    });
}

function bulkDriver(string $n, string $company = BULK_ORG, ?string $vehicle = null): string
{
    $uuid = sprintf('00000000-0000-4000-8000-%012d', (int) $n);
    $user = sprintf('00000000-0000-4000-9000-%012d', (int) $n);
    DB::table('users')->insert(['uuid' => $user, 'company_uuid' => $company, 'name' => "Driver $n"]);
    DB::table('drivers')->insert([
        'uuid' => $uuid, 'public_id' => "driver_t$n", 'company_uuid' => $company, 'user_uuid' => $user,
        'vehicle_uuid' => $vehicle, 'location' => DB::raw("ST_PointFromText('POINT(0 0)', 0)"),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return $uuid;
}

function bulkPoint(string $driver, int $secondsAgo, float $lat, float $lng, array $extra = []): array
{
    return [
        'id' => (string) Str::uuid(), 'driver' => $driver, 'latitude' => $lat, 'longitude' => $lng,
        'heading' => 90, 'speed' => 5, 'altitude' => null,
        'captured_at' => now('UTC')->subSeconds($secondsAgo)->toIso8601ZuluString(),
        ...$extra,
    ];
}

function bulkCall(array $points, ?bool $broadcast = null): Illuminate\Http\JsonResponse
{
    session(['company' => BULK_ORG]);
    $body = ['points' => $points] + ($broadcast === null ? [] : ['broadcast' => $broadcast]);

    return app(PositionController::class)->bulk(Request::create('/v1/positions/bulk', 'POST', $body));
}

function bulkLocation(string $table, string $uuid): string
{
    return (string) DB::table($table)->where('uuid', $uuid)->value(DB::raw("CONCAT(CAST(ST_Y(location) AS DECIMAL(10,6)), ' ', CAST(ST_X(location) AS DECIMAL(10,6)))"));
}

beforeEach(function () {
    config(['api.cache.enabled' => false]);
    bulkSchema();
    Event::fake([DriverLocationChanged::class, VehicleLocationChanged::class]);
});

test('stores points, moves each driver to its newest point and its vehicle with it', function () {
    DB::table('vehicles')->insert(['uuid' => $v = '00000000-0000-4000-a000-000000000001', 'company_uuid' => BULK_ORG, 'location' => DB::raw("ST_PointFromText('POINT(0 0)', 0)")]);
    $d1 = bulkDriver('1', BULK_ORG, $v);
    $d2 = bulkDriver('2');

    $res = bulkCall([
        bulkPoint('driver_t1', 120, 47.601, -122.301),
        bulkPoint('driver_t1', 60, 47.602, -122.302),
        bulkPoint($d2, 60, 47.611, -122.311),
    ])->getData(true);

    expect($res)->toMatchArray(['inserted' => 3, 'duplicates' => 0, 'drivers_updated' => 2, 'vehicles_updated' => 1, 'rejected' => []])
        ->and(bulkLocation('drivers', $d1))->toBe('47.602000 -122.302000')
        ->and(bulkLocation('vehicles', $v))->toBe('47.602000 -122.302000')
        ->and(bulkLocation('drivers', $d2))->toBe('47.611000 -122.311000')
        ->and(DB::table('positions')->where('subject_uuid', $v)->count())->toBe(0);
    Event::assertDispatchedTimes(DriverLocationChanged::class, 2);
    Event::assertDispatchedTimes(VehicleLocationChanged::class, 1);
});

test('a replayed batch inserts nothing, moves nobody and broadcasts nothing', function () {
    bulkDriver('1');
    $points = [bulkPoint('driver_t1', 60, 47.6, -122.3), bulkPoint('driver_t1', 30, 47.61, -122.31)];
    bulkCall($points);
    Event::fake([DriverLocationChanged::class, VehicleLocationChanged::class]);

    expect(bulkCall($points)->getData(true))->toMatchArray(['inserted' => 0, 'duplicates' => 2, 'drivers_updated' => 0])
        ->and(DB::table('positions')->count())->toBe(2);
    Event::assertNotDispatched(DriverLocationChanged::class);
});

test('an older batch never moves a driver back', function () {
    $d1 = bulkDriver('1');
    bulkCall([bulkPoint('driver_t1', 60, 47.6, -122.3)]);
    // a newer position from elsewhere, as track writes it
    DB::table('positions')->insert(['uuid' => (string) Str::uuid(), 'subject_uuid' => $d1, 'coordinates' => DB::raw("ST_PointFromText('POINT(-122.4 47.7)', 0)"), 'created_at' => now('UTC')->subSeconds(10), 'updated_at' => now()]);
    DB::table('drivers')->where('uuid', $d1)->update(['location' => DB::raw("ST_PointFromText('POINT(-122.4 47.7)', 0)")]);

    $res = bulkCall([bulkPoint('driver_t1', 30, 47.5, -122.5)])->getData(true);

    expect($res)->toMatchArray(['inserted' => 1, 'drivers_updated' => 0])
        ->and(bulkLocation('drivers', $d1))->toBe('47.700000 -122.400000');
});

test('drivers of another organization and unknown drivers are rejected and not written', function () {
    $other = bulkDriver('9', BULK_OTHER);
    $res   = bulkCall([bulkPoint('driver_t9', 10, 47.6, -122.3), bulkPoint('driver_nobody', 10, 47.6, -122.3)])->getData(true);

    expect($res['inserted'])->toBe(0)
        ->and(array_column($res['rejected'], 'reason'))->toBe(['unknown_driver', 'unknown_driver'])
        ->and(bulkLocation('drivers', $other))->toBe('0.000000 0.000000')
        ->and(DB::table('positions')->count())->toBe(0);
});

test('a failure inside the transaction writes nothing and broadcasts nothing', function () {
    bulkDriver('1');
    $points = array_map(fn ($i) => bulkPoint('driver_t1', 700 - $i, 47.6, -122.3), range(0, 599));
    $points[550]['id'] = 'eeeeeeee-0000-4000-8000-000000000550';
    DB::unprepared("CREATE TRIGGER bulk_test_fail BEFORE INSERT ON positions FOR EACH ROW BEGIN IF NEW.uuid = 'eeeeeeee-0000-4000-8000-000000000550' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced'; END IF; END");

    try {
        expect(fn () => bulkCall($points))->toThrow(Illuminate\Database\QueryException::class);
    } finally {
        DB::unprepared('DROP TRIGGER IF EXISTS bulk_test_fail');
    }

    expect(DB::table('positions')->count())->toBe(0);
    Event::assertNotDispatched(DriverLocationChanged::class);
});

test('broadcast false moves the driver without an event', function () {
    bulkDriver('1');
    expect(bulkCall([bulkPoint('driver_t1', 5, 47.6, -122.3)], false)->getData(true)['drivers_updated'])->toBe(1);
    Event::assertNotDispatched(DriverLocationChanged::class);
});

test('validation: more than 2000 points, a bad id, coordinates out of range, a bad time', function (array $body) {
    session(['company' => BULK_ORG]);
    $res = app(PositionController::class)->bulk(Request::create('/v1/positions/bulk', 'POST', $body));

    expect($res->getStatusCode())->toBe(422)
        ->and(DB::table('positions')->count())->toBe(0);
})->with([
    'over the cap'     => [['points' => array_fill(0, 2001, ['id' => '00000000-0000-4000-8000-000000000001', 'driver' => 'd', 'latitude' => 1, 'longitude' => 1, 'captured_at' => '2026-10-06T10:00:00Z'])]],
    'bad id'           => [['points' => [['id' => 'nope', 'driver' => 'd', 'latitude' => 1, 'longitude' => 1, 'captured_at' => '2026-10-06T10:00:00Z']]]],
    'latitude 91'      => [['points' => [['id' => '00000000-0000-4000-8000-000000000001', 'driver' => 'd', 'latitude' => 91, 'longitude' => 1, 'captured_at' => '2026-10-06T10:00:00Z']]]],
    'time not iso8601' => [['points' => [['id' => '00000000-0000-4000-8000-000000000001', 'driver' => 'd', 'latitude' => 1, 'longitude' => 1, 'captured_at' => 'yesterday']]]],
]);

test('exactly 2000 points are accepted', function () {
    bulkDriver('1');
    $points = array_map(fn ($i) => bulkPoint('driver_t1', 4000 - $i, 47.6, -122.3), range(0, 1999));

    expect(bulkCall($points, false)->getData(true)['inserted'])->toBe(2000);
});

// A connection whose COMMIT loses a write conflict, like a Galera node that
// fails certification, for the first $conflicts commits (dispatch-fleetbase
// #85). The failed COMMIT leaves the transaction open on the connection,
// which is the state that makes Laravel's own COMMIT-time retry die with
// "There is already an active transaction".
class BulkFlakyCommitPdo extends PDO
{
    public int $conflicts = 0;
    public int $commits   = 0;

    public function commit(): bool
    {
        $this->commits++;
        if ($this->commits <= $this->conflicts) {
            $e = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            (new ReflectionProperty(PDOException::class, 'code'))->setValue($e, '40001');

            throw $e;
        }

        return parent::commit();
    }
}

function bulkFlakyCommit(int $conflicts): BulkFlakyCommitPdo
{
    $config = DB::connection()->getConfig();
    $pdo    = new BulkFlakyCommitPdo("mysql:host={$config['host']};port={$config['port']};dbname={$config['database']};charset=utf8mb4", $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->conflicts = $conflicts;
    DB::connection()->setPdo($pdo);
    DB::connection()->setReadPdo($pdo);

    return $pdo;
}

afterEach(fn () => DB::purge());

test('a commit that loses a write conflict is rolled back and retried, and the batch lands once', function () {
    $d1  = bulkDriver('1');
    $pdo = bulkFlakyCommit(2);

    $res = bulkCall([bulkPoint('driver_t1', 60, 47.6, -122.3), bulkPoint('driver_t1', 30, 47.61, -122.31)]);

    expect($res->getStatusCode())->toBe(200)
        ->and($pdo->commits)->toBe(3)
        ->and($res->getData(true))->toMatchArray(['inserted' => 2, 'duplicates' => 0, 'drivers_updated' => 1])
        ->and(DB::table('positions')->count())->toBe(2)
        ->and(bulkLocation('drivers', $d1))->toBe('47.610000 -122.310000')
        ->and(DB::transactionLevel())->toBe(0);
    Event::assertDispatchedTimes(DriverLocationChanged::class, 1);
});

test('a write conflict that persists answers 503 with Retry-After, writes nothing and broadcasts nothing', function () {
    $d1  = bulkDriver('1');
    $pdo = bulkFlakyCommit(99);

    $res = bulkCall([bulkPoint('driver_t1', 60, 47.6, -122.3)]);

    expect($res->getStatusCode())->toBe(503)
        ->and($res->headers->get('Retry-After'))->toBe('1')
        ->and($res->getContent())->not->toContain('SQL')
        ->and($pdo->commits)->toBe(3)
        ->and(DB::transactionLevel())->toBe(0);
    DB::purge();
    expect(DB::table('positions')->count())->toBe(0)
        ->and(bulkLocation('drivers', $d1))->toBe('0.000000 0.000000');
    Event::assertNotDispatched(DriverLocationChanged::class);
});

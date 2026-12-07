<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Events\DriverLocationChanged;
use Fleetbase\FleetOps\Events\VehicleLocationChanged;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Position;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\FleetOps\Support\WriteConflict;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Bulk driver position ingest.
 *
 * A client that buffers driver locations (for example a server that receives
 * phone pings) sends them here in one request instead of one `track` call per
 * ping. Everything is written in a single transaction:
 *
 *  - one `positions` row per point, keyed by the client point id (so a replayed
 *    batch inserts nothing),
 *  - the newest point per driver becomes `drivers.location`, unless a newer
 *    position is already stored for that driver,
 *  - the driver's vehicle location follows the driver (no vehicle positions rows).
 *
 * After commit, one DriverLocationChanged (and VehicleLocationChanged) is
 * broadcast per driver that moved, when `broadcast` is true.
 *
 * Skipped on purpose: reverse geocoding, geofence detection and the current
 * order lookup. Clients keep calling `track` for points where those matter.
 */
class PositionController extends Controller
{
    /** Most points accepted in one request. */
    public const MAX_POINTS = 2000;

    /** Rows per INSERT statement. */
    public const INSERT_CHUNK = 500;

    /** Drivers (or vehicles) per grouped UPDATE statement. */
    public const UPDATE_CHUNK = 100;

    /** Validation messages returned at most. */
    protected const MAX_ERRORS = 20;

    /**
     * Store a batch of driver positions.
     *
     * Body: { points: [{ id, driver, order?, latitude, longitude, heading?, speed?, altitude?, captured_at }], broadcast?: bool }
     * Answer: { inserted, duplicates, drivers_updated, vehicles_updated, rejected: [{ id, reason }], unknown_orders: [id] }
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function bulk(Request $request)
    {
        $companyUuid = session('company');
        if (!$companyUuid) {
            return response()->json(['errors' => ['No organization for this API key.']], 401);
        }

        $points    = $request->input('points');
        $broadcast = $request->has('broadcast') ? filter_var($request->input('broadcast'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : true;
        $errors    = $this->validatePoints($points);
        if ($broadcast === null) {
            $errors[] = 'broadcast must be true or false.';
        }
        if ($errors) {
            return response()->json(['errors' => array_slice($errors, 0, static::MAX_ERRORS)], 422);
        }

        [$accepted, $rejected, $unknownOrders] = $this->resolvePoints($points, $companyUuid);

        $result = ['inserted' => 0, 'duplicates' => 0, 'drivers_updated' => 0, 'vehicles_updated' => 0, 'moved' => [], 'vehicles' => []];
        if ($accepted) {
            // Retried when the write or its COMMIT loses a write conflict (a
            // deadlock, or a Galera certification failure on a multi-writer
            // cluster). WriteConflict::retry rolls back before every new
            // attempt: Laravel's own retry after a failed COMMIT does not, and
            // the next attempt then dies with "There is already an active
            // transaction" (dispatch-fleetbase #85). The closure has no side
            // effects outside the database, so a retry starts clean.
            try {
                $result = WriteConflict::retry(DB::connection(), fn () => $this->write($accepted, $companyUuid));
            } catch (\Throwable $e) {
                if (!WriteConflict::isConflict($e) && !WriteConflict::isStaleTransaction($e)) {
                    throw $e;
                }

                // Still conflicting after every attempt: nothing was written,
                // so the client can send the same batch again (point ids make
                // a replay safe).
                return WriteConflict::response('batch');
            }
        }

        // Only after commit: a rolled back batch never reaches the console.
        if ($broadcast) {
            $this->broadcastMoved($result['moved'], $result['vehicles']);
        }
        if ($result['inserted'] > 0 || $result['moved']) {
            $this->invalidateCaches($companyUuid, !empty($result['vehicles']));
        }

        return response()->json([
            'inserted'         => $result['inserted'],
            'duplicates'       => $result['duplicates'],
            'drivers_updated'  => $result['drivers_updated'],
            'vehicles_updated' => $result['vehicles_updated'],
            'rejected'         => $rejected,
            'unknown_orders'   => $unknownOrders,
        ]);
    }

    /**
     * Check the request shape. Returns a list of messages, empty when valid.
     */
    protected function validatePoints($points): array
    {
        if (!is_array($points) || !array_is_list($points)) {
            return ['points must be an array.'];
        }
        if (count($points) > static::MAX_POINTS) {
            return ['points may not have more than ' . static::MAX_POINTS . ' items.'];
        }

        $errors = [];
        foreach ($points as $i => $point) {
            if (count($errors) >= static::MAX_ERRORS) {
                break;
            }
            $at = "points.$i";
            if (!is_array($point)) {
                $errors[] = "$at must be an object.";
                continue;
            }
            if (!is_string($point['id'] ?? null) || !Str::isUuid($point['id'])) {
                $errors[] = "$at.id must be a valid UUID.";
            }
            if (!static::isRef($point['driver'] ?? null)) {
                $errors[] = "$at.driver is required.";
            }
            if (isset($point['order']) && !static::isRef($point['order'])) {
                $errors[] = "$at.order must be an order id.";
            }
            if (!static::isNumberBetween($point['latitude'] ?? null, -90, 90)) {
                $errors[] = "$at.latitude must be a number between -90 and 90.";
            }
            if (!static::isNumberBetween($point['longitude'] ?? null, -180, 180)) {
                $errors[] = "$at.longitude must be a number between -180 and 180.";
            }
            foreach (['heading', 'speed', 'altitude'] as $field) {
                if (isset($point[$field]) && !static::isNumberBetween($point[$field], -1e9, 1e9)) {
                    $errors[] = "$at.$field must be a number or null.";
                }
            }
            if (static::parseTime($point['captured_at'] ?? null) === null) {
                $errors[] = "$at.captured_at must be an ISO 8601 date.";
            }
        }

        return $errors;
    }

    /**
     * Resolve driver and order references inside the key's organization, two
     * queries in all. Points for unknown drivers are rejected; an unknown order
     * only drops the order link, the point is still stored.
     *
     * @return array{0: array, 1: array, 2: array}
     */
    protected function resolvePoints(array $points, string $companyUuid): array
    {
        $driverRefs = array_values(array_unique(array_map(fn ($p) => (string) $p['driver'], $points)));
        $orderRefs  = array_values(array_unique(array_filter(array_map(fn ($p) => isset($p['order']) ? (string) $p['order'] : null, $points))));

        $drivers = [];
        // Same visibility as Driver's global scope (DriverScope): the driver's user must exist.
        $withUser = fn ($q) => $q->whereExists(fn ($users) => $users->select(DB::raw(1))->from('users')->whereColumn('users.uuid', 'drivers.user_uuid')->whereNull('users.deleted_at'));
        foreach ($this->lookup('drivers', $driverRefs, $companyUuid, ['uuid', 'public_id', 'vehicle_uuid'], $withUser) as $row) {
            $drivers[$row->public_id] = $row;
            $drivers[strtolower($row->uuid)] = $row;
        }
        $orders = [];
        foreach ($orderRefs ? $this->lookup('orders', $orderRefs, $companyUuid, ['uuid', 'public_id']) : [] as $row) {
            $orders[$row->public_id] = $row->uuid;
            $orders[strtolower($row->uuid)] = $row->uuid;
        }

        $now                                  = Carbon::now('UTC');
        [$accepted, $rejected, $unknownOrders] = [[], [], []];
        foreach ($points as $point) {
            $driver = $drivers[$point['driver']] ?? $drivers[strtolower($point['driver'])] ?? null;
            if (!$driver) {
                $rejected[] = ['id' => $point['id'], 'reason' => 'unknown_driver'];
                continue;
            }
            $orderUuid = null;
            if (isset($point['order'])) {
                $orderUuid = $orders[$point['order']] ?? $orders[strtolower($point['order'])] ?? null;
                if (!$orderUuid) {
                    $unknownOrders[] = $point['id'];
                }
            }
            // A device clock ahead of the server must not create rows from the future.
            $capturedAt = static::parseTime($point['captured_at']);
            $accepted[] = [
                'id'           => strtolower($point['id']),
                'driver_uuid'  => $driver->uuid,
                'vehicle_uuid' => $driver->vehicle_uuid,
                'order_uuid'   => $orderUuid,
                'latitude'     => (float) $point['latitude'],
                'longitude'    => (float) $point['longitude'],
                'heading'      => static::numberOrNull($point['heading'] ?? null),
                'speed'        => static::numberOrNull($point['speed'] ?? null),
                'altitude'     => static::numberOrNull($point['altitude'] ?? null),
                'at'           => ($capturedAt->greaterThan($now) ? $now : $capturedAt)->format('Y-m-d H:i:s'),
            ];
        }

        return [$accepted, $rejected, $unknownOrders];
    }

    /**
     * Rows of a company-owned table matched by public id or uuid.
     */
    protected function lookup(string $table, array $refs, string $companyUuid, array $columns, ?\Closure $scope = null): array
    {
        $query = DB::table($table)
            ->where("$table.company_uuid", $companyUuid)
            ->whereNull("$table.deleted_at")
            ->where(fn ($q) => $q->whereIn("$table.public_id", $refs)->orWhereIn("$table.uuid", $refs));
        if ($scope) {
            $scope($query);
        }

        return $query->get(array_map(fn ($column) => "$table.$column", $columns))->all();
    }

    /**
     * The transaction body: lock, dedupe, insert, guarded updates.
     */
    protected function write(array $accepted, string $companyUuid): array
    {
        $now         = Carbon::now('UTC')->format('Y-m-d H:i:s');
        $driverUuids = array_values(array_unique(array_column($accepted, 'driver_uuid')));
        sort($driverUuids);

        // 1. Lock the drivers first, before any plain read. InnoDB takes the
        //    transaction's read snapshot at the first non-locking read, so the
        //    position reads below see every `track` that committed before the
        //    lock, and a later `track` waits for this commit (it updates the
        //    driver row before inserting its position).
        DB::table('drivers')->whereIn('uuid', $driverUuids)->orderBy('uuid')->lockForUpdate()->pluck('uuid');

        // 2. Point ids already stored: a replayed batch is all duplicates and
        //    moves nobody.
        $ids      = array_values(array_unique(array_column($accepted, 'id')));
        $existing = [];
        foreach (array_chunk($ids, static::INSERT_CHUNK) as $chunk) {
            foreach (DB::table('positions')->whereIn('uuid', $chunk)->pluck('uuid') as $uuid) {
                $existing[strtolower($uuid)] = true;
            }
        }
        $seen  = [];
        $fresh = [];
        foreach ($accepted as $point) {
            if (isset($existing[$point['id']]) || isset($seen[$point['id']])) {
                continue;
            }
            $seen[$point['id']] = true;
            $fresh[]            = $point;
        }

        // 3. Newest fresh point per driver, and the newest stored position of
        //    those drivers (subject_uuid, created_at index). An older batch, or
        //    a batch that arrives after an arrival `track`, never moves a
        //    driver back.
        $newest = [];
        foreach ($fresh as $point) {
            $current = $newest[$point['driver_uuid']] ?? null;
            if (!$current || $point['at'] >= $current['at']) {
                $newest[$point['driver_uuid']] = $point;
            }
        }
        $stored = $newest ? DB::table('positions')
            ->whereIn('subject_uuid', array_keys($newest))
            ->groupBy('subject_uuid')
            ->select('subject_uuid', DB::raw('MAX(created_at) as latest'))
            ->pluck('latest', 'subject_uuid')
            ->all() : [];
        $moved = array_filter($newest, fn ($point) => !isset($stored[$point['driver_uuid']]) || (string) $stored[$point['driver_uuid']] <= $point['at']);

        // 4. Position rows. The client point id is positions.uuid (unique), so
        //    a concurrent replay of the same batch is ignored, not an error.
        $inserted = 0;
        $morph    = (new Driver())->getMorphClass();
        foreach (array_chunk($fresh, static::INSERT_CHUNK) as $chunk) {
            $inserted += DB::table('positions')->insertOrIgnore(array_map(fn ($point) => [
                'uuid'         => $point['id'],
                'company_uuid' => $companyUuid,
                'order_uuid'   => $point['order_uuid'],
                'subject_uuid' => $point['driver_uuid'],
                'subject_type' => $morph,
                'coordinates'  => Utils::parsePointToWkt(new Point($point['latitude'], $point['longitude'])),
                'heading'      => $point['heading'],
                'speed'        => $point['speed'],
                'altitude'     => $point['altitude'],
                'created_at'   => $point['at'],
                'updated_at'   => $now,
            ], $chunk));
        }

        // 5. Grouped driver updates, with the same newer-row guard in SQL.
        $driversUpdated = 0;
        foreach (array_chunk($moved, static::UPDATE_CHUNK, true) as $chunk) {
            $driversUpdated += $this->groupedLocationUpdate('drivers', $chunk, $now, $companyUuid, true);
        }

        // 6. Vehicles follow their driver. No vehicle positions rows: the
        //    driver rows are the history.
        $vehicles = [];
        foreach ($moved as $point) {
            $vehicleUuid = $point['vehicle_uuid'];
            if ($vehicleUuid && (!isset($vehicles[$vehicleUuid]) || $point['at'] >= $vehicles[$vehicleUuid]['at'])) {
                $vehicles[$vehicleUuid] = $point;
            }
        }
        $vehiclesUpdated = 0;
        foreach (array_chunk($vehicles, static::UPDATE_CHUNK, true) as $chunk) {
            $vehiclesUpdated += $this->groupedLocationUpdate('vehicles', $chunk, $now, $companyUuid, false);
        }

        return [
            'inserted'         => $inserted,
            'duplicates'       => count($accepted) - $inserted,
            'drivers_updated'  => $driversUpdated,
            'vehicles_updated' => $vehiclesUpdated,
            'moved'            => $moved,
            'vehicles'         => $vehicles,
        ];
    }

    /**
     * UPDATE <table> SET location = CASE uuid WHEN ? THEN <point> ... END, ...
     * WHERE uuid IN (...). Portable across MySQL 8 and MariaDB (no VALUES row
     * constructors). With $guard, rows that already have a newer position than
     * their point are left alone.
     *
     * @param array $points keyed by the row uuid
     */
    protected function groupedLocationUpdate(string $table, array $points, string $now, string $companyUuid, bool $guard): int
    {
        $grammar  = DB::connection()->getQueryGrammar();
        $uuids    = array_keys($points);
        $sets     = [];
        $bindings = [];

        $location = 'CASE `uuid`';
        foreach ($points as $uuid => $point) {
            // Coordinates are validated floats, so the WKT literal is safe.
            $location .= ' WHEN ? THEN ' . Utils::parsePointToWkt(new Point($point['latitude'], $point['longitude']))->getValue($grammar);
            $bindings[] = $uuid;
        }
        $sets[] = "`location` = $location END";

        // vehicles has no latitude/longitude columns, only location.
        $columns = $table === 'drivers' ? ['latitude', 'longitude', 'heading', 'speed', 'altitude'] : ['heading', 'speed', 'altitude'];
        foreach ($columns as $column) {
            $case = 'CASE `uuid`';
            foreach ($points as $uuid => $point) {
                $case .= ' WHEN ? THEN ?';
                array_push($bindings, $uuid, $point[$column]);
            }
            $sets[] = "`$column` = $case END";
        }
        $sets[]     = '`updated_at` = ?';
        $bindings[] = $now;

        $sql = "UPDATE `$table` SET " . implode(', ', $sets)
            . ' WHERE `uuid` IN (' . implode(', ', array_fill(0, count($uuids), '?')) . ') AND `company_uuid` = ?';
        array_push($bindings, ...$uuids);
        $bindings[] = $companyUuid;

        if ($guard) {
            $limit = 'CASE `' . $table . '`.`uuid`';
            foreach ($points as $uuid => $point) {
                $limit .= ' WHEN ? THEN ?';
                array_push($bindings, $uuid, $point['at']);
            }
            $sql .= " AND NOT EXISTS (SELECT 1 FROM `positions` AS `p` WHERE `p`.`subject_uuid` = `$table`.`uuid` AND `p`.`created_at` > $limit END)";
        }

        return DB::update($sql, $bindings);
    }

    /**
     * One location event per moved driver (and per updated vehicle). A broadcast
     * failure does not fail the request: the batch is already committed.
     */
    protected function broadcastMoved(array $moved, array $vehicles): void
    {
        if ($moved) {
            $drivers = Driver::with('user')->whereIn('uuid', array_keys($moved))->get();
            foreach ($drivers as $driver) {
                try {
                    broadcast(new DriverLocationChanged($driver));
                } catch (\Throwable $e) {
                    Log::warning('positions/bulk: driver broadcast failed', ['driver' => $driver->uuid, 'error' => $e->getMessage()]);
                }
            }
        }
        if ($vehicles) {
            foreach (Vehicle::whereIn('uuid', array_keys($vehicles))->get() as $vehicle) {
                try {
                    $driverUuid = $vehicles[$vehicle->uuid]['driver_uuid'];
                    $driver     = isset($drivers) ? $drivers->firstWhere('uuid', $driverUuid) : null;
                    broadcast(new VehicleLocationChanged($vehicle, ['driver' => $driver?->public_id]));
                } catch (\Throwable $e) {
                    Log::warning('positions/bulk: vehicle broadcast failed', ['vehicle' => $vehicle->uuid, 'error' => $e->getMessage()]);
                }
            }
        }
    }

    /**
     * The bulk path skips model events, so the API cache is invalidated once here.
     */
    protected function invalidateCaches(string $companyUuid, bool $vehicles): void
    {
        try {
            Driver::invalidateApiCacheManually($companyUuid);
            Position::invalidateApiCacheManually($companyUuid);
            if ($vehicles) {
                Vehicle::invalidateApiCacheManually($companyUuid);
            }
        } catch (\Throwable $e) {
            Log::warning('positions/bulk: api cache invalidation failed', ['error' => $e->getMessage()]);
        }
    }

    protected static function isRef($value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= 191;
    }

    protected static function isNumberBetween($value, float $min, float $max): bool
    {
        if (is_bool($value) || !is_numeric($value)) {
            return false;
        }
        $number = (float) $value;

        return is_finite($number) && $number >= $min && $number <= $max;
    }

    protected static function numberOrNull($value): ?string
    {
        return $value === null ? null : (string) (float) $value;
    }

    protected static function parseTime($value): ?Carbon
    {
        // ISO 8601 only (date, time, optional fraction and offset).
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}(:?\d{2})?)?$/i', $value)) {
            return null;
        }
        try {
            return Carbon::parse($value)->utc();
        } catch (\Throwable $e) {
            return null;
        }
    }
}

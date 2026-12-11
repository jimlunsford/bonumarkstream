<?php
/*
 * Rate limits share one database store.
 *
 * Every rate limit records its hits in one table, throttle_hits, and counts
 * them there over a sliding window. A hit names up to three keys, each in a
 * fixed place: for registration, the client's address, the username and the
 * email address. Only the salted hash of a key is stored, made by
 * bms_salted_hash() with the limit's name and the key's place, never an
 * address or a name. A limit counts the hits of its own bucket that share a
 * key with the request in the same place.
 *
 * Requests that arrive at once cannot get past a limit together: a request
 * records its hit in a statement of its own, which commits at once, and only
 * then counts. Each request so counts every hit recorded before its own, and
 * of any number of requests that arrive together for the last place, at most
 * one gets it.
 * bms_throttle_take() does this for a limit of N hits in a window. A hit a
 * limit refuses is removed again, unless that limit counts refused requests
 * too, against all of its keys or only some. A hit can also be settled as a
 * success, which the limits that count only failures leave out.
 *
 * Each hit keeps the time after which no limit reads it. Recording a hit
 * removes up to 100 hits past that time, so the table holds about the hits
 * of the current windows, a day at most.
 *
 * Before migration 0039 has created the table, every function here throws
 * BmsThrottleUnavailableException, whose tableMissing() is true. Each limit
 * says what it does then; sign-in lets attempts through, so the owner can
 * sign in and finish the upgrade from Admin.
 */
require_once __DIR__ . '/database.php';

/** Thrown when the rate limit store cannot be read or written. */
final class BmsThrottleUnavailableException extends RuntimeException
{
    public function __construct(private bool $tableMissing, ?Throwable $previous = null)
    {
        parent::__construct($tableMissing ? 'Rate limits wait for the database upgrade.' : 'Rate limits are not available right now.', 0, $previous);
    }

    /** True while the table does not exist: before migration 0039 has run. */
    public function tableMissing(): bool
    {
        return $this->tableMissing;
    }
}

/**
 * Run $work with the database, turning a failure of the store into
 * BmsThrottleUnavailableException.
 *
 * @template T
 * @param callable(PDO): T $work
 * @return T
 */
function bms_throttle_db(callable $work): mixed
{
    try {
        $pdo = bms_db();
    } catch (Throwable $e) {
        throw new BmsThrottleUnavailableException(false, $e);
    }
    if ($pdo->inTransaction()) {
        // A hit recorded inside a transaction would stay invisible to other
        // requests until it commits, and the count would not be safe.
        throw new LogicException('Rate limits are counted outside a database transaction.');
    }
    try {
        return $work($pdo);
    } catch (PDOException $e) {
        $missing = (string)$e->getCode() === '42S02' || (int)($e->errorInfo[1] ?? 0) === 1146;
        throw new BmsThrottleUnavailableException($missing, $e);
    }
}

/** The stored form of $value in place $place (1 to 3) of the limit $bucket. */
function bms_throttle_key(string $bucket, int $place, string $value): string
{
    return bms_salted_hash('throttle', $bucket . "\0" . $place . "\0" . $value);
}

/**
 * The stored keys of a hit: each value's hash in its place, '' for a place
 * left empty (null).
 *
 * @param list<?string> $values
 * @return array{0:string,1:string,2:string}
 */
function bms_throttle_keys(string $bucket, array $values): array
{
    $values = array_values($values);
    if (count($values) < 1 || count($values) > 3) {
        throw new InvalidArgumentException('A rate limit hit has one to three keys.');
    }
    $keys = ['', '', ''];
    foreach ($values as $index => $value) {
        $keys[$index] = $value === null ? '' : bms_throttle_key($bucket, $index + 1, (string)$value);
    }
    return $keys;
}

/**
 * Record one hit of $bucket and return its id. $values are its keys in
 * their places; null leaves a place empty, and an empty place matches
 * nothing. The hit is kept for $keepSeconds: the longest window that reads it.
 *
 * @param list<?string> $values
 */
function bms_throttle_record(string $bucket, array $values, int $keepSeconds, bool $succeeded = false): int
{
    $keys = bms_throttle_keys($bucket, $values);
    $id = bms_throttle_db(static function (PDO $pdo) use ($bucket, $keys, $keepSeconds, $succeeded): int {
        $stmt = $pdo->prepare('INSERT INTO ' . bms_table('throttle_hits') . ' (bucket, key_one, key_two, key_three, succeeded, hit_at, expires_at) VALUES (:bucket, :key_one, :key_two, :key_three, :succeeded, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ' . max(1, $keepSeconds) . ' SECOND)');
        $stmt->execute([
            'bucket' => $bucket,
            'key_one' => $keys[0],
            'key_two' => $keys[1],
            'key_three' => $keys[2],
            'succeeded' => $succeeded ? 1 : 0,
        ]);
        return (int)$pdo->lastInsertId();
    });
    bms_throttle_prune();
    return $id;
}

/**
 * Count the hits of $bucket in the last $windowSeconds that share a key
 * with $values in the same place. With keys in several places, a hit that
 * shares any of them counts once. A place given as null is not compared.
 *
 * Options: failures_only counts only hits not settled as a success;
 * inclusive counts a hit exactly $windowSeconds old too.
 *
 * @param list<?string> $values
 * @param array{failures_only?:bool,inclusive?:bool} $options
 * @return array{hits:int,oldest_age:int} oldest_age is the age in seconds
 *     of the oldest hit counted, 0 when none is.
 */
function bms_throttle_count(string $bucket, array $values, int $windowSeconds, array $options = []): array
{
    $matched = bms_throttle_matched($bucket, $values, $windowSeconds, $options);
    if ($matched['sql'] === '') {
        return ['hits' => 0, 'oldest_age' => 0];
    }
    return bms_throttle_db(static function (PDO $pdo) use ($matched): array {
        $stmt = $pdo->prepare('SELECT COUNT(*) AS hits, COALESCE(TIMESTAMPDIFF(SECOND, MIN(hit_at), UTC_TIMESTAMP()), 0) AS oldest_age FROM (' . $matched['sql'] . ') matched');
        $stmt->execute($matched['params']);
        $row = $stmt->fetch() ?: [];
        return ['hits' => (int)($row['hits'] ?? 0), 'oldest_age' => max(0, (int)($row['oldest_age'] ?? 0))];
    });
}

/**
 * The query of the hits bms_throttle_count() counts, with its parameters:
 * each hit's id and time, or sql '' when no place is compared.
 *
 * @param list<?string> $values
 * @param array{failures_only?:bool,inclusive?:bool} $options
 * @return array{sql:string,params:array<string,string>}
 */
function bms_throttle_matched(string $bucket, array $values, int $windowSeconds, array $options): array
{
    $keys = bms_throttle_keys($bucket, $values);
    $window = max(1, $windowSeconds);
    $comparison = !empty($options['inclusive']) ? '>=' : '>';
    $failures = !empty($options['failures_only']) ? ' AND succeeded = 0' : '';
    $selects = [];
    $params = [];
    foreach (['key_one', 'key_two', 'key_three'] as $index => $column) {
        if ($keys[$index] === '') {
            continue;
        }
        $selects[] = 'SELECT id, hit_at FROM ' . bms_table('throttle_hits') . ' WHERE bucket = :bucket' . $index . ' AND ' . $column . ' = :key' . $index . ' AND hit_at ' . $comparison . ' UTC_TIMESTAMP() - INTERVAL ' . $window . ' SECOND' . $failures;
        $params['bucket' . $index] = $bucket;
        $params['key' . $index] = $keys[$index];
    }
    // UNION, not UNION ALL: a hit that shares several keys counts once.
    return ['sql' => implode(' UNION ', $selects), 'params' => $params];
}

/**
 * The age in seconds of the $nth oldest hit bms_throttle_count() counts
 * with the same arguments, or 0 when it counts fewer.
 *
 * @param list<?string> $values
 * @param array{failures_only?:bool,inclusive?:bool} $options
 */
function bms_throttle_age_of(string $bucket, array $values, int $windowSeconds, array $options, int $nth): int
{
    $matched = bms_throttle_matched($bucket, $values, $windowSeconds, $options);
    if ($matched['sql'] === '' || $nth < 1) {
        return 0;
    }
    return bms_throttle_db(static function (PDO $pdo) use ($matched, $nth): int {
        $stmt = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, hit_at, UTC_TIMESTAMP()) AS age FROM (' . $matched['sql'] . ') matched ORDER BY hit_at ASC, id ASC LIMIT 1 OFFSET ' . ($nth - 1));
        $stmt->execute($matched['params']);
        return max(0, (int)($stmt->fetchColumn() ?: 0));
    });
}

/**
 * The hits of $bucket in the last $windowSeconds whose first key is
 * $value, oldest first: each hit's id, the stored key in its second place,
 * whether it was settled as a success, and its age in seconds.
 *
 * @return list<array{id:int,key_two:string,succeeded:bool,age:int}>
 */
function bms_throttle_hits(string $bucket, string $value, int $windowSeconds): array
{
    $key = bms_throttle_key($bucket, 1, $value);
    $window = max(1, $windowSeconds);
    return bms_throttle_db(static function (PDO $pdo) use ($bucket, $key, $window): array {
        $stmt = $pdo->prepare('SELECT id, key_two, succeeded, TIMESTAMPDIFF(SECOND, hit_at, UTC_TIMESTAMP()) AS age FROM ' . bms_table('throttle_hits') . ' WHERE bucket = :bucket AND key_one = :key_one AND hit_at > UTC_TIMESTAMP() - INTERVAL ' . $window . ' SECOND ORDER BY hit_at ASC, id ASC');
        $stmt->execute(['bucket' => $bucket, 'key_one' => $key]);
        $hits = [];
        foreach ($stmt->fetchAll() ?: [] as $row) {
            $hits[] = [
                'id' => (int)$row['id'],
                'key_two' => (string)$row['key_two'],
                'succeeded' => (int)$row['succeeded'] === 1,
                'age' => max(0, (int)$row['age']),
            ];
        }
        return $hits;
    });
}

/** Settle hit $id as a success or a failure. */
function bms_throttle_settle(int $id, bool $succeeded): void
{
    if ($id < 1) {
        return;
    }
    bms_throttle_db(static function (PDO $pdo) use ($id, $succeeded): void {
        $pdo->prepare('UPDATE ' . bms_table('throttle_hits') . ' SET succeeded = :succeeded WHERE id = :id')
            ->execute(['succeeded' => $succeeded ? 1 : 0, 'id' => $id]);
    });
}

/** Remove hit $id, for a request a limit refused or one that did not happen after all. */
function bms_throttle_release(int $id): void
{
    if ($id < 1) {
        return;
    }
    bms_throttle_db(static function (PDO $pdo) use ($id): void {
        $pdo->prepare('DELETE FROM ' . bms_table('throttle_hits') . ' WHERE id = :id')->execute(['id' => $id]);
    });
}

/** bms_throttle_release(), for a request that goes on whether or not the hit could be removed. */
function bms_throttle_release_quietly(int $id): void
{
    try {
        bms_throttle_release($id);
    } catch (Throwable $e) {
        // The hit expires with its window.
    }
}

/**
 * Keep hit $id counted against the keys in $places (1 to 3) only: the
 * others are emptied, and an empty place matches nothing.
 *
 * @param list<int> $places
 */
function bms_throttle_narrow(int $id, array $places): void
{
    $emptied = [];
    foreach (['key_one', 'key_two', 'key_three'] as $index => $column) {
        if (!in_array($index + 1, $places, true)) {
            $emptied[] = $column . " = ''";
        }
    }
    if ($id < 1 || $emptied === []) {
        return;
    }
    bms_throttle_db(static function (PDO $pdo) use ($id, $emptied): void {
        $pdo->prepare('UPDATE ' . bms_table('throttle_hits') . ' SET ' . implode(', ', $emptied) . ' WHERE id = :id')->execute(['id' => $id]);
    });
}

/**
 * Take a place under a limit of $limit hits in $windowSeconds: record this
 * request's hit, then count it with the hits recorded before it. Over the
 * limit the request is refused and its hit removed, unless keep_refused is
 * set because the limit counts refused requests too. retry_after is the
 * time, in whole seconds and at least 1, until enough of the hits counted
 * have left the window for a request to be taken again.
 *
 * Options: keep_seconds (how long the hit is kept; the window by default),
 * keep_refused, refused_places (with keep_refused, the places, 1 to 3, of
 * the keys a refused hit stays counted against; all of them by default),
 * and bms_throttle_count()'s failures_only and inclusive.
 *
 * @param list<?string> $values
 * @param array{keep_seconds?:int,keep_refused?:bool,refused_places?:list<int>,failures_only?:bool,inclusive?:bool} $options
 * @return array{allowed:bool,id:int,hits:int,retry_after:int}
 */
function bms_throttle_take(string $bucket, array $values, int $limit, int $windowSeconds, array $options = []): array
{
    $id = bms_throttle_record($bucket, $values, (int)($options['keep_seconds'] ?? $windowSeconds));
    try {
        $count = bms_throttle_count($bucket, $values, $windowSeconds, $options);
    } catch (Throwable $e) {
        bms_throttle_release_quietly($id);
        throw $e;
    }
    if ($count['hits'] <= $limit) {
        return ['allowed' => true, 'id' => $id, 'hits' => $count['hits'], 'retry_after' => 0];
    }
    if (empty($options['keep_refused'])) {
        bms_throttle_release_quietly($id);
        $id = 0;
    } elseif (isset($options['refused_places'])) {
        try {
            bms_throttle_narrow($id, $options['refused_places']);
        } catch (Throwable $e) {
            // The refused hit stays counted against all of its keys.
        }
    }
    // A request is taken again once at most $limit - 1 of the hits still
    // counted remain: once the nth oldest of them has left the window. A hit
    // is counted until it is older than the window, or, for an inclusive
    // window, until it is a second older than that.
    $remaining = $count['hits'] - ($id === 0 ? 1 : 0);
    $leaving = max(1, $remaining - $limit + 1);
    try {
        $age = $leaving === 1 ? $count['oldest_age'] : bms_throttle_age_of($bucket, $values, $windowSeconds, $options, $leaving);
    } catch (Throwable $e) {
        $age = $count['oldest_age'];
    }
    $leaves = max(1, $windowSeconds) + (!empty($options['inclusive']) ? 1 : 0);
    return ['allowed' => false, 'id' => $id, 'hits' => $count['hits'], 'retry_after' => max(1, $leaves - $age)];
}

/**
 * Remove up to $limit hits that no limit reads any more. Recording a hit
 * calls this, and it never fails the request: an expired hit left behind is
 * removed by a later one. The ids are read first and removed by id, so the
 * delete locks only those rows, never a range other requests write into.
 */
function bms_throttle_prune(int $limit = 100): int
{
    try {
        $pdo = bms_db();
        if ($pdo->inTransaction()) {
            return 0;
        }
        $stmt = $pdo->query('SELECT id FROM ' . bms_table('throttle_hits') . ' WHERE expires_at < UTC_TIMESTAMP() ORDER BY expires_at ASC LIMIT ' . max(1, $limit));
        $ids = array_map('intval', $stmt ? ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: []) : []);
        if ($ids === []) {
            return 0;
        }
        return (int)$pdo->exec('DELETE FROM ' . bms_table('throttle_hits') . ' WHERE id IN (' . implode(',', $ids) . ') AND expires_at < UTC_TIMESTAMP()');
    } catch (Throwable $e) {
        return 0;
    }
}

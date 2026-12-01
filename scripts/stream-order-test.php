<?php
/**
 * Stream order: local clock pieces (Work 52). Needs no database.
 *
 * Home, the archive, the feeds, search, the sitemap, and Admin -> Content
 * sort posts in SQL, and read published times from before the v0.5.23
 * storage cutover, and creation times, on a local clock. PHP decides the UTC
 * offset of a local time, including one that a daylight saving change skips
 * or repeats, so bms_stream_order_local_pieces() asks PHP where that offset
 * changes, and bms_stream_order_offset_sql() turns the pieces into the SQL
 * that applies them.
 *
 * For every time zone PHP knows, from 1900 to 2031, this checks the pieces
 * against new DateTimeImmutable() at every piece boundary and around every
 * transition, and at random times. For a set of zones with unusual rules it
 * evaluates the generated SQL itself and compares it with PHP. It runs on
 * each PHP version CI tests, so a change in how PHP resolves local times
 * shows here. It also checks that LIKE wildcards in search text are escaped.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require dirname(__DIR__) . '/_bonumark_stream/app/stream-order.php';

$checks = 0;
$failures = [];

function stream_order_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures[] = $label;
        fwrite(STDOUT, 'FAIL ' . $label . "\n");
    }
}

/** The offset PHP applies to the local time $local, as seconds. */
function stream_order_php_offset(DateTimeZone $zone, int $local): int
{
    return $local - (new DateTimeImmutable(gmdate('Y-m-d H:i:s', $local), $zone))->getTimestamp();
}

/**
 * Evaluate the SQL of bms_stream_order_offset_sql() for the encoded reading
 * $x: a nested CASE WHEN k.bms_x < N THEN ... ELSE ... END over integers.
 */
function stream_order_evaluate(string $sql, int $x): int
{
    $position = 0;
    $read = static function () use (&$read, $sql, &$position, $x): int {
        if (preg_match('/\G(-?[0-9]+)/A', $sql, $match, 0, $position) === 1) {
            $position += strlen($match[0]);
            return (int)$match[1];
        }
        if (preg_match('/\GCASE WHEN k\.bms_x < ([0-9]+) THEN /A', $sql, $match, 0, $position) !== 1) {
            throw new RuntimeException('Unexpected SQL at ' . $position . ': ' . substr($sql, $position, 40));
        }
        $position += strlen($match[0]);
        $boundary = (int)$match[1];
        $then = $read();
        if (substr($sql, $position, 6) !== ' ELSE ') {
            throw new RuntimeException('Expected ELSE at ' . $position);
        }
        $position += 6;
        $else = $read();
        if (substr($sql, $position, 4) !== ' END') {
            throw new RuntimeException('Expected END at ' . $position);
        }
        $position += 4;
        return $x < $boundary ? $then : $else;
    };
    $value = $read();
    if ($position !== strlen($sql)) {
        throw new RuntimeException('Trailing SQL at ' . $position);
    }
    return $value;
}

$from = gmmktime(0, 0, 0, 1, 1, 1900);
$to = gmmktime(0, 0, 0, 1, 1, 2031);
mt_srand(52);
$zones = DateTimeZone::listIdentifiers();
$samples = 0;
foreach ($zones as $name) {
    $zone = new DateTimeZone($name);
    $pieces = bms_stream_order_local_pieces($zone, $from, $to);
    $points = [];
    foreach ($pieces as [$start]) {
        if ($start !== PHP_INT_MIN) {
            foreach ([-3601, -1801, -61, -1, 0, 1, 60, 1800, 3600] as $delta) {
                $points[] = $start + $delta;
            }
        }
    }
    foreach ($zone->getTransitions($from, $to) ?: [] as $transition) {
        foreach ([-7200, -3600, -1200, -1, 0, 1, 1200, 3600, 7200] as $delta) {
            $points[] = (int)$transition['ts'] + (int)$transition['offset'] + $delta;
        }
    }
    for ($index = 0; $index < 200; $index++) {
        $points[] = mt_rand($from, $to);
    }
    $wrong = [];
    foreach ($points as $local) {
        if ($local < $from || $local > $to) {
            continue;
        }
        $samples++;
        if (bms_stream_order_piece_offset($pieces, $local) !== stream_order_php_offset($zone, $local)) {
            $wrong[] = gmdate('Y-m-d H:i:s', $local);
        }
    }
    stream_order_expect($wrong === [], $name . ': the pieces give PHP\'s offset at every sampled local time' . ($wrong === [] ? '' : ' (not at ' . implode(', ', array_slice($wrong, 0, 5)) . ')'));
}
fwrite(STDOUT, 'Checked ' . count($zones) . ' time zones at ' . number_format($samples) . " local times on PHP " . PHP_VERSION . ".\n");

// The SQL applies the pieces as PHP does, on the readings the queries
// encode: (local + BMS_STREAM_CLOCK_BIAS) * 4 + clock.
foreach (['America/New_York', 'Europe/London', 'Australia/Lord_Howe', 'Africa/Accra', 'Pacific/Apia', 'Asia/Kathmandu', 'America/Phoenix', 'UTC'] as $name) {
    $zone = new DateTimeZone($name);
    foreach ([BMS_STREAM_CLOCK_SITE, BMS_STREAM_CLOCK_DEFAULT] as $clock) {
        $pieces = bms_stream_order_local_pieces($zone, $from, $to);
        $sql = bms_stream_order_offset_sql('k.bms_x', $pieces, $clock);
        $wrong = [];
        $points = [];
        foreach ($pieces as [$start]) {
            if ($start !== PHP_INT_MIN) {
                array_push($points, $start - 1, $start, $start + 1);
            }
        }
        for ($index = 0; $index < 300; $index++) {
            $points[] = mt_rand($from, $to);
        }
        foreach ($points as $local) {
            $x = ($local + BMS_STREAM_CLOCK_BIAS) * 4 + $clock;
            if (stream_order_evaluate($sql, $x) !== stream_order_php_offset($zone, $local)) {
                $wrong[] = gmdate('Y-m-d H:i:s', $local);
            }
        }
        stream_order_expect($wrong === [], $name . ' clock ' . $clock . ': the SQL offset of ' . count($pieces) . ' pieces matches PHP' . ($wrong === [] ? '' : ' (not at ' . implode(', ', array_slice($wrong, 0, 5)) . ')'));
    }
}

// A zone with no transitions is one piece.
$fixed = bms_stream_order_local_pieces(new DateTimeZone('+05:30'), $from, $to);
stream_order_expect($fixed === [[PHP_INT_MIN, 19800]] && bms_stream_order_offset_sql('k.bms_x', $fixed, BMS_STREAM_CLOCK_SITE) === '19800', 'A fixed-offset zone reads as one piece');

// Search text keeps LIKE's wildcards and the escape character literal.
stream_order_expect(bms_stream_like_escape('100%_!a') === '100!%!_!!a', 'LIKE wildcards and the escape character are escaped');

fwrite(STDOUT, "\nStream order test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);

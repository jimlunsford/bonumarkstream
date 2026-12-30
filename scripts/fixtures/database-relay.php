<?php
/**
 * Stands between a disposable site and its database, so that a test can have
 * the database answer late or not at all.
 *
 *   php database-relay.php <address to listen on> <the database, as BMS_DB_HOST has it> <state file>
 *
 * What the state file holds decides:
 *
 * - nothing: everything goes through, both ways;
 * - "silent": a connection is taken, and nothing is ever said on it;
 * - "one": while a connection is open, another is turned away, as by a
 *   database that has no room for more;
 * - "hold <seconds> <text>": the answer to a statement with that text in it
 *   comes that much later.
 *
 * It prints a line for each connection. bts_relay_start() starts it.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    /**
     * Start a relay for the site $site and lead the site to it. Returns what
     * sets its state, and what counts the connections since the last count.
     *
     * @return array{address: string, say: callable(string): void, connections: callable(): int}
     */
    function bts_relay_start(string $site = ''): array
    {
        $folder = bts_temp_dir('relay');
        $address = bts_free_address();
        file_put_contents($folder . '/state', '');
        bts_start([PHP_BINARY, __FILE__, $address, (string)getenv('BMS_DB_HOST'), $folder . '/state'], $folder . '/log', null, null, basename(__FILE__));
        bts_expect(bts_wait_for_address($address), 'The relay to the database listens');
        if ($site !== '') {
            $config = bts_site($site)['root'] . '/_bonumark_stream/config.php';
            $values = require $config;
            $values['database']['host'] = $address;
            file_put_contents($config, "<?php\nreturn " . var_export($values, true) . ";\n");
        }
        // The one that found it listening is no page's.
        for ($waited = 0; $waited < 200 && !str_contains((string)file_get_contents($folder . '/log'), "taken\n"); $waited++) {
            usleep(10000);
        }
        $counted = 0;
        $connections = static function () use ($folder, &$counted): int {
            $all = substr_count((string)file_get_contents($folder . '/log'), "taken\n");
            $new = $all - $counted;
            $counted = $all;
            return $new;
        };
        $connections();
        return ['address' => $address, 'connections' => $connections, 'say' => static function (string $state) use ($folder): void {
            file_put_contents($folder . '/state.new', $state);
            rename($folder . '/state.new', $folder . '/state');
        }];
    }

    return;
}

[, $address, $database, $file] = $argv;
$target = 'tcp://' . $database . (preg_match('/:\d+$/D', $database) === 1 ? '' : ':3306');
if (preg_match('~^localhost(?::(/.+))?$~D', $database, $match) === 1) {
    $target = 'unix://' . ($match[1] ?? ((string)ini_get('pdo_mysql.default_socket') ?: '/var/run/mysqld/mysqld.sock'));
}
$listen = stream_socket_server('tcp://' . $address, $number, $message);
if ($listen === false) {
    fwrite(STDERR, $message . "\n");
    exit(1);
}
$pairs = [];
// Whether the site still uses the connection $pair: it says goodbye before it closes one.
$open = static function (array $pair): bool {
    $read = [$pair['site']];
    $write = $except = null;
    return @stream_select($read, $write, $except, 0) === 0 || !in_array((string)stream_socket_recvfrom($pair['site'], 5, STREAM_PEEK), ['', "\x01\0\0\0\x01"], true);
};
while (true) {
    $read = [$listen];
    foreach ($pairs as $pair) {
        $read[] = $pair['site'];
        if ($pair['database'] !== null && microtime(true) >= $pair['until']) {
            $read[] = $pair['database'];
        }
    }
    $write = $except = null;
    if (@stream_select($read, $write, $except, 0, 20000) === false) {
        exit(1);
    }
    // Read now, so that what comes after a test set it finds it.
    $state = (string)@file_get_contents($file);
    $hold = preg_match('/^hold ([0-9.]+) (.+)$/sD', $state, $match) === 1 ? [(float)$match[1], $match[2]] : null;
    if (in_array($listen, $read, true)) {
        $site = @stream_socket_accept($listen, 0);
        if ($site !== false && $state === 'one') {
            // The one of the page before is closed by then.
            usleep(200000);
        }
        if ($site !== false && $state === 'one' && array_filter($pairs, $open) !== []) {
            fwrite($site, "\x17\0\0\0\xff\x10\x04Too many connections");
            fclose($site);
            fwrite(STDOUT, "taken\n");
        } elseif ($site !== false) {
            $pairs[] = ['site' => $site, 'database' => $state === 'silent' ? null : (stream_socket_client($target, $number, $message, 10) ?: null), 'until' => 0.0];
            fwrite(STDOUT, "taken\n");
        }
    }
    foreach ($pairs as $index => $pair) {
        foreach (['site' => 'database', 'database' => 'site'] as $from => $to) {
            if ($pair[$from] === null || !in_array($pair[$from], $read, true)) {
                continue;
            }
            $bytes = (string)fread($pair[$from], 65536);
            if ($bytes === '') {
                foreach ([$pair['site'], $pair['database']] as $end) {
                    is_resource($end) && fclose($end);
                }
                unset($pairs[$index]);
                break;
            }
            if ($from === 'site' && $hold !== null && str_contains($bytes, $hold[1])) {
                $pairs[$index]['until'] = microtime(true) + $hold[0];
            }
            for ($sent = 0; $pair[$to] !== null && $sent < strlen($bytes); $sent += (int)$written) {
                $written = @fwrite($pair[$to], substr($bytes, $sent));
                if ($written === false || $written === 0) {
                    break;
                }
            }
        }
    }
}

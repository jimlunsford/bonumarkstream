<?php
/**
 * Editor Recovery's alignment under PHP's JIT (Work 65E). Needs no database.
 *
 * bms_editor_recovery_align() finds the best alignment of a post's lines
 * with the blocks of an earlier revision, and says which matches every best
 * alignment shares. With opcache's JIT, PHP 8.4 and 8.5 computed it wrongly:
 * in function mode (opcache.jit=function, or a numeric setting such as
 * 1235) the table it fills from the end while both its loops counted down,
 * and in tracing mode its sums and comparisons of the values it read from
 * its arrays. Editor Recovery then found no match where it had several.
 * See docs/COMPATIBILITY.md.
 *
 * This test runs the alignment on sets of generated cases with the running
 * PHP, each set in a new process, for each JIT mode, function, 1235 and
 * tracing, each with a JIT buffer, and with the JIT off. Every mode must
 * give, case by case, the result the JIT off gives. Each process first
 * reports whether its JIT is on in the mode asked for, or off. A mode this
 * PHP cannot turn on, without opcache or without a JIT on this platform, is
 * reported with SKIP.
 *
 * The cases are the same on every run: sizes up to 24 lines and 14 blocks,
 * and up to 60 lines and 30 blocks, with up to three matches a block, from
 * fixed seeds. A set has many cases, and each set starts in a new process,
 * because the tracing JIT compiles a loop only once it is hot, from the
 * cases it has run, and went wrong on some sets only.
 *
 * BMS_EDITOR_RECOVERY_TEST_SOURCE optionally selects the application tree
 * whose alignment is tested, by default this checkout.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

/** The case sets: seed, number of cases, most lines, most blocks. */
const ERA_SETS = [
    [1, 3000, 24, 14], [2, 3000, 24, 14], [3, 3000, 24, 14], [4, 3000, 24, 14], [5, 3000, 24, 14], [6, 3000, 24, 14],
    [1, 600, 60, 30], [2, 600, 60, 30], [3, 600, 60, 30], [4, 600, 60, 30],
];
/** The JIT modes checked against the JIT off. */
const ERA_MODES = ['function', '1235', 'tracing'];

$source = (string)getenv('BMS_EDITOR_RECOVERY_TEST_SOURCE');
$source = rtrim($source !== '' ? $source : dirname(__DIR__), '/');

if (($argv[1] ?? '') === '--cases' && isset(ERA_SETS[(int)($argv[2] ?? -1)])) {
    // A process of one mode and one set: the state of its JIT, then a hash
    // of each case's result, one a line.
    require $source . '/_bonumark_stream/app/editor-recovery.php';
    $status = function_exists('opcache_get_status') ? (opcache_get_status(false) ?: []) : [];
    $jit = (array)($status['jit'] ?? []);
    fwrite(STDOUT, json_encode([
        'php' => PHP_VERSION,
        'opcache' => !empty($status['opcache_enabled']),
        'jit_on' => !empty($jit['on']),
        'jit' => (string)ini_get('opcache.jit'),
        'buffer' => (string)ini_get('opcache.jit_buffer_size'),
    ]) . "\n");
    foreach ([ERA_SETS[(int)$argv[2]]] as [$seed, $count, $mostLines, $mostBlocks]) {
        mt_srand($seed);
        for ($case = 0; $case < $count; $case++) {
            $n = mt_rand(0, $mostLines);
            $m = mt_rand(0, $mostBlocks);
            $groups = [];
            for ($g = 0; $g < $m; $g++) {
                $groups[$g] = ['original' => 'b' . mt_rand(0, 4)];
            }
            $matches = [];
            $matchCount = $m === 0 || $n === 0 ? 0 : mt_rand(0, 3 * $m);
            for ($k = 0; $k < $matchCount; $k++) {
                $length = min(mt_rand(1, 3), $n);
                $start = mt_rand(0, $n - $length);
                $matches[] = [$start, $length, mt_rand(0, $m - 1), mt_rand(0, 2), $length, []];
            }
            fwrite(STDOUT, md5(json_encode(bms_editor_recovery_align($n, $m, $matches, $groups))) . "\n");
        }
    }
    exit(0);
}

/**
 * The cases of set $set run in a new process with $settings: its JIT's
 * state, and each case's result hash, or an error.
 *
 * @return array{state: array<string, mixed>, results: list<string>, error: string}
 */
function era_run(int $set, array $settings): array
{
    $command = [PHP_BINARY];
    foreach ($settings as $name => $value) {
        $command[] = '-d';
        $command[] = $name . '=' . $value;
    }
    array_push($command, __FILE__, '--cases', (string)$set);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return ['state' => [], 'results' => [], 'error' => 'could not start PHP'];
    }
    $output = (string)stream_get_contents($pipes[1]);
    $errors = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    $lines = preg_split('/\R/', rtrim($output)) ?: [];
    $state = json_decode((string)array_shift($lines), true);
    if ($code !== 0 || !is_array($state)) {
        return ['state' => [], 'results' => [], 'error' => 'exit ' . $code . ': ' . trim($errors . "\n" . $output)];
    }
    return ['state' => $state, 'results' => $lines, 'error' => ''];
}

$passes = 0;
$failures = 0;
$check = static function (bool $condition, string $label) use (&$passes, &$failures): void {
    if ($condition) {
        $passes++;
        fwrite(STDOUT, 'PASS ' . $label . "\n");
    } else {
        $failures++;
        fwrite(STDOUT, 'FAIL ' . $label . "\n");
    }
};

$opcache = ['opcache.enable' => '1', 'opcache.enable_cli' => '1'];
$off = [];
$offProblems = [];
foreach (array_keys(ERA_SETS) as $set) {
    $off[$set] = era_run($set, $opcache + ['opcache.jit' => 'disable', 'opcache.jit_buffer_size' => '0']);
    if ($off[$set]['error'] !== '' || count($off[$set]['results']) !== ERA_SETS[$set][1] || !empty($off[$set]['state']['jit_on'])) {
        $offProblems[] = 'set ' . $set . ($off[$set]['error'] !== '' ? ': ' . $off[$set]['error'] : '');
    }
}
$total = array_sum(array_column(ERA_SETS, 1));
$check($offProblems === [], 'With the JIT off, the alignment runs on all ' . $total . ' cases of the ' . count(ERA_SETS) . ' sets' . ($offProblems !== [] ? ': not ' . implode('; ', $offProblems) : ''));

foreach (ERA_MODES as $mode) {
    $differ = [];
    $problems = [];
    $php = PHP_VERSION;
    foreach (array_keys(ERA_SETS) as $set) {
        $run = era_run($set, $opcache + ['opcache.jit' => $mode, 'opcache.jit_buffer_size' => '64M']);
        $php = (string)($run['state']['php'] ?? $php);
        if ($run['error'] === '' && empty($run['state']['jit_on'])) {
            fwrite(STDOUT, 'SKIP With opcache.jit=' . $mode . ': this PHP did not turn the JIT on (' . json_encode($run['state']) . ").\n");
            continue 2;
        }
        if ($run['error'] !== '' || count($run['results']) !== ERA_SETS[$set][1]) {
            $problems[] = 'set ' . $set . ' did not run' . ($run['error'] !== '' ? ': ' . $run['error'] : '');
            continue;
        }
        $wrong = 0;
        foreach ($off[$set]['results'] as $index => $expected) {
            if ($run['results'][$index] !== $expected) {
                $wrong++;
            }
        }
        if ($wrong > 0) {
            $differ[] = 'set ' . $set . ', ' . $wrong . ' of ' . ERA_SETS[$set][1];
        }
    }
    $check($problems === [] && $differ === [],
        'With opcache.jit=' . $mode . ' and a JIT buffer, PHP ' . $php . ' gives the result the JIT off gives in every case'
        . ($problems !== [] ? ': ' . implode('; ', $problems) : '') . ($differ !== [] ? ': cases differ in ' . implode('; ', $differ) : ''));
}

fwrite(STDOUT, "\nEditor Recovery alignment test: {$passes} passed, {$failures} failed.\n");
exit($failures > 0 ? 1 : 0);

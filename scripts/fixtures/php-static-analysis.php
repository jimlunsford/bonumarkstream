<?php
/**
 * Static analysis of Bonumark Stream's own PHP, for the checks of Work 60:
 * scripts/include-closure-test.php, scripts/unreferenced-functions-test.php
 * and scripts/function-exists-guards-test.php. It reads the source with
 * PHP's tokenizer; nothing it reads is run.
 *
 * The files it reads are the application's: every PHP file outside scripts/,
 * and the four CLI tools in scripts/ that an owner runs
 * (run-scheduled-tasks.php, run-migrations.php, deployment-check.php and
 * deploy-update.php). Tests and development tools are left out;
 * scripts/unreferenced-functions-test.php reads them only for the functions
 * they call.
 *
 * What a file has loaded at a point in its code (its "context") is worked
 * out from the require, require_once, include and include_once lines whose
 * path is written out (__DIR__ . '/x.php', dirname(__DIR__) . '/x.php'):
 *
 * - A require outside any function loads its file and everything that file
 *   loads the same way, transitively: the file's require closure. Code
 *   outside any function has what the lines above it loaded; a function
 *   has the closure of the whole file, since it runs once the file has
 *   loaded.
 * - A require inside a function or closure counts for the code after it in
 *   that function or closure, whichever branch it sits in. So does a call to
 *   a loader function, one whose body is only require lines.
 * - A closure also has what was loaded where it is written.
 * - A file pulled in with a plain include or require (not _once) is a view:
 *   its code runs inside the file that includes it, so it also has what
 *   every file that includes it had loaded at that line. Theme templates,
 *   theme components and migrations are pulled in with a path the code works
 *   out; they are views of the function that includes them in themes.php,
 *   theme-layouts.php and database.php.
 *
 * A call made where function_exists() has been checked for the function, or
 * for another function the same file defines, is guarded: it runs only when
 * that file has loaded. psa_guard_regions() lists the shapes of check it
 * understands.
 *
 * What is certainly loaded at a point (PsaApplication::certainContext()) is
 * the same, counting only the require lines and loader calls that always run
 * before that point: each stands on its own at the top level of a block that
 * holds the point, not in a branch the point is outside, and not in a switch.
 * For a function, a file's require lines count when they stand at the top
 * level of the file with no return above them.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

/** The CLI tools in scripts/ that an owner runs; the rest of scripts/ is tests and development tools. */
const PSA_OWNER_TOOLS = ['scripts/run-scheduled-tasks.php', 'scripts/run-migrations.php', 'scripts/deployment-check.php', 'scripts/deploy-update.php'];

/**
 * The files pulled in with a path the code works out, as views of the
 * function that pulls them in: [pattern for the file's path, the file
 * that includes it, the function that does].
 */
const PSA_DYNAMIC_VIEWS = [
    ['#^_bonumark_stream/app/views/[^/]+/templates/.+\.php$#', '_bonumark_stream/app/themes.php', 'bms_render_public_theme_template'],
    ['#^_bonumark_stream/app/views/[^/]+/components/.+\.php$#', '_bonumark_stream/app/theme-layouts.php', 'bms_render_core_public_component'],
    ['#^_bonumark_stream/migrations/[^/]+\.php$#', '_bonumark_stream/app/database.php', 'bms_migration_statements'],
    ['#^_bonumark_stream/migrations/php/[^/]+\.php$#', '_bonumark_stream/app/database.php', 'bms_run_migration_step'],
];

/** The application's PHP files under $root, as absolute paths, sorted. */
function psa_application_files(string $root): array
{
    $root = rtrim($root, '/');
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static function (SplFileInfo $file) use ($root): bool {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if ($file->isDir()) {
                return !in_array($relative, ['.git', 'node_modules', 'scripts'], true);
            }
            return str_ends_with($relative, '.php');
        }
    ));
    foreach ($iterator as $file) {
        $files[] = $file->getPathname();
    }
    foreach (PSA_OWNER_TOOLS as $tool) {
        if (is_file($root . '/' . $tool)) {
            $files[] = $root . '/' . $tool;
        }
    }
    $files = array_map(static fn(string $path): string => (string)realpath($path), $files);
    sort($files);
    return array_values(array_unique($files));
}

/** The index of the next (or, with $step -1, previous) token that is not whitespace or a comment. */
function psa_significant(array $tokens, int $index, int $step = 1): ?int
{
    for ($i = $index + $step; $i >= 0 && $i < count($tokens); $i += $step) {
        if (!$tokens[$i]->isIgnorable()) {
            return $i;
        }
    }
    return null;
}

function psa_opens(PhpToken $token): bool
{
    return $token->text === '(' || $token->text === '[' || $token->text === '{' || $token->id === T_CURLY_OPEN || $token->id === T_DOLLAR_OPEN_CURLY_BRACES;
}

function psa_closes(PhpToken $token): bool
{
    return $token->text === ')' || $token->text === ']' || $token->text === '}';
}

/** An operator's text, with the spellings of the logical operators made one. */
function psa_operator(PhpToken $token): string
{
    return match ($token->id) {
        T_BOOLEAN_AND => '&&',
        T_BOOLEAN_OR => '||',
        T_COALESCE => '??',
        T_DOUBLE_ARROW => '=>',
        T_LOGICAL_AND => 'and',
        T_LOGICAL_OR => 'or',
        T_LOGICAL_XOR => 'xor',
        default => $token->text,
    };
}

/** The index of the bracket that closes the one at $open. */
function psa_matching(array $tokens, int $open): ?int
{
    $depth = 0;
    for ($i = $open; $i < count($tokens); $i++) {
        if (psa_opens($tokens[$i])) {
            $depth++;
        } elseif (psa_closes($tokens[$i])) {
            $depth--;
            if ($depth === 0) {
                return $i;
            }
        }
    }
    return null;
}

/** The index of the bracket left open around $index, or null when $index is a statement of its own block. */
function psa_enclosing(array $tokens, int $index): ?int
{
    $depth = 0;
    for ($i = $index - 1; $i >= 0; $i--) {
        if (psa_closes($tokens[$i])) {
            $depth++;
        } elseif (psa_opens($tokens[$i])) {
            if ($depth === 0) {
                return $i;
            }
            $depth--;
        } elseif ($depth === 0 && $tokens[$i]->text === ';') {
            return null;
        }
    }
    return null;
}

/** The index of the first of $stops after $index at its own bracket depth, or of the bracket that closes the group. */
function psa_scan(array $tokens, int $index, array $stops): int
{
    $depth = 0;
    for ($i = $index + 1; $i < count($tokens); $i++) {
        $token = $tokens[$i];
        if (psa_opens($token)) {
            $depth++;
        } elseif (psa_closes($token)) {
            if ($depth === 0) {
                return $i;
            }
            $depth--;
        } elseif ($depth === 0 && in_array(psa_operator($token), $stops, true)) {
            return $i;
        }
    }
    return count($tokens) - 1;
}

/**
 * The path a require expression names, when it is written out: string
 * literals, __DIR__, dirname(__DIR__) and dirname(__DIR__, n) joined with
 * dots. Null for any other expression.
 */
function psa_include_path(array $expression, string $directory): ?string
{
    $parts = [];
    $count = count($expression);
    for ($i = 0; $i < $count; $i++) {
        $token = $expression[$i];
        if ($token->isIgnorable() || $token->text === '.' || $token->text === '(' || $token->text === ')') {
            continue;
        }
        if ($token->id === T_DIR) {
            $parts[] = $directory;
        } elseif ($token->id === T_CONSTANT_ENCAPSED_STRING) {
            $parts[] = stripcslashes(substr($token->text, 1, -1));
        } elseif ($token->id === T_STRING && strtolower($token->text) === 'dirname') {
            $depth = 0;
            $base = null;
            $levels = 1;
            for ($i++; $i < $count; $i++) {
                $inner = $expression[$i];
                if ($inner->text === '(') {
                    $depth++;
                } elseif ($inner->text === ')') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                } elseif ($inner->id === T_DIR) {
                    $base = $directory;
                } elseif ($inner->id === T_LNUMBER) {
                    $levels = (int)$inner->text;
                } elseif (!$inner->isIgnorable() && $inner->text !== ',') {
                    return null;
                }
            }
            if ($base === null) {
                return null;
            }
            $parts[] = dirname($base, $levels);
        } else {
            return null;
        }
    }
    if ($parts === []) {
        return null;
    }
    $path = implode('', $parts);
    return realpath($path) ?: $path;
}

/**
 * One file read: its scopes (the file, each function, method, closure and
 * class), the functions it defines, its require lines, its calls to bms_
 * functions, the strings that name a bms_ function, and its
 * function_exists() checks.
 */
function psa_read_file(string $path, string $root): array
{
    $tokens = PhpToken::tokenize((string)file_get_contents($path));
    $file = [
        'path' => $path,
        'relative' => substr($path, strlen(rtrim($root, '/')) + 1),
        'tokens' => $tokens,
        'scopes' => [0 => ['kind' => 'file', 'name' => '', 'parent' => null, 'declared' => 0, 'open' => null, 'close' => count($tokens)]],
        'functions' => [],
        'requires' => [],
        'calls' => [],
        'strings' => [],
        'guards' => [],
    ];
    $stack = [];          // open braces: ['scope' => id] or ['scope' => null] for a plain block
    $pending = null;      // a function, closure or class waiting for its opening brace
    $current = static function () use (&$stack): int {
        for ($k = count($stack) - 1; $k >= 0; $k--) {
            if ($stack[$k] !== null) {
                return $stack[$k];
            }
        }
        return 0;
    };
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if ($token->text === '{' || $token->id === T_CURLY_OPEN || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
            if ($pending !== null && $token->text === '{') {
                $file['scopes'][$pending]['open'] = $i;
                $stack[] = $pending;
                $pending = null;
            } else {
                $stack[] = null;
            }
            continue;
        }
        if ($token->text === '}') {
            $closed = array_pop($stack);
            if ($closed !== null) {
                $file['scopes'][$closed]['close'] = $i;
            }
            continue;
        }
        if ($token->text === ';' && $pending !== null) {
            $pending = null; // an abstract or interface method has no body
            continue;
        }
        $scope = $current();
        if ($token->id === T_FUNCTION) {
            $previous = psa_significant($tokens, $i, -1);
            if ($previous !== null && $tokens[$previous]->id === T_USE) {
                continue; // use function ...;
            }
            $next = psa_significant($tokens, $i);
            if ($next !== null && $tokens[$next]->text === '&') {
                $next = psa_significant($tokens, $next);
            }
            $id = count($file['scopes']);
            $inClass = $file['scopes'][$scope]['kind'] === 'class';
            if ($next !== null && $tokens[$next]->id === T_STRING) {
                $name = $tokens[$next]->text;
                $file['scopes'][$id] = ['kind' => $inClass ? 'method' : 'function', 'name' => $name, 'parent' => $scope, 'declared' => $i, 'open' => null, 'close' => null, 'line' => $token->line];
                if (!$inClass) {
                    $file['functions'][strtolower($name)] = ['name' => $name, 'line' => $token->line, 'scope' => $id, 'conditional' => $stack !== []];
                }
            } else {
                $file['scopes'][$id] = ['kind' => 'closure', 'name' => '', 'parent' => $scope, 'declared' => $i, 'open' => null, 'close' => null, 'line' => $token->line];
            }
            $pending = $id;
            continue;
        }
        if (in_array($token->id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            $previous = psa_significant($tokens, $i, -1);
            if ($previous !== null && $tokens[$previous]->id === T_DOUBLE_COLON) {
                continue; // Foo::class
            }
            $id = count($file['scopes']);
            $next = psa_significant($tokens, $i);
            $file['scopes'][$id] = ['kind' => 'class', 'name' => $next !== null && $tokens[$next]->id === T_STRING ? $tokens[$next]->text : '', 'parent' => $scope, 'declared' => $i, 'open' => null, 'close' => null, 'line' => $token->line];
            $pending = $id;
            continue;
        }
        if (in_array($token->id, [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
            $expression = [];
            for ($j = $i + 1; $j < $count && $tokens[$j]->text !== ';'; $j++) {
                $expression[] = $tokens[$j];
            }
            $file['requires'][] = [
                'pos' => $i,
                'line' => $token->line,
                'kind' => strtolower($token->text),
                'target' => psa_include_path($expression, dirname($path)),
                'scope' => $scope,
            ];
            continue;
        }
        if ($token->id === T_STRING || $token->id === T_NAME_FULLY_QUALIFIED) {
            $lower = strtolower(ltrim($token->text, '\\'));
            $next = psa_significant($tokens, $i);
            if ($next === null || $tokens[$next]->text !== '(') {
                continue;
            }
            $previous = psa_significant($tokens, $i, -1);
            if ($lower === 'function_exists') {
                $argument = psa_significant($tokens, $next);
                $close = $argument !== null ? psa_significant($tokens, $argument) : null;
                if ($argument !== null && $tokens[$argument]->id === T_CONSTANT_ENCAPSED_STRING && $close !== null && $tokens[$close]->text === ')') {
                    $name = strtolower(ltrim(stripcslashes(substr($tokens[$argument]->text, 1, -1)), '\\'));
                    if (str_starts_with($name, 'bms_')) {
                        $file['guards'][] = ['name' => $name, 'pos' => $i, 'line' => $token->line, 'scope' => $scope,
                            'negated' => $previous !== null && $tokens[$previous]->text === '!', 'close' => $close];
                    }
                }
                continue;
            }
            if (!str_starts_with($lower, 'bms_')) {
                continue;
            }
            if ($previous !== null && in_array($tokens[$previous]->id, [T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW, T_CONST], true)) {
                continue;
            }
            if ($previous !== null && $tokens[$previous]->text === '&') {
                $before = psa_significant($tokens, $previous, -1);
                if ($before !== null && $tokens[$before]->id === T_FUNCTION) {
                    continue;
                }
            }
            $file['calls'][] = ['name' => $lower, 'pos' => $i, 'line' => $token->line, 'scope' => $scope];
            continue;
        }
        if ($token->id === T_CONSTANT_ENCAPSED_STRING) {
            $value = stripcslashes(substr($token->text, 1, -1));
            if (preg_match('/^\\\\?bms_[A-Za-z0-9_]+$/', $value) === 1) {
                $file['strings'][] = ['name' => strtolower(ltrim($value, '\\')), 'pos' => $i, 'line' => $token->line, 'scope' => $scope];
            }
        }
    }
    return $file;
}

/**
 * The regions of code a function_exists() check protects, as [start, end]
 * token ranges (both ends excluded), and the shape of the check:
 *
 *   function_exists('f') && f()            and
 *   function_exists('f') && x ? f() : y    and-ternary
 *   function_exists('f') ? f() : y         ternary
 *   !function_exists('f') ? y : f()        ternary-not
 *   !function_exists('f') || f()           or-not
 *   !function_exists('f') || x ? y : f()   or-not-ternary
 *   if (function_exists('f') && ...) { f(); }                 if
 *   if (!function_exists('f') || ...) { ... } else { f(); }   if-not-else
 *   if (!function_exists('f') || ...) { return; } f();        if-not-exit
 *
 * Anything else ("other", "if-not") protects nothing.
 */
function psa_guard_regions(array $tokens, array $guard): array
{
    $start = $guard['negated'] ? (int)psa_significant($tokens, $guard['pos'], -1) : $guard['pos'];
    $close = $guard['close'];
    $negated = $guard['negated'];
    $regions = [];
    $shape = 'other';
    $next = psa_significant($tokens, $close);
    $operator = $next !== null ? psa_operator($tokens[$next]) : '';
    if (!$negated && ($operator === '&&' || $operator === 'and')) {
        $end = psa_scan($tokens, $close, ['||', 'or', 'xor', '?', '??', ':', ',', ';', '=>']);
        $regions[] = [$close, $end];
        $shape = 'and';
        if ($tokens[$end]->text === '?') {
            $regions[] = [$end, psa_scan($tokens, $end, [':'])];
            $shape = 'and-ternary';
        }
    } elseif (!$negated && $operator === '?') {
        $regions[] = [$next, psa_scan($tokens, $next, [':'])];
        $shape = 'ternary';
    } elseif ($negated && ($operator === '||' || $operator === 'or')) {
        $end = psa_scan($tokens, $close, ['and', 'xor', '?', '??', ':', ',', ';', '=>']);
        $regions[] = [$close, $end];
        $shape = 'or-not';
        if ($tokens[$end]->text === '?') {
            $colon = psa_scan($tokens, $end, [':']);
            $regions[] = [$colon, psa_scan($tokens, $colon, [',', ';', '=>', '??'])];
            $shape = 'or-not-ternary';
        }
    } elseif ($negated && $operator === '?') {
        $colon = psa_scan($tokens, $next, [':']);
        $regions[] = [$colon, psa_scan($tokens, $colon, [',', ';', '=>', '??'])];
        $shape = 'ternary-not';
    }

    // The condition of an if or elseif.
    $open = psa_enclosing($tokens, $start);
    if ($open === null || $tokens[$open]->text !== '(') {
        return ['regions' => $regions, 'shape' => $shape];
    }
    $keyword = psa_significant($tokens, $open, -1);
    if ($keyword === null || !in_array($tokens[$keyword]->id, [T_IF, T_ELSEIF], true)) {
        return ['regions' => $regions, 'shape' => $shape];
    }
    $conditionClose = (int)psa_matching($tokens, $open);
    $hasOr = false;
    $hasAnd = false;
    $depth = 0;
    for ($i = $open + 1; $i < $conditionClose; $i++) {
        if (psa_opens($tokens[$i])) {
            $depth++;
        } elseif (psa_closes($tokens[$i])) {
            $depth--;
        } elseif ($depth === 0) {
            $operator = psa_operator($tokens[$i]);
            $hasOr = $hasOr || in_array($operator, ['||', 'or', 'xor'], true);
            $hasAnd = $hasAnd || in_array($operator, ['&&', 'and'], true);
        }
    }
    $body = psa_significant($tokens, $conditionClose);
    if ($body === null || $tokens[$body]->text === ':') {
        return ['regions' => $regions, 'shape' => $shape]; // the alternative syntax is not read
    }
    $bodyEnd = $tokens[$body]->text === '{' ? (int)psa_matching($tokens, $body) : psa_scan($tokens, $conditionClose, [';']);
    if (!$negated && !$hasOr) {
        $regions[] = [$body - 1, $bodyEnd];
        return ['regions' => $regions, 'shape' => 'if'];
    }
    if ($negated && !$hasAnd) {
        $after = psa_significant($tokens, $bodyEnd);
        if ($after !== null && $tokens[$after]->id === T_ELSE) {
            $else = psa_significant($tokens, $after);
            if ($else !== null && $tokens[$else]->text === '{') {
                $regions[] = [$else, (int)psa_matching($tokens, $else)];
                return ['regions' => $regions, 'shape' => 'if-not-else'];
            }
        }
        if (psa_body_leaves($tokens, $body, $bodyEnd)) {
            $block = psa_enclosing($tokens, $keyword);
            $regions[] = [$bodyEnd, $block !== null ? (int)psa_matching($tokens, $block) : count($tokens)];
            return ['regions' => $regions, 'shape' => 'if-not-exit'];
        }
        return ['regions' => $regions, 'shape' => $shape === 'other' ? 'if-not' : $shape];
    }
    return ['regions' => $regions, 'shape' => $shape];
}

/**
 * Whether the statement that starts at token $position, in scope $scope of
 * $file, always runs before token $target: it stands on its own at the top
 * level of a block that holds $target (the scope's own body, or a block in
 * it), not in a switch, whose cases can jump past it. With $target null, it
 * stands at the top level of the scope's body. With $noReturnBefore, no
 * return statement of the scope's own code comes before it either.
 */
function psa_runs_before(array $file, int $position, int $scope, ?int $target, bool $noReturnBefore = false): bool
{
    $tokens = $file['tokens'];
    $previous = psa_significant($tokens, $position, -1);
    if ($previous !== null && $tokens[$previous]->text === ':') {
        // only the colon that opens a block of the alternative syntax
        $before = psa_significant($tokens, $previous, -1);
        $keyword = $before !== null && $tokens[$before]->text === ')' ? psa_significant($tokens, (int)psa_opening($tokens, $before), -1) : $before;
        if ($keyword === null || !in_array($tokens[$keyword]->id, [T_IF, T_ELSEIF, T_ELSE, T_FOREACH, T_FOR, T_WHILE, T_DECLARE], true)) {
            return false;
        }
    } elseif ($previous !== null && !in_array($tokens[$previous]->text, [';', '{', '}'], true)
        && !in_array($tokens[$previous]->id, [T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML], true)) {
        return false; // inside an expression, or the body of a control structure written without braces
    }
    $nested = [];
    foreach ($file['scopes'] as $id => $nestedScope) {
        if ($id !== 0 && $nestedScope['parent'] === $scope && $nestedScope['open'] !== null && $nestedScope['close'] !== null) {
            $nested[$nestedScope['open']] = $nestedScope['close'];
        }
    }
    $open = $file['scopes'][$scope]['open'];
    $end = $target ?? $position;
    $blocks = [];    // the blocks open at each point: [kind, where it opened]
    $atPosition = null;
    for ($i = $open === null ? 0 : $open + 1; $i <= $end && $i < count($tokens); $i++) {
        if ($i === $position) {
            $atPosition = $blocks;
            if ($target === null) {
                break;
            }
        }
        if ($i === $target) {
            break;
        }
        if (isset($nested[$i])) {
            $i = $nested[$i];
            continue;
        }
        $token = $tokens[$i];
        if ($token->text === '{' || $token->id === T_CURLY_OPEN || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $before = psa_significant($tokens, $i, -1);
            $isSwitch = false;
            if ($before !== null && $tokens[$before]->text === ')') {
                $keyword = psa_significant($tokens, (int)psa_opening($tokens, $before), -1);
                $isSwitch = $keyword !== null && $tokens[$keyword]->id === T_SWITCH;
            }
            $blocks[] = [$isSwitch ? 'switch' : 'block', $i];
        } elseif ($token->text === '}') {
            array_pop($blocks);
        } elseif (in_array($token->id, [T_IF, T_ELSEIF, T_FOREACH, T_FOR, T_WHILE, T_SWITCH, T_DECLARE, T_ELSE], true)) {
            // the alternative syntax: if (...): ... else: ... endif;
            $after = $token->id === T_ELSE ? $i : psa_matching($tokens, (int)psa_significant($tokens, $i));
            $colon = $after !== null ? psa_significant($tokens, $after) : null;
            if ($colon !== null && $tokens[$colon]->text === ':') {
                if ($token->id === T_ELSE || $token->id === T_ELSEIF) {
                    array_pop($blocks);
                }
                $blocks[] = [$token->id === T_SWITCH ? 'switch' : 'block', $i];
            }
        } elseif (in_array($token->id, [T_ENDIF, T_ENDFOREACH, T_ENDFOR, T_ENDWHILE, T_ENDSWITCH, T_ENDDECLARE], true)) {
            array_pop($blocks);
        } elseif ($noReturnBefore && $token->id === T_RETURN && $atPosition === null) {
            return false;
        }
    }
    if ($atPosition === null) {
        return false;
    }
    if ($target === null) {
        return $atPosition === [];
    }
    foreach ($atPosition as [$kind]) {
        if ($kind === 'switch') {
            return false;
        }
    }
    return array_slice($blocks, 0, count($atPosition)) === $atPosition;
}

/** The index of the bracket that opens the one that closes at $close. */
function psa_opening(array $tokens, int $close): ?int
{
    $depth = 0;
    for ($i = $close; $i >= 0; $i--) {
        if (psa_closes($tokens[$i])) {
            $depth++;
        } elseif (psa_opens($tokens[$i])) {
            $depth--;
            if ($depth === 0) {
                return $i;
            }
        }
    }
    return null;
}

/** True when the statement or block from $start to $end always leaves: its last statement returns, throws, exits, continues or breaks. */
function psa_body_leaves(array $tokens, int $start, int $end): bool
{
    $leaving = [T_RETURN, T_THROW, T_EXIT, T_CONTINUE, T_BREAK];
    if ($tokens[$start]->text !== '{') {
        return in_array($tokens[$start]->id, $leaving, true);
    }
    $last = null;
    $statementStarts = true;
    $depth = 0;
    for ($i = $start + 1; $i < $end; $i++) {
        $token = $tokens[$i];
        if ($token->isIgnorable()) {
            continue;
        }
        if ($depth === 0 && $statementStarts) {
            $last = $i;
            $statementStarts = false;
        }
        if (psa_opens($token)) {
            $depth++;
        } elseif (psa_closes($token)) {
            $depth--;
            if ($depth === 0 && $token->text === '}') {
                $statementStarts = true;
            }
        } elseif ($depth === 0 && $token->text === ';') {
            $statementStarts = true;
        }
    }
    return $last !== null && in_array($tokens[$last]->id, $leaving, true);
}

/**
 * The application read whole: every file, the functions each defines, which
 * files each loads, and what is loaded at any point of its code.
 */
final class PsaApplication
{
    /** @var array<string, array> files by absolute path */
    public array $files = [];
    /** @var array<string, list<string>> each bms_ function (lower case) to the files that define it */
    public array $definitions = [];
    /** @var array<string, array<string, true>> each file to the files its require closure holds, itself included */
    private array $closures = [];
    /** @var array<string, list<array{0: string, 1: int, 2: int}>> each view to the places that include it: [file, position, scope] */
    private array $includedAt = [];
    /** @var array<string, list<string>> each loader function (lower case) to the files it requires */
    private array $loaders = [];
    private array $contextCache = [];
    /** @var array<string, array<string, true>> each file to the files it certainly loads, itself included */
    private array $certainClosures = [];
    private array $certainContextCache = [];

    public function __construct(public string $root)
    {
        $this->root = rtrim((string)realpath($root), '/');
        foreach (psa_application_files($this->root) as $path) {
            $this->files[$path] = psa_read_file($path, $this->root);
        }
        foreach ($this->files as $path => $file) {
            foreach ($file['functions'] as $lower => $function) {
                if (str_starts_with($lower, 'bms_')) {
                    $this->definitions[$lower][] = $path;
                }
            }
        }
        foreach ($this->files as $path => $file) {
            $this->closures[$path] = $this->reach([$path]);
            foreach ($file['functions'] as $lower => $function) {
                $targets = $this->loaderTargets($file, $function['scope']);
                if ($targets !== null) {
                    $this->loaders[$lower] = $targets;
                }
            }
            foreach ($file['requires'] as $require) {
                if (in_array($require['kind'], ['require', 'include'], true) && $require['target'] !== null && isset($this->files[$require['target']])) {
                    $this->includedAt[$require['target']][] = [$path, $require['pos'], $require['scope']];
                }
            }
        }
        foreach (PSA_DYNAMIC_VIEWS as [$pattern, $includer, $function]) {
            $includerPath = $this->root . '/' . $includer;
            $site = null;
            foreach ($this->files[$includerPath]['requires'] ?? [] as $require) {
                $scope = $this->files[$includerPath]['scopes'][$require['scope']];
                if ($require['target'] === null && $scope['kind'] === 'function' && strtolower($scope['name']) === $function) {
                    $site = [$includerPath, $require['pos'], $require['scope']];
                }
            }
            if ($site === null) {
                throw new RuntimeException('psa: ' . $includer . ' no longer includes a file in ' . $function . '(); update PSA_DYNAMIC_VIEWS.');
            }
            foreach ($this->files as $path => $file) {
                if (preg_match($pattern, $file['relative']) === 1) {
                    $this->includedAt[$path][] = $site;
                }
            }
        }
    }

    /** The relative path of a file. */
    public function relative(string $path): string
    {
        return $this->files[$path]['relative'] ?? substr($path, strlen($this->root) + 1);
    }

    /** The files reached from $start by require lines outside any function, transitively. */
    private function reach(array $start): array
    {
        $seen = [];
        $queue = $start;
        while ($queue !== []) {
            $path = array_pop($queue);
            if (isset($seen[$path]) || !isset($this->files[$path])) {
                continue;
            }
            $seen[$path] = true;
            foreach ($this->files[$path]['requires'] as $require) {
                if ($require['scope'] === 0 && $require['target'] !== null && !isset($seen[$require['target']])) {
                    $queue[] = $require['target'];
                }
            }
        }
        return $seen;
    }

    /** The files a function requires when its body is only require lines with written-out paths; null for any other function. */
    private function loaderTargets(array $file, int $scope): ?array
    {
        $open = $file['scopes'][$scope]['open'];
        $close = $file['scopes'][$scope]['close'];
        if ($open === null || $close === null) {
            return null;
        }
        $targets = [];
        $tokens = $file['tokens'];
        $expectStatement = true;
        for ($i = $open + 1; $i < $close; $i++) {
            if ($tokens[$i]->isIgnorable()) {
                continue;
            }
            if ($expectStatement) {
                if (!in_array($tokens[$i]->id, [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
                    return null;
                }
                $target = null;
                foreach ($file['requires'] as $require) {
                    if ($require['pos'] === $i) {
                        $target = $require['target'];
                    }
                }
                if ($target === null) {
                    return null;
                }
                $targets[] = $target;
                $expectStatement = false;
            } elseif ($tokens[$i]->text === ';') {
                $expectStatement = true;
            }
        }
        return $targets === [] ? null : $targets;
    }

    /** The closure of $path, itself included. */
    public function closure(string $path): array
    {
        return $this->closures[$path] ?? [$path => true];
    }

    /**
     * The files loaded at token $position of $path, in scope $scope: what a
     * call there can rely on.
     *
     * @return array<string, true>
     */
    public function context(string $path, int $position, int $scope, int $depth = 0): array
    {
        $key = $path . '#' . $scope . '#' . $position;
        if (isset($this->contextCache[$key])) {
            return $this->contextCache[$key];
        }
        $file = $this->files[$path];
        $kind = $file['scopes'][$scope]['kind'];
        if ($kind === 'file') {
            $loaded = [$path => true];
        } elseif ($kind === 'closure') {
            $parent = $file['scopes'][$scope]['parent'];
            $loaded = $this->closure($path) + $this->context($path, $file['scopes'][$scope]['declared'], $parent, $depth + 1);
        } else {
            $loaded = $this->closure($path);
        }
        foreach ($file['requires'] as $require) {
            if ($require['scope'] === $scope && $require['pos'] < $position && $require['target'] !== null) {
                $loaded += $this->closure($require['target']);
            }
        }
        foreach ($file['calls'] as $call) {
            if ($call['scope'] === $scope && $call['pos'] < $position && isset($this->loaders[$call['name']])) {
                foreach ($this->loaders[$call['name']] as $target) {
                    $loaded += $this->closure($target);
                }
            }
        }
        if (isset($this->includedAt[$path]) && $depth < 8) {
            $inherited = null;
            foreach ($this->includedAt[$path] as [$includer, $sitePosition, $siteScope]) {
                $site = $this->context($includer, $sitePosition, $siteScope, $depth + 1);
                $inherited = $inherited === null ? $site : array_intersect_key($inherited, $site);
            }
            $loaded += $inherited ?? [];
        }
        return $this->contextCache[$key] = $loaded;
    }

    /**
     * The files a file certainly loads, itself included: those its require
     * lines at the top level of the file, with no return above them, load,
     * and theirs, transitively. What the file's own functions can rely on.
     *
     * @return array<string, true>
     */
    public function certainClosure(string $path): array
    {
        if (isset($this->certainClosures[$path])) {
            return $this->certainClosures[$path];
        }
        $seen = [];
        $queue = [$path];
        while ($queue !== []) {
            $next = array_pop($queue);
            if (isset($seen[$next]) || !isset($this->files[$next])) {
                continue;
            }
            $seen[$next] = true;
            foreach ($this->files[$next]['requires'] as $require) {
                if ($require['scope'] === 0 && $require['target'] !== null && !isset($seen[$require['target']])
                    && psa_runs_before($this->files[$next], $require['pos'], 0, null, true)) {
                    $queue[] = $require['target'];
                }
            }
        }
        return $this->certainClosures[$path] = $seen;
    }

    /**
     * The files certainly loaded at token $position of $path, in scope
     * $scope: those context() finds, counting only the require lines and
     * loader calls that always run before that point.
     *
     * @return array<string, true>
     */
    public function certainContext(string $path, int $position, int $scope, int $depth = 0): array
    {
        $key = $path . '#' . $scope . '#' . $position;
        if (isset($this->certainContextCache[$key])) {
            return $this->certainContextCache[$key];
        }
        $file = $this->files[$path];
        $kind = $file['scopes'][$scope]['kind'];
        if ($kind === 'file') {
            $loaded = [$path => true];
        } elseif ($kind === 'closure') {
            $parent = $file['scopes'][$scope]['parent'];
            $loaded = $this->certainClosure($path) + $this->certainContext($path, $file['scopes'][$scope]['declared'], $parent, $depth + 1);
        } else {
            $loaded = $this->certainClosure($path);
        }
        foreach ($file['requires'] as $require) {
            if ($require['scope'] === $scope && $require['pos'] < $position && $require['target'] !== null
                && psa_runs_before($file, $require['pos'], $scope, $position)) {
                $loaded += $this->certainClosure($require['target']);
            }
        }
        foreach ($file['calls'] as $call) {
            if ($call['scope'] === $scope && $call['pos'] < $position && isset($this->loaders[$call['name']])
                && psa_runs_before($file, $call['pos'], $scope, $position)) {
                foreach ($this->loaders[$call['name']] as $target) {
                    $loaded += $this->certainClosure($target);
                }
            }
        }
        if (isset($this->includedAt[$path]) && $depth < 8) {
            $inherited = null;
            foreach ($this->includedAt[$path] as [$includer, $sitePosition, $siteScope]) {
                $site = $this->certainContext($includer, $sitePosition, $siteScope, $depth + 1);
                $inherited = $inherited === null ? $site : array_intersect_key($inherited, $site);
            }
            $loaded += $inherited ?? [];
        }
        return $this->certainContextCache[$key] = $loaded;
    }

    /** Whether $name (lower case) is defined, at a point with context $loaded, by a file loaded there. */
    public function definedIn(string $name, array $loaded): bool
    {
        foreach ($this->definitions[$name] ?? [] as $definer) {
            if (isset($loaded[$definer])) {
                return true;
            }
        }
        return false;
    }

    /**
     * The function_exists() check that protects $call in $path, if one does:
     * a check for the called function, or for another function the same file
     * defines, in the same function, whose region holds the call.
     */
    public function guardFor(string $path, array $call): ?array
    {
        $file = $this->files[$path];
        foreach ($file['guards'] as $guard) {
            if ($guard['scope'] !== $call['scope']) {
                continue;
            }
            if ($guard['name'] !== $call['name']
                && array_intersect($this->definitions[$guard['name']] ?? [], $this->definitions[$call['name']] ?? []) === []) {
                continue;
            }
            foreach (psa_guard_regions($file['tokens'], $guard)['regions'] as [$start, $end]) {
                if ($call['pos'] > $start && $call['pos'] < $end) {
                    return $guard;
                }
            }
        }
        return null;
    }
}

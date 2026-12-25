<?php
/**
 * Admin stylesheet inventory for the dead Admin CSS checks (Work 57).
 *
 * bac_parse() reads a stylesheet into its style rules: the selectors, the
 * @media, @supports and @container conditions around the rule, and each
 * declaration, with the line and byte range of everything.
 *
 * bac_markup_index() reads the runtime source (the PHP, JavaScript and JSON
 * that ship, not scripts/ or docs/) and records every class, id and
 * attribute name its markup can contain: every word in a PHP string, inline
 * HTML, a JavaScript string or template, or a JSON value, outside comments.
 * A string that is joined to a value only known at runtime, such as
 * 'status-' . $status or `is-${state}`, gives a prefix or a suffix, and every
 * name with that prefix or suffix counts as possibly present.
 *
 * bac_selector_unmatched() says whether a selector can match that markup: a
 * selector cannot when one of its compound selectors needs a class, id or
 * attribute that is not possibly present. Element names, pseudo-classes and
 * :not() add no requirement, so the answer errs toward "matchable".
 *
 * bac_dead_candidates() returns the rules that no selector can match and
 * whose custom properties nothing uses. A rule is provably dead only if
 * Chrome's CSS coverage also never sees it match on any Admin screen
 * (scripts/admin-css-runtime-test.php).
 *
 * bac_overridden() returns the declarations that always lose to a later one.
 * bac_sentinel_sheet() gives every literal color of a stylesheet a sentinel
 * color of its own, and bac_runtime_findings() reads what a sentinel tour of
 * the Admin found: dead rules, drawn colors off the Admin palette, and the
 * literal colors no toured screen draws.
 */
declare(strict_types=1);

require_once __DIR__ . '/export-ignore.php';

/** The Admin stylesheets, in the order the Admin layout loads them. */
function bac_admin_stylesheets(): array
{
    return ['assets/admin.css', 'assets/admin-shell.css', 'assets/admin-content-list.css', 'assets/admin-editor-workflow.css', 'assets/admin-media-library.css',
        'assets/admin-comments.css', 'assets/admin-accounts.css', 'assets/admin-registration.css', 'assets/admin-appearance.css', 'assets/admin-settings.css',
        'assets/admin-places.css', 'assets/admin-operations.css', 'assets/admin-preview-bar.css'];
}

/** The 1-based line of a byte offset. */
function bac_line(string $text, int $offset): int
{
    return substr_count($text, "\n", 0, max(0, min($offset, strlen($text)))) + 1;
}

/** The text with every comment blanked out, keeping every offset and newline. */
function bac_strip_comments(string $css): string
{
    $out = $css;
    $length = strlen($css);
    $quote = '';
    for ($i = 0; $i < $length; $i++) {
        $char = $css[$i];
        if ($quote !== '') {
            if ($char === '\\') {
                $i++;
            } elseif ($char === $quote) {
                $quote = '';
            }
            continue;
        }
        if ($char === '"' || $char === "'") {
            $quote = $char;
            continue;
        }
        if ($char === '/' && ($css[$i + 1] ?? '') === '*') {
            $end = strpos($css, '*/', $i + 2);
            $end = $end === false ? $length : $end + 2;
            for ($j = $i; $j < $end; $j++) {
                if ($out[$j] !== "\n") {
                    $out[$j] = ' ';
                }
            }
            $i = $end - 1;
        }
    }
    return $out;
}

/** The offset of the next $stop character at depth 0 outside strings, or the length. */
function bac_scan_to(string $text, int $from, string $stops): int
{
    $length = strlen($text);
    $depth = 0;
    $quote = '';
    for ($i = $from; $i < $length; $i++) {
        $char = $text[$i];
        if ($quote !== '') {
            if ($char === '\\') {
                $i++;
            } elseif ($char === $quote) {
                $quote = '';
            }
            continue;
        }
        if ($char === '"' || $char === "'") {
            $quote = $char;
        } elseif ($depth <= 0 && str_contains($stops, $char)) {
            return $i;
        } elseif ($char === '(' || $char === '[') {
            $depth++;
        } elseif ($char === ')' || $char === ']') {
            $depth--;
        }
    }
    return $length;
}

/** The offset of the '}' that closes the block opened at $open. */
function bac_block_end(string $text, int $open): int
{
    $depth = 0;
    $length = strlen($text);
    $quote = '';
    for ($i = $open; $i < $length; $i++) {
        $char = $text[$i];
        if ($quote !== '') {
            if ($char === '\\') {
                $i++;
            } elseif ($char === $quote) {
                $quote = '';
            }
            continue;
        }
        if ($char === '"' || $char === "'") {
            $quote = $char;
        } elseif ($char === '{') {
            $depth++;
        } elseif ($char === '}') {
            $depth--;
            if ($depth === 0) {
                return $i;
            }
        }
    }
    throw new RuntimeException('Unclosed block at offset ' . $open . '.');
}

/** Split on a character at depth 0 outside strings. */
function bac_split(string $text, string $separator): array
{
    $parts = [];
    $start = 0;
    while (true) {
        $at = bac_scan_to($text, $start, $separator);
        $parts[] = substr($text, $start, $at - $start);
        if ($at >= strlen($text)) {
            return $parts;
        }
        $start = $at + 1;
    }
}

function bac_squash(string $text): string
{
    return trim((string)preg_replace('/\s+/', ' ', $text));
}

/**
 * Parse a stylesheet into style rules, in source order. Each rule has:
 * index, start, end (byte offsets of the selector start and after the
 * closing brace), line, end_line, selector_text, selectors, context (the
 * conditions around it, outermost first), and declarations, each with
 * property, value, important, start, end (the byte range of the
 * declaration and its semicolon), line, end_line.
 */
function bac_parse(string $css): array
{
    $text = bac_strip_comments($css);
    $rules = [];
    $walk = static function (int $from, int $to, array $context) use (&$walk, &$rules, $text): void {
        $at = $from;
        while ($at < $to) {
            while ($at < $to && ctype_space($text[$at])) {
                $at++;
            }
            if ($at >= $to) {
                return;
            }
            $stop = bac_scan_to($text, $at, '{;}');
            if ($stop >= $to || $text[$stop] === '}') {
                return;
            }
            $prelude = substr($text, $at, $stop - $at);
            if ($text[$stop] === ';') {
                $at = $stop + 1;
                continue;
            }
            $close = bac_block_end($text, $stop);
            if (str_starts_with(ltrim($prelude), '@')) {
                $name = strtolower((string)preg_replace('/^@([a-z-]+).*$/s', '$1', ltrim($prelude)));
                if (in_array($name, ['media', 'supports', 'container', 'layer', 'document'], true)) {
                    $walk($stop + 1, $close, array_merge($context, [bac_squash($prelude)]));
                }
                $at = $close + 1;
                continue;
            }
            $selectorText = bac_squash($prelude);
            $declarations = [];
            $position = $stop + 1;
            while ($position < $close) {
                $end = min(bac_scan_to($text, $position, ';'), $close);
                $piece = substr($text, $position, $end - $position);
                if (trim($piece) !== '') {
                    $lead = strlen($piece) - strlen(ltrim($piece));
                    $colon = strpos($piece, ':');
                    if ($colon !== false) {
                        $property = strtolower(trim(substr($piece, 0, $colon)));
                        $value = trim(substr($piece, $colon + 1));
                        $important = false;
                        if (preg_match('/!\s*important\s*$/i', $value) === 1) {
                            $important = true;
                            $value = trim((string)preg_replace('/!\s*important\s*$/i', '', $value));
                        }
                        $start = $position + $lead;
                        $declarationEnd = $end < $close ? $end + 1 : $position + strlen(rtrim($piece));
                        $declarations[] = ['property' => str_starts_with($property, '--') ? trim(substr($piece, $lead, $colon - $lead)) : $property,
                            'value' => $value, 'important' => $important,
                            'start' => $start, 'end' => $declarationEnd, 'line' => bac_line($text, $start), 'end_line' => bac_line($text, $declarationEnd - 1)];
                    }
                }
                $position = $end + 1;
            }
            $start = $at;
            $rules[] = ['index' => count($rules), 'start' => $start, 'end' => $close + 1, 'open' => $stop, 'line' => bac_line($text, $start), 'end_line' => bac_line($text, $close),
                'selector_text' => $selectorText, 'selectors' => array_values(array_filter(array_map('bac_squash', bac_split($selectorText, ',')), 'strlen')),
                'context' => $context, 'declarations' => $declarations];
            $at = $close + 1;
        }
    };
    $walk(0, strlen($text), []);
    return $rules;
}

/** The at-rule blocks of a stylesheet: prelude, start, open, end offsets, and the style rules inside. */
function bac_blocks(string $css): array
{
    $text = bac_strip_comments($css);
    $blocks = [];
    $walk = static function (int $from, int $to) use (&$walk, &$blocks, $text): void {
        $at = $from;
        while ($at < $to) {
            $stop = bac_scan_to($text, $at, '{;}');
            if ($stop >= $to || $text[$stop] === '}') {
                return;
            }
            if ($text[$stop] === ';') {
                $at = $stop + 1;
                continue;
            }
            $close = bac_block_end($text, $stop);
            $prelude = ltrim(substr($text, $at, $stop - $at));
            if (str_starts_with($prelude, '@')) {
                $start = $at + (strlen(substr($text, $at, $stop - $at)) - strlen($prelude));
                $blocks[] = ['prelude' => bac_squash($prelude), 'start' => $start, 'open' => $stop, 'end' => $close + 1, 'line' => bac_line($text, $start), 'end_line' => bac_line($text, $close)];
                $walk($stop + 1, $close);
            }
            $at = $close + 1;
        }
    };
    $walk(0, strlen($text));
    return $blocks;
}

/**
 * The runtime source files: every shipped PHP, JavaScript and JSON file, or
 * every shipped file with one of the extensions named,
 * outside scripts/, docs/ and the release metadata. The repository-only
 * paths, which .gitattributes export-ignores, such as BUILDS.json, never ship.
 */
function bac_runtime_files(string $root, string $extensions = 'php|js|json'): array
{
    $files = [];
    $skip = ['.git', 'scripts', 'docs', 'node_modules', '_bonumark_stream/RELEASE-MANIFEST.json', '_bonumark_stream/PACKAGE.json',
        '_bonumark_stream/backups', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/content', '_bonumark_stream/import-staging', 'media'];
    $ignored = bm_export_ignored_paths($root) ?? [];
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($root, $skip, $ignored): bool {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
        return !in_array($relative, $skip, true) && !bm_export_ignored($relative . ($file->isDir() ? '/' : ''), $ignored);
    }));
    foreach ($iterator as $file) {
        if ($file->isFile() && preg_match('/\.(' . $extensions . ')$/', $file->getFilename()) === 1) {
            $files[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
        }
    }
    sort($files);
    return $files;
}

/**
 * The string pieces of a PHP file, outside comments, each with whether a
 * runtime value is joined directly before or after it.
 *
 * @return list<array{text:string, before:bool, after:bool}>
 */
function bac_php_pieces(string $source): array
{
    $tokens = token_get_all($source);
    $pieces = [];
    $count = count($tokens);
    $significant = static function (int $from, int $step) use ($tokens, $count) {
        for ($i = $from; $i >= 0 && $i < $count; $i += $step) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $token;
        }
        return null;
    };
    $isConcat = static fn($token): bool => $token === '.' || (is_array($token) && $token[0] === T_CONCAT_EQUAL);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token)) {
            continue;
        }
        [$type, $text] = $token;
        if ($type === T_CONSTANT_ENCAPSED_STRING) {
            $body = substr($text, 1, -1);
            $body = $text[0] === '"' ? stripcslashes($body) : str_replace(["\\'", '\\\\'], ["'", '\\'], $body);
            $pieces[] = ['text' => $body, 'before' => $isConcat($significant($i - 1, -1)), 'after' => $isConcat($significant($i + 1, 1))];
        } elseif ($type === T_ENCAPSED_AND_WHITESPACE) {
            // A piece of a "..." string or a heredoc around a variable.
            $previous = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            $quoteBefore = $previous === '"' || (is_array($previous) && $previous[0] === T_START_HEREDOC);
            $quoteAfter = $next === '"' || (is_array($next) && $next[0] === T_END_HEREDOC);
            $pieces[] = ['text' => $text, 'before' => !$quoteBefore, 'after' => !$quoteAfter];
        } elseif ($type === T_INLINE_HTML) {
            $pieces[] = ['text' => $text, 'before' => $i > 0, 'after' => $i < $count - 1];
        }
    }
    // A sprintf() format joins a value where it says %s or %d.
    $split = [];
    foreach ($pieces as $piece) {
        $parts = preg_split('/%(?:\d+\$)?[-+ 0]*\d*(?:\.\d+)?[sdfu]/', $piece['text']);
        $last = count($parts) - 1;
        foreach ($parts as $index => $part) {
            $split[] = ['text' => $part, 'before' => $index > 0 || $piece['before'], 'after' => $index < $last || $piece['after']];
        }
    }
    return $split;
}

/**
 * The string pieces of a JavaScript file, outside comments: quoted strings
 * and template literal pieces, each with whether a runtime value is joined
 * directly before or after it.
 */
function bac_js_pieces(string $source): array
{
    $pieces = [];
    $length = strlen($source);
    $previousSignificant = '';
    $significantAfter = static function (int $from) use ($source, $length): string {
        for ($i = $from; $i < $length; $i++) {
            if (ctype_space($source[$i])) {
                continue;
            }
            if ($source[$i] === '/' && ($source[$i + 1] ?? '') === '*') {
                $end = strpos($source, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;
                continue;
            }
            return $source[$i];
        }
        return '';
    };
    for ($i = 0; $i < $length; $i++) {
        $char = $source[$i];
        if ($char === '/' && ($source[$i + 1] ?? '') === '/') {
            $end = strpos($source, "\n", $i);
            $i = $end === false ? $length : $end;
            continue;
        }
        if ($char === '/' && ($source[$i + 1] ?? '') === '*') {
            $end = strpos($source, '*/', $i + 2);
            $i = $end === false ? $length : $end + 1;
            continue;
        }
        if ($char === '/' && ($previousSignificant === '' || str_contains('(,=:[!&|?{};+-*%<>~^', $previousSignificant))) {
            // A regular expression literal.
            $inClass = false;
            for ($j = $i + 1; $j < $length; $j++) {
                if ($source[$j] === '\\') {
                    $j++;
                } elseif ($source[$j] === '[') {
                    $inClass = true;
                } elseif ($source[$j] === ']') {
                    $inClass = false;
                } elseif ($source[$j] === '/' && !$inClass) {
                    break;
                } elseif ($source[$j] === "\n") {
                    break;
                }
            }
            $pieces[] = ['text' => substr($source, $i + 1, $j - $i - 1), 'before' => false, 'after' => false];
            $i = $j;
            $previousSignificant = 'r';
            continue;
        }
        if ($char === '"' || $char === "'") {
            $body = '';
            for ($j = $i + 1; $j < $length && $source[$j] !== $char; $j++) {
                if ($source[$j] === '\\') {
                    $body .= $source[$j + 1] ?? '';
                    $j++;
                    continue;
                }
                $body .= $source[$j];
            }
            $pieces[] = ['text' => $body, 'before' => $previousSignificant === '+', 'after' => $significantAfter($j + 1) === '+'];
            $i = $j;
            $previousSignificant = 's';
            continue;
        }
        if ($char === '`') {
            // A template literal: each piece between ${...} is joined to a value.
            $body = '';
            $before = $previousSignificant === '+';
            for ($j = $i + 1; $j < $length; $j++) {
                if ($source[$j] === '\\') {
                    $body .= $source[$j + 1] ?? '';
                    $j++;
                    continue;
                }
                if ($source[$j] === '`') {
                    break;
                }
                if ($source[$j] === '$' && ($source[$j + 1] ?? '') === '{') {
                    $pieces[] = ['text' => $body, 'before' => $before, 'after' => true];
                    $body = '';
                    $before = true;
                    $depth = 0;
                    for ($j += 1; $j < $length; $j++) {
                        if ($source[$j] === '{') {
                            $depth++;
                        } elseif ($source[$j] === '}') {
                            $depth--;
                            if ($depth === 0) {
                                break;
                            }
                        } elseif ($source[$j] === '`' || $source[$j] === '"' || $source[$j] === "'") {
                            // A string inside the expression: read it as its own piece.
                            $quote = $source[$j];
                            $inner = '';
                            for ($k = $j + 1; $k < $length && $source[$k] !== $quote; $k++) {
                                if ($source[$k] === '\\') {
                                    $k++;
                                    continue;
                                }
                                $inner .= $source[$k];
                            }
                            $pieces[] = ['text' => $inner, 'before' => true, 'after' => true];
                            $j = $k;
                        }
                    }
                    continue;
                }
                $body .= $source[$j];
            }
            $pieces[] = ['text' => $body, 'before' => $before, 'after' => $significantAfter($j + 1) === '+'];
            $i = $j;
            $previousSignificant = 's';
            continue;
        }
        if (!ctype_space($char)) {
            $previousSignificant = ctype_alnum($char) || $char === '_' || $char === '$' || $char === ')' || $char === ']' ? 'w' : $char;
        }
    }
    return $pieces;
}

/** Every string value in a JSON document. */
function bac_json_pieces(string $source): array
{
    $pieces = [];
    $data = json_decode($source, true);
    array_walk_recursive($data, static function ($value, $key) use (&$pieces): void {
        $pieces[] = ['text' => (string)$key, 'before' => false, 'after' => false];
        if (is_string($value)) {
            $pieces[] = ['text' => $value, 'before' => false, 'after' => false];
        }
    });
    return $pieces;
}

/**
 * The names the runtime markup can contain.
 *
 * @return array{tokens: array<string,true>, prefixes: array<string,list<string>>, suffixes: array<string,list<string>>, text: string}
 */
function bac_markup_index(string $root): array
{
    $tokens = [];
    $prefixes = [];
    $suffixes = [];
    $text = '';
    foreach (bac_runtime_files($root) as $file) {
        $source = (string)file_get_contents($root . '/' . $file);
        $pieces = match (pathinfo($file, PATHINFO_EXTENSION)) {
            'php' => bac_php_pieces($source),
            'js' => bac_js_pieces($source),
            default => bac_json_pieces($source),
        };
        foreach ($pieces as $piece) {
            $body = $piece['text'];
            $text .= $body . "\n";
            foreach (preg_split('/[^A-Za-z0-9_-]+/', $body) ?: [] as $word) {
                if ($word !== '') {
                    $tokens[$word] = true;
                }
            }
            // el.dataset.placeSelect is the data-place-select attribute.
            if (preg_match_all('/\bdataset\.([A-Za-z][A-Za-z0-9]*)/', $body, $matches) > 0) {
                foreach ($matches[1] as $name) {
                    $tokens['data-' . strtolower((string)preg_replace('/([A-Z])/', '-$1', $name))] = true;
                }
            }
            if ($piece['after'] && preg_match('/([A-Za-z0-9_-]*[-_])$/', $body, $match) === 1 && $match[1] !== '-' && $match[1] !== '_') {
                $prefixes[$match[1]][bac_attribute_kind(substr($body, 0, -strlen($match[1])))][] = $file;
            }
            if ($piece['before'] && preg_match('/^([-_][A-Za-z0-9_-]*)/', $body, $match) === 1 && $match[1] !== '-' && $match[1] !== '_') {
                $suffixes[$match[1]]['unknown'][] = $file;
            }
        }
        if (pathinfo($file, PATHINFO_EXTENSION) === 'js' && preg_match_all('/\bdataset\.([A-Za-z][A-Za-z0-9]*)/', $source, $matches) > 0) {
            foreach ($matches[1] as $name) {
                $tokens['data-' . strtolower((string)preg_replace('/([A-Z])/', '-$1', $name))] = true;
            }
        }
    }
    foreach ([&$prefixes, &$suffixes] as &$list) {
        foreach ($list as $affix => $kinds) {
            foreach ($kinds as $kind => $files) {
                $list[$affix][$kind] = array_values(array_unique($files));
            }
        }
    }
    unset($list);
    ksort($prefixes);
    ksort($suffixes);
    return ['tokens' => $tokens, 'prefixes' => $prefixes, 'suffixes' => $suffixes, 'text' => $text];
}

/**
 * What a string joined to a runtime value builds, from the text before it:
 * a class name inside class="...", an id inside id="..." or an attribute
 * that names one, another attribute's value, or unknown when the string
 * is not inside an attribute.
 */
function bac_attribute_kind(string $before): string
{
    if (preg_match('/([A-Za-z_:][-A-Za-z0-9_:.]*)\s*=\s*(["\'])([^"\']*)$/', $before, $match) !== 1) {
        return 'unknown';
    }
    $attribute = strtolower($match[1]);
    return match (true) {
        $attribute === 'class' => 'class',
        in_array($attribute, ['id', 'for', 'form', 'list', 'headers', 'aria-labelledby', 'aria-describedby', 'aria-controls', 'aria-owns', 'aria-activedescendant', 'aria-details', 'aria-errormessage'], true) => 'id',
        default => 'value',
    };
}

/**
 * Whether a name can be present in the markup, and why. $as is class, id
 * or value: a class or id name, or an attribute value.
 */
function bac_name_present(array $index, string $name, string $as = 'class'): ?string
{
    if (isset($index['tokens'][$name])) {
        return 'literal';
    }
    $applies = static fn(string $kind): bool => $kind === 'unknown' || $kind === $as || $as === 'value';
    foreach (['prefixes' => 'str_starts_with', 'suffixes' => 'str_ends_with'] as $list => $test) {
        foreach ($index[$list] as $affix => $kinds) {
            if (!$test($name, (string)$affix)) {
                continue;
            }
            foreach ($kinds as $kind => $files) {
                if ($applies($kind)) {
                    return ($list === 'prefixes' ? 'prefix ' : 'suffix ') . $affix . ' in ' . $kind . ' (' . implode(', ', $files) . ')';
                }
            }
        }
    }
    return null;
}

/**
 * Split a selector into its compound selectors, each a list of simple
 * selectors: [kind, name, argument]. Kinds: type, class, id, attr, pseudo,
 * pseudo-element.
 */
function bac_compounds(string $selector): array
{
    $compounds = [];
    $current = [];
    $length = strlen($selector);
    $identifier = static function (int &$i) use ($selector, $length): string {
        $name = '';
        while ($i < $length && (ctype_alnum($selector[$i]) || in_array($selector[$i], ['-', '_', '\\'], true) || ord($selector[$i]) > 127)) {
            if ($selector[$i] === '\\') {
                $name .= $selector[$i + 1] ?? '';
                $i += 2;
                continue;
            }
            $name .= $selector[$i++];
        }
        return $name;
    };
    for ($i = 0; $i < $length;) {
        $char = $selector[$i];
        if (ctype_space($char) || $char === '>' || $char === '+' || $char === '~') {
            if ($current !== []) {
                $compounds[] = $current;
                $current = [];
            }
            $i++;
            continue;
        }
        if ($char === '.') {
            $i++;
            $current[] = ['class', $identifier($i), ''];
        } elseif ($char === '#') {
            $i++;
            $current[] = ['id', $identifier($i), ''];
        } elseif ($char === '[') {
            $end = bac_scan_to($selector, $i + 1, ']');
            $current[] = ['attr', substr($selector, $i + 1, $end - $i - 1), ''];
            $i = $end + 1;
        } elseif ($char === ':') {
            $element = ($selector[$i + 1] ?? '') === ':';
            $i += $element ? 2 : 1;
            $name = strtolower($identifier($i));
            $argument = '';
            if (($selector[$i] ?? '') === '(') {
                $end = bac_scan_to($selector, $i + 1, ')');
                $argument = substr($selector, $i + 1, $end - $i - 1);
                $i = $end + 1;
            }
            $current[] = [$element ? 'pseudo-element' : 'pseudo', $name, $argument];
        } elseif ($char === '*') {
            $i++;
            $current[] = ['type', '*', ''];
        } else {
            $name = $identifier($i);
            if ($name === '') {
                $i++;
                continue;
            }
            $current[] = ['type', strtolower($name), ''];
        }
    }
    if ($current !== []) {
        $compounds[] = $current;
    }
    return $compounds;
}

/**
 * Whether a selector can match the runtime markup. Returns null when it can,
 * or the first requirement that nothing provides, such as ".theme-card".
 */
function bac_selector_unmatched(array $index, string $selector): ?string
{
    foreach (bac_compounds($selector) as $compound) {
        foreach ($compound as [$kind, $name, $argument]) {
            if ($kind === 'class' && bac_name_present($index, $name) === null) {
                return '.' . $name;
            }
            if ($kind === 'id' && bac_name_present($index, $name, 'id') === null) {
                return '#' . $name;
            }
            if ($kind === 'attr') {
                if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_:-]*)\s*(?:([~|^$*]?=)\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s\]]+))\s*(?:[iIsS])?)?\s*$/', $name, $match) !== 1) {
                    continue;
                }
                $attribute = strtolower($match[1]);
                if (!isset($index['tokens'][$attribute])) {
                    return '[' . $name . ']';
                }
                $operator = $match[2] ?? '';
                $value = ($match[3] ?? '') . ($match[4] ?? '') . ($match[5] ?? '');
                if ($operator === '' || $value === '' || in_array($attribute, ['class', 'style', 'href', 'src', 'type', 'name', 'value', 'role', 'lang', 'dir'], true) && $operator !== '=') {
                    continue;
                }
                if (in_array($operator, ['=', '~=', '|='], true) && preg_match('/^[A-Za-z0-9_-]+$/', $value) === 1) {
                    if (bac_name_present($index, $value, 'value') === null) {
                        return '[' . $name . ']';
                    }
                } elseif (!str_contains($index['text'], $value)) {
                    return '[' . $name . ']';
                }
            }
            if ($kind === 'pseudo' && in_array($name, ['is', 'where', 'matches', '-webkit-any', 'has'], true)) {
                $any = false;
                $first = '';
                foreach (bac_split($argument, ',') as $inner) {
                    $inner = ltrim(trim($inner), '>+~ ');
                    $missing = bac_selector_unmatched($index, $inner);
                    if ($missing === null) {
                        $any = true;
                        break;
                    }
                    $first = $first ?: $missing;
                }
                if (!$any) {
                    return ':' . $name . '(' . $first . ')';
                }
            }
        }
    }
    return null;
}

/** The custom properties a stylesheet text uses with var(). */
function bac_custom_properties_used(string $text): array
{
    preg_match_all('/var\(\s*(--[A-Za-z0-9_-]+)/', $text, $matches);
    return array_fill_keys($matches[1], true);
}

/**
 * Every place outside its own declarations where a custom property name is
 * used: var() in any CSS the site ships, or the name in runtime PHP or JS.
 */
function bac_custom_property_index(string $root): array
{
    $used = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
        if (!$file->isFile() || preg_match('#^(?:\.git|scripts|docs|node_modules|media)/#', $relative) === 1) {
            continue;
        }
        $extension = pathinfo($relative, PATHINFO_EXTENSION);
        $source = '';
        if ($extension === 'css') {
            $source = bac_strip_comments((string)file_get_contents($file->getPathname()));
            foreach (array_keys(bac_custom_properties_used($source)) as $name) {
                $used[$name][] = $relative;
            }
        } elseif (in_array($extension, ['php', 'js', 'json'], true)) {
            $pieces = match ($extension) {
                'php' => bac_php_pieces((string)file_get_contents($file->getPathname())),
                'js' => bac_js_pieces((string)file_get_contents($file->getPathname())),
                default => bac_json_pieces((string)file_get_contents($file->getPathname())),
            };
            foreach ($pieces as $piece) {
                if (preg_match_all('/(--[A-Za-z][A-Za-z0-9_-]*)/', $piece['text'], $matches) > 0) {
                    foreach ($matches[1] as $name) {
                        $used[$name][] = $relative;
                    }
                }
            }
        }
    }
    foreach ($used as $name => $files) {
        $used[$name] = array_values(array_unique($files));
    }
    return $used;
}

/**
 * The rules of the Admin stylesheets that are statically unmatched and whose
 * custom properties nothing uses, keyed "file:line".
 */
function bac_dead_candidates(string $root, ?array $index = null, ?array $properties = null): array
{
    $index ??= bac_markup_index($root);
    $properties ??= bac_custom_property_index($root);
    $candidates = [];
    foreach (bac_admin_stylesheets() as $file) {
        if (!is_file($root . '/' . $file)) {
            continue;
        }
        foreach (bac_parse((string)file_get_contents($root . '/' . $file)) as $rule) {
            $reasons = [];
            foreach ($rule['selectors'] as $selector) {
                $missing = bac_selector_unmatched($index, $selector);
                if ($missing === null) {
                    continue 2;
                }
                $reasons[] = $missing;
            }
            foreach ($rule['declarations'] as $declaration) {
                if (str_starts_with($declaration['property'], '--') && isset($properties[$declaration['property']])) {
                    continue 2;
                }
            }
            $rule['file'] = $file;
            $rule['missing'] = $reasons;
            $candidates[$file . ':' . $rule['line']] = $rule;
        }
    }
    return $candidates;
}

/** A selector with one space around each combinator, outside brackets and parentheses. */
function bac_normalize_selector(string $selector): string
{
    $out = '';
    $depth = 0;
    $length = strlen($selector);
    for ($i = 0; $i < $length; $i++) {
        $char = $selector[$i];
        if ($char === '(' || $char === '[') {
            $depth++;
        } elseif ($char === ')' || $char === ']') {
            $depth--;
        }
        if ($depth === 0 && in_array($char, ['>', '+', '~'], true)) {
            $out = rtrim($out) . ' ' . $char . ' ';
            while ($i + 1 < $length && ctype_space($selector[$i + 1])) {
                $i++;
            }
            continue;
        }
        $out .= $char;
    }
    return bac_squash($out);
}

/** The CSS named colors, lower case. */
function bac_named_colors(): array
{
    return ['aliceblue', 'antiquewhite', 'aqua', 'aquamarine', 'azure', 'beige', 'bisque', 'black', 'blanchedalmond', 'blue', 'blueviolet', 'brown', 'burlywood',
        'cadetblue', 'chartreuse', 'chocolate', 'coral', 'cornflowerblue', 'cornsilk', 'crimson', 'cyan', 'darkblue', 'darkcyan', 'darkgoldenrod', 'darkgray', 'darkgreen',
        'darkgrey', 'darkkhaki', 'darkmagenta', 'darkolivegreen', 'darkorange', 'darkorchid', 'darkred', 'darksalmon', 'darkseagreen', 'darkslateblue', 'darkslategray',
        'darkslategrey', 'darkturquoise', 'darkviolet', 'deeppink', 'deepskyblue', 'dimgray', 'dimgrey', 'dodgerblue', 'firebrick', 'floralwhite', 'forestgreen', 'fuchsia',
        'gainsboro', 'ghostwhite', 'gold', 'goldenrod', 'gray', 'green', 'greenyellow', 'grey', 'honeydew', 'hotpink', 'indianred', 'indigo', 'ivory', 'khaki', 'lavender',
        'lavenderblush', 'lawngreen', 'lemonchiffon', 'lightblue', 'lightcoral', 'lightcyan', 'lightgoldenrodyellow', 'lightgray', 'lightgreen', 'lightgrey', 'lightpink',
        'lightsalmon', 'lightseagreen', 'lightskyblue', 'lightslategray', 'lightslategrey', 'lightsteelblue', 'lightyellow', 'lime', 'limegreen', 'linen', 'magenta', 'maroon',
        'mediumaquamarine', 'mediumblue', 'mediumorchid', 'mediumpurple', 'mediumseagreen', 'mediumslateblue', 'mediumspringgreen', 'mediumturquoise', 'mediumvioletred',
        'midnightblue', 'mintcream', 'mistyrose', 'moccasin', 'navajowhite', 'navy', 'oldlace', 'olive', 'olivedrab', 'orange', 'orangered', 'orchid', 'palegoldenrod',
        'palegreen', 'paleturquoise', 'palevioletred', 'papayawhip', 'peachpuff', 'peru', 'pink', 'plum', 'powderblue', 'purple', 'rebeccapurple', 'red', 'rosybrown',
        'royalblue', 'saddlebrown', 'salmon', 'sandybrown', 'seagreen', 'seashell', 'sienna', 'silver', 'skyblue', 'slateblue', 'slategray', 'slategrey', 'snow',
        'springgreen', 'steelblue', 'tan', 'teal', 'thistle', 'tomato', 'turquoise', 'violet', 'wheat', 'white', 'whitesmoke', 'yellow', 'yellowgreen'];
}

/**
 * The literal colors in a declaration value: hex, rgb(), rgba(), hsl(),
 * hsla() and named colors, outside url() and strings. transparent and
 * currentColor are not literal colors here.
 */
function bac_literal_colors(string $value): array
{
    $text = (string)preg_replace(['/url\([^)]*\)/i', '/"[^"]*"|\'[^\']*\'/', '/--[A-Za-z0-9_-]+/'], ' ', $value);
    preg_match_all('/#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?)\([^)]*\)|\b(?:' . implode('|', bac_named_colors()) . ')\b/i', $text, $matches);
    return array_values(array_filter($matches[0], static fn(string $color): bool => $color[0] !== '#' || in_array(strlen($color), [4, 5, 7, 9], true)));
}

/**
 * The pages that load each Admin stylesheet, in load order: the Admin
 * layout, the sign-in screen and the installer, and an Admin preview of a
 * public page.
 */
function bac_page_sheets(): array
{
    $layout = array_values(array_diff(bac_admin_stylesheets(), ['assets/admin-preview-bar.css']));
    return [
        'layout' => $layout,
        'login' => ['assets/admin.css', 'assets/admin-shell.css'],
        'installer' => ['assets/admin.css', 'assets/admin-shell.css'],
        'preview' => ['assets/admin-shell.css', 'assets/admin-preview-bar.css'],
    ];
}

/** The pages a selector in a stylesheet can match on: a body class limits it to its pages. */
function bac_selector_pages(string $file, string $selector): array
{
    $pages = [];
    foreach (bac_page_sheets() as $page => $sheets) {
        if (in_array($file, $sheets, true)) {
            $pages[] = $page;
        }
    }
    $first = bac_compounds($selector)[0] ?? [];
    $classes = array_column(array_filter($first, static fn(array $part): bool => $part[0] === 'class'), 1);
    if (in_array('bonumark-admin', $classes, true) || array_filter($classes, static fn(string $class): bool => str_starts_with($class, 'admin-screen-')) !== []) {
        $pages = array_values(array_intersect($pages, ['layout']));
    } elseif (in_array('bonumark-admin-login', $classes, true)) {
        $pages = array_values(array_intersect($pages, ['login', 'installer']));
    }
    return $pages;
}

/** The longhands and shorthands each shorthand sets, for the shorthands every browser has. */
function bac_shorthand_members(): array
{
    $sides = ['top', 'right', 'bottom', 'left'];
    $members = [
        'margin' => array_map(static fn(string $side): string => 'margin-' . $side, $sides),
        'padding' => array_map(static fn(string $side): string => 'padding-' . $side, $sides),
        'border-width' => array_map(static fn(string $side): string => 'border-' . $side . '-width', $sides),
        'border-style' => array_map(static fn(string $side): string => 'border-' . $side . '-style', $sides),
        'border-color' => array_map(static fn(string $side): string => 'border-' . $side . '-color', $sides),
        'border-radius' => ['border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius'],
        'background' => ['background-color', 'background-image', 'background-repeat', 'background-position', 'background-size', 'background-attachment', 'background-origin', 'background-clip'],
        'outline' => ['outline-color', 'outline-style', 'outline-width'],
        'font' => ['font-family', 'font-size', 'font-weight', 'font-style', 'font-variant', 'line-height'],
        'list-style' => ['list-style-type', 'list-style-position', 'list-style-image'],
        'flex' => ['flex-grow', 'flex-shrink', 'flex-basis'],
        'overflow' => ['overflow-x', 'overflow-y'],
        'transition' => ['transition-property', 'transition-duration', 'transition-timing-function', 'transition-delay'],
    ];
    foreach ($sides as $side) {
        $members['border-' . $side] = ['border-' . $side . '-width', 'border-' . $side . '-style', 'border-' . $side . '-color'];
    }
    $members['border'] = array_merge(['border-width', 'border-style', 'border-color'], array_map(static fn(string $side): string => 'border-' . $side, $sides),
        $members['border-width'], $members['border-style'], $members['border-color']);
    return $members;
}

/**
 * What a value uses that some browsers in use cannot parse: newer functions,
 * units and keywords, and the slash alpha of rgb() and hsl(). None for a
 * value with var(), which every browser keeps when it reads the stylesheet.
 */
function bac_value_features(string $value): array
{
    $value = strtolower($value);
    if (str_contains($value, 'var(')) {
        return [];
    }
    $features = [];
    foreach ([
        '/\b(min|max|clamp|color-mix|env|light-dark|oklch|oklab|lab|lch|hwb|color|fit-content|anchor|round|mod|rem|sin|cos|attr|image-set|cross-fade|conic-gradient|repeating-conic-gradient)\(/' => '%s()',
        '/\d(dvh|svh|lvh|dvw|svw|lvw|dvi|dvb|cqw|cqh|cqi|cqb|cqmin|cqmax|vi|vb|lh|rlh|ic|cap)\b/' => '%s unit',
        '/\b(fit-content|max-content|min-content|subgrid|contents|balance|pretty|stretch|clip|overlay|anchor-center|stable|both-edges|dense|start|end|space-evenly|-webkit-[a-z-]+|-moz-[a-z-]+)\b/' => '%s keyword',
        '/(?:rgba?|hsla?)\([^)]*(\/)/' => 'slash alpha',
    ] as $pattern => $label) {
        if (preg_match_all($pattern, $value, $matches) > 0) {
            foreach ($matches[1] as $match) {
                $features[sprintf($label, $match)] = true;
            }
        }
    }
    $features = array_keys($features);
    sort($features);
    return $features;
}

/**
 * Whether every browser that keeps an earlier declaration of the property
 * also keeps this value: var() always parses, and so do values built only
 * from long-supported functions, units and keywords.
 */
function bac_value_always_parses(string $value): bool
{
    return bac_value_features($value) === [];
}

/**
 * The declarations of the Admin stylesheets that always lose to a later
 * declaration: one in the same rule, or in a later rule with the same
 * selector, under the same @media/@supports/@container conditions or fewer,
 * that comes after it on every page where the earlier one can apply, sets
 * the property (or a shorthand that sets it), is !important if the earlier
 * one is, and parses wherever the earlier one does: by default, everywhere
 * (bac_value_always_parses()); $keptWherever(later, earlier) may say so for
 * a pair of values instead.
 *
 * @param array<string, list<array>> $sheets file => bac_parse() rules
 * @return array<string, array> "file:rule:declaration" => [file, rule, declaration, by]
 */
function bac_overridden(array $sheets, ?callable $keptWherever = null): array
{
    // Whether every browser that keeps the earlier value keeps the later one.
    $keptWherever ??= static fn(string $later, string $earlier): bool => bac_value_always_parses($later);
    $members = bac_shorthand_members();
    $covers = static function (string $later, string $earlier) use ($members): bool {
        return $later === $earlier || in_array($earlier, $members[$later] ?? [], true);
    };
    // Every rule, indexed by each of its normalized selectors.
    $bySelector = [];
    foreach ($sheets as $file => $rules) {
        foreach ($rules as $rule) {
            foreach ($rule['selectors'] as $selector) {
                $bySelector[bac_normalize_selector($selector)][] = [$file, $rule];
            }
        }
    }
    $order = array_flip(bac_admin_stylesheets());
    $later = static function (string $earlierFile, array $earlierRule, string $laterFile, array $laterRule, array $pages): bool {
        if ($earlierFile === $laterFile) {
            return $laterRule['index'] > $earlierRule['index'];
        }
        foreach ($pages as $page) {
            $sheets = bac_page_sheets()[$page];
            $first = array_search($earlierFile, $sheets, true);
            $second = array_search($laterFile, $sheets, true);
            if ($first === false || $second === false || $second < $first) {
                return false;
            }
        }
        return $pages !== [];
    };
    $result = [];
    foreach ($sheets as $file => $rules) {
        foreach ($rules as $rule) {
            foreach ($rule['declarations'] as $position => $declaration) {
                $property = $declaration['property'];
                if (preg_match('/^-(?:webkit|moz|ms)-/', strtolower($declaration['value'])) === 1 || preg_match('/(?:^|[\s,(])-(?:webkit|moz|ms)-/', strtolower($declaration['value'])) === 1) {
                    continue;
                }
                $winners = [];
                foreach ($rule['selectors'] as $selector) {
                    $normalized = bac_normalize_selector($selector);
                    $pages = bac_selector_pages($file, $selector);
                    $winner = null;
                    // A later declaration in the same rule.
                    foreach (array_slice($rule['declarations'], $position + 1) as $next) {
                        if ($covers($next['property'], $property) && (!$declaration['important'] || $next['important']) && $keptWherever($next['value'], $declaration['value'])) {
                            $winner = $file . ':' . $next['line'];
                        }
                    }
                    foreach ($bySelector[$normalized] ?? [] as [$otherFile, $other]) {
                        if ($winner !== null) {
                            break;
                        }
                        if (($otherFile === $file && $other['index'] === $rule['index']) || !$later($file, $rule, $otherFile, $other, $pages)) {
                            continue;
                        }
                        if (array_slice($rule['context'], 0, count($other['context'])) !== $other['context']) {
                            continue;
                        }
                        foreach ($other['declarations'] as $next) {
                            if ($covers($next['property'], $property) && (!$declaration['important'] || $next['important']) && $keptWherever($next['value'], $declaration['value'])) {
                                $winner = $otherFile . ':' . $next['line'];
                            }
                        }
                    }
                    if ($winner === null) {
                        continue 2;
                    }
                    $winners[] = $winner;
                }
                $result[$file . ':' . $rule['index'] . ':' . $position] = ['file' => $file, 'rule' => $rule, 'declaration' => $declaration, 'by' => array_values(array_unique($winners))];
            }
        }
    }
    return $result;
}

/**
 * A copy of a stylesheet in which every literal color of every declaration
 * is a sentinel color of its own, rgb(1, g, b) with the original alpha, so
 * that a browser shows which declarations a page draws. Every sentinel is
 * added to $map (id => file, line, selector, context, property, value,
 * color). Lines and rule positions stay as they were.
 */
function bac_sentinel_sheet(string $css, string $file, int &$next, array &$map): string
{
    $replacements = [];
    foreach (bac_parse($css) as $rule) {
        foreach ($rule['declarations'] as $position => $declaration) {
            $text = substr($css, $declaration['start'], $declaration['end'] - $declaration['start']);
            $colon = strpos($text, ':');
            // Blank out url(), strings and custom property names, keeping offsets.
            $masked = (string)preg_replace_callback(['/url\([^)]*\)/i', '/"[^"]*"|\'[^\']*\'/', '/--[A-Za-z0-9_-]+/'],
                static fn(array $match): string => str_repeat(' ', strlen($match[0])), $text);
            preg_match_all('/#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?)\([^)]*\)|\b(?:' . implode('|', bac_named_colors()) . ')\b/i', $masked, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$color, $offset]) {
                if ($offset < $colon || ($color[0] === '#' && !in_array(strlen($color), [4, 5, 7, 9], true))) {
                    continue;
                }
                $id = $next++;
                $alpha = bac_color_alpha($color);
                $sentinel = $alpha === null ? sprintf('rgb(1, %d, %d)', $id >> 8, $id & 255) : sprintf('rgba(1, %d, %d, %s)', $id >> 8, $id & 255, $alpha);
                $map[$id] = ['file' => $file, 'line' => $declaration['line'], 'rule' => $rule['index'], 'declaration' => $position, 'selector' => $rule['selector_text'],
                    'context' => $rule['context'], 'property' => $declaration['property'], 'value' => $declaration['value'], 'color' => $color];
                $replacements[] = [$declaration['start'] + $offset, strlen($color), $sentinel];
            }
        }
    }
    usort($replacements, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
    foreach ($replacements as [$offset, $length, $sentinel]) {
        $css = substr_replace($css, $sentinel, $offset, $length);
    }
    return $css;
}

/** The alpha of a literal color as written, or null when it is opaque. */
function bac_color_alpha(string $color): ?string
{
    if ($color[0] === '#') {
        $hex = substr($color, 1);
        if (strlen($hex) === 4 || strlen($hex) === 8) {
            $digits = strlen($hex) === 4 ? str_repeat($hex[3], 2) : substr($hex, 6, 2);
            return rtrim(rtrim(sprintf('%.4f', hexdec($digits) / 255), '0'), '.');
        }
        return null;
    }
    if (preg_match('/^(?:rgba?|hsla?)\((.*)\)$/is', $color, $match) === 1) {
        $parts = preg_split('/\s*[,\/]\s*|\s+/', trim($match[1]));
        if (count($parts) === 4) {
            $alpha = trim($parts[3]);
            return str_ends_with($alpha, '%') ? (string)((float)$alpha / 100) : $alpha;
        }
    }
    return null;
}

/**
 * A color as rgba(r, g, b, a) with whole channels and alpha to three
 * places, or null when it is not a literal color.
 */
function bac_normalize_color(string $color): ?string
{
    $color = strtolower(trim($color));
    static $named = ['black' => '000000', 'white' => 'ffffff', 'red' => 'ff0000', 'green' => '008000', 'blue' => '0000ff', 'gray' => '808080', 'grey' => '808080',
        'silver' => 'c0c0c0', 'yellow' => 'ffff00', 'orange' => 'ffa500'];
    if (isset($named[$color])) {
        $color = '#' . $named[$color];
    }
    $alpha = 1.0;
    if ($color !== '' && $color[0] === '#') {
        $hex = substr($color, 1);
        if (strlen($hex) === 3 || strlen($hex) === 4) {
            $hex = implode('', array_map(static fn(string $digit): string => $digit . $digit, str_split($hex)));
        }
        if (strlen($hex) !== 6 && strlen($hex) !== 8) {
            return null;
        }
        [$r, $g, $b] = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
        if (strlen($hex) === 8) {
            $alpha = hexdec(substr($hex, 6, 2)) / 255;
        }
    } elseif (preg_match('/^rgba?\((.*)\)$/s', $color, $match) === 1) {
        $parts = preg_split('/\s*[,\/]\s*|\s+/', trim($match[1]));
        if (count($parts) < 3) {
            return null;
        }
        $channel = static fn(string $part): float => str_ends_with($part, '%') ? (float)$part * 2.55 : (float)$part;
        [$r, $g, $b] = [$channel($parts[0]), $channel($parts[1]), $channel($parts[2])];
        if (isset($parts[3])) {
            $alpha = str_ends_with($parts[3], '%') ? (float)$parts[3] / 100 : (float)$parts[3];
        }
    } else {
        return null;
    }
    return sprintf('rgba(%d, %d, %d, %s)', round($r), round($g), round($b), rtrim(rtrim(sprintf('%.3f', $alpha), '0'), '.'));
}

/** The key of a rule: its file, its conditions and its selector text. */
function bac_rule_key(string $file, array $rule): string
{
    return $file . ' | ' . ($rule['context'] === [] ? '' : '@' . implode(' @', $rule['context']) . ' ') . $rule['selector_text'];
}

/** Remove a temporary directory the checks made. */
function bac_remove_fixture(string $path): void
{
    if (!is_dir($path)) {
        @unlink($path);
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($path);
}

/** The key of a declaration: its file, conditions, selector, property and value. */
function bac_declaration_key(array $entry): string
{
    return $entry['file'] . ' | ' . ($entry['context'] === [] ? '' : '@' . implode(' @', $entry['context']) . ' ') . bac_squash($entry['selector']) . ' | ' . $entry['property'] . ': ' . bac_squash($entry['value']);
}

/**
 * Why a literal color declaration that is neither dead nor drawn is left:
 * its color is the fallback of a custom property every Admin page defines,
 * its rule never matched on a toured screen, its rule matched but a later
 * declaration always won, or it applied without being drawn (such as the
 * color of a border with no width).
 */
function bac_unproven_reason(array $state): string
{
    if ($state['seen']) {
        return 'applies, never drawn';
    }
    if ($state['fallback']) {
        return 'fallback of a custom property every Admin page defines';
    }
    if ($state['matched']) {
        return 'its rule matches, a later declaration always wins';
    }
    return 'its rule never matched on a toured screen' . ($state['affixes'] === [] ? '' : '; only a name built at runtime could match it (' . implode(', ', $state['affixes']) . ')');
}

/**
 * The runtime prefixes and suffixes a rule needs to be matchable: none when
 * a name written out in the markup can match one of its selectors, otherwise
 * those that supply its missing names, such as "prefix context- in unknown".
 */
function bac_rule_affixes(array $index, array $rule): array
{
    $literal = $index;
    $literal['prefixes'] = [];
    $literal['suffixes'] = [];
    $affixes = [];
    foreach ($rule['selectors'] as $selector) {
        if (bac_selector_unmatched($literal, $selector) === null) {
            return [];
        }
        foreach (bac_compounds($selector) as $compound) {
            foreach ($compound as [$kind, $name]) {
                if ($kind === 'class' || $kind === 'id') {
                    $how = bac_name_present($index, $name, $kind);
                    if ($how !== null && $how !== 'literal') {
                        $affixes[] = explode(' (', $how)[0];
                    }
                }
            }
        }
    }
    return array_values(array_unique($affixes));
}

/** The colors of the Admin palette: every --admin-* token value of the dark token rule, normalized. */
function bac_admin_palette(string $root): array
{
    $tokens = [];
    foreach (bac_parse((string)file_get_contents($root . '/assets/admin-shell.css')) as $rule) {
        if ($rule['context'] === [] && in_array('body.bonumark-admin', $rule['selectors'], true)) {
            foreach ($rule['declarations'] as $declaration) {
                if (str_starts_with($declaration['property'], '--admin-') && !isset($tokens[$declaration['property']])) {
                    $tokens[$declaration['property']] = $declaration['value'];
                }
            }
            if ($tokens !== []) {
                break;
            }
        }
    }
    $palette = [];
    foreach ($tokens as $value) {
        for ($depth = 0; $depth < 5 && preg_match('/var\((--admin-[a-z0-9-]+)\)/', $value) === 1; $depth++) {
            $value = (string)preg_replace_callback('/var\((--admin-[a-z0-9-]+)\)/', static fn(array $match): string => $tokens[$match[1]] ?? $match[0], $value);
        }
        foreach (bac_literal_colors($value) as $color) {
            $normalized = bac_normalize_color($color);
            if ($normalized !== null) {
                $palette[$normalized] = true;
            }
        }
    }
    return $palette;
}

/**
 * What a sentinel tour of the Admin found (scripts/admin-css-runtime-test.php):
 * the number of states; the provably dead rules (statically unmatched, their
 * custom properties unused, never matched in Chrome) and any rule Chrome
 * matched that the static scan finds no markup for; the drawn literal colors
 * that are not Admin palette colors; and the literal color declarations that
 * are neither dead nor drawn, with why each is left.
 *
 * $results are the tour results by configuration, and $sentinels the map
 * bac_sentinel_sheet() made of the tree that was toured.
 */
function bac_runtime_findings(string $source, array $results, array $sentinels): array
{
    $covered = [];
    $drawn = [];
    $seen = [];
    $states = 0;
    foreach ($results as $configuration => $result) {
        if (!is_array($result)) {
            continue;
        }
        $states += count($result['states']);
        foreach ((array)$result['coverage'] as $file => $lines) {
            foreach ($lines as $line) {
                $covered[$file][(int)$line] = true;
            }
        }
        foreach ((array)$result['drawn'] as $id => $where) {
            $drawn[(int)$id] = $where;
        }
        foreach ((array)$result['seen'] as $id => $where) {
            $seen[(int)$id] = $where;
        }
    }
    // Provably dead rules: statically unmatched, their custom properties unused,
    // and never matched in Chrome.
    $candidates = bac_dead_candidates($source);
    $dead = [];
    $unsound = [];
    foreach ($candidates as $key => $rule) {
        if (isset($covered[$rule['file']][$rule['line']])) {
            $unsound[] = $key . ' ' . $rule['selector_text'];
        } else {
            $dead[] = $key . ' ' . substr($rule['selector_text'], 0, 80);
        }
    }

    // Literal colors: every drawn one is a palette color, and the rest are listed.
    $palette = bac_admin_palette($source);
    $deadRules = [];
    foreach ($candidates as $rule) {
        $deadRules[$rule['file'] . ':' . $rule['index']] = true;
    }
    $rules = [];
    foreach (bac_admin_stylesheets() as $file) {
        if (is_file($source . '/' . $file)) {
            foreach (bac_parse((string)file_get_contents($source . '/' . $file)) as $rule) {
                $rules[$file . ':' . $rule['index']] = $rule;
            }
        }
    }
    $index = bac_markup_index($source);
    // The custom properties every Admin page defines: those of the token rule
    // for the Admin, sign-in and installer body classes in assets/admin-shell.css.
    $defined = [];
    foreach (bac_parse((string)file_get_contents($source . '/assets/admin-shell.css')) as $rule) {
        if ($rule['context'] === [] && in_array('body.bonumark-admin', $rule['selectors'], true) && in_array('body.bonumark-admin-login', $rule['selectors'], true)) {
            foreach ($rule['declarations'] as $declaration) {
                if (str_starts_with($declaration['property'], '--')) {
                    $defined[$declaration['property']] = true;
                }
            }
        }
    }
    $offPalette = [];
    $byDeclaration = [];
    foreach ($sentinels as $id => $entry) {
        $key = bac_declaration_key($entry);
        // Every literal color of the value sits in the fallback of a defined custom property.
        $outside = (string)preg_replace_callback('/var\(\s*(--[a-z0-9-]+)\s*,((?:[^()]|\((?2)\))*)\)/i',
            static fn(array $match): string => isset($defined[$match[1]]) ? '' : $match[0], $entry['value']);
        $rule = $rules[$entry['file'] . ':' . $entry['rule']];
        $matched = isset($covered[$entry['file']][$rule['line']]);
        $byDeclaration[$key] ??= ['drawn' => false, 'seen' => false, 'dead' => isset($deadRules[$entry['file'] . ':' . $entry['rule']]),
            'fallback' => bac_literal_colors($outside) === [], 'matched' => $matched, 'affixes' => $matched ? [] : bac_rule_affixes($index, $rule)];
        if (isset($drawn[$id])) {
            $byDeclaration[$key]['drawn'] = true;
            $normalized = bac_normalize_color($entry['color']);
            if ($normalized === null || !isset($palette[$normalized])) {
                $offPalette[] = $entry['file'] . ':' . $entry['line'] . ' ' . bac_squash($entry['selector']) . ' { ' . $entry['property'] . ': ' . bac_squash($entry['value']) . ' } on ' . implode(', ', array_slice((array)$drawn[$id], 0, 2));
            }
        }
        if (isset($seen[$id])) {
            $byDeclaration[$key]['seen'] = true;
        }
    }
    $offPalette = array_values(array_unique($offPalette));
    $unproven = [];
    foreach ($byDeclaration as $key => $state) {
        if (!$state['drawn'] && !$state['dead']) {
            $unproven[$key] = bac_unproven_reason($state);
        }
    }
    ksort($unproven);
    return ['states' => $states, 'dead' => $dead, 'unsound' => $unsound, 'off_palette' => $offPalette, 'unproven' => $unproven];
}

<?php

/**
 * What a theme's stylesheets load. A stylesheet may load only files of its
 * own theme, by relative addresses, and data: addresses, so a page asks no
 * other server for anything on a theme's account. Theme Health reads them
 * (bms_theme_stylesheets_errors()): a theme with any other address is neither
 * installed nor activated, and one that is installed already is not loaded
 * (bms_active_public_theme_slug()).
 *
 * The stylesheet is read as a browser reads it, by CSS Syntax Module Level 3:
 * comments, escapes, upper case, quotes, and addresses without them.
 * themes.php loads this file.
 */

require_once __DIR__ . '/functions.php';

/** The functions whose text, given as it is, is the address of a file. */
const BMS_THEME_ADDRESS_FUNCTIONS = ['src', 'image', 'image-set', '-webkit-image-set'];

/** $written, a name or the text of an address as it stands in a stylesheet, with its escapes read, or, where PHP can't read it, a text no theme can have. */
function bms_theme_stylesheet_text(string $written): string
{
    return !str_contains($written, '\\') ? $written : preg_replace_callback('/\\\\(?:([0-9A-Fa-f]{1,6})[ \t\n]?|\n|(.)|\z)/s', static function (array $match): string {
        if (($match[1] ?? '') === '') {
            return $match[2] ?? '';
        }
        $code = hexdec($match[1]);
        // Letters outside ASCII are not told apart: none of them is a part
        // of a name or of an address that is looked for.
        return $code > 0 && $code < 128 ? chr((int)$code) : "\u{FFFD}";
    }, $written) ?? '//' . $written;
}

/**
 * The addresses the stylesheet $css loads files from, in its order: each its
 * text, whether an @import names it, and, where it can't be read off the
 * stylesheet, the function that holds it, as in image-set(var(--picture)).
 * Null when it can't be read at all.
 *
 * @return list<array{address:string,import:bool,unread:string}>|null
 */
function bms_theme_stylesheet_addresses(string $css): ?array
{
    $css = str_replace(["\r\n", "\r", "\f", "\0"], ["\n", "\n", "\n", "\u{FFFD}"], $css);
    $length = strlen($css);
    $escape = '\\\\(?:[0-9A-Fa-f]{1,6}[ \t\n]?|[^0-9A-Fa-f\n])';
    $letter = '[A-Za-z0-9_\x80-\xFF-]';
    $name = '(?:' . $letter . '++|' . $escape . ')++';
    $comment = '/\*(?:[^*]++|\*(?!/))*+(?:\*/)?+';
    // An escape by number takes the space or the new line after it with it.
    $inside = '(?:\\\\(?:[0-9A-Fa-f]{1,6}[ \t\n]?+|[^0-9A-Fa-f])';
    $string = '"[^"\\\\\n]*+' . $inside . '[^"\\\\\n]*+)*+"?+|\'[^\'\\\\\n]*+' . $inside . '[^\'\\\\\n]*+)*+\'?+';
    $functions = implode('|', array_merge(['url'], BMS_THEME_ADDRESS_FUNCTIONS));
    // The next name that can lead to an address: an @import, one of the
    // functions, or a name with an escape in it, which can spell either.
    // Comments, strings and every other name are passed over whole.
    $next = '~(?:' . $comment . '|' . $string . '|<!--|(?!@(?:import|namespace)(?!' . $letter . ')|(?:' . $functions . ')\()@?+' . $letter . '++(?!\\\\))(*SKIP)(*F)'
        . '|(?<string>(?!))|(?<sign>@?+)(?<name>' . $name . ')(?<call>\(?+)~is';
    // Inside one of the functions, each piece in turn.
    $each = '~\G(?:' . $comment . '|(?<string>' . $string . ')|<!--|(?<sign>@?+)(?<name>' . $name . ')(?<call>\(?+)|.)~s';
    $space = '(?:[ \t\n]++|' . $comment . ')*+';
    $found = [];
    // The functions that are open, from the first one of an address on.
    $open = [];
    $import = -1;
    $at = 0;
    while ($at < $length && ($matched = preg_match($open === [] ? $next : $each, $css, $match, PREG_OFFSET_CAPTURE, $at)) !== 0) {
        if ($matched === false) {
            return null;
        }
        $from = $match[0][1];
        $at = $from + strlen($match[0][0]);
        $direct = in_array(end($open), BMS_THEME_ADDRESS_FUNCTIONS, true);
        if (($match['string'][1] ?? -1) >= 0) {
            if ($direct) {
                $found[] = ['address' => bms_theme_stylesheet_text(trim($match[0][0], $match[0][0][0])), 'import' => false, 'unread' => ''];
            }
            continue;
        }
        if (($match['name'][1] ?? -1) < 0) {
            if ($match[0][0] === '(') {
                $open[] = '';
            } elseif ($match[0][0] === ')') {
                array_pop($open);
            }
            continue;
        }
        $word = strtolower(bms_theme_stylesheet_text($match['name'][0]));
        $call = $match['call'][0] === '(';
        if ($match['sign'][0] === '@') {
            if ($word === 'namespace' && $open === [] && ($named = preg_match('~\G' . $space . '(?:(?!url\()' . $letter . '++' . $space . ')?+(?:' . $string . '|url\([ \t\n]*+(?:' . $string . '|[^"\'()\\\\ \t\n]*+)[ \t\n]*+\))' . $space . ';~i', $css, $rest, 0, $at)) !== 0) {
                if ($named === false) {
                    return null;
                }
                // It names a language, and nothing is loaded.
                $at += strlen($rest[0]);
            } elseif ($word === 'import' && !$call) {
                if (preg_match('~\G' . $space . '(' . $string . ')?+~s', $css, $rest, 0, $at) !== 1) {
                    return null;
                }
                $at += strlen($rest[0]);
                $import = $at;
                if (($rest[1] ?? '') !== '') {
                    $found[] = ['address' => bms_theme_stylesheet_text(trim($rest[1], $rest[1][0])), 'import' => true, 'unread' => ''];
                }
            }
            if (!$call || $open === []) {
                continue;
            }
            $open[] = '';
            continue;
        }
        if (!$call) {
            continue;
        }
        if ($word === 'url') {
            if (preg_match('~\G[ \t\n]*+(' . $string . ')?+~s', $css, $rest, 0, $at) !== 1) {
                return null;
            }
            if (($rest[1] ?? '') !== '') {
                $found[] = ['address' => bms_theme_stylesheet_text(trim($rest[1], $rest[1][0])), 'import' => $import === $from, 'unread' => ''];
                $at += strlen($rest[0]);
                if ($open !== []) {
                    $open[] = $word;
                }
            } elseif (($plain = preg_match('~\G[ \t\n]*+((?:[^"\'()\\\\\x00-\x20\x7F]++|' . $escape . ')*+)[ \t\n]*+(?:\)|\z)~', $css, $rest, 0, $at)) === 1) {
                $found[] = ['address' => bms_theme_stylesheet_text($rest[1]), 'import' => $import === $from, 'unread' => ''];
                $at += strlen($rest[0]);
            } elseif ($plain === 0 && preg_match('~\G(?:[^)\\\\]++|\\\\.)*+\)?+~s', $css, $rest, 0, $at) === 1) {
                // Written in a way no browser reads: it loads nothing.
                $at += strlen($rest[0]);
            } else {
                return null;
            }
            continue;
        }
        if (in_array($word, BMS_THEME_ADDRESS_FUNCTIONS, true)) {
            $open[] = $word;
        } elseif ($open !== []) {
            // Anything but a picture's own function can stand for an address.
            if ($direct && !in_array($word, ['type', 'calc', 'cross-fade', '-webkit-cross-fade', 'element', '-moz-element', 'paint'], true) && !str_ends_with($word, '-gradient')) {
                $found[] = ['address' => '', 'import' => false, 'unread' => end($open) . '(' . $word . '())'];
            }
            $open[] = $word;
        }
    }
    return $found;
}

/**
 * Whether $address, as a stylesheet $depth folders inside its theme names it,
 * leads out of the theme's folder, read as a browser reads an address. A
 * data: address holds its file itself, and an about: one loads nothing.
 */
function bms_theme_address_is_outside(string $address, int $depth): bool
{
    $address = str_replace(["\t", "\n", "\r"], '', trim($address, "\x00..\x20"));
    if (preg_match('/^([a-z][a-z0-9+.-]*+):/i', $address, $scheme) === 1) {
        return !in_array(strtolower($scheme[1]), ['data', 'about'], true);
    }
    $path = str_replace('\\', '/', substr($address, 0, strcspn($address, '?#')));
    if (str_starts_with($path, '/')) {
        return true;
    }
    foreach (array_slice(explode('/', str_ireplace('%2e', '.', $path)), 0, -1) as $folder) {
        $depth += $folder === '..' ? -1 : ($folder === '.' ? 0 : 1);
        if ($depth < 0) {
            return true;
        }
    }
    return false;
}

/** $address as a sentence of Theme Health shows it: on one line, and cut where it is long. */
function bms_theme_address_shown(string $address): string
{
    $shown = trim((string)preg_replace('/[\x00-\x20\x7F]+/', ' ', $address));
    return strlen($shown) > 160 ? bms_text_substr($shown, 0, 150) . '…' : $shown;
}

/**
 * Why the theme whose public files are in $root can't be used, for its
 * stylesheets: a sentence for each address outside the theme, with the file
 * that names it. Every stylesheet in the folder is read, declared or not: one
 * can import another.
 *
 * @param list<string> $declared the stylesheets theme.json declares
 * @return list<string>
 */
function bms_theme_stylesheets_errors(string $root, array $declared): array
{
    $root = rtrim(str_replace('\\', '/', $root), '/');
    $files = $declared;
    // Into folders that are links too, each folder once.
    $folders = [''];
    $seen = [];
    while (($folder = array_pop($folders)) !== null) {
        $real = realpath($root . '/' . $folder);
        if ($real === false || isset($seen[$real])) {
            continue;
        }
        $seen[$real] = true;
        foreach (array_diff(@scandir($real) ?: [], ['.', '..']) as $entry) {
            if (is_dir($real . '/' . $entry)) {
                $folders[] = $folder . $entry . '/';
            } elseif (strtolower(pathinfo($entry, PATHINFO_EXTENSION)) === 'css') {
                $files[] = $folder . $entry;
            }
        }
    }
    $errors = [];
    foreach (array_unique($files) as $file) {
        if (is_file($root . '/' . $file)) {
            array_push($errors, ...bms_theme_stylesheet_errors($root . '/' . $file, $file));
        }
    }
    return $errors;
}

/**
 * The same for one stylesheet, $file, named $name in its theme. Every page
 * asks, more than once, so what was read holds for the request while the
 * file is the same.
 *
 * @return list<string>
 */
function bms_theme_stylesheet_errors(string $file, string $name): array
{
    static $read = [];
    $key = $file . '|' . (int)@filemtime($file) . '|' . (int)@filesize($file);
    if (isset($read[$key])) {
        return $read[$key];
    }
    $css = @file_get_contents($file);
    if ($css === false) {
        return $read[$key] = [$name . ' can\'t be read, so what it loads can\'t be checked.'];
    }
    $css = str_starts_with($css, "\u{FEFF}") ? substr($css, 3) : $css;
    // In some other character sets the same bytes read as other text.
    if (preg_match('/^(?:\xFE\xFF|\xFF\xFE)/', $css) === 1 || (preg_match('/^@charset "([^"]*)"/', $css, $set) === 1 && !in_array(strtolower(trim($set[1])), ['utf-8', 'utf8', 'us-ascii', 'ascii', 'iso-8859-1', 'latin1', 'windows-1252'], true))) {
        return $read[$key] = [$name . ' is not in UTF-8, so what it loads can\'t be checked. Save it as UTF-8.'];
    }
    $addresses = bms_theme_stylesheet_addresses($css);
    if ($addresses === null) {
        return $read[$key] = [$name . ' can\'t be read, so what it loads can\'t be checked.'];
    }
    $errors = [];
    foreach ($addresses as ['address' => $address, 'import' => $import, 'unread' => $unread]) {
        if ($unread !== '') {
            $errors[] = $name . ' takes an address from another value, ' . $unread . ', which can\'t be checked. Write the address itself there.';
        } elseif ($import && preg_match('/^data:/i', str_replace(["\t", "\n", "\r"], '', trim($address, "\x00..\x20"))) === 1) {
            $errors[] = $name . ' imports a stylesheet written in a data: address, which can\'t be checked. Put it in a file of the theme.';
        } elseif ($import && !bms_theme_address_is_outside($address, substr_count($name, '/')) && !str_ends_with(strtolower(rtrim(substr($address, 0, strcspn($address, '?#')), "\x00..\x20")), '.css')) {
            $errors[] = $name . ' imports a file that is not a .css file, which can\'t be checked: ' . bms_theme_address_shown($address) . '.';
        } elseif (bms_theme_address_is_outside($address, substr_count($name, '/'))) {
            $errors[] = $name . ' names an address outside the theme: ' . bms_theme_address_shown($address) . '. A theme\'s stylesheets can load only the theme\'s own files, by relative addresses, and data: addresses.';
        }
    }
    return $read[$key] = array_slice(array_values(array_unique($errors)), 0, 5);
}

<?php
/**
 * README check (Work 67). No database or server is used.
 *
 * README.md follows the project README standard. Checked here, on this
 * tree's README.md, or on FILE when one is named:
 *
 * 1. Sections: it starts with its one title, "# Bonumark Stream", and an
 *    opening paragraph, then has Screenshots, What It Does, How It Was
 *    Built, Run It, Status, Documents, License and Credits, and About the
 *    Maintainer, each once and in that order. Other sections may sit
 *    between them.
 * 2. Title case: in every heading each word starts with a capital letter,
 *    except a, an, and, as, at, but, by, for, in, nor, of, off, on, or, per,
 *    so, the, to, up, via and yet inside a heading. A word with a digit in
 *    it, such as v0.8.8, and code, such as `main`, are left as they are.
 * 3. Dashes: no em dash and no en dash.
 * 4. Wording: "publishing system" is not used. Bonumark Stream is a
 *    publishing platform.
 * 5. Versions, in the lines under "## Status":
 *    - "Current version" starts with VERSION;
 *    - "Latest public release" starts with the newest build BUILDS.json
 *      records on a GitHub release, names no other version in its text or
 *      its links, and gives the date of the "Publicly released" line in
 *      that build's release notes, docs/releases/vX.Y.Z.md. A build that is
 *      prepared as the public release counts as it before BUILDS.json has
 *      its GitHub release: VERSION, where it is newer than every public
 *      release and its release notes have the "Publicly released" line;
 *    - "Current development build" starts with VERSION while VERSION is
 *      newer than the latest public release, and links that build's
 *      release notes; it never starts with a public release, and names no
 *      version but VERSION and the latest public release;
 *    - the README says "vX.Y.x is the current development line" once, for
 *      VERSION's line.
 * 6. Requirements: "## Run It" names the PHP, MySQL, and MariaDB floors
 *    docs/COMPATIBILITY.md documents.
 * 7. Links: every relative link and image names a file or folder that is
 *    here, and its anchor, if any, a heading of that Markdown file. A link
 *    to a repository-only path, one .gitattributes export-ignores, uses the
 *    path's GitHub address, since a release package leaves the path out;
 *    the screenshots in docs/images/ are the one exception. A GitHub
 *    address on main names a path that is here, and a release address a
 *    GitHub release BUILDS.json records.
 * 8. Alt text: every image, in Markdown or HTML, has alt text.
 *
 * Then it changes this tree's README.md in one way for each check, and
 * confirms the check finds the change, so no check passes by finding
 * nothing.
 *
 *   php scripts/readme-test.php [FILE]
 *
 * FILE is checked in place of README.md, its links read from the
 * repository root as README.md's are, and the changes are not made.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
require __DIR__ . '/fixtures/export-ignore.php';

const BM_README_TITLE = 'Bonumark Stream';
const BM_README_SECTIONS = ['Screenshots', 'What It Does', 'How It Was Built', 'Run It', 'Status', 'Documents', 'License and Credits', 'About the Maintainer'];
const BM_README_MINOR_WORDS = ['a', 'an', 'and', 'as', 'at', 'but', 'by', 'for', 'in', 'nor', 'of', 'off', 'on', 'or', 'per', 'so', 'the', 'to', 'up', 'via', 'yet'];
const BM_README_REPOSITORY = 'https://github.com/jimlunsford/bonumarkstream';
const BM_README_CHECKS = ['Sections', 'Title case', 'Dashes', 'Wording', 'Versions', 'Requirements', 'Links', 'Alt text'];

/** $text with every line of a fenced code block emptied, so line numbers stay. */
function bm_readme_without_code(string $text): string
{
    $lines = preg_split('/\R/', $text) ?: [];
    $inFence = false;
    foreach ($lines as $index => $line) {
        $fence = preg_match('/^\s*(```|~~~)/', $line) === 1;
        if ($fence || $inFence) {
            $lines[$index] = '';
        }
        $inFence = $fence ? !$inFence : $inFence;
    }
    return implode("\n", $lines);
}

/**
 * The headings of $text, outside code blocks.
 *
 * @return list<array{level:int,text:string,line:int}>
 */
function bm_readme_headings(string $text): array
{
    $headings = [];
    foreach (explode("\n", bm_readme_without_code($text)) as $index => $line) {
        if (preg_match('/^(#{1,6})[ \t]+(.*?)(?:[ \t]+#+)?[ \t]*$/', $line, $match) === 1) {
            $headings[] = ['level' => strlen($match[1]), 'text' => $match[2], 'line' => $index + 1];
        }
    }
    return $headings;
}

/** The text under "## $name" in $text, up to the next "## " heading. */
function bm_readme_section(string $text, string $name): ?string
{
    if (preg_match('/^## ' . preg_quote($name, '/') . '[ \t]*\R(.*?)(?=^## |\z)/ms', $text, $match) !== 1) {
        return null;
    }
    return $match[1];
}

/**
 * The anchors of a Markdown file: the ones GitHub gives its headings, and
 * the ids and names of its HTML anchors.
 *
 * @return array<string,true>
 */
function bm_readme_anchors(string $text): array
{
    $anchors = [];
    $seen = [];
    foreach (bm_readme_headings($text) as $heading) {
        $plain = (string)preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $heading['text']);
        $plain = (string)preg_replace('/<[^>]+>/', '', str_replace(['`', '**', '__'], '', $plain));
        $slug = str_replace(' ', '-', (string)preg_replace('/[^\p{L}\p{M}\p{N}\p{Pc}\- ]/u', '', mb_strtolower($plain, 'UTF-8')));
        $repeat = $seen[$slug] ?? 0;
        $seen[$slug] = $repeat + 1;
        $anchors[$repeat === 0 ? $slug : $slug . '-' . $repeat] = true;
    }
    if (preg_match_all('/<a\s[^>]*\b(?:id|name)\s*=\s*["\']([^"\']+)["\']/i', $text, $matches) > 0) {
        foreach ($matches[1] as $anchor) {
            $anchors[$anchor] = true;
        }
    }
    return $anchors;
}

/**
 * The links and images of $text, outside code: Markdown images and links,
 * also inside one another, reference definitions, and HTML img and a tags.
 *
 * @return list<array{image:bool,target:string,alt:string,line:int}>
 */
function bm_readme_links(string $text): array
{
    // Code spans become spaces of the same length, so offsets stay.
    $text = (string)preg_replace_callback('/`[^`\n]*`/', static fn(array $match): string => str_repeat(' ', strlen($match[0])), bm_readme_without_code($text));
    $lineOf = static fn(int $offset): int => substr_count($text, "\n", 0, $offset) + 1;
    $links = [];
    $destination = '\(\s*<?([^()\s<>]*)>?(?:\s+"[^"]*")?\s*\)';
    if (preg_match_all('/!\[([^\[\]]*)\]' . $destination . '/', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
        foreach ($matches as $match) {
            $links[] = ['image' => true, 'target' => $match[2][0], 'alt' => $match[1][0], 'line' => $lineOf($match[0][1])];
        }
    }
    // An image inside a link's text counts as its alt text.
    $linkText = (string)preg_replace_callback('/!\[([^\[\]]*)\]' . $destination . '/', static fn(array $match): string => str_pad($match[1], strlen($match[0])), $text);
    if (preg_match_all('/(?<!!)\[([^\[\]]*)\]' . $destination . '/', $linkText, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
        foreach ($matches as $match) {
            $links[] = ['image' => false, 'target' => $match[2][0], 'alt' => '', 'line' => $lineOf($match[0][1])];
        }
    }
    if (preg_match_all('/^[ \t]{0,3}\[[^\]]+\]:[ \t]*<?([^\s>]+)>?/m', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
        foreach ($matches as $match) {
            $links[] = ['image' => false, 'target' => $match[1][0], 'alt' => '', 'line' => $lineOf($match[0][1])];
        }
    }
    $attribute = static fn(string $tag, string $name): ?string
        => preg_match('/\s' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $value) === 1 ? ($value[2] ?? $value[1]) : null;
    if (preg_match_all('/<(img|a)\b[^>]*>/i', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
        foreach ($matches as $match) {
            $image = strtolower($match[1][0]) === 'img';
            $target = $attribute($match[0][0], $image ? 'src' : 'href');
            if ($image || $target !== null) {
                $links[] = ['image' => $image, 'target' => (string)$target, 'alt' => (string)$attribute($match[0][0], 'alt'), 'line' => $lineOf($match[0][1])];
            }
        }
    }
    usort($links, static fn(array $a, array $b): int => $a['line'] <=> $b['line']);
    return $links;
}

/** The date of the "Publicly released" line in $version's release notes, or ''. */
function bm_readme_release_date(string $root, string $version): string
{
    $path = $root . '/docs/releases/v' . $version . '.md';
    $notes = is_file($path) ? (string)file_get_contents($path) : '';
    return preg_match('/^\*\*Publicly released ([A-Z][a-z]+ [0-9]{1,2}, [0-9]{4})\.\*\*/m', $notes, $match) === 1 ? $match[1] : '';
}

/**
 * What the README is checked against, read from $root: VERSION, the latest
 * public release and its date, the documented floors, and the
 * repository-only paths.
 *
 * @return array{version:string,public:string,public_date:string,public_versions:list<string>,floors:array<string,string>,export_ignored:list<string>,problems:list<string>}
 */
function bm_readme_facts(string $root): array
{
    $problems = [];
    $version = is_file($root . '/VERSION') ? trim((string)file_get_contents($root . '/VERSION')) : '';
    if (preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $version) !== 1) {
        $problems[] = 'VERSION does not hold a version such as 1.2.3.';
        $version = '';
    }

    $public = '';
    $publicVersions = [];
    $ledger = is_file($root . '/BUILDS.json') ? json_decode((string)file_get_contents($root . '/BUILDS.json'), true) : null;
    if (!is_array($ledger) || !is_array($ledger['builds'] ?? null)) {
        $problems[] = 'BUILDS.json is missing, or is not the ledger of delivered builds.';
    } else {
        foreach ($ledger['builds'] as $build) {
            $built = is_array($build) ? (string)($build['version'] ?? '') : '';
            if ($built !== '' && is_array($build['delivered_to'] ?? null) && in_array('GitHub release v' . $built, $build['delivered_to'], true)) {
                $publicVersions[] = $built;
                $public = $public === '' || version_compare($built, $public) > 0 ? $built : $public;
            }
        }
        if ($public === '') {
            $problems[] = 'BUILDS.json records no build on a GitHub release.';
        }
        // A build prepared as the public release, before BUILDS.json records
        // its GitHub release: VERSION is newer than every public release, and
        // its own release notes say when it is released.
        if ($version !== '' && ($public === '' || version_compare($version, $public) > 0) && bm_readme_release_date($root, $version) !== '') {
            $publicVersions[] = $version;
            $public = $version;
        }
    }
    $publicDate = '';
    if ($public !== '') {
        $publicDate = bm_readme_release_date($root, $public);
        if ($publicDate === '') {
            $problems[] = 'docs/releases/v' . $public . '.md, the release notes of the latest public release, has no "**Publicly released <Month D, YYYY>.**" line.';
        }
    }

    $floors = [];
    $compatibility = is_file($root . '/docs/COMPATIBILITY.md') ? (string)file_get_contents($root . '/docs/COMPATIBILITY.md') : '';
    $documented = bm_readme_section($compatibility, 'Documented floors') ?? '';
    foreach (['PHP', 'MySQL', 'MariaDB'] as $name) {
        if (preg_match('/^- ' . $name . ' ([0-9]+\.[0-9]+)\+$/m', $documented, $match) === 1) {
            $floors[$name] = $match[1];
        } else {
            $problems[] = 'docs/COMPATIBILITY.md has no "- ' . $name . ' X.Y+" line under "## Documented floors".';
        }
    }

    $exportIgnored = [];
    try {
        $exportIgnored = bm_export_ignored_paths($root) ?? [];
    } catch (RuntimeException $error) {
        $problems[] = $error->getMessage();
    }
    if ($exportIgnored === []) {
        $problems[] = '.gitattributes names no repository-only path.';
    }

    return [
        'version' => $version,
        'public' => $public,
        'public_date' => $publicDate,
        'public_versions' => $publicVersions,
        'floors' => $floors,
        'export_ignored' => $exportIgnored,
        'problems' => $problems,
    ];
}

/**
 * How $text, as README.md at $root, breaks the README standard, by check.
 *
 * @param array<string,mixed> $facts from bm_readme_facts()
 * @return array<string,list<string>> each of BM_README_CHECKS, with its problems
 */
function bm_readme_problems(string $text, string $root, array $facts): array
{
    $problems = array_fill_keys(BM_README_CHECKS, []);
    $headings = bm_readme_headings($text);

    // 1. Sections.
    $titles = array_values(array_filter($headings, static fn(array $heading): bool => $heading['level'] === 1));
    if (preg_match('/\A\s*# ' . preg_quote(BM_README_TITLE, '/') . '[ \t]*\R(.*?)(?=^## |\z)/ms', bm_readme_without_code($text), $opening) !== 1 || count($titles) !== 1) {
        $problems['Sections'][] = 'The README does not start with its one title, "# ' . BM_README_TITLE . '"; it has ' . count($titles) . ' title(s).';
    } elseif (trim($opening[1]) === '') {
        $problems['Sections'][] = 'There is no opening paragraph between the title and the first section.';
    }
    $sections = array_values(array_map(static fn(array $heading): string => $heading['text'],
        array_filter($headings, static fn(array $heading): bool => $heading['level'] === 2)));
    $positions = [];
    foreach (BM_README_SECTIONS as $name) {
        $found = array_keys($sections, $name, true);
        if (count($found) === 1) {
            $positions[$name] = $found[0];
        } else {
            $problems['Sections'][] = 'The section "## ' . $name . '" is in the README ' . (count($found) === 0 ? 'nowhere' : count($found) . ' times') . '; it belongs there once.';
        }
    }
    asort($positions);
    if (count($positions) === count(BM_README_SECTIONS) && array_keys($positions) !== BM_README_SECTIONS) {
        $problems['Sections'][] = 'The sections are out of order: ' . implode(', ', array_keys($positions)) . '. The standard\'s order is ' . implode(', ', BM_README_SECTIONS) . '.';
    }

    // 2. Title case.
    foreach ($headings as $heading) {
        $plain = (string)preg_replace(['/!?\[([^\]]*)\]\([^)]*\)/', '/`[^`]*`/', '/<[^>]+>/'], ['$1', 'Code', ''], $heading['text']);
        $words = preg_split('/\s+/', trim($plain), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $last = count($words) - 1;
        foreach ($words as $position => $word) {
            foreach (explode('-', trim($word, '"\'*_()[]')) as $part => $piece) {
                if (preg_match('/^\p{Ll}/u', $piece) !== 1 || preg_match('/[0-9]/', $piece) === 1) {
                    continue;
                }
                $inside = ($position > 0 || $part > 0) && $position < $last;
                if (!$inside || !in_array(rtrim($piece, '.,:;!?'), BM_README_MINOR_WORDS, true)) {
                    $problems['Title case'][] = 'Line ' . $heading['line'] . ': "' . $heading['text'] . '" is not in title case: "' . $piece . '" starts with a small letter.';
                    break 2;
                }
            }
        }
    }

    // 3. Dashes, and 4. wording.
    foreach (explode("\n", $text) as $index => $line) {
        if (str_contains($line, "\u{2014}") || str_contains($line, "\u{2013}")) {
            $problems['Dashes'][] = 'Line ' . ($index + 1) . ' has an em dash or an en dash.';
        }
        if (stripos($line, 'publishing system') !== false) {
            $problems['Wording'][] = 'Line ' . ($index + 1) . ' says "publishing system". Bonumark Stream is a publishing platform.';
        }
    }

    // 5. Versions.
    $status = bm_readme_section($text, 'Status') ?? '';
    $version = (string)$facts['version'];
    $public = (string)$facts['public'];
    $leads = static fn(string $line, string $value): bool => preg_match('/^' . preg_quote($value, '/') . '(?![0-9]|\.[0-9])/', $line) === 1;
    // The versions a line names: in its text, and in its links to release
    // notes and to GitHub releases.
    $named = static function (string $line): array {
        preg_match_all('/\]\(([^)]*)\)/', $line, $addresses);
        preg_match_all('/(?<![0-9A-Za-z.])v([0-9]+\.[0-9]+\.[0-9]+)(?![0-9]|\.[0-9])/', (string)preg_replace('/\]\([^)]*\)/', ']', $line), $text);
        preg_match_all('#(?:^|/)releases/(?:tag/)?v([0-9]+\.[0-9]+\.[0-9]+)(?:\.md)?(?:\#.*)?$#m', implode("\n", $addresses[1]), $links);
        preg_match_all('#(?:^|/)docs/releases/v([0-9]+\.[0-9]+\.[0-9]+)\.md(?:\#.*)?$#m', implode("\n", $addresses[1]), $notes);
        return ['all' => array_values(array_unique(array_merge($text[1], $links[1]))), 'notes' => array_values(array_unique($notes[1]))];
    };
    $statusLines = static function (string $label) use ($status): array {
        preg_match_all('/^- \*\*' . preg_quote($label, '/') . ':\*\* (.*)$/m', $status, $matches);
        return $matches[1];
    };
    $current = $statusLines('Current version');
    if (count($current) !== 1) {
        $problems['Versions'][] = 'The "- **Current version:**" line is under "## Status" ' . count($current) . ' times; it belongs there once.';
    } elseif ($version !== '' && !$leads($current[0], $version)) {
        $problems['Versions'][] = 'The "Current version" line names ' . (string)strtok($current[0], ', ') . '; VERSION is ' . $version . '.';
    }
    $latest = $statusLines('Latest public release');
    if (count($latest) !== 1) {
        $problems['Versions'][] = 'The "- **Latest public release:**" line is under "## Status" ' . count($latest) . ' times; it belongs there once.';
    } elseif ($public !== '') {
        if (preg_match('/^v([0-9]+\.[0-9]+\.[0-9]+), published ([A-Z][a-z]+ [0-9]{1,2}, [0-9]{4})\./', $latest[0], $match) !== 1) {
            $problems['Versions'][] = 'The "Latest public release" line does not start "vX.Y.Z, published Month D, YYYY.": it reads "' . $latest[0] . '".';
        } elseif ($facts['public_date'] !== '' && $match[1] === $public && $match[2] !== $facts['public_date']) {
            $problems['Versions'][] = 'The "Latest public release" line dates v' . $match[1] . ' ' . $match[2] . '; its release notes say "Publicly released ' . $facts['public_date'] . '."';
        }
        foreach ($named($latest[0])['all'] as $other) {
            if ($other !== $public) {
                $problems['Versions'][] = 'The "Latest public release" line names v' . $other . '; the newest build BUILDS.json records on a GitHub release is v' . $public . '.';
            }
        }
    }
    $build = $statusLines('Current development build');
    $newer = $version !== '' && $public !== '' && version_compare($version, $public) > 0;
    if ($newer && (count($build) !== 1 || !$leads($build[0], 'v' . $version))) {
        $problems['Versions'][] = 'The "- **Current development build:**" line under "## Status" does not start with v' . $version . ', which is newer than the latest public release, v' . $public . '.';
    }
    foreach ($build as $line) {
        if (!$newer && $version !== '' && $leads($line, 'v' . $version)) {
            $problems['Versions'][] = 'The "Current development build" line starts with v' . $version . ', which is a public release.';
        }
        $versions = $named($line);
        foreach (array_diff($versions['all'], [$version, $public]) as $other) {
            $problems['Versions'][] = 'The "Current development build" line names v' . $other . '; it names only the build, v' . $version . ', and the latest public release, v' . $public . '.';
        }
        if ($newer && $versions['notes'] !== [$version]) {
            $problems['Versions'][] = 'The "Current development build" line links ' . ($versions['notes'] === [] ? 'no release notes' : 'the release notes of v' . implode(', v', $versions['notes']))
                . '; it links the notes of v' . $version . ', docs/releases/v' . $version . '.md.';
        }
    }
    preg_match_all('/\bv([0-9]+\.[0-9]+)\.x is the current development line\b/', $text, $lines);
    $line = implode('.', array_slice(explode('.', $version), 0, 2));
    if (count($lines[1]) !== 1) {
        $problems['Versions'][] = 'The README says "vX.Y.x is the current development line" ' . count($lines[1]) . ' times; it says it once.';
    } elseif ($version !== '' && $lines[1][0] !== $line) {
        $problems['Versions'][] = 'The README says v' . $lines[1][0] . '.x is the current development line; VERSION, ' . $version . ', is on the ' . $line . ' line.';
    }

    // 6. Requirements.
    $runIt = bm_readme_section($text, 'Run It') ?? '';
    foreach ((array)$facts['floors'] as $name => $floor) {
        if (!str_contains($runIt, $name . ' ' . $floor . ' or newer')) {
            $problems['Requirements'][] = '"## Run It" does not say "' . $name . ' ' . $floor . ' or newer", the floor docs/COMPATIBILITY.md documents.';
        }
    }

    // 7. Links, and 8. alt text.
    $anchors = ['' => bm_readme_anchors($text)];
    $anchorsOf = static function (string $relative) use (&$anchors, $root): array {
        return $anchors[$relative] ??= bm_readme_anchors((string)file_get_contents($root . '/' . $relative));
    };
    $checkAnchor = static function (string $relative, string $anchor, string $where) use (&$problems, $anchorsOf): void {
        if ($anchor !== '' && ($relative === '' || str_ends_with(strtolower($relative), '.md')) && !isset($anchorsOf($relative)[$anchor])) {
            $problems['Links'][] = $where . 'the anchor #' . $anchor . ' names no heading of ' . ($relative === '' ? 'the README' : $relative) . '.';
        }
    };
    foreach (bm_readme_links($text) as $link) {
        $where = 'Line ' . $link['line'] . ': ';
        $target = $link['target'];
        if ($link['image'] && trim(html_entity_decode($link['alt'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
            $problems['Alt text'][] = $where . 'the image ' . ($target === '' ? 'with no address' : $target) . ' has no alt text.';
        }
        [$address, $anchor] = array_pad(explode('#', $target, 2), 2, '');
        if ($address === '' && $anchor === '') {
            $problems['Links'][] = $where . 'a link or image has no address.';
        } elseif ($address === '') {
            $checkAnchor('', $anchor, $where);
        } elseif (preg_match('/^[a-z][a-z0-9+.-]*:/i', $address) === 1) {
            if (preg_match('#^' . preg_quote(BM_README_REPOSITORY, '#') . '/(?:blob|tree)/main/([^?]+)$#', $address, $match) === 1) {
                $relative = rtrim(rawurldecode($match[1]), '/');
                if (str_contains('/' . $relative . '/', '/../') || str_contains('/' . $relative . '/', '/./') || !file_exists($root . '/' . $relative)) {
                    $problems['Links'][] = $where . $address . ' names ' . $relative . ', which is not in the repository.';
                } else {
                    $checkAnchor($relative, $anchor, $where);
                }
            } elseif (preg_match('#^' . preg_quote(BM_README_REPOSITORY, '#') . '/releases/tag/v([0-9]+\.[0-9]+\.[0-9]+)$#', $address, $match) === 1
                && !in_array($match[1], (array)$facts['public_versions'], true)) {
                $problems['Links'][] = $where . $address . ' names v' . $match[1] . ', which BUILDS.json records on no GitHub release.';
            }
        } else {
            $relative = rawurldecode(explode('?', $address, 2)[0]);
            $path = rtrim((string)preg_replace('#(?:^|(?<=/))\./#', '', $relative), '/');
            if (str_starts_with($relative, '/') || $path === '' || str_contains('/' . $path . '/', '/../') || !file_exists($root . '/' . $path)) {
                $problems['Links'][] = $where . $target . ' names a ' . ($link['image'] ? 'file' : 'file or folder') . ' that is not in the repository.';
                continue;
            }
            $folder = is_dir($root . '/' . $path);
            if (bm_export_ignored($path . ($folder ? '/' : ''), (array)$facts['export_ignored']) && !($link['image'] && str_starts_with($path, 'docs/images/'))) {
                $problems['Links'][] = $where . $target . ' is a repository-only path, which release packages leave out: link its GitHub address, '
                    . BM_README_REPOSITORY . '/' . ($folder ? 'tree' : 'blob') . '/main/' . $path . '.';
            }
            $checkAnchor($path, $anchor, $where);
        }
    }

    return $problems;
}

$root = dirname(__DIR__);
$file = $argv[1] ?? '';
$name = $file !== '' ? $file : 'README.md';
$path = $file !== '' ? $file : $root . '/README.md';
$readme = is_file($path) ? (string)file_get_contents($path) : null;
if ($readme === null) {
    fwrite(STDERR, 'Cannot read ' . $name . ".\n");
    exit(1);
}

$failures = 0;
$expect = static function (bool $condition, string $label, array $details = []) use (&$failures): void {
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures++;
        foreach ($details as $detail) {
            fwrite(STDOUT, '    ' . $detail . "\n");
        }
    }
};

$facts = bm_readme_facts($root);
$expect($facts['problems'] === [], 'VERSION, BUILDS.json, the latest public release\'s notes, docs/COMPATIBILITY.md and .gitattributes give the facts the README is checked against'
    . ($facts['problems'] === [] ? ': VERSION ' . $facts['version'] . ', latest public release v' . $facts['public'] . ' (' . $facts['public_date'] . ')' : ''), $facts['problems']);

$found = bm_readme_problems($readme, $root, $facts);
foreach ($found as $check => $problems) {
    $expect($problems === [], $name . ': ' . $check, $problems);
}

// Each check finds a change that breaks it. Each change is made to the
// README's own text, so a change that finds nothing to change fails too.
if ($file === '' && array_merge(...array_values($found)) === []) {
    // $from is a pattern when it starts with / or #, else plain text.
    $change = static function (string $from, string $to) use ($readme): ?string {
        $count = 0;
        $changed = in_array($from[0] ?? '', ['/', '#'], true) ? (string)preg_replace($from, $to, $readme, -1, $count) : str_replace($from, $to, $readme, $count);
        return $count > 0 ? $changed : null;
    };
    $append = static fn(string $line): string => rtrim($readme) . "\n\n" . $line . "\n";
    $version = preg_quote($facts['version'], '/');
    $public = preg_quote($facts['public'], '/');
    $controls = [
        ['Sections', 'a second title', $append('# Another Title'), 'does not start with its one title'],
        ['Sections', 'a section left out', $change("\n## Documents\n", "\n"), 'The section "## Documents" is in the README nowhere'],
        ['Sections', 'two sections swapped', str_contains($readme, "\n## Run It\n") && str_contains($readme, "\n## Status\n")
            ? strtr($readme, ["\n## Run It\n" => "\n## Status\n", "\n## Status\n" => "\n## Run It\n"]) : null, 'The sections are out of order'],
        ['Title case', 'a heading in sentence case', $append('### What it does well'), '"it" starts with a small letter'],
        ['Title case', 'a small word that ends a heading', $append('### Where It Comes from'), '"from" starts with a small letter'],
        ['Title case', 'a hyphenated word in sentence case', $append('### Self-hosted Sites'), '"hosted" starts with a small letter'],
        ['Dashes', 'an em dash', $append("An em dash \u{2014} here."), 'has an em dash or an en dash'],
        ['Dashes', 'an en dash', $append("Pages 1\u{2013}2."), 'has an em dash or an en dash'],
        ['Wording', '"publishing system"', $append('A self-hosted Publishing System.'), 'says "publishing system"'],
        ['Versions', 'another current version', $change('/^(- \*\*Current version:\*\* )' . $version . '\b/m', '${1}0.0.1'), 'The "Current version" line names 0.0.1'],
        ['Versions', 'no current version line', $change('/^- \*\*Current version:\*\* .*\R/m', ''), 'The "- **Current version:**" line is under "## Status" 0 times'],
        ['Versions', 'an older public release', $change('/^(- \*\*Latest public release:\*\* )v' . $public . ',/m', '${1}v0.0.1,'), 'names v0.0.1; the newest build BUILDS.json records on a GitHub release'],
        ['Versions', 'another release date', $change('/^(- \*\*Latest public release:\*\* v' . $public . ', published )[A-Z][a-z]+ [0-9]{1,2}, [0-9]{4}\./m', '${1}January 1, 2020.'), 'its release notes say "Publicly released'],
        ['Versions', 'another development line', $change('/\bv[0-9]+\.[0-9]+\.x is the current development line\b/', 'v0.0.x is the current development line'), 'v0.0.x is the current development line; VERSION'],
        ['Requirements', 'another MariaDB floor', $change('/\bMariaDB [0-9]+\.[0-9]+ or newer/', 'MariaDB 1.0 or newer'), 'does not say "MariaDB'],
        ['Links', 'a link to a missing file', $append('[Nowhere](docs/NOWHERE.md)'), 'docs/NOWHERE.md names a file or folder that is not in the repository'],
        ['Links', 'a link to a missing heading', $append('[Nowhere](docs/INSTALL.md#no-such-heading)'), 'the anchor #no-such-heading names no heading of docs/INSTALL.md'],
        ['Links', 'a link to a missing heading of the README', $append('[Nowhere](#no-such-heading)'), 'the anchor #no-such-heading names no heading of the README'],
        ['Links', 'a relative link to a repository-only file', $append('[Roadmap](docs/development/ROADMAP.md)'), 'is a repository-only path'],
        ['Links', 'a relative link to a repository-only folder', $append('[Development](docs/development/)'), 'is a repository-only path'],
        ['Links', 'a GitHub address of a missing path', $append('[Nowhere](' . BM_README_REPOSITORY . '/blob/main/docs/NOWHERE.md)'), 'names docs/NOWHERE.md, which is not in the repository'],
        ['Links', 'a release that is not on GitHub', $append('[Download](' . BM_README_REPOSITORY . '/releases/tag/v0.0.1)'), 'names v0.0.1, which BUILDS.json records on no GitHub release'],
        ['Links', 'a missing image', $append('![A screenshot](docs/images/nowhere.png)'), 'docs/images/nowhere.png names a file that is not in the repository'],
        ['Alt text', 'an image without alt text', $append('![](docs/images/stream-phone.png)'), 'has no alt text'],
        ['Alt text', 'an image without alt text inside a link', $append('[![ ](docs/images/stream-phone.png)](docs/INSTALL.md)'), 'has no alt text'],
        ['Alt text', 'an HTML image without alt text', $append('<img src="docs/images/stream-phone.png" width="240">'), 'has no alt text'],
        ['Alt text', 'an HTML image with empty alt text', $append('<img src="docs/images/stream-phone.png" alt="">'), 'has no alt text'],
    ];
    // An earlier public release, for the changes that name one.
    $older = array_values(array_diff($facts['public_versions'], [$facts['public']]));
    usort($older, 'version_compare');
    $older = $older === [] ? '0.0.1' : (string)end($older);
    $controls[] = ['Versions', 'a latest public release line that links another release',
        $change('#(^- \*\*Latest public release:\*\* .*/releases/tag/v)' . $public . '\b#m', '${1}' . $older), 'names v' . $older . '; the newest build'];
    if ($facts['version'] !== '' && $facts['public'] !== '' && version_compare($facts['version'], $facts['public']) > 0) {
        $controls[] = ['Versions', 'a development build line that starts with another build',
            $change('/^(- \*\*Current development build:\*\* )v' . $version . '(?![0-9]|\.[0-9])/m', '${1}v0.0.1'), 'does not start with v' . $facts['version']];
        $controls[] = ['Versions', 'a development build line that links other release notes',
            $change('#(^- \*\*Current development build:\*\* .*docs/releases/v)' . $version . '\.md#m', '${1}' . $older . '.md'), 'links the release notes of v' . $older];
        $controls[] = ['Versions', 'a development build line that names an older public release',
            $change('/^(- \*\*Current development build:\*\* .*\bv)' . $public . '(?![0-9]|\.[0-9])/m', '${1}' . $older), 'names v' . $older . '; it names only the build'];
    }
    // Allowed: small words inside a heading, and code and versions in one.
    $allowed = $append("### Notes on the Stream\n\n### Upgrading to v0.9.0 With `deploy-update.php`");
    $expect(array_merge(...array_values(bm_readme_problems($allowed, $root, $facts))) === [], 'The README check allows small words inside a heading, and a version or code in one');
    foreach ($controls as [$check, $label, $changed, $expected]) {
        if ($changed === null) {
            $expect(false, 'The README check finds ' . $label . ' (' . $check . ')', ['The text this change makes is not in the README.']);
            continue;
        }
        $problems = bm_readme_problems($changed, $root, $facts)[$check];
        $hits = array_filter($problems, static fn(string $problem): bool => str_contains($problem, $expected));
        $expect($hits !== [], 'The README check finds ' . $label . ' (' . $check . ')', $problems === [] ? ['It found nothing.'] : $problems);
    }
}

if ($failures > 0) {
    fwrite(STDERR, "README test failed: {$failures} check(s).\n");
    exit(1);
}
fwrite(STDOUT, "README test passed.\n");

<?php
/**
 * Editor recovery: blocks of a Stream Post or Page that v0.8.7's editor
 * rewrote.
 *
 * A save from v0.8.7's full Admin editor sent the post's whole Markdown
 * through the editor's own conversion (see editor-v087.php) and stored what
 * came out: nested lists flattened, ordered lists numbered from 1, link and
 * image titles and code languages dropped, hard-wrapped lines joined, list
 * items split at their links, and more, in blocks nobody touched. A save
 * keeps the version before it as a revision, so a block as it was written is
 * often still in an earlier revision of the same Stream Post. A Page keeps
 * revisions of the saves made since Pages began keeping them (migration
 * 0041), and none of earlier ones, so a Page is read only through those.
 *
 * Reading changes nothing. bms_editor_recovery_restore() puts an earlier
 * block back only when the owner asks, through the body save that Quick edit
 * and Link Recovery use (bms_update_post_body()). Once the restore is
 * written, the version before it is kept as a revision; a restore that is
 * refused writes nothing and keeps no revision.
 *
 * How a block is found. The revisions of a post are read newest first, and
 * each is compared with the text saved after it (for the newest, the current
 * Markdown): the port of v0.8.7's conversion runs on the earlier text, and
 * the later text is lined up with the earlier one's blocks. A run of lines
 * of the later text is the same block when it is equal to an earlier block,
 * and v0.8.7's rewrite of it when it is byte for byte what the conversion
 * makes of that block. Every build from v0.5.0 on rewrote a post on a save
 * the same way, from a renderer that changed once, in v0.8.6; the port runs
 * both renderers, and a rewrite by either counts. A block of the current
 * Markdown is followed back through the revisions this way. It is found
 * when every step back was one of those two and at least one was a
 * rewrite: its original is the block as it stood before the oldest rewrite.
 * It is unsure when the owner also edited it (in the save that rewrote it,
 * or after), when it lines up with more than one earlier block, or when it
 * was moved. Restore is offered only for a found block.
 *
 * A revision is kept by the save that replaced it, so its time is when that
 * save was made. Only a save made before the site left v0.8.7
 * (bms_editor_recovery_left_v087_at()) can be that editor's. In a later one
 * a list numbered again or a title taken out is the owner's own edit, so a
 * block is followed back through it only as it is. Later saves that left the
 * post as it was before them cancel out: a restore that was taken back can be
 * made again. An imported revision keeps the time it had where it was made.
 *
 * A post is read through its newest BMS_EDITOR_RECOVERY_MAX_REVISIONS
 * revisions and at most BMS_EDITOR_RECOVERY_POST_BYTES of their text. A post
 * that still had blocks to follow back when that ran out is listed with a
 * note, with or without found blocks, so its older saves are not passed over
 * in silence.
 *
 * A link whose address Link Recovery put back counts as unchanged, so the
 * two screens agree: the block is still found, and restoring it keeps that
 * address, which its original must hold. An address the original does not
 * hold, such as one the owner typed by hand, makes the block unsure.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/editor-v087.php';
require_once __DIR__ . '/link-recovery.php';

/** Posts with results listed on one page of the screen. */
const BMS_EDITOR_RECOVERY_PER_PAGE = 20;
/** Revisions read for one post, newest first. */
const BMS_EDITOR_RECOVERY_MAX_REVISIONS = 500;
/** The largest alignment table built for one revision. */
const BMS_EDITOR_RECOVERY_MAX_CELLS = 250000;
/** Revision text converted for one page of the screen, in bytes; the post being read is always finished. */
const BMS_EDITOR_RECOVERY_PAGE_BYTES = 1048576;
/** Revision text converted for one post, in bytes. */
const BMS_EDITOR_RECOVERY_POST_BYTES = 2097152;
/** Posts read for one page of the screen. */
const BMS_EDITOR_RECOVERY_PAGE_POSTS = 400;
/** Post ids read from the database at once while a page is gathered. */
const BMS_EDITOR_RECOVERY_BATCH = 200;
/** Characters of a block shown on the screen; Compare Revision shows all of it. */
const BMS_EDITOR_RECOVERY_PREVIEW_CHARS = 3000;

/** A restore that was refused before anything was written; its message is for the owner. */
final class BmsEditorRecoveryRefused extends RuntimeException
{
}

/**
 * The lines of $text, split at \n, \r\n or \r as the renderer splits them,
 * with the byte where each starts and ends (before its line break).
 *
 * @return array{lines: list<string>, starts: list<int>, ends: list<int>}
 */
function bms_editor_recovery_lines(string $text): array
{
    $lines = [];
    $starts = [];
    $ends = [];
    $offset = 0;
    $length = strlen($text);
    while (true) {
        $span = strcspn($text, "\r\n", $offset);
        $end = $offset + $span;
        $lines[] = substr($text, $offset, $span);
        $starts[] = $offset;
        $ends[] = $end;
        if ($end >= $length) {
            break;
        }
        $offset = $end + (($text[$end] === "\r" && $end + 1 < $length && $text[$end + 1] === "\n") ? 2 : 1);
    }
    return ['lines' => $lines, 'starts' => $starts, 'ends' => $ends];
}

/**
 * When this site left v0.8.7, or an earlier version, in UTC: when migration
 * 0036 ran, which came with the release whose editor keeps a post's text. A
 * site installed later ran it as it was installed. '' when it has not run,
 * or when that can't be read: then any save can be the old editor's.
 */
function bms_editor_recovery_left_v087_at(): string
{
    static $at = null;
    if ($at === null) {
        try {
            $statement = bms_db()->prepare('SELECT ran_at FROM ' . bms_table('migrations') . ' WHERE migration = ?');
            $statement->execute(['0036_posts_generated_text']);
            $at = (string)$statement->fetchColumn();
        } catch (Throwable $e) {
            bms_log_lookup_failure('bms_editor_recovery_left_v087_at', $e);
            $at = '';
        }
    }
    return $at;
}

/** Whether a post has a revision that a save made up to $left kept; $left is '' for any. */
function bms_editor_recovery_has_save_before(array $row, string $left): bool
{
    if ($left === '') {
        return true;
    }
    [$condition, $parameters] = bms_link_recovery_revision_condition($row);
    $statement = bms_db()->prepare('SELECT 1 FROM ' . bms_table('revisions') . ' WHERE ' . $condition . ' AND created_at <= ? LIMIT 1');
    $statement->execute([...$parameters, $left]);
    $found = $statement->fetchColumn() !== false;
    $statement->closeCursor();
    return $found;
}

/**
 * The hash of the text of each of $revisions, a post's newest first, that a
 * save made after $left kept, by its place in the list: as
 * bms_editor_recovery_analyze() compares texts, without the blank lines
 * around them. Reads at most BMS_EDITOR_RECOVERY_POST_BYTES of text, and
 * nothing where fewer than two are that new, since two saves can't cancel out.
 *
 * @param list<array{id:int, created_at:string, status:string}> $revisions
 * @return array<int, string>
 */
function bms_editor_recovery_hashes_since(array $revisions, string $left): array
{
    $new = $left === '' ? [] : array_filter($revisions, static fn(array $revision): bool => $revision['created_at'] > $left);
    if (count($new) < 2) {
        return [];
    }
    $hashes = [];
    $bytes = 0;
    foreach ($new as $at => $revision) {
        $body = bms_link_recovery_revision_body($revision['id']);
        $bytes += strlen((string)$body);
        if ($bytes > BMS_EDITOR_RECOVERY_POST_BYTES) {
            break;
        }
        if ($body !== null) {
            $hashes[$at] = hash('sha256', trim(implode("\n", bms_editor_recovery_lines($body)['lines'])));
        }
    }
    return $hashes;
}

/** True when a line is blank to the renderer. */
function bms_editor_recovery_blank(string $line): bool
{
    return trim($line) === '';
}

/**
 * A block of text as the alignment reads it: its non-blank lines (as ids
 * from $dictionary), the blank lines between each two of them, and the
 * index in $lines of each non-blank line.
 *
 * @param list<string> $lines
 * @param array<string, int> $dictionary
 * @return array{ids: list<int>, gaps: list<string>, at: list<int>}
 */
function bms_editor_recovery_shape(array $lines, array &$dictionary): array
{
    $ids = [];
    $gaps = [];
    $at = [];
    $gap = [];
    foreach ($lines as $index => $line) {
        if (bms_editor_recovery_blank($line)) {
            $gap[] = $line;
            continue;
        }
        if ($ids !== []) {
            $gaps[] = count($gap) . "\n" . implode("\n", $gap);
        }
        $gap = [];
        $ids[] = $dictionary[$line] ??= count($dictionary);
        $at[] = $index;
    }
    return ['ids' => $ids, 'gaps' => $gaps, 'at' => $at];
}

/**
 * The lines of a text whose links or images point at #, as line => list of
 * [column, length] of each # address on it, read as Link Recovery reads them.
 *
 * @param list<string> $lines
 * @return array<int, list<array{0: int, 1: int}>>
 */
function bms_editor_recovery_placeholder_lines(array $lines): array
{
    $text = implode("\n", $lines);
    if (!str_contains($text, '#')) {
        return [];
    }
    $lineStarts = [0];
    foreach ($lines as $index => $line) {
        $lineStarts[$index + 1] = $lineStarts[$index] + strlen($line) + 1;
    }
    $found = [];
    foreach (bms_link_recovery_tokens($text) as $token) {
        if (!bms_link_recovery_is_placeholder($token['target'])) {
            continue;
        }
        $offset = (int)$token['target_start'];
        $low = 0;
        $high = count($lines) - 1;
        $line = 0;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            if ($lineStarts[$middle] <= $offset) {
                $line = $middle;
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }
        $found[$line][] = [$offset - $lineStarts[$line], (int)$token['target_length']];
    }
    return $found;
}

/**
 * A pattern for a line whose # addresses Link Recovery may have put back:
 * the line as it is, except that each # may be any address on one line.
 *
 * @param list<array{0: int, 1: int}> $spans
 */
function bms_editor_recovery_address_pattern(string $line, array $spans): string
{
    usort($spans, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    $pattern = '';
    $offset = 0;
    foreach ($spans as [$column, $length]) {
        $pattern .= preg_quote(substr($line, $offset, $column - $offset), '/') . '([^\r\n)]+?)';
        $offset = $column + $length;
    }
    return '/^' . $pattern . preg_quote(substr($line, $offset), '/') . '$/D';
}

/**
 * The groups of $outputs with the parts of a list of two kinds as one. To
 * v0.8.7 a numbered list with bullets under its items was a list for each
 * run of one kind, and it wrote a blank line between them. A blank line ends
 * a list, so put back one by one the parts no longer hang together. Lists
 * with no blank line between them in $older are one group where the page
 * reads them otherwise than with one; what v0.8.7 made of it is what it made
 * of each, with a blank line between. Any other blocks read the same either
 * way, and stay apart, so an edit in one leaves the other to be found.
 *
 * @return list<array{from:int, to:int, texts:array<int, string>}>
 */
function bms_editor_recovery_whole_lists(array $outputs, array $older): array
{
    require_once __DIR__ . '/markdown.php';
    $groups = [];
    // The list so far, as bms_markdown_parse_list() reads it: the columns the
    // items a later one can nest under have their text at, outermost first,
    // and the kind of the outermost list; null after anything but a list.
    $open = [];
    $ordered = null;
    $end = -2;
    foreach ($outputs['groups'] as $group) {
        [$first, $last] = [(int)$outputs['blocks'][$group['from']][0], (int)$outputs['blocks'][$group['to']][1]];
        $list = [];
        for ($line = $first; $line <= $last && $list !== null; $line++) {
            $item = bms_markdown_list_item(rtrim((string)$older[$line]));
            if ($item === null) {
                $list = null;
            } else {
                $list[] = $item;
            }
        }
        if ($list === null) {
            $ordered = null;
            $groups[] = $group;
            continue;
        }
        $under = array_filter($open, static fn(int $column): bool => $column <= $list[0]['indent']);
        if ($ordered !== null && $first === $end + 1 && ($under !== [] || $ordered === $list[0]['ordered'])) {
            // It nests under the list before it, or goes on with it.
            $whole = array_pop($groups);
            foreach ($group['texts'] as $k => $text) {
                $whole['texts'][$k] = trim($whole['texts'][$k] . "\n\n" . $text, "\n");
            }
            $whole['to'] = $group['to'];
            $group = $whole;
        } else {
            $open = [];
            $ordered = null;
        }
        foreach ($list as $item) {
            while ($open !== [] && $open[count($open) - 1] > $item['indent']) {
                array_pop($open);
            }
            $ordered = $open === [] ? $item['ordered'] : $ordered;
            $open[] = $item['text_column'];
        }
        $groups[] = $group;
        $end = $last;
    }
    return $groups;
}

/**
 * Line up a later text with the blocks of an earlier one.
 *
 * $newer holds the later text's lines; $older the earlier text's lines, and
 * $outputs the port's answer for the earlier text. The later text is read as
 * its non-blank lines. Each block (group) of the earlier text can match a
 * run of them equal to the block as written ('same') or to one of the texts
 * v0.8.7 made of it ('damage'), with the same blank lines inside. The
 * alignment keeps the most matched lines in the order of both texts.
 *
 * Returns groups (first and last line of each in $older, its text, whether
 * v0.8.7 changed it, and the variants that dropped it); matches, in order,
 * each with its first and last line in $newer, the group, the kind, the
 * variants that wrote it, whether every best alignment matches the same
 * lines to the same earlier text (forced) and to the same block (strict),
 * and the addresses Link Recovery put back; regions, what lies between two
 * matches (lines of the later text, groups of the earlier one, or both), with
 * each earlier block in one that moved there a region of its own unless
 * $split is false (bms_editor_recovery_split_region()); and evidence, whether this step was a v0.8.7 save: a block it rewrote, or the
 * whole text exactly as v0.8.7 saved it. A block the owner also edited in
 * that save is neither, so a region has signs, true when parts of it are as
 * v0.8.7 writes them (bms_editor_recovery_signs()), and saved says whether
 * the step was a v0.8.7 save by its evidence or by those.
 *
 * With $rewrites false, the save was made after the site left v0.8.7, so
 * nothing in it is a rewrite: a block only stays as it is.
 */
function bms_editor_recovery_step(array $newer, array $older, array $outputs, bool $rewrites = true, bool $split = true): array
{
    $dictionary = [];
    $later = bms_editor_recovery_shape($newer, $dictionary);
    $ids = $later['ids'];
    $lineAt = $later['at'];
    // The blank lines before each non-blank line of the later text.
    $gapsBefore = array_merge([''], $later['gaps']);
    $n = count($ids);

    $placeholders = bms_editor_recovery_placeholder_lines($older);
    $outputs['groups'] = bms_editor_recovery_whole_lists($outputs, $older);
    $groups = [];
    $options = [];
    foreach ($outputs['groups'] as $g => $group) {
        $first = (int)$outputs['blocks'][$group['from']][0];
        $end = (int)$outputs['blocks'][$group['to']][1];
        // The blank lines the group ends with, counted up from its end, as
        // bms_editor_recovery_align() counts: PHP's JIT miscompiled loops
        // that count down (docs/COMPATIBILITY.md).
        $trailing = 0;
        while ($trailing < $end - $first && bms_editor_recovery_blank((string)($older[$end - $trailing] ?? ''))) {
            $trailing++;
        }
        $last = $end - $trailing;
        $lines = array_slice($older, $first, $last - $first + 1);
        $original = implode("\n", $lines);
        $drop = [];
        $variants = [];
        $changes = false;
        $kept = false;
        foreach ($group['texts'] as $k => $text) {
            if ($text === $original || !$rewrites) {
                $kept = true;
                continue;
            }
            $changes = true;
            if ($text === '') {
                $drop[] = $k;
            } else {
                $variants[$text][] = $k;
            }
        }
        $groups[$g] = ['first' => $first, 'last' => $last, 'original' => $original, 'changes' => $changes, 'kept' => $kept, 'drop' => $drop];
        $shape = bms_editor_recovery_shape($lines, $dictionary);
        $tolerant = [];
        foreach ($shape['at'] as $position => $index) {
            if (isset($placeholders[$first + $index])) {
                $tolerant[$position] = bms_editor_recovery_address_pattern($lines[$index], $placeholders[$first + $index]);
            }
        }
        $options[$g] = [['kind' => 'same', 'shape' => $shape, 'variants' => [], 'tolerant' => $tolerant]];
        foreach ($variants as $text => $ks) {
            $options[$g][] = ['kind' => 'damage', 'shape' => bms_editor_recovery_shape(explode("\n", (string)$text), $dictionary), 'variants' => $ks, 'tolerant' => []];
        }
    }
    $m = count($groups);
    $large = ($n + 1) * ($m + 1) > BMS_EDITOR_RECOVERY_MAX_CELLS;

    // Every place an option matches: [start, length, group, option, weight, addresses].
    $positions = [];
    foreach ($ids as $i => $id) {
        $positions[$id][] = $i;
    }
    $matches = [];
    foreach ($options as $g => $list) {
        foreach ($list as $o => $option) {
            $shape = $option['shape'];
            $length = count($shape['ids']);
            if ($length === 0 || $length > $n) {
                continue;
            }
            $starts = isset($option['tolerant'][0]) ? range(0, $n - $length) : ($positions[$shape['ids'][0]] ?? []);
            if ($large && count($starts) > 64) {
                // A very long text: a line found this often cannot anchor it.
                continue;
            }
            foreach ($starts as $start) {
                if ($start + $length > $n) {
                    continue;
                }
                $addresses = [];
                for ($p = 0; $p < $length; $p++) {
                    if ($p > 0 && $gapsBefore[$start + $p] !== $shape['gaps'][$p - 1]) {
                        continue 2;
                    }
                    if ($ids[$start + $p] === $shape['ids'][$p]) {
                        continue;
                    }
                    if (!isset($option['tolerant'][$p]) || preg_match($option['tolerant'][$p], $newer[$lineAt[$start + $p]], $found) !== 1) {
                        continue 2;
                    }
                    foreach (array_slice($found, 1) as $address) {
                        if ($address !== '#') {
                            $addresses[] = $address;
                        }
                    }
                }
                $matches[] = [$start, $length, $g, $o, $length, $addresses];
            }
        }
    }

    $chosen = $large ? bms_editor_recovery_anchor($matches) : bms_editor_recovery_align($n, $m, $matches, $groups);

    $result = [];
    $evidence = false;
    $evidenceVariants = [];
    foreach ($chosen as $entry) {
        [$start, $length, $g, $o, , $addresses] = $matches[$entry['match']];
        $option = $options[$g][$o];
        $result[] = [
            'from' => $lineAt[$start],
            'to' => $lineAt[$start + $length - 1],
            'start' => $start,
            'end' => $start + $length - 1,
            'group' => $g,
            'kind' => $option['kind'],
            'variants' => $option['variants'],
            'forced' => $entry['forced'],
            'strict' => $entry['strict'],
            'addresses' => array_values(array_unique($addresses)),
        ];
        if ($option['kind'] === 'damage') {
            $evidence = true;
            array_push($evidenceVariants, ...$option['variants']);
        }
    }
    $whole = trim(implode("\n", $newer));
    foreach ($outputs['texts'] as $k => $text) {
        if ($rewrites && $text === $whole) {
            $evidence = true;
            $evidenceVariants[] = $k;
        }
    }

    // What lies between two matches, and around the first and last.
    $regions = [];
    $previous = null;
    foreach (array_merge($result, [null]) as $match) {
        $lineFrom = $previous === null ? 0 : $previous['end'] + 1;
        $lineTo = $match === null ? $n - 1 : $match['start'] - 1;
        $groupFrom = $previous === null ? 0 : $previous['group'] + 1;
        $groupTo = $match === null ? $m - 1 : $match['group'] - 1;
        if ($lineFrom <= $lineTo || $groupFrom <= $groupTo) {
            $regions[] = [
                'from' => $lineFrom <= $lineTo ? $lineAt[$lineFrom] : null,
                'to' => $lineFrom <= $lineTo ? $lineAt[$lineTo] : null,
                'start' => $lineFrom,
                'end' => $lineTo,
                'groups' => $groupFrom <= $groupTo ? [$groupFrom, $groupTo] : null,
                // The lines of the later text around it, for putting a dropped block back.
                'after' => $previous === null ? null : $previous['to'],
                'before' => $match === null ? null : $match['from'],
                'certain' => ($previous === null || $previous['strict']) && ($match === null || $match['strict']),
                'moved' => null,
                'signs' => false,
                'texts' => [],
            ];
        }
        $previous = $match;
    }

    // Later lines that are exactly an earlier block no match took: moved.
    $taken = [];
    foreach ($result as $match) {
        $taken[$match['group']] = true;
    }
    $free = [];
    foreach ($matches as [$start, $length, $g, $o]) {
        if (!isset($taken[$g])) {
            $free[$start][] = ['length' => $length, 'moved' => ['group' => $g, 'kind' => $options[$g][$o]['kind']]];
        }
    }
    $between = $regions;
    $regions = [];
    foreach ($between as $region) {
        if ($region['from'] !== null) {
            $length = $region['end'] - $region['start'] + 1;
            foreach ($free[$region['start']] ?? [] as $place) {
                if ($place['length'] === $length) {
                    $region['moved'] = $place['moved'];
                    break;
                }
            }
        }
        if ($split && $region['from'] !== null && $region['moved'] === null) {
            array_push($regions, ...bms_editor_recovery_split_region($region, $free, $lineAt, $gapsBefore));
        } else {
            $regions[] = $region;
        }
    }

    // A block that v0.8.7 always rewrites and that is as it was: not its save.
    $another = false;
    foreach ($result as $match) {
        $another = $another || ($match['kind'] === 'same' && $groups[$match['group']]['changes'] && !$groups[$match['group']]['kept']);
    }
    $signs = false;
    foreach ($regions as &$region) {
        if (!$rewrites || $another || $region['from'] === null || $region['groups'] === null) {
            continue;
        }
        [$groupFrom, $groupTo] = $region['groups'];
        $texts = [];
        for ($g = $groupFrom; $g <= $groupTo; $g++) {
            foreach ($outputs['groups'][$g]['texts'] as $k => $text) {
                $texts[$k] = isset($texts[$k]) ? $texts[$k] . "\n\n" . $text : $text;
            }
        }
        $region['texts'] = array_values(array_unique($texts));
        $region['signs'] = bms_editor_recovery_signs(
            array_slice($newer, $region['from'], $region['to'] - $region['from'] + 1),
            array_slice($older, $groups[$groupFrom]['first'], $groups[$groupTo]['last'] - $groups[$groupFrom]['first'] + 1),
            $region['texts']
        );
        $signs = $signs || $region['signs'];
    }
    unset($region);

    return [
        'groups' => $groups,
        'matches' => $result,
        'regions' => $regions,
        'evidence' => $evidence,
        'saved' => $evidence || $signs,
        'evidence_variants' => array_values(array_unique($evidenceVariants)),
    ];
}

/**
 * $region, lines of the later text between two matches, with each block it
 * holds whole that is exactly one of the earlier text's from another place as
 * a region of its own, marked as moved. A block that moved past several
 * shorter ones leaves them in one region like this.
 *
 * $free has, by its first line, each place where an earlier block no match
 * took is found, $lineAt the line of each non-blank line, and $gapsBefore the
 * blank lines before it (bms_editor_recovery_shape()). A block is whole
 * between blank lines and the ends of the region. The longest are taken
 * first, and each earlier block once.
 *
 * What is left is new text, as before. Where the region also has earlier
 * blocks, it is still compared with these, as one text, so only blocks at its
 * two ends leave it.
 *
 * @return list<array<string, mixed>>
 */
function bms_editor_recovery_split_region(array $region, array $free, array $lineAt, array $gapsBefore): array
{
    $first = $region['start'];
    $last = $region['end'];
    $own = $region['groups'];
    $places = [];
    for ($start = $first; $start <= $last; $start++) {
        foreach ($start === $first || $gapsBefore[$start] !== "0\n" ? $free[$start] ?? [] : [] as $place) {
            $end = $start + $place['length'] - 1;
            $group = $place['moved']['group'];
            if ($end <= $last && ($end === $last || $gapsBefore[$end + 1] !== "0\n") && ($own === null || $group < $own[0] || $group > $own[1])) {
                $places[] = ['start' => $start, 'end' => $end, 'moved' => $place['moved']];
            }
        }
    }
    usort($places, static fn(array $a, array $b): int => $b['end'] - $b['start'] <=> $a['end'] - $a['start']);
    $moved = [];
    $groups = [];
    $held = [];
    foreach ($places as $place) {
        $lines = range($place['start'], $place['end']);
        if (!isset($groups[$place['moved']['group']]) && array_intersect_key($held, array_flip($lines)) === []) {
            $groups[$place['moved']['group']] = true;
            $held += array_fill_keys($lines, true);
            $moved[$place['start']] = $place;
        }
    }
    ksort($moved);
    if ($own !== null) {
        while (isset($moved[$first])) {
            $first = $moved[$first]['end'] + 1;
        }
        foreach (array_reverse($moved) as $place) {
            if ($place['start'] >= $first && $place['end'] === $last) {
                $last = $place['start'] - 1;
            }
        }
        $moved = array_filter($moved, static fn(array $place): bool => $place['end'] < $first || $place['start'] > $last);
    }
    if ($moved === []) {
        return [$region];
    }

    $piece = static fn(int $start, int $end, ?array $from, ?array $groups): array => array_replace($region, [
        'from' => $lineAt[$start], 'to' => $lineAt[$end], 'start' => $start, 'end' => $end, 'groups' => $groups, 'moved' => $from,
    ]);
    $regions = [];
    $next = $region['start'];
    foreach ($moved as $place) {
        if ($place['start'] > $next) {
            $regions[] = $piece($next, $place['start'] - 1, null, $own);
        }
        $regions[] = $piece($place['start'], $place['end'], $place['moved'], null);
        $next = $place['end'] + 1;
    }
    if ($next <= $region['end']) {
        $regions[] = $piece($next, $region['end'], null, $own);
    } elseif ($own !== null && $first > $last) {
        // Its own earlier blocks are gone from the later text.
        $regions[] = array_replace($region, ['from' => null, 'to' => null, 'certain' => false]);
    }
    return $regions;
}

/**
 * Whether the lines $later, which the owner edited, are $earlier as v0.8.7
 * saved it and the owner changed it further: they hold more of what one of
 * $texts, the texts v0.8.7 makes of $earlier, has and $earlier has not than
 * of what $earlier has and that text has not. Compared are whole lines, each
 * two words in a row on a line, with the white space the line begins with,
 * and single words that hold a letter, such as an address without its title.
 *
 * @param list<string> $later
 * @param list<string> $earlier
 * @param list<string> $texts
 */
function bms_editor_recovery_signs(array $later, array $earlier, array $texts): bool
{
    $count = static function (array $lines): array {
        $parts = [];
        foreach ($lines as $line) {
            $line = rtrim($line);
            if ($line === '' || trim($line) === '') {
                continue;
            }
            $parts['line ' . $line] = ($parts['line ' . $line] ?? 0) + 1;
            $words = preg_split('/[ \t]+/', trim($line)) ?: [];
            $before = substr($line, 0, strlen($line) - strlen(ltrim($line)));
            foreach ($words as $index => $word) {
                if ($index > 0) {
                    $pair = 'pair ' . $before . $words[$index - 1] . ' ' . $word;
                    $parts[$pair] = ($parts[$pair] ?? 0) + 1;
                    $before = '';
                }
                if (preg_match('/[A-Za-z\x80-\xFF]/', $word) === 1) {
                    $parts['word ' . $word] = ($parts['word ' . $word] ?? 0) + 1;
                }
            }
        }
        return $parts;
    };
    $now = $count($later);
    $then = $count($earlier);
    foreach ($texts as $text) {
        $made = $count(explode("\n", $text));
        $signs = 0;
        foreach ($made as $part => $times) {
            $signs += $times > ($then[$part] ?? 0) && ($now[$part] ?? 0) > ($then[$part] ?? 0) ? 1 : 0;
        }
        foreach ($signs > 0 ? $then : [] as $part => $times) {
            $signs -= $times > ($made[$part] ?? 0) && ($now[$part] ?? 0) > ($made[$part] ?? 0) ? 1 : 0;
        }
        if ($signs > 0) {
            return true;
        }
    }
    return false;
}

/**
 * The regions of a step whose save was made after the site left v0.8.7, with
 * each block that save put back as one of its own. Blocks restored in one
 * save lie next to each other, and read as one they would be compared with
 * one earlier text, though each may come from another save. A block was put
 * back where the earlier text has what v0.8.7 makes of it: the same step,
 * read the other way round. $newer and $older are the lines of the two texts.
 *
 * @return list<array<string, mixed>>
 */
function bms_editor_recovery_restored_regions(array $step, array $newer, array $older): array
{
    $starts = [];
    $ends = [];
    foreach ($step['groups'] as $g => $group) {
        $starts[$group['first']] = $g;
        $ends[$group['last']] = $g;
    }
    $regions = [];
    foreach ($step['regions'] as $region) {
        $regions[] = $region;
        if ($region['from'] === null || $region['groups'] === null || $region['moved'] !== null) {
            continue;
        }
        $first = $step['groups'][$region['groups'][0]]['first'];
        $last = $step['groups'][$region['groups'][1]]['last'];
        $lines = array_slice($newer, $region['from'], $region['to'] - $region['from'] + 1);
        $outputs = bms_v087_editor_outputs(implode("\n", $lines), 3, BMS_V087_RENDERERS);
        if ($outputs === null) {
            continue;
        }
        $back = bms_editor_recovery_step(array_slice($older, $first, $last - $first + 1), $lines, $outputs, split: false);
        $pieces = [];
        $restored = false;
        foreach ($back['matches'] as $match) {
            $restored = $restored || $match['kind'] === 'damage';
            $pieces[] = [$match['group'], $match['group'], $match['from'], $match['to']];
        }
        foreach ($back['regions'] as $between) {
            if ($between['groups'] !== null) {
                $pieces[] = [$between['groups'][0], $between['groups'][1], $between['from'], $between['to']];
            }
        }
        if (!$restored) {
            continue;
        }
        $split = [];
        foreach ($pieces as [$from, $to, $earlierFrom, $earlierTo]) {
            $groups = null;
            if ($earlierFrom !== null) {
                $groups = [$starts[$first + $earlierFrom] ?? null, $ends[$first + $earlierTo] ?? null];
                if ($groups[0] === null || $groups[1] === null) {
                    // Not whole blocks of the earlier text: read it as one.
                    continue 2;
                }
            }
            $split[] = array_replace($region, [
                'from' => $region['from'] + $back['groups'][$from]['first'],
                'to' => $region['from'] + $back['groups'][$to]['last'],
                'groups' => $groups,
            ]);
        }
        array_pop($regions);
        array_push($regions, ...$split);
    }
    return $regions;
}

/**
 * The best alignment of $n later lines with $m earlier blocks, given every
 * place a block matches, as match indexes in order, each with forced (every
 * best alignment matches the same lines to the same earlier text) and
 * strict (and to the same block).
 *
 * Each number read back from $matches, $forward and $backward is cast to
 * int: PHP 8.4 and 8.5 with opcache's JIT in tracing mode computed the sums
 * and comparisons of those values wrongly without it (a PHP bug; see
 * docs/COMPATIBILITY.md). scripts/editor-recovery-alignment-test.php checks
 * that every JIT mode gives the result the JIT off gives.
 *
 * @return list<array{match: int, forced: bool, strict: bool}>
 */
function bms_editor_recovery_align(int $n, int $m, array $matches, array $groups): array
{
    $width = $m + 1;
    $byEnd = [];
    $byStart = [];
    foreach ($matches as $index => [$start, $length, $g]) {
        $byEnd[$start + $length][$g][] = $index;
        $byStart[$start][$g][] = $index;
    }
    $forward = array_fill(0, ($n + 1) * $width, 0);
    for ($i = 0; $i <= $n; $i++) {
        $row = $i * $width;
        for ($j = 0; $j <= $m; $j++) {
            $best = $i > 0 ? (int)$forward[$row - $width + $j] : 0;
            if ($j > 0) {
                if ((int)$forward[$row + $j - 1] > $best) {
                    $best = (int)$forward[$row + $j - 1];
                }
                foreach ($byEnd[$i][$j - 1] ?? [] as $index) {
                    $value = (int)$forward[(int)$matches[$index][0] * $width + $j - 1] + (int)$matches[$index][4];
                    if ($value > $best) {
                        $best = $value;
                    }
                }
            }
            $forward[$row + $j] = $best;
        }
    }
    // The same from the end. The loops count up, and $i and $j count down
    // with them: PHP 8.4 and 8.5 with opcache's JIT in function mode filled
    // this table wrongly while the loops themselves counted down (a PHP bug;
    // see docs/COMPATIBILITY.md).
    $backward = array_fill(0, ($n + 1) * $width, 0);
    for ($fromEnd = 0; $fromEnd <= $n; $fromEnd++) {
        $i = $n - $fromEnd;
        $row = $i * $width;
        for ($fromRight = 0; $fromRight <= $m; $fromRight++) {
            $j = $m - $fromRight;
            $best = $i < $n ? (int)$backward[$row + $width + $j] : 0;
            if ($j < $m) {
                if ((int)$backward[$row + $j + 1] > $best) {
                    $best = (int)$backward[$row + $j + 1];
                }
                foreach ($byStart[$i][$j] ?? [] as $index) {
                    $value = (int)$matches[$index][4] + (int)$backward[($i + (int)$matches[$index][1]) * $width + $j + 1];
                    if ($value > $best) {
                        $best = $value;
                    }
                }
            }
            $backward[$row + $j] = $best;
        }
    }
    $best = (int)$forward[$n * $width + $m];

    // One best alignment: a match wherever one is best, the same block before a rewrite.
    $path = [];
    $i = 0;
    $j = 0;
    while ($i < $n || $j < $m) {
        $here = (int)$backward[$i * $width + $j];
        $taken = null;
        if ($j < $m && isset($byStart[$i][$j])) {
            $candidates = $byStart[$i][$j];
            usort($candidates, static fn(int $a, int $b): int => [(int)$matches[$a][3] === 0 ? 0 : 1, -(int)$matches[$a][1]] <=> [(int)$matches[$b][3] === 0 ? 0 : 1, -(int)$matches[$b][1]]);
            foreach ($candidates as $index) {
                if ((int)$matches[$index][4] + (int)$backward[($i + (int)$matches[$index][1]) * $width + $j + 1] === $here) {
                    $taken = $index;
                    break;
                }
            }
        }
        if ($taken !== null) {
            $path[] = $taken;
            $i += (int)$matches[$taken][1];
            $j++;
        } elseif ($i < $n && (int)$backward[($i + 1) * $width + $j] === $here) {
            $i++;
        } else {
            $j++;
        }
    }

    // Is each chosen match in every best alignment?
    $covering = [];
    foreach ($matches as $index => [$start, $length]) {
        for ($p = $start; $p < $start + $length; $p++) {
            $covering[$p][] = $index;
        }
    }
    $chosen = [];
    foreach ($path as $index) {
        [$start, $length, $g] = $matches[$index];
        // The best alignment that leaves this line unmatched.
        $skip = 0;
        for ($k = 0; $k <= $m; $k++) {
            $value = (int)$forward[$start * $width + $k] + (int)$backward[($start + 1) * $width + $k];
            if ($value > $skip) {
                $skip = $value;
            }
        }
        $forced = $skip < $best;
        $strict = $forced;
        foreach ($covering[$start] ?? [] as $other) {
            if ($other === $index) {
                continue;
            }
            [$otherStart, $otherLength, $otherGroup] = $matches[$other];
            if ((int)$forward[$otherStart * $width + $otherGroup] + (int)$matches[$other][4] + (int)$backward[($otherStart + $otherLength) * $width + $otherGroup + 1] !== $best) {
                continue;
            }
            $strict = false;
            if ($otherStart !== $start || $otherLength !== $length || $groups[$otherGroup]['original'] !== $groups[$g]['original']) {
                $forced = false;
            }
        }
        $chosen[] = ['match' => $index, 'forced' => $forced, 'strict' => $strict];
    }
    return $chosen;
}

/**
 * For a text too long to align line by line: the matches that are unique on
 * both sides (one place in the later text, one block of the earlier one),
 * kept in the order of both. Everything between them is left as a region.
 *
 * @return list<array{match: int, forced: bool, strict: bool}>
 */
function bms_editor_recovery_anchor(array $matches): array
{
    $byPlace = [];
    $byGroup = [];
    foreach ($matches as $index => [$start, $length, $g]) {
        $byPlace[$start][] = $index;
        $byGroup[$g][] = $index;
    }
    $unique = [];
    foreach ($matches as $index => [$start, $length, $g]) {
        if (count($byPlace[$start]) === 1 && count($byGroup[$g]) === 1) {
            $unique[] = $index;
        }
    }
    usort($unique, static fn(int $a, int $b): int => $matches[$a][0] <=> $matches[$b][0]);
    // The longest run whose blocks are in order (patience sorting).
    $tails = [];
    $previous = [];
    foreach ($unique as $position => $index) {
        $low = 0;
        $high = count($tails);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($matches[$unique[$tails[$middle]]][2] < $matches[$index][2]) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $previous[$position] = $low > 0 ? $tails[$low - 1] : -1;
        $tails[$low] = $position;
    }
    $run = [];
    for ($position = $tails === [] ? -1 : $tails[count($tails) - 1]; $position >= 0; $position = $previous[$position]) {
        $run[] = $unique[$position];
    }
    $chosen = [];
    $end = -1;
    foreach (array_reverse($run) as $index) {
        if ($matches[$index][0] > $end) {
            $chosen[] = ['match' => $index, 'forced' => true, 'strict' => true];
            $end = $matches[$index][0] + $matches[$index][1] - 1;
        }
    }
    return $chosen;
}

/**
 * What one Stream Post's revisions say about its blocks. $row is its posts
 * row.
 *
 * Returns blocks in the order of the current Markdown, each with ordinal
 * (from 0), state ('found' or 'unsure'), reason (for unsure: 'edited' when
 * the owner edited the block after v0.8.7 rewrote it, 'edited_in_save' when
 * the owner edited it in the save that rewrote it, 'ambiguous' when it lines
 * up with more than one earlier block, 'moved', 'removed' when v0.8.7 would
 * have removed it but it may have been deleted on purpose, 'address' when
 * a link v0.8.7 saved as # was given an address the original does not hold,
 * by Link Recovery or by hand), from and
 * to (its current lines) or insert (for a block v0.8.7 removed: the current
 * line to put it after, -1 for the start, false when unknown), current and
 * original text, the revision the original is in, and changes (what
 * changed, in words). Also the revisions read, whether a limit stopped the
 * reading while blocks were still being followed back (older revisions were
 * left unread), whether a revision could not be read by the port, and the
 * bytes converted.
 *
 * @return array{blocks: list<array<string, mixed>>, revisions_read: int, revisions_capped: bool, unreadable: bool, bytes: int}
 */
function bms_editor_recovery_analyze(array $row): array
{
    $result = ['blocks' => [], 'revisions_read' => 0, 'revisions_capped' => false, 'unreadable' => false, 'bytes' => 0];
    $body = (string)($row['content_body'] ?? '');
    if (trim($body) === '' || !in_array((string)($row['post_type'] ?? ''), ['stream', 'page'], true)) {
        return $result;
    }
    $left = bms_editor_recovery_left_v087_at();
    if (!bms_editor_recovery_has_save_before($row, $left)) {
        // Every save it has a revision of was made by a later editor.
        return $result;
    }
    $currentLines = bms_editor_recovery_lines($body)['lines'];

    // Items: blocks of the current Markdown followed back, each with its
    // current lines (c), its lines in the text compared now (n), and what was
    // learned about it. They start at the first revision that differs.
    $items = null;
    $findings = [];
    // The texts between the saves made since the site left v0.8.7.
    $since = '';
    $newer = $currentLines;
    $newerText = trim(implode("\n", $currentLines));
    // One more than is read, to know whether older revisions are left.
    $revisions = bms_link_recovery_revision_list($row, BMS_EDITOR_RECOVERY_MAX_REVISIONS + 1);
    $unread = count($revisions) > BMS_EDITOR_RECOVERY_MAX_REVISIONS;
    $revisions = array_slice($revisions, 0, BMS_EDITOR_RECOVERY_MAX_REVISIONS);
    $hashes = bms_editor_recovery_hashes_since($revisions, $left);
    for ($at = 0; $at < count($revisions); $at++) {
        if ($items === []) {
            break;
        }
        // Where the post was once the same, letter by letter, the saves since
        // then cancel out, as a restore and Restore Over Current after it do.
        $same = $hashes === [] ? [] : array_keys($hashes, hash('sha256', $newerText), true);
        if ($same !== [] && end($same) >= $at) {
            $at = end($same);
            continue;
        }
        $revision = $revisions[$at];
        if ($result['bytes'] >= BMS_EDITOR_RECOVERY_POST_BYTES) {
            $result['revisions_capped'] = true;
            break;
        }
        $olderBody = bms_link_recovery_revision_body($revision['id']);
        $result['revisions_read']++;
        if ($olderBody === null || trim($olderBody) === '') {
            continue;
        }
        $olderLines = bms_editor_recovery_lines($olderBody)['lines'];
        $olderText = trim(implode("\n", $olderLines));
        if ($olderText === $newerText) {
            // That save changed nothing but blank lines around the text.
            continue;
        }
        $result['bytes'] += strlen($olderBody);
        // What the editor of v0.8.6 and v0.8.7, or of v0.5.0 to v0.8.5, saved for it.
        $outputs = bms_v087_editor_outputs($olderBody, 3, BMS_V087_RENDERERS);
        unset($olderBody);
        if ($outputs === null) {
            // The port cannot say what the editor made of this revision: stop here.
            $result['unreadable'] = true;
            break;
        }
        $rewrites = $left === '' || $revision['created_at'] <= $left;
        $step = bms_editor_recovery_step($newer, $olderLines, $outputs, $rewrites);
        unset($outputs);
        if (!$rewrites) {
            $step['regions'] = bms_editor_recovery_restored_regions($step, $newer, $olderLines);
            $since .= "\n" . implode("\n", $olderLines) . "\n\0";
        }
        if ($items === null) {
            $items = [];
            foreach (array_merge($step['matches'], $step['regions']) as $piece) {
                if ($piece['from'] !== null) {
                    $items[] = ['c' => [$piece['from'], $piece['to']], 'n' => [$piece['from'], $piece['to']], 'tainted' => false, 'ambiguous' => false, 'moved' => false, 'addresses' => [], 'findings' => []];
                }
            }
        }
        $items = bms_editor_recovery_advance($items, $step, $revision, $currentLines, $newer, $olderLines, $findings);
        $newer = $olderLines;
        $newerText = $olderText;
        unset($step);
    }
    if ($unread && $items !== [] && !$result['unreadable']) {
        // Blocks were still being followed back when the revisions read ran out.
        $result['revisions_capped'] = true;
    }
    foreach ($items ?? [] as $item) {
        array_push($findings, ...$item['findings']);
    }

    // Keep what still differs from its original, and check any address put back since.
    $currentText = implode("\n", $currentLines);
    $filled = static fn(string $text): array => array_values(array_filter(explode("\n", $text), static fn(string $line): bool => !bms_editor_recovery_blank($line)));
    $blocks = [];
    foreach ($findings as $finding) {
        if ($finding['insert'] === null) {
            $now = implode("\n", array_slice($currentLines, $finding['from'], $finding['to'] - $finding['from'] + 1));
            if ($now === $finding['original']) {
                continue;
            }
            if ($finding['reason'] === 'edited' && str_contains($since, "\n" . $finding['original'] . "\n")) {
                // It was put back since, and edited after that.
                continue;
            }
            if ($finding['reason'] === 'edited' && !empty($finding['lined_up']) && $filled($now) === $filled($finding['original'])) {
                // The parts of a list of two kinds, put back one by one, as
                // Restore did through v0.8.11: only the blank lines are left.
                $finding['state'] = 'found';
                $finding['reason'] = '';
            }
        } else {
            $now = '';
            if (str_contains($currentText, $finding['original']) || str_contains($since, "\n" . $finding['original'] . "\n")) {
                continue;
            }
        }
        if ($finding['state'] === 'found' && $finding['addresses'] !== []) {
            $targets = [];
            foreach (bms_link_recovery_tokens($finding['original']) as $token) {
                $targets[$token['target']] = true;
            }
            foreach ($finding['addresses'] as $address) {
                if (!isset($targets[$address])) {
                    $finding['state'] = 'unsure';
                    $finding['reason'] = 'address';
                }
            }
        }
        $finding['current'] = $now;
        $finding['changes'] = bms_editor_recovery_changes($finding['original'], $now);
        $blocks[] = $finding;
    }
    $place = static fn(array $block): float => $block['insert'] === null ? (float)$block['from'] : ($block['insert'] === false ? INF : $block['insert'] + 0.5);
    usort($blocks, static fn(array $a, array $b): int => $place($a) <=> $place($b));
    foreach ($blocks as $ordinal => &$block) {
        $block['ordinal'] = $ordinal;
    }
    unset($block);
    $result['blocks'] = $blocks;
    return $result;
}

/**
 * One step back. Each item, in the lines of the newer text, is joined with
 * the matches and regions it shares lines with; each joined item moves to
 * the lines of the earlier text with what this step says about it, or ends
 * and leaves its findings in $findings. Returns the items that go on.
 */
function bms_editor_recovery_advance(array $items, array $step, array $revision, array $currentLines, array $newerLines, array $olderLines, array &$findings): array
{
    $source = ['id' => (int)$revision['id'], 'created_at' => (string)$revision['created_at'], 'status' => (string)$revision['status']];

    // The pieces of this step that hold later lines.
    $pieces = [];
    foreach ($step['matches'] as $match) {
        $pieces[] = ['kind' => $match['kind'], 'from' => $match['from'], 'to' => $match['to'], 'groups' => [$match['group'], $match['group']], 'match' => $match];
    }
    foreach ($step['regions'] as $region) {
        if ($region['from'] === null) {
            continue;
        }
        if ($region['moved'] !== null) {
            $g = $region['moved']['group'];
            $pieces[] = ['kind' => 'moved_' . $region['moved']['kind'], 'from' => $region['from'], 'to' => $region['to'], 'groups' => [$g, $g]];
        } else {
            $pieces[] = ['kind' => $region['groups'] === null ? 'new' : 'edited', 'from' => $region['from'], 'to' => $region['to'], 'groups' => $region['groups'], 'texts' => $region['signs'] ? $region['texts'] : []];
        }
    }

    // Join items and pieces that share lines. An edited item can hold the
    // lines of several earlier blocks, and one of those can have moved and be
    // an item of its own: then its lines are that one's.
    $order = array_keys($items);
    $edited = static fn(array $item): array => [$item['tainted'] ? 1 : 0, $item['n'][1] - $item['n'][0]];
    usort($order, static fn(int $a, int $b): int => $edited($items[$b]) <=> $edited($items[$a]));
    $owner = [];
    foreach ($order as $index) {
        for ($line = $items[$index]['n'][0]; $line <= $items[$index]['n'][1]; $line++) {
            $owner[$line] = $index;
        }
    }
    $parent = range(0, count($items) + count($pieces) - 1);
    $find = static function (int $x) use (&$parent): int {
        while ($parent[$x] !== $x) {
            $parent[$x] = $parent[$parent[$x]];
            $x = $parent[$x];
        }
        return $x;
    };
    $absorbed = [];
    foreach ($pieces as $p => $piece) {
        for ($line = $piece['from']; $line <= $piece['to']; $line++) {
            if (isset($owner[$line])) {
                $parent[$find(count($items) + $p)] = $find($owner[$line]);
            } elseif (!bms_editor_recovery_blank((string)$newerLines[$line])) {
                // A line no item holds: it is not in the current Markdown.
                $absorbed[$p] = true;
            }
        }
    }
    $components = [];
    foreach ($items as $index => $item) {
        $components[$find($index)]['items'][] = $index;
    }
    foreach ($pieces as $p => $piece) {
        $root = $find(count($items) + $p);
        if (isset($components[$root])) {
            $components[$root]['pieces'][] = $p;
        }
    }

    $next = [];
    foreach ($components as $component) {
        $item = bms_editor_recovery_join(array_map(static fn(int $index): array => $items[$index], $component['items']), $currentLines);
        $kinds = [];
        $groupFrom = PHP_INT_MAX;
        $groupTo = -1;
        $forced = true;
        $strict = true;
        $variants = [];
        $inside = [];
        foreach ($component['pieces'] ?? [] as $p) {
            $piece = $pieces[$p];
            $kinds[isset($absorbed[$p]) ? 'edited' : $piece['kind']] = true;
            if (isset($piece['match'])) {
                $forced = $forced && $piece['match']['forced'];
                $strict = $strict && $piece['match']['strict'];
                array_push($variants, ...$piece['match']['variants']);
                $item['addresses'] = array_values(array_unique(array_merge($item['addresses'], $piece['match']['addresses'])));
            }
            if ($piece['groups'] !== null) {
                $groupFrom = min($groupFrom, $piece['groups'][0]);
                $groupTo = max($groupTo, $piece['groups'][1]);
                for ($g = $piece['groups'][0]; $g <= $piece['groups'][1]; $g++) {
                    $inside[$g] = true;
                }
            }
        }
        if (!empty($item['foreign'])) {
            $kinds['edited'] = true;
        }
        // Earlier blocks inside the span that no piece holds: dropped by v0.8.7, or deleted.
        for ($g = $groupFrom; $g <= $groupTo; $g++) {
            if (!isset($inside[$g])) {
                $dropped = array_intersect($step['groups'][$g]['drop'], $step['evidence_variants']) !== [];
                $kinds[$step['evidence'] && $dropped ? 'dropped' : 'edited'] = true;
            }
        }
        if ($groupTo < $groupFrom) {
            // Written in this save: there is nothing earlier to follow.
            array_push($findings, ...$item['findings']);
            continue;
        }
        $span = [$step['groups'][$groupFrom]['first'], $step['groups'][$groupTo]['last']];
        $original = implode("\n", array_slice($olderLines, $span[0], $span[1] - $span[0] + 1));
        $finding = static fn(string $state, string $reason, ?array $at = null): array => [
            'state' => $state, 'reason' => $reason, 'from' => ($at ?? $item['c'])[0], 'to' => ($at ?? $item['c'])[1], 'insert' => null,
            'original' => $original, 'revision' => $source, 'variants' => array_values(array_unique($variants)), 'addresses' => $item['addresses'],
        ];
        $rewritten = isset($kinds['damage']) || isset($kinds['dropped']) || isset($kinds['moved_damage']);
        if (isset($kinds['moved_same']) || isset($kinds['moved_damage'])) {
            $item['moved'] = true;
        }

        if (isset($kinds['edited']) || isset($kinds['new'])) {
            $changed = false;
            for ($g = $groupFrom; $g <= $groupTo; $g++) {
                $changed = $changed || $step['groups'][$g]['changes'];
            }
            if ($item['findings'] !== []) {
                // Rewritten in a later save; this edit came before that. If
                // this save was v0.8.7's too and rewrote the block as well,
                // the text it left is no original: this one is.
                $damaged = [];
                foreach ($component['items'] as $index) {
                    if ($items[$index]['findings'] !== [] && !bms_editor_recovery_rewritten_here($items[$index]['n'], array_map(static fn(int $p): array => $pieces[$p], $component['pieces'] ?? []), $step['groups'], $newerLines, $olderLines)) {
                        array_push($findings, ...$items[$index]['findings']);
                    } else {
                        $damaged[] = $items[$index];
                    }
                }
                if ($step['saved'] && $changed && $damaged !== []) {
                    $findings[] = $finding('unsure', 'edited_in_save', bms_editor_recovery_join($damaged, $currentLines)['c']);
                } else {
                    array_push($findings, ...array_merge(...array_column($damaged, 'findings')));
                }
                continue;
            }
            if ($step['saved'] && $changed) {
                $findings[] = $finding('unsure', 'edited_in_save');
                continue;
            }
            $item['tainted'] = true;
            $item['n'] = $span;
            $next[] = $item;
            continue;
        }
        if ($rewritten) {
            // Followed further back while it lines up, so that its original
            // is the block before the oldest rewrite: a block the owner
            // edited, or restored, after a rewrite is compared with that.
            $reason = $item['tainted'] ? 'edited' : ($item['moved'] ? 'moved' : (($item['ambiguous'] || !$forced) ? 'ambiguous' : ''));
            $item['findings'] = [$finding($reason === '' ? 'found' : 'unsure', $reason) + ['lined_up' => $forced && !$item['moved'] && !$item['ambiguous']]];
            if (!$strict || $item['moved']) {
                array_push($findings, ...$item['findings']);
                continue;
            }
            $item['n'] = $span;
            $next[] = $item;
            continue;
        }
        // The same block as before: follow it further back.
        $item['ambiguous'] = $item['ambiguous'] || !$strict;
        $item['n'] = $span;
        $next[] = $item;
    }

    // Blocks v0.8.7 removed between two items: a block of their own, put back between them.
    foreach ($step['regions'] as $region) {
        if ($region['from'] !== null || $region['groups'] === null) {
            continue;
        }
        $before = $region['after'] !== null && isset($owner[$region['after']]) ? $owner[$region['after']] : null;
        $after = $region['before'] !== null && isset($owner[$region['before']]) ? $owner[$region['before']] : null;
        if ($before !== null && $after !== null && $find($before) === $find($after)) {
            // Inside one item: read with it above.
            continue;
        }
        [$groupFrom, $groupTo] = $region['groups'];
        $all = true;
        $any = false;
        for ($g = $groupFrom; $g <= $groupTo; $g++) {
            $removed = array_intersect($step['groups'][$g]['drop'], $step['evidence_variants']) !== [];
            $all = $all && $step['evidence'] && $removed;
            $any = $any || $step['groups'][$g]['drop'] !== [];
        }
        if (!$any) {
            continue;
        }
        $insert = bms_editor_recovery_place($items, $region, $currentLines);
        $sure = $all && $insert !== false && $region['certain'];
        $first = $step['groups'][$groupFrom]['first'];
        $last = $step['groups'][$groupTo]['last'];
        $findings[] = [
            'state' => $sure ? 'found' : 'unsure', 'reason' => $sure ? '' : 'removed', 'from' => null, 'to' => null, 'insert' => $insert,
            'original' => implode("\n", array_slice($olderLines, $first, $last - $first + 1)), 'revision' => $source, 'variants' => [], 'addresses' => [],
        ];
    }
    return $next;
}

/**
 * Whether the lines $lines (the first and last in $newerLines) of a text a
 * save left hold what v0.8.7 made of the text before it, given the $pieces
 * of that step around them: they are in a block it rewrote, or among lines
 * the owner also edited and as it writes them (bms_editor_recovery_signs()).
 */
function bms_editor_recovery_rewritten_here(array $lines, array $pieces, array $groups, array $newerLines, array $olderLines): bool
{
    foreach ($pieces as $piece) {
        if ($piece['to'] < $lines[0] || $piece['from'] > $lines[1]) {
            continue;
        }
        if ($piece['kind'] === 'damage' || $piece['kind'] === 'moved_damage') {
            return true;
        }
        if (($piece['texts'] ?? []) !== []) {
            $first = $groups[$piece['groups'][0]]['first'];
            $from = max($lines[0], $piece['from']);
            if (bms_editor_recovery_signs(
                array_slice($newerLines, $from, min($lines[1], $piece['to']) - $from + 1),
                array_slice($olderLines, $first, $groups[$piece['groups'][1]]['last'] - $first + 1),
                $piece['texts']
            )) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Items joined into one: their current lines from the first to the last,
 * and 'foreign' when a non-blank current line between them is in none.
 */
function bms_editor_recovery_join(array $members, array $currentLines): array
{
    if (count($members) === 1) {
        return $members[0];
    }
    usort($members, static fn(array $a, array $b): int => $a['c'][0] <=> $b['c'][0]);
    $joined = $members[0];
    $joined['findings'] = [];
    $covered = [];
    foreach ($members as $member) {
        for ($line = $member['c'][0]; $line <= $member['c'][1]; $line++) {
            $covered[$line] = true;
        }
        $joined['c'] = [min($joined['c'][0], $member['c'][0]), max($joined['c'][1], $member['c'][1])];
        $joined['n'] = [min($joined['n'][0], $member['n'][0]), max($joined['n'][1], $member['n'][1])];
        foreach (['tainted', 'ambiguous', 'moved'] as $flag) {
            $joined[$flag] = $joined[$flag] || $member[$flag];
        }
        $joined['addresses'] = array_values(array_unique(array_merge($joined['addresses'], $member['addresses'])));
        array_push($joined['findings'], ...$member['findings']);
    }
    for ($line = $joined['c'][0]; $line <= $joined['c'][1]; $line++) {
        if (!isset($covered[$line]) && !bms_editor_recovery_blank((string)$currentLines[$line])) {
            $joined['foreign'] = true;
        }
    }
    return $joined;
}

/**
 * Where a block v0.8.7 removed goes back in the current Markdown: the
 * current line to put it after (-1 for the start), or false when the place
 * is not certain.
 */
function bms_editor_recovery_place(array $items, array $region, array $currentLines): int|false
{
    $holder = static function (?int $line) use ($items): ?array {
        if ($line === null) {
            return null;
        }
        foreach ($items as $item) {
            if ($line >= $item['n'][0] && $line <= $item['n'][1]) {
                return $item;
            }
        }
        return null;
    };
    $before = $holder($region['after']);
    $after = $holder($region['before']);
    if (($region['after'] !== null && $before === null) || ($region['before'] !== null && $after === null) || ($before === null && $after === null)) {
        return false;
    }
    $from = $before !== null ? $before['c'][1] + 1 : 0;
    $to = $after !== null ? $after['c'][0] - 1 : count($currentLines) - 1;
    for ($line = $from; $line <= $to; $line++) {
        if (!bms_editor_recovery_blank((string)$currentLines[$line])) {
            return false;
        }
    }
    return $before !== null ? $before['c'][1] : -1;
}

/**
 * What v0.8.7 changed in a block, in words for the owner: compared from the
 * original and current text. These words explain; they decide nothing.
 *
 * @return list<string>
 */
function bms_editor_recovery_changes(string $original, string $current): array
{
    if ($current === '') {
        return [preg_match('/<img\b|!\[/i', $original) === 1 ? 'Image removed' : 'Block removed'];
    }
    $count = static fn(string $pattern, string $text): int => (int)preg_match_all($pattern, $text);
    $all = static function (string $pattern, string $text, int $group = 1): array {
        preg_match_all($pattern, $text, $found);
        return $found[$group] ?? [];
    };
    $links = static fn(string $text): array => $all('/(?<!!)\[((?:[^\[\]]|\[[^\[\]]*\])*)\]\(([^()\s]*(?:\([^()\s]*\)[^()\s]*)*)(?:\s+"[^"]*")?\)/', $text, 0);
    $parts = static function (string $text, int $group) use ($all): array {
        return $all('/(?<!!)\[((?:[^\[\]]|\[[^\[\]]*\])*)\]\(([^()\s]*(?:\([^()\s]*\)[^()\s]*)*)(?:\s+"[^"]*")?\)/', $text, $group);
    };
    $images = static fn(string $text, int $group): array => $all('/!\[([^\]]*)\]\(([^)\s]*)(?:\s+"[^"]*")?\)/', $text, $group);
    $listItems = '/^[ \t]*(?:[-*+]|\d+\.)[ \t]+\S/m';
    $nonBlank = static fn(string $text): int => count(array_filter(explode("\n", $text), static fn(string $line): bool => trim($line) !== ''));
    $codeLines = static function (string $text): array {
        $lines = [];
        $inside = false;
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^[ \t]*```/', $line) === 1) {
                $inside = !$inside;
                continue;
            }
            if ($inside) {
                $lines[] = $line;
            }
        }
        return $lines;
    };
    $marks = static fn(string $text): string => preg_replace(['/^[ \t]*(?:[-*+]|\d+\.)[ \t]+/m', '/^[ \t]*(?:[-*_][ \t]*){3,}$/m', '/`[^`\n]*`/', '/\]\([^)\n]*\)/'], ['', '', '', ']'], $text) ?? $text;

    $labels = [];
    if ($count('/^[ \t]+(?:[-*+]|\d+\.)[ \t]+\S/m', $original) > $count('/^[ \t]+(?:[-*+]|\d+\.)[ \t]+\S/m', $current)) {
        $labels[] = 'Nesting';
    }
    $numbers = $all('/^[ \t]*(\d+)\.[ \t]+\S/m', $original);
    if ($numbers !== [] && $numbers !== array_slice($all('/^[ \t]*(\d+)\.[ \t]+\S/m', $current), 0, count($numbers))) {
        $labels[] = 'Numbering';
    }
    if ($count('/\]\([^)\n]*\s"[^"\n]*"\s*\)/', $original) > $count('/\]\([^)\n]*\s"[^"\n]*"\s*\)/', $current)) {
        $labels[] = 'Titles';
    }
    if ($count('/^[ \t]*```[ \t]*[A-Za-z0-9_-]+/m', $original) > $count('/^[ \t]*```[ \t]*[A-Za-z0-9_-]+/m', $current)) {
        $labels[] = 'Code language';
    }
    $originalCode = $codeLines($original);
    if (count(preg_grep('/^[ \t]+\S/', $originalCode) ?: []) > count(preg_grep('/^[ \t]+\S/', $codeLines($current)) ?: [])) {
        $labels[] = 'Code indentation';
    }
    if (str_contains($original, '[![') && substr_count($original, '[![') > substr_count($current, '[![')) {
        $labels[] = 'Linked image';
    }
    $originalAlts = $images($original, 1);
    $currentAlts = $images($current, 1);
    if ($originalAlts !== [] && count($originalAlts) === count($currentAlts) && $originalAlts !== $currentAlts) {
        $labels[] = 'Alt text';
    }
    $originalSources = $images($original, 2);
    $currentSources = $images($current, 2);
    if ($originalSources !== [] && count($originalSources) === count($currentSources) && $originalSources !== $currentSources) {
        $labels[] = 'Image addresses';
    }
    if ($count('/<(?:img|figure|picture)\b/i', $original) > $count('/<(?:img|figure|picture)\b/i', $current)) {
        $labels[] = 'HTML image';
    }
    if (count($images($original, 0)) + $count('/<img\b/i', $original) > count($images($current, 0)) + $count('/<img\b/i', $current)) {
        $labels[] = 'Image removed';
    }
    $originalTargets = $parts($original, 2);
    $currentTargets = $parts($current, 2);
    if (count($links($original)) === count($links($current)) && $originalTargets !== $currentTargets) {
        $labels[] = 'Link addresses';
    } elseif (substr_count($current, '](#)') > substr_count($original, '](#)')) {
        $labels[] = 'Link addresses';
    }
    $originalTexts = $parts($original, 1);
    $currentTexts = $parts($current, 1);
    if ($originalTexts !== [] && count($originalTexts) === count($currentTexts) && $originalTexts !== $currentTexts && !in_array('Linked image', $labels, true)) {
        $labels[] = 'Link text';
    }
    if ($count('/\[https?:\/\//', $current) > $count('/\[https?:\/\//', $original)) {
        $labels[] = 'Web addresses linked';
    }
    $plainOriginal = $marks($original);
    $plainCurrent = $marks($current);
    if (substr_count($plainOriginal, '_') > substr_count($plainCurrent, '_') || substr_count($plainOriginal, '*') !== substr_count($plainCurrent, '*')) {
        $labels[] = 'Emphasis';
    }
    $originalLines = $nonBlank($original);
    $currentLines = $nonBlank($current);
    if ($currentLines > $originalLines && $count($listItems, $original) > 0 && count($codeLines($current)) <= count($originalCode) + 1) {
        $labels[] = 'List items split';
    } elseif ($currentLines < $originalLines) {
        $labels[] = 'Line breaks';
    }
    if ($count('/^[ \t]*[*+][ \t]+\S/m', $original) > $count('/^[ \t]*[*+][ \t]+\S/m', $current) || $count('/^[ \t]*(?:[*_][ \t]*){3,}$/m', $original) > $count('/^[ \t]*(?:[*_][ \t]*){3,}$/m', $current)) {
        $labels[] = 'Bullets and rules';
    }
    if ($count('/\|[ \t]*:-+|-+:[ \t]*\|/', $original) > $count('/\|[ \t]*:-+|-+:[ \t]*\|/', $current)) {
        $labels[] = 'Table alignment';
    }
    $originalSpans = $all('/`([^`\n]+)`/', $original);
    $currentSpans = $all('/`([^`\n]+)`/', $current);
    if ($originalSpans !== [] && count($originalSpans) === count($currentSpans) && $originalSpans !== $currentSpans) {
        $labels[] = 'Code';
    }
    if ($count('/&[A-Za-z0-9#]+;?/', $original) !== $count('/&[A-Za-z0-9#]+;?/', $current) || substr_count($original, "\xC2\xA0") > substr_count($current, "\xC2\xA0") || substr_count($original, '\\') !== substr_count($current, '\\') || $count('/\S {2,}\S/', $original) > $count('/\S {2,}\S/', $current)) {
        if (!in_array('Linked image', $labels, true)) {
            $labels[] = 'Spaces and characters';
        }
    }
    return $labels === [] ? ['Other changes'] : $labels;
}

/**
 * The SQL condition for the posts the screen reads: Stream Posts and Pages
 * outside Trash that have a revision. A revision kept without its post's id
 * is matched by slug for Stream Posts only, as
 * bms_link_recovery_revision_list() reads them.
 */
function bms_editor_recovery_candidate_sql(): string
{
    $revisions = bms_table('revisions');
    return "p.post_type IN ('stream', 'page') AND p.status IN ('published', 'draft', 'scheduled')"
        . " AND (EXISTS (SELECT 1 FROM {$revisions} r WHERE r.post_id = p.id)"
        . " OR (p.post_type = 'stream' AND EXISTS (SELECT 1 FROM {$revisions} r WHERE r.post_id IS NULL AND r.slug = p.slug AND r.created_at >= p.created_at"
        . (bms_revisions_post_type_ready() ? " AND r.post_type = 'stream'" : '') . ')))';
}

/**
 * Ids of the posts the screen reads, newest first, older than $before (all
 * when $before is 0), at most $limit.
 *
 * @return list<int>
 */
function bms_editor_recovery_candidates(int $before, int $limit): array
{
    $sql = 'SELECT p.id FROM ' . bms_table('posts') . ' p WHERE ' . bms_editor_recovery_candidate_sql() . ($before > 0 ? ' AND p.id < ?' : '') . ' ORDER BY p.id DESC LIMIT ' . max(1, $limit);
    $statement = bms_db()->prepare($sql);
    $statement->execute($before > 0 ? [$before] : []);
    $ids = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN) ?: []);
    $statement->closeCursor();
    return $ids;
}

/** How many posts the screen reads in all, and how many of them are newer than $before. */
function bms_editor_recovery_counts(int $before): array
{
    $total = (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('posts') . ' p WHERE ' . bms_editor_recovery_candidate_sql())->fetchColumn();
    $newer = 0;
    if ($before > 0) {
        $statement = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('posts') . ' p WHERE ' . bms_editor_recovery_candidate_sql() . ' AND p.id >= ?');
        $statement->execute([$before]);
        $newer = (int)$statement->fetchColumn();
        $statement->closeCursor();
    }
    return ['total' => $total, 'newer' => $newer];
}

/** The posts row of a Stream Post or Page the screen reads, or null. */
function bms_editor_recovery_row(int $postId): ?array
{
    $statement = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . " WHERE id = ? AND post_type IN ('stream', 'page') AND status IN ('published', 'draft', 'scheduled') LIMIT 1");
    $statement->execute([$postId]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    $statement->closeCursor();
    return is_array($row) ? $row : null;
}

/** $text cut to what the screen shows, and whether it was cut. */
function bms_editor_recovery_preview(string $text): array
{
    if (bms_text_length($text) <= BMS_EDITOR_RECOVERY_PREVIEW_CHARS) {
        return [$text, false];
    }
    return [bms_text_substr($text, 0, BMS_EDITOR_RECOVERY_PREVIEW_CHARS), true];
}

/**
 * One page of the screen. Posts are read newest first from just older than
 * $before (from the newest when 0), until BMS_EDITOR_RECOVERY_PER_PAGE posts
 * have results or the page's share of work is done; the post being read is
 * always finished. A post has results when it has blocks to show, or when
 * some of its older revisions could not be read. Returns the posts with
 * results, how many posts were read, the oldest one read (where the next
 * page starts), whether older posts are left, and the counts the screen
 * shows.
 */
function bms_editor_recovery_page(int $before = 0): array
{
    $items = [];
    $examined = 0;
    $bytes = 0;
    $oldest = 0;
    $more = false;
    $cursor = max(0, $before);
    $found = 0;
    $unsure = 0;
    while (true) {
        $ids = bms_editor_recovery_candidates($cursor, BMS_EDITOR_RECOVERY_BATCH);
        foreach ($ids as $id) {
            if (count($items) >= BMS_EDITOR_RECOVERY_PER_PAGE || $bytes >= BMS_EDITOR_RECOVERY_PAGE_BYTES || $examined >= BMS_EDITOR_RECOVERY_PAGE_POSTS) {
                $more = true;
                break 2;
            }
            $cursor = $id;
            $row = bms_editor_recovery_row($id);
            if ($row === null) {
                continue;
            }
            $analysis = bms_editor_recovery_analyze($row);
            $examined++;
            $bytes += $analysis['bytes'];
            $oldest = $id;
            if ($analysis['blocks'] !== [] || $analysis['unreadable'] || $analysis['revisions_capped']) {
                $content = bms_database_row_to_content_page($row);
                $blocks = [];
                foreach ($analysis['blocks'] as $block) {
                    [$original, $originalCut] = bms_editor_recovery_preview((string)$block['original']);
                    [$current, $currentCut] = bms_editor_recovery_preview((string)$block['current']);
                    $blocks[] = [
                        'ordinal' => $block['ordinal'], 'state' => $block['state'], 'reason' => $block['reason'],
                        'from' => $block['from'], 'to' => $block['to'], 'insert' => $block['insert'],
                        'original' => $original, 'original_cut' => $originalCut, 'current' => $current, 'current_cut' => $currentCut,
                        'original_hash' => hash('sha256', (string)$block['original']),
                        'revision' => $block['revision'], 'changes' => $block['changes'],
                    ];
                    $found += $block['state'] === 'found' ? 1 : 0;
                    $unsure += $block['state'] === 'unsure' ? 1 : 0;
                }
                $items[] = [
                    'post_id' => (int)$row['id'],
                    'post_type' => (string)$row['post_type'],
                    'status' => (string)$content['status'],
                    'title' => bms_stream_listed_title($content),
                    'slug' => (string)$content['slug'],
                    'filename' => (string)$content['filename'],
                    'content_hash' => bms_link_recovery_content_hash($content),
                    'blocks' => $blocks,
                    'revisions_capped' => $analysis['revisions_capped'],
                    'unreadable' => $analysis['unreadable'],
                ];
                unset($content, $blocks);
            }
            unset($row, $analysis);
        }
        if (count($ids) < BMS_EDITOR_RECOVERY_BATCH) {
            break;
        }
    }
    $counts = bms_editor_recovery_counts($before);
    return [
        'items' => $items,
        'examined' => $examined,
        'before' => $before,
        'next' => $more ? $oldest : 0,
        'more' => $more,
        'total_posts' => $counts['total'],
        'newer_posts' => $counts['newer'],
        'found' => $found,
        'unsure' => $unsure,
    ];
}

/**
 * The blocks a restore of $ordinals would write, as ordinal => where it goes
 * and a hash of what is written: found blocks only.
 */
function bms_editor_recovery_plan(array $blocks, array $ordinals): array
{
    $plan = [];
    foreach ($blocks as $block) {
        if (in_array((int)$block['ordinal'], $ordinals, true) && ($block['state'] ?? '') === 'found') {
            $plan[(int)$block['ordinal']] = [
                'from' => $block['from'],
                'to' => $block['to'],
                'insert' => $block['insert'],
                'original' => (string)($block['original_hash'] ?? hash('sha256', (string)$block['original'])),
            ];
        }
    }
    ksort($plan);
    return $plan;
}

/** A fingerprint of a plan, so a restore writes exactly what the owner saw. */
function bms_editor_recovery_plan_fingerprint(int $postId, array $plan): string
{
    return hash('sha256', 'editor-recovery' . "\n" . $postId . "\n" . json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/**
 * $body with the planned blocks put back: each found block's lines replaced
 * by its original, each removed block put back after the line before it
 * with a blank line on each side. Every other byte is kept.
 */
function bms_editor_recovery_apply(string $body, array $blocks): string
{
    $split = bms_editor_recovery_lines($body);
    $edits = [];
    foreach ($blocks as $block) {
        $original = (string)$block['original'];
        if ($block['insert'] === null) {
            $edits[] = [$split['starts'][$block['from']], $split['ends'][$block['to']], $original];
            continue;
        }
        $after = (int)$block['insert'];
        if ($after < 0) {
            $first = 0;
            while ($first < count($split['lines']) - 1 && bms_editor_recovery_blank($split['lines'][$first])) {
                $first++;
            }
            $edits[] = [$split['starts'][$first], $split['starts'][$first], $original . "\n\n"];
            continue;
        }
        $nextBlank = !isset($split['lines'][$after + 1]) || bms_editor_recovery_blank($split['lines'][$after + 1]);
        $edits[] = [$split['ends'][$after], $split['ends'][$after], "\n\n" . $original . ($nextBlank ? '' : "\n")];
    }
    // From the end of the text back. Where a removed block goes in right
    // before a block that is replaced, both start at the same byte: the
    // block is replaced first, and the other put in before it.
    usort($edits, static fn(array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
    $end = PHP_INT_MAX;
    foreach ($edits as [$start, $stop, $text]) {
        if ($stop > $end) {
            throw new BmsEditorRecoveryRefused('Two blocks overlap. Nothing was restored.');
        }
        $body = substr_replace($body, $text, $start, $stop - $start);
        $end = $start;
    }
    return $body;
}

/**
 * Put earlier blocks back into one Stream Post or Page: the blocks numbered
 * $ordinals, as the screen showed them. $contentHash and $fingerprint are
 * the hash and plan fingerprint the screen showed; when either no longer
 * matches, nothing is written. The write itself succeeds only while the
 * post is still exactly as it was read here, so an edit saved in the
 * meantime is never written over: then nothing is written either. The body
 * keeps every other byte, and what the site made of the text follows it
 * (bms_values_made_from_body()). The version before is kept as a revision, as a
 * save keeps it, and followers get an Update as for any edit.
 *
 * @param list<int> $ordinals
 * @return array{title: string, restored: int}
 */
function bms_editor_recovery_restore(int $postId, array $ordinals, string $contentHash, string $fingerprint): array
{
    $row = bms_editor_recovery_row($postId);
    if ($row === null) {
        throw new BmsEditorRecoveryRefused('That post was not found. Nothing was restored.');
    }
    $page = bms_database_row_to_content_page($row);
    $title = (string)$page['title'];
    if (!hash_equals(bms_link_recovery_content_hash($page), $contentHash)) {
        throw new BmsEditorRecoveryRefused('“' . $title . '” changed after this page loaded, so nothing was restored. Review its blocks again.');
    }
    $ordinals = array_values(array_unique(array_map('intval', $ordinals)));
    $analysis = bms_editor_recovery_analyze($row);
    $plan = bms_editor_recovery_plan($analysis['blocks'], $ordinals);
    if ($plan === [] || count($plan) !== count($ordinals) || !hash_equals(bms_editor_recovery_plan_fingerprint($postId, $plan), $fingerprint)) {
        throw new BmsEditorRecoveryRefused('The blocks of “' . $title . '” no longer match what this page showed, so nothing was restored. Review them again.');
    }
    $chosen = array_values(array_filter($analysis['blocks'], static fn(array $block): bool => isset($plan[(int)$block['ordinal']])));
    $body = bms_editor_recovery_apply((string)$page['body'], $chosen);
    if (strlen($body) > 1024 * 1024 * 2) {
        // The body save takes at most 2 MB; refuse before a revision is kept.
        throw new BmsEditorRecoveryRefused('“' . $title . '” would be over 2 MB, more than a restore can save, so nothing was restored. Put the blocks back in the editor.');
    }

    $section = (string)$page['section'];
    $filename = (string)$page['filename'];
    $authorId = bms_content_author_id_for_file($section, $filename);
    if ($authorId === null && (int)($page['author_id'] ?? 0) > 0) {
        $authorId = (int)$page['author_id'];
    }
    try {
        bms_update_post_body($page, $body, ['source' => 'editor_recovery', 'exact' => true, 'unchanged' => $row, 'values' => bms_values_made_from_body($page, $body)]);
    } catch (BmsStreamPostChanged $e) {
        throw new BmsEditorRecoveryRefused('“' . $title . '” changed after this page loaded, so nothing was restored. Review its blocks again.');
    }
    // Kept once the restore is written, so a refused one leaves no revision.
    bms_record_revision_from_page($page, $page['status'] === 'published' ? 'published' : 'draft', $filename, $authorId);
    bms_keep_earlier_autosave($page);
    return ['title' => $title, 'restored' => count($plan)];
}

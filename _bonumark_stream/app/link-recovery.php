<?php
/**
 * Link recovery: links and images whose address an earlier editor wrote as #.
 *
 * v0.8.7 wrote every mailto: and relative address as # when a post was saved
 * from the full Admin editor, even a link nobody touched, and the Link button
 * has written such addresses as # since v0.5.30. A save keeps the version
 * before it as a revision, so the original address is often still in an
 * earlier revision of the same Stream Post or Page. A Page keeps revisions of
 * the saves made since Pages began keeping them, and none of earlier ones.
 *
 * Reading changes nothing. bms_link_recovery_restore() puts original
 * addresses back only when the owner asks, through the body save that Quick
 * edit uses (bms_update_post_body()). Once the restore is written, the
 * version before it is kept as a revision; a restore that is refused writes
 * nothing and keeps no revision.
 *
 * Links are read the way the public renderer reads them
 * (bms_inline_markdown()): code blocks and code spans hold no links, images
 * are found before links, and a link's text may hold an image. An address
 * still ends at its first ")", as it did for the editors that wrote #, so a
 * restored address puts back what they read; the renderer now reads balanced
 * parentheses in an address whole. A link of the current Markdown is matched
 * to a link of a revision by its text and its place: the links of both are
 * aligned in order, as the longest common subsequence of their texts. A link
 * that pairs with exactly one earlier address in every such alignment is
 * found, if the words around it agree: the same words, where its text is
 * there more than once in either version, as "here" often is, and otherwise
 * more than half of them (bms_link_recovery_same_words(),
 * bms_link_recovery_shares_words()). Where several lines have the same words,
 * as under two headings, the words around the lines must fit it best too, and
 * it them (bms_link_recovery_fit()). One that could pair with links of different
 * addresses, has no partner in some best alignment, or stands among other
 * words is unsure: it is listed with what the revision had, and
 * it is not restored.
 */

require_once __DIR__ . '/database.php';

/** Items listed on one page of the screen. */
const BMS_LINK_RECOVERY_PER_PAGE = 20;
/** Revisions read for one item, newest first. */
const BMS_LINK_RECOVERY_MAX_REVISIONS = 500;
/** The largest alignment table built for one item and one revision. */
const BMS_LINK_RECOVERY_MAX_CELLS = 250000;
/** Bytes of post text read at once while the items are counted. */
const BMS_LINK_RECOVERY_BATCH_BYTES = 4194304;
/** Earlier addresses listed for one unsure link. */
const BMS_LINK_RECOVERY_MAX_CANDIDATES = 10;
/** The largest revision file read from content/revisions/. */
const BMS_LINK_RECOVERY_MAX_FILE_BYTES = 4194304;

/**
 * The links and images of a Markdown text, in the order they start.
 *
 * Each token has kind ('link' or 'image'), label (the text between the
 * brackets, as written), target (the address as written, trimmed),
 * target_start and target_length (the trimmed address's bytes in $markdown),
 * start and end (its first byte and the byte after its last), and key (kind
 * and label normalized, for matching).
 *
 * @return list<array{kind:string,label:string,target:string,target_start:int,target_length:int,start:int,end:int,key:string}>
 */
function bms_link_recovery_tokens(string $markdown): array
{
    $masked = bms_link_recovery_mask_code($markdown);
    // Raw <img> tags become placeholders before Markdown images are read.
    $masked = preg_replace_callback('#<img\b[^>]*>#i', static fn(array $m): string => str_repeat("\x01", strlen($m[0])), $masked) ?? $masked;

    $tokens = [];
    // A link's text never runs across a blank line, which ends a paragraph.
    // It is read once: it ends at the first "]" or not at all, so where no
    // address follows, no "[" inside it begins a link either, and the search
    // goes on from there. A bracket left open in a very long paragraph used
    // to run PHP's pattern engine out of stack, which read as no links.
    $label = '(?:(?!\n[ \t\r]*\n)[^\]])';
    if (preg_match_all('/!\[(' . $label . '*+)(*SKIP)\]\(([^\r\n)]+?)(?:\s+"([^"]*)")?\)/', $masked, $images, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($images as $match) {
            [$whole, $start] = $match[0];
            if (str_contains($whole, "\x01")) {
                // The renderer leaves an image that holds a placeholder as text.
                continue;
            }
            $token = bms_link_recovery_token('image', $markdown, $match);
            if ($token !== null) {
                $tokens[] = $token;
            }
            $masked = substr_replace($masked, str_repeat("\x01", strlen($whole)), $start, strlen($whole));
        }
    }
    if (preg_match_all('/\[(' . $label . '++)(*SKIP)\]\(([^\s)]+)(?:\s+"([^"]*)")?\)/', $masked, $links, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($links as $match) {
            // A link's text may hold a placeholder, its address and title never.
            if (str_contains($match[2][0], "\x01") || (isset($match[3]) && $match[3][1] >= 0 && str_contains($match[3][0], "\x01"))) {
                continue;
            }
            $token = bms_link_recovery_token('link', $markdown, $match);
            if ($token !== null) {
                $tokens[] = $token;
            }
        }
    }
    usort($tokens, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
    return $tokens;
}

/** One token from a regular-expression match over the masked text. */
function bms_link_recovery_token(string $kind, string $markdown, array $match): ?array
{
    $start = (int)$match[0][1];
    $label = substr($markdown, (int)$match[1][1], strlen((string)$match[1][0]));
    $rawTarget = (string)$match[2][0];
    $targetStart = (int)$match[2][1];
    $trimmed = ltrim($rawTarget);
    $targetStart += strlen($rawTarget) - strlen($trimmed);
    $trimmed = rtrim($trimmed);
    if ($trimmed === '') {
        return null;
    }
    return [
        'kind' => $kind,
        'label' => $label,
        'target' => $trimmed,
        'target_start' => $targetStart,
        'target_length' => strlen($trimmed),
        'start' => $start,
        'end' => $start + strlen((string)$match[0][0]),
        'key' => bms_link_recovery_label_key($kind, $label),
    ];
}

/**
 * $markdown with fenced code blocks and code spans replaced by placeholder
 * bytes of the same length, so offsets stay those of $markdown.
 */
function bms_link_recovery_mask_code(string $markdown): string
{
    $masked = $markdown;
    $offset = 0;
    $inFence = false;
    $fenceStart = 0;
    $length = strlen($markdown);
    while ($offset <= $length) {
        $end = strpos($markdown, "\n", $offset);
        $lineEnd = $end === false ? $length : $end;
        $line = trim(substr($markdown, $offset, $lineEnd - $offset));
        if (!$inFence && preg_match('/^```([A-Za-z0-9_-]+)?\s*$/', $line) === 1) {
            $inFence = true;
            $fenceStart = $offset;
        } elseif ($inFence && preg_match('/^```\s*$/', $line) === 1) {
            $masked = bms_link_recovery_mask_range($masked, $fenceStart, $lineEnd);
            $inFence = false;
        }
        if ($end === false) {
            break;
        }
        $offset = $end + 1;
    }
    if ($inFence) {
        // The renderer reads an unclosed fence to the end of the text.
        $masked = bms_link_recovery_mask_range($masked, $fenceStart, $length);
    }
    return preg_replace_callback('/`[^`\n]+`/', static fn(array $m): string => str_repeat("\x01", strlen($m[0])), $masked) ?? $masked;
}

/** $text with the bytes from $from up to $to replaced by placeholder bytes, keeping line breaks. */
function bms_link_recovery_mask_range(string $text, int $from, int $to): string
{
    $part = preg_replace('/[^\n]/', "\x01", substr($text, $from, $to - $from)) ?? '';
    return substr_replace($text, $part, $from, $to - $from);
}

/**
 * What two links must share to be the same link: their kind and their text,
 * read past the changes earlier editors made when they wrote a link back.
 * Bold and italic marks, backslash escapes and spacing are ignored, and so
 * are letter case and square brackets: a link inside square brackets begins
 * at the first of them, which the editor of v0.8.7 left out. An image without alternative text matches one whose
 * alternative text is "Image", which v0.8.7 wrote for it.
 */
function bms_link_recovery_label_key(string $kind, string $label): string
{
    $text = preg_replace('/!\[([^\]]*)\]\([^)]*\)/', ' image $1 ', $label) ?? $label;
    $text = preg_replace('/\\\\(.)/s', '$1', $text) ?? $text;
    $text = str_replace(["\xC2\xA0", '*', '_', '`', '~', '[', ']'], [' ', '', '', '', '', '', ''], $text);
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    if ($kind === 'image' && $text === '') {
        $text = 'image';
    }
    return $kind . "\0" . $text;
}

/**
 * The words of a piece of Markdown that the editors that wrote # left as
 * they were: lower case, without punctuation, Markdown marks, the addresses
 * of links, whose text counts, or images, some of which they took out.
 *
 * @return list<string>
 */
function bms_link_recovery_words(string $markdown): array
{
    // A linked image came back with backslashes before its brackets.
    $text = str_replace('\\', '', $markdown);
    $text = preg_replace(['/!\[[^\]]*\]\([^)]*\)/', '/<img\b[^>]*>/i'], ' ', $text) ?? $text;
    $text = preg_replace('/\]\((?:[^()\n]|\([^()\n]*\))*+\)/', ' ', $text) ?? $text;
    // Each save wrote a "<" or "&" in code as an entity once more.
    for ($round = 0; $round < 10 && str_contains($text, '&'); $round++) {
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $text) {
            break;
        }
        $text = $decoded;
    }
    $text = str_replace(['*', '_', '`', '~'], '', $text);
    $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    if (preg_match_all('/[\p{L}\p{N}\p{M}]+|\p{So}/u', $text, $found) === false) {
        preg_match_all('/[^\s[:punct:]]+/', $text, $found);
    }
    return $found[0];
}

/**
 * Where each of $tokens, the links and images of $markdown, stands among its
 * words: words, those of the whole text but its code blocks, in order; and
 * places, by the token's index, each with at and to (its own first word and
 * the word after its last), first and end (the same of the line it is on),
 * and start and stop (that line's bytes). A line is what the page shows as
 * one: a paragraph, whatever its line breaks, a list item, a heading or a
 * table's row.
 *
 * @return array{words: list<string>, places: list<array{at:int,to:int,first:int,end:int,start:int,stop:int}>}
 */
function bms_link_recovery_places(string $markdown, array $tokens): array
{
    // The lines: [first byte, byte after the last], and whether the next line can go on with it.
    $lines = [];
    $goesOn = false;
    $quoted = false;
    $fenced = false;
    $next = 0;
    $hold = 0;
    $length = strlen($markdown);
    for ($start = 0; $start <= $length; $start = $end + 1) {
        $break = strpos($markdown, "\n", $start);
        $end = $break === false ? $length : $break;
        for (; $next < count($tokens) && $tokens[$next]['start'] < $start; $next++) {
            $hold = max($hold, $tokens[$next]['end']);
        }
        $line = substr($markdown, $start, $end - $start);
        if ($start < $hold && $lines !== []) {
            // Inside a link's text, which can run over a line break.
            $lines[count($lines) - 1][1] = $end;
            continue;
        }
        // A fence as bms_link_recovery_mask_code() reads one.
        if (preg_match($fenced ? '/^```\s*$/' : '/^```([A-Za-z0-9_-]+)?\s*$/', trim($line)) === 1) {
            $fenced = !$fenced;
            $goesOn = false;
            continue;
        }
        preg_match('/^(?:>\s?)*/', $line, $quote);
        $text = substr($line, strlen($quote[0]));
        if ($fenced || trim($text) === '') {
            $goesOn = false;
            continue;
        }
        $alone = preg_match('/^\s*(?:[-*+]|\d+\.)\s+/', $text, $marker) === 1 || preg_match('/^(?:#{1,6}\s+|\s*\|)/', $text, $marker) === 1;
        if ($goesOn && !$alone && $quoted === ($quote[0] !== '')) {
            $lines[count($lines) - 1][1] = $end;
            continue;
        }
        $lines[] = [$start + strlen($quote[0]) + strlen($marker[0] ?? ''), $end];
        $goesOn = !$alone;
        $quoted = $quote[0] !== '';
    }

    $words = [];
    $places = [];
    $token = 0;
    foreach ($lines as [$start, $stop]) {
        $cuts = [$start => true, $stop => true];
        $first = $token;
        for (; $token < count($tokens) && $tokens[$token]['start'] < $stop; $token++) {
            $cuts[max($start, $tokens[$token]['start'])] = true;
            $cuts[min($stop, max($start, $tokens[$token]['end']))] = true;
        }
        $begin = count($words);
        if ($token === $first) {
            array_push($words, ...bms_link_recovery_words(substr($markdown, $start, $stop - $start)));
            continue;
        }
        ksort($cuts);
        $cuts = array_keys($cuts);
        $count = [$start => $begin];
        for ($cut = 1; $cut < count($cuts); $cut++) {
            array_push($words, ...bms_link_recovery_words(substr($markdown, $cuts[$cut - 1], $cuts[$cut] - $cuts[$cut - 1])));
            $count[$cuts[$cut]] = count($words);
        }
        for ($index = $first; $index < $token; $index++) {
            $places[$index] = [
                'at' => $count[max($start, $tokens[$index]['start'])],
                'to' => $count[min($stop, max($start, $tokens[$index]['end']))],
                'first' => $begin, 'end' => count($words), 'start' => $start, 'stop' => $stop,
            ];
        }
    }
    return ['words' => $words, 'places' => $places];
}

/**
 * Whether link $i of the text $now stands among the words that link $j of
 * the earlier text $then does, both as bms_link_recovery_places() gives
 * them: the words of its line before it and after it are the same. v0.8.7
 * split a list item at its links, and joined the lines of a paragraph and of
 * a table whose columns are aligned, so the words of the longer line count
 * in both texts, over as many lines as they take.
 */
function bms_link_recovery_same_words(array $now, int $i, array $then, int $j): bool
{
    $a = $now['places'][$i] ?? null;
    $b = $then['places'][$j] ?? null;
    if ($a === null || $b === null) {
        return false;
    }
    $before = max($a['at'] - $a['first'], $b['at'] - $b['first']);
    $after = max($a['end'] - $a['to'], $b['end'] - $b['to']);
    return bms_link_recovery_words_shared($now, $a, $then, $b, $before, $after) === [$before, $after];
}

/**
 * How many words before the link at $a in the text $now and before the one at
 * $b in $then are the same, counted back from each up to $before of them,
 * and how many after them, up to $after.
 *
 * @return array{0:int,1:int}
 */
function bms_link_recovery_words_shared(array $now, array $a, array $then, array $b, int $before, int $after): array
{
    $back = 0;
    $most = min($before, $a['at'], $b['at']);
    while ($back < $most && $now['words'][$a['at'] - $back - 1] === $then['words'][$b['at'] - $back - 1]) {
        $back++;
    }
    $on = 0;
    $most = min($after, count($now['words']) - $a['to'], count($then['words']) - $b['to']);
    while ($on < $most && $now['words'][$a['to'] + $on] === $then['words'][$b['to'] + $on]) {
        $on++;
    }
    return [$back, $on];
}

/**
 * How well the surroundings of link $i of $now and link $j of $then agree:
 * how many words are the same before them, and how many after them, as far as
 * the texts go. Reaching both texts' first word, or last, counts as one more.
 *
 * $runs keeps, by how far apart they stand in the two texts, the stretches of
 * over 100 words of $now already found to be the same in $then, so that a post
 * with some hundred links in the same words is compared once along each and
 * not for each pair.
 *
 * @param array<int, list<array{0:int,1:int}>> $runs
 * @return array{0:int,1:int}
 */
function bms_link_recovery_fit(array $now, int $i, array $then, int $j, array &$runs): array
{
    $a = $now['places'][$i];
    $b = $then['places'][$j];
    $apart = $a['at'] - $b['at'];
    $back = null;
    if ($apart === $a['to'] - $b['to']) {
        foreach ($runs[$apart] ?? [] as [$from, $until]) {
            if ($from <= $a['at'] && $a['to'] <= $until) {
                [$back, $on] = [$a['at'] - $from, $until - $a['to']];
                break;
            }
        }
    }
    if ($back === null) {
        [$back, $on] = bms_link_recovery_words_shared($now, $a, $then, $b, count($now['words']), count($now['words']));
        if ($back + $on > 100 && $apart === $a['to'] - $b['to'] && array_slice($now['words'], $a['at'], $a['to'] - $a['at']) === array_slice($then['words'], $b['at'], $b['to'] - $b['at'])) {
            $runs[$apart][] = [$a['at'] - $back, $a['to'] + $on];
        }
    }
    return [
        $back + ($a['at'] === $back && $b['at'] === $back ? 1 : 0),
        $on + (count($now['words']) - $a['to'] === $on && count($then['words']) - $b['to'] === $on ? 1 : 0),
    ];
}

/**
 * The keys of $fits (bms_link_recovery_fit()) that no other one beats: none
 * agrees as far on both sides and further on one.
 *
 * @param array<int, array{0:int,1:int}> $fits
 * @return list<int>
 */
function bms_link_recovery_best(array $fits): array
{
    $back = max(array_column($fits, 0));
    $on = max(array_column($fits, 1));
    $best = array_keys($fits, [$back, $on], true);
    if ($best !== []) {
        return $best;
    }
    uasort($fits, static fn(array $x, array $y): int => [$y[0], $y[1]] <=> [$x[0], $x[1]]);
    $furthest = -1;
    $last = -1;
    foreach ($fits as $key => [$back, $on]) {
        if ($on > $furthest || ($on === $furthest && $back === $last)) {
            $best[] = $key;
            [$furthest, $last] = [$on, $back];
        }
    }
    sort($best);
    return $best;
}

/**
 * The links $indexes of $then (bms_link_recovery_places()) by the word before
 * each on its line, as 'w' and the word, or '' for one that is first.
 *
 * @return array<string, list<int>>
 */
function bms_link_recovery_by_word_before(array $then, array $indexes): array
{
    $found = [];
    foreach ($indexes as $index) {
        $place = $then['places'][$index] ?? null;
        if ($place !== null) {
            $found[$place['at'] > $place['first'] ? 'w' . $then['words'][$place['at'] - 1] : ''][] = $index;
        }
    }
    return $found;
}

/**
 * Whether more than half of the words beside link $i of $now, or beside link
 * $j of the earlier text $then, whichever has fewer, are beside the other
 * too: a line the owner edited, and not another one with a link of the same
 * text. A link alone on its line in both has no words to tell by, and one
 * alone in only one of them is another, unless the words run on over more
 * lines (bms_link_recovery_same_words()).
 */
function bms_link_recovery_shares_words(array $now, int $i, array $then, int $j): bool
{
    $beside = static function (array $text, int $index): array {
        $place = $text['places'][$index] ?? null;
        return $place === null ? [] : array_merge(array_slice($text['words'], $place['first'], $place['at'] - $place['first']), array_slice($text['words'], $place['to'], $place['end'] - $place['to']));
    };
    $a = $beside($now, $i);
    $b = $beside($then, $j);
    if ($a === [] || $b === []) {
        return $a === $b;
    }
    $left = array_count_values($b);
    $shared = 0;
    foreach ($a as $word) {
        if (($left[$word] ?? 0) > 0) {
            $left[$word]--;
            $shared++;
        }
    }
    return $shared * 2 > min(count($a), count($b));
}

/** A piece of Markdown on one line as plain text, with the text of its links and images. */
function bms_link_recovery_plain(string $text): string
{
    $text = preg_replace('/^[ \t]*(?:>[ \t]?)+/m', '', $text) ?? $text;
    $text = preg_replace('/!?\[([^\[\]]*)\]\((?:[^()\n]|\([^()\n]*\))*+\)/', '$1', $text) ?? $text;
    $text = preg_replace('/^[^\[\]]*\]\((?:[^()\n]|\([^()\n]*\))*+\)|!?\[$/', '', $text) ?? $text;
    $text = preg_replace('/(?<![\p{L}\p{N}])_+|_+(?![\p{L}\p{N}])/u', '', $text) ?? $text;
    $text = str_replace(['*', '`', '~~', '\\', '|'], ['', '', '', '', ' '], html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return preg_replace('/\s+/', ' ', $text) ?? $text;
}

/**
 * The sentence $token, a link or image of $markdown, stands in, as plain
 * text, for telling links with the same text apart; '' when it has no other
 * words. $place is the token's of bms_link_recovery_places().
 */
function bms_link_recovery_sentence(string $markdown, array $token, ?array $place): string
{
    if ($place === null) {
        return '';
    }
    $start = max($place['start'], $token['start'] - 600);
    $stop = min($place['stop'], $token['end'] + 600);
    $before = bms_link_recovery_plain(mb_scrub(substr($markdown, $start, $token['start'] - $start), 'UTF-8'));
    $after = bms_link_recovery_plain(mb_scrub(substr($markdown, $token['end'], $stop - $token['end']), 'UTF-8'));
    $before = ltrim(preg_replace('/^.*[.!?\x{2026}]["\')\]\x{201D}\x{2019}]*\s(?=.*\S)/su', '', $before) ?? $before);
    $after = rtrim(preg_replace('/^(.*?[.!?\x{2026}]["\')\]\x{201D}\x{2019}]*)\s.*$/su', '$1', $after) ?? $after);
    if (preg_match('/[\p{L}\p{N}\p{So}]/u', $before . $after) !== 1) {
        return '';
    }
    if (bms_text_length($before) > 80) {
        $before = '…' . ltrim(preg_replace('/^\S*\s/u', '', bms_text_substr($before, -80)) ?? '');
    }
    if (bms_text_length($after) > 80) {
        $after = rtrim(preg_replace('/\s\S*$/u', '', bms_text_substr($after, 0, 80)) ?? '') . '…';
    }
    $label = trim(bms_link_recovery_plain($token['label']));
    return trim($before . ($label === '' && $token['kind'] === 'image' ? 'image' : $label) . $after);
}

/**
 * The line before the one a link stands on, as plain text, such as the
 * heading over it; '' when there is none. $place is the link's of
 * bms_link_recovery_places().
 */
function bms_link_recovery_line_before(string $markdown, ?array $place): string
{
    $lines = $place === null ? [] : explode("\n", rtrim(substr($markdown, max(0, $place['start'] - 600), min(600, $place['start']))));
    // The marks before the line itself, such as a list's, are its own.
    $own = $place === null ? '' : (string)strrchr("\n" . substr($markdown, 0, $place['start']), "\n");
    if (trim($own) !== '') {
        array_pop($lines);
    }
    while ($lines !== [] && preg_match('/[\p{L}\p{N}\p{So}]/u', mb_scrub((string)end($lines), 'UTF-8')) !== 1) {
        array_pop($lines);
    }
    $line = preg_replace('/^\s*(?:>\s?)*(?:#{1,6}\s+|(?:[-*+]|\d+\.)\s+)?/', '', mb_scrub((string)end($lines), 'UTF-8')) ?? '';
    $line = trim(bms_link_recovery_plain($line));
    return bms_text_length($line) > 80 ? '…' . ltrim(preg_replace('/^\S*\s/u', '', bms_text_substr($line, -80)) ?? '') : $line;
}

/** True when a written address is the placeholder # that stands for no address. */
function bms_link_recovery_is_placeholder(string $target): bool
{
    return trim($target) === '#';
}

/**
 * For each current token index in $wanted, the revision token indexes it
 * pairs with in some longest alignment of the two token lists, compared by
 * key. 'moved' is true when the text is in the revision only out of order,
 * so the indexes are every revision token with the same key. 'certain' is
 * true when the token has a partner in every longest alignment.
 *
 * @param list<string> $currentKeys
 * @param list<string> $revisionKeys
 * @param list<int> $wanted
 * @return array<int, array{indexes: list<int>, moved: bool, certain: bool}>
 */
function bms_link_recovery_align(array $currentKeys, array $revisionKeys, array $wanted): array
{
    // Only keys present in both lists can pair; dropping the rest keeps
    // every alignment and makes the table smaller.
    $shared = array_intersect_key(array_flip($currentKeys), array_flip($revisionKeys));
    $current = [];
    $currentPlace = [];
    foreach ($currentKeys as $index => $key) {
        if (isset($shared[$key])) {
            $currentPlace[$index] = count($current);
            $current[] = $key;
        }
    }
    $revision = [];
    $revisionIndex = [];
    foreach ($revisionKeys as $index => $key) {
        if (isset($shared[$key])) {
            $revisionIndex[] = $index;
            $revision[] = $key;
        }
    }
    $n = count($current);
    $m = count($revision);
    $result = [];
    $sameKey = static function (string $key) use ($revision, $revisionIndex): array {
        $indexes = [];
        foreach ($revision as $j => $candidate) {
            if ($candidate === $key) {
                $indexes[] = $revisionIndex[$j];
            }
        }
        return $indexes;
    };
    if (($n + 1) * ($m + 1) > BMS_LINK_RECOVERY_MAX_CELLS) {
        // Too many links to align: a text that occurs once in each is still
        // the same link; anything else is unsure.
        $counts = array_count_values($current);
        $revisionCounts = array_count_values($revision);
        foreach ($wanted as $i) {
            $key = $currentKeys[$i];
            if (!isset($currentPlace[$i])) {
                $result[$i] = ['indexes' => [], 'moved' => false, 'certain' => false];
                continue;
            }
            $unique = ($counts[$key] ?? 0) === 1 && ($revisionCounts[$key] ?? 0) === 1;
            $result[$i] = ['indexes' => $sameKey($key), 'moved' => !$unique, 'certain' => $unique];
        }
        return $result;
    }

    // Each number read back from $forward and $backward is cast to int, and
    // every loop counts up: an index that runs from the end is worked out
    // from the count. PHP 8.4 and 8.5 with opcache's JIT miscompiled loops
    // that count down in Editor Recovery's alignment and in Compare (a PHP
    // bug; see docs/COMPATIBILITY.md).
    $width = $m + 1;
    $forward = array_fill(0, ($n + 1) * $width, 0);
    for ($i = 1; $i <= $n; $i++) {
        $key = $current[$i - 1];
        $row = $i * $width;
        $previous = $row - $width;
        for ($j = 1; $j <= $m; $j++) {
            if ($key === $revision[$j - 1]) {
                $forward[$row + $j] = (int)$forward[$previous + $j - 1] + 1;
            } else {
                $up = (int)$forward[$previous + $j];
                $left = (int)$forward[$row + $j - 1];
                $forward[$row + $j] = $up > $left ? $up : $left;
            }
        }
    }
    // The same from the end: $i and $j count down as the loops count up.
    $backward = array_fill(0, ($n + 1) * $width, 0);
    for ($fromEnd = 1; $fromEnd <= $n; $fromEnd++) {
        $i = $n - $fromEnd;
        $key = $current[$i];
        $row = $i * $width;
        $next = $row + $width;
        for ($fromRight = 1; $fromRight <= $m; $fromRight++) {
            $j = $m - $fromRight;
            if ($key === $revision[$j]) {
                $backward[$row + $j] = (int)$backward[$next + $j + 1] + 1;
            } else {
                $down = (int)$backward[$next + $j];
                $right = (int)$backward[$row + $j + 1];
                $backward[$row + $j] = $down > $right ? $down : $right;
            }
        }
    }
    $longest = (int)$forward[$n * $width + $m];
    foreach ($wanted as $i) {
        if (!isset($currentPlace[$i])) {
            $result[$i] = ['indexes' => [], 'moved' => false, 'certain' => false];
            continue;
        }
        $place = $currentPlace[$i];
        $key = $current[$place];
        $indexes = [];
        // The longest alignment that leaves this token without a partner.
        $without = 0;
        for ($j = 0; $j <= $m; $j++) {
            $without = max($without, (int)$forward[$place * $width + $j] + (int)$backward[($place + 1) * $width + $j]);
        }
        for ($j = 0; $j < $m; $j++) {
            if ($revision[$j] === $key && (int)$forward[$place * $width + $j] + 1 + (int)$backward[($place + 1) * $width + $j + 1] === $longest) {
                $indexes[] = $revisionIndex[$j];
            }
        }
        $result[$i] = $indexes !== []
            ? ['indexes' => $indexes, 'moved' => false, 'certain' => $without < $longest]
            : ['indexes' => $sameKey($key), 'moved' => true, 'certain' => false];
    }
    return $result;
}

/** The SQL condition that keeps the posts whose text may hold a # address. */
function bms_link_recovery_sql_filter(): string
{
    return "post_type IN ('stream', 'page') AND status IN ('published', 'draft', 'scheduled')"
        . " AND (content_body LIKE '%](#)%' OR content_body LIKE '%](# %')";
}

/**
 * The posts and Pages whose current Markdown has a link or image pointing at
 * #, newest first, as post id => number of such links. Texts are read in
 * batches of at most BMS_LINK_RECOVERY_BATCH_BYTES, so memory stays the same
 * however many posts the site has.
 *
 * @return array<int, int>
 */
function bms_link_recovery_item_counts(): array
{
    $pdo = bms_db();
    $sizes = $pdo->query('SELECT id, LENGTH(content_body) FROM ' . bms_table('posts') . ' WHERE ' . bms_link_recovery_sql_filter() . ' ORDER BY id DESC')->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    $found = [];
    $batch = [];
    $bytes = 0;
    $read = static function (array $ids) use ($pdo, &$found): void {
        $statement = $pdo->prepare('SELECT id, content_body FROM ' . bms_table('posts') . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $statement->execute($ids);
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            $count = 0;
            foreach (bms_link_recovery_tokens((string)$row['content_body']) as $token) {
                $count += bms_link_recovery_is_placeholder($token['target']) ? 1 : 0;
            }
            if ($count > 0) {
                $found[(int)$row['id']] = $count;
            }
        }
        $statement->closeCursor();
    };
    foreach ($sizes as $id => $size) {
        if ($batch !== [] && $bytes + (int)$size > BMS_LINK_RECOVERY_BATCH_BYTES) {
            $read($batch);
            $batch = [];
            $bytes = 0;
        }
        $batch[] = (int)$id;
        $bytes += (int)$size;
    }
    if ($batch !== []) {
        $read($batch);
    }
    // Keep the order of $sizes: newest first.
    $ordered = [];
    foreach (array_keys($sizes) as $id) {
        if (isset($found[(int)$id])) {
            $ordered[(int)$id] = $found[(int)$id];
        }
    }
    return $ordered;
}

/**
 * The SQL condition, and its parameters, for the revisions that may hold an
 * earlier version of an item: those recorded for its id, and for a Stream
 * Post those recorded without an id under its slug since it was created (a
 * scheduled post's revisions are).
 *
 * @return array{0:string, 1:list<int|string>}
 */
function bms_link_recovery_revision_condition(array $row): array
{
    $postId = (int)($row['id'] ?? 0);
    if ((string)($row['post_type'] ?? '') !== 'stream' || trim((string)($row['slug'] ?? '')) === '') {
        return ['post_id = ?', [$postId]];
    }
    return ['(post_id = ? OR (post_id IS NULL AND slug = ? AND created_at >= ?' . (bms_revisions_post_type_ready() ? " AND post_type = 'stream'" : '') . '))',
        [$postId, (string)$row['slug'], (string)($row['created_at'] ?? '1970-01-01 00:00:00')]];
}

/**
 * The revisions that may hold an earlier version of an item
 * (bms_link_recovery_revision_condition()), newest first, at most $limit of
 * them.
 *
 * @return list<array{id:int, created_at:string, status:string}>
 */
function bms_link_recovery_revision_list(array $row, int $limit = BMS_LINK_RECOVERY_MAX_REVISIONS): array
{
    [$condition, $parameters] = bms_link_recovery_revision_condition($row);
    $statement = bms_db()->prepare('SELECT id, created_at, status FROM ' . bms_table('revisions') . ' WHERE ' . $condition . ' ORDER BY id DESC LIMIT ' . max(1, $limit));
    $statement->execute($parameters);
    $list = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) ?: [] as $revision) {
        $list[] = ['id' => (int)$revision['id'], 'created_at' => (string)$revision['created_at'], 'status' => (string)$revision['status']];
    }
    return $list;
}

/**
 * The Markdown body of one revision, or null when it has none. A revision
 * keeps its body in the database; one recorded without it may name a file
 * under content/revisions/, which is read when it is there.
 */
function bms_link_recovery_revision_body(int $revisionId): ?string
{
    $statement = bms_db()->prepare('SELECT content_body, markdown_path FROM ' . bms_table('revisions') . ' WHERE id = ?');
    $statement->execute([$revisionId]);
    $revision = $statement->fetch(PDO::FETCH_ASSOC);
    $statement->closeCursor();
    if (!is_array($revision)) {
        return null;
    }
    $body = (string)($revision['content_body'] ?? '');
    if (trim($body) !== '') {
        return $body;
    }
    $raw = bms_revision_file_text((string)($revision['markdown_path'] ?? ''), BMS_LINK_RECOVERY_MAX_FILE_BYTES);
    if ($raw === null) {
        return null;
    }
    $parsed = bms_parse_markdown_string($raw);
    return (string)($parsed['body'] ?? '');
}

/**
 * Every link and image of one post or Page that points at #, with what its
 * revisions say about it. $row is the item's posts row.
 *
 * Each link has ordinal (its place among the item's # links, from 0), kind,
 * label, sentence (what it stands in, bms_link_recovery_sentence()), after
 * (the line before it, bms_link_recovery_line_before(), where its text is
 * there more than once or it has no sentence), target_start, and state: 'found' with original and revision, 'unsure'
 * with candidates (the addresses the revision had, those that fit best and
 * at most BMS_LINK_RECOVERY_MAX_CANDIDATES), more (whether it had more that
 * fit as well), revision and reason
 * ('moved' when it is in another place there, 'ambiguous' when more than
 * one link could be the one, 'uneven' when one fits and the links with its
 * text don't line up one to one, 'words' when it stands among other words), or
 * 'unknown'. A found or unsure one also has places, by address: the sentence
 * each of those addresses stood in, and the line before it. Revisions are read newest first, one
 * at a time; a link is settled by the newest revision that has a real
 * address in its place.
 *
 * @return array{links: list<array<string, mixed>>, revisions_read: int, revisions_capped: bool}
 */
function bms_link_recovery_analyze(array $row): array
{
    $body = (string)($row['content_body'] ?? '');
    $tokens = bms_link_recovery_tokens($body);
    $keys = array_column($tokens, 'key');
    $links = [];
    $open = [];
    foreach ($tokens as $index => $token) {
        if (!bms_link_recovery_is_placeholder($token['target'])) {
            continue;
        }
        $links[$index] = [
            'ordinal' => count($links),
            'kind' => $token['kind'],
            'label' => $token['label'],
            'target_start' => $token['target_start'],
            'target_length' => $token['target_length'],
            'state' => 'unknown',
        ];
        $open[$index] = true;
    }
    $now = $links === [] ? null : bms_link_recovery_places($body, $tokens);
    foreach (array_keys($links) as $index) {
        $links[$index]['sentence'] = bms_link_recovery_sentence($body, $tokens[$index], $now['places'][$index] ?? null);
    }
    $times = array_count_values($keys);
    foreach (array_keys($links) as $index) {
        $links[$index]['after'] = $links[$index]['sentence'] === '' || $times[$keys[$index]] > 1 ? bms_link_recovery_line_before($body, $now['places'][$index] ?? null) : '';
    }
    $read = 0;
    $revisions = $links === [] ? [] : bms_link_recovery_revision_list($row);
    foreach ($revisions as $revision) {
        if ($open === []) {
            break;
        }
        $revisionBody = bms_link_recovery_revision_body($revision['id']);
        $read++;
        if ($revisionBody === null || trim($revisionBody) === '') {
            continue;
        }
        $earlier = bms_link_recovery_tokens($revisionBody);
        if ($earlier === []) {
            continue;
        }
        $earlierKeys = array_column($earlier, 'key');
        $withKey = [];
        $hasAddress = [];
        foreach ($earlierKeys as $j => $key) {
            $withKey[$key][] = $j;
            if (!bms_link_recovery_is_placeholder($earlier[$j]['target'])) {
                $hasAddress[$key] = true;
            }
        }
        $real = static fn(array $indexes): array => array_values(array_unique(array_filter(array_map(static fn(int $j): string => $earlier[$j]['target'], $indexes), static fn(string $target): bool => !bms_link_recovery_is_placeholder($target))));
        $then = null;
        $unchanged = null;
        $after = [];
        $others = [];
        $runs = [];
        $pairs = bms_link_recovery_align($keys, $earlierKeys, array_keys($open));
        foreach ($pairs as $index => $pair) {
            $same = $withKey[$keys[$index]] ?? [];
            if ($pair['indexes'] === [] || !isset($hasAddress[$keys[$index]])) {
                // This revision had # here too; an older one may not.
                continue;
            }
            $then ??= bms_link_recovery_places($revisionBody, $earlier);
            $often = $times[$keys[$index]] > 1 || count($same) > 1;
            // The links with this text that stand among the same words: of
            // those after the same word, or first on their line.
            $alike = [];
            $taken = false;
            if ($often && (!$pair['moved'] || count($same) <= 500)) {
                $after[$keys[$index]] ??= bms_link_recovery_by_word_before($then, $same);
                $at = $now['places'][$index]['at'] ?? 0;
                $near = array_merge($after[$keys[$index]][''] ?? [], $at > 0 ? $after[$keys[$index]]['w' . $now['words'][$at - 1]] ?? [] : []);
                $alike = array_values(array_filter($near, static fn(int $j): bool => bms_link_recovery_same_words($now, $index, $then, $j)));
                sort($alike);
                $unchanged ??= $now['words'] === $then['words'];
                if ($unchanged && !$pair['moved'] && array_intersect($pair['indexes'], $alike) !== []) {
                    // Every word is as it was, so each link is in its place.
                    $alike = array_values(array_intersect($pair['indexes'], $alike));
                } elseif (count($alike) > 1 && count($real($alike)) > 1) {
                    // As under two headings: the words around the lines tell.
                    $fits = [];
                    foreach ($alike as $j) {
                        $fits[$j] = bms_link_recovery_fit($now, $index, $then, $j, $runs);
                    }
                    $alike = bms_link_recovery_best($fits);
                }
                if (!$unchanged && count($alike) === 1 && in_array($alike[0], $pair['indexes'], true)) {
                    // And the other way round: a new line with the same words
                    // may stand where another link's line stood.
                    $j = $alike[0];
                    $others[$keys[$index]] ??= bms_link_recovery_by_word_before($now, array_keys($keys, $keys[$index], true));
                    $at = $then['places'][$j]['at'] ?? 0;
                    $near = array_merge($others[$keys[$index]][''] ?? [], $at > 0 ? $others[$keys[$index]]['w' . $then['words'][$at - 1]] ?? [] : []);
                    $fits = [];
                    foreach ($near as $other) {
                        if ($other === $index || bms_link_recovery_same_words($now, $other, $then, $j)) {
                            $fits[$other] = bms_link_recovery_fit($now, $other, $then, $j, $runs);
                        }
                    }
                    $taken = count($fits) > 1 && bms_link_recovery_best($fits) !== [$index];
                }
            }
            $agrees = !$pair['moved'] && ($often ? array_intersect($pair['indexes'], $alike) !== [] : bms_link_recovery_same_words($now, $index, $then, $pair['indexes'][0]) || bms_link_recovery_shares_words($now, $index, $then, $pair['indexes'][0]));
            if (($alike !== [] ? $real($alike) : ($pair['moved'] ? $same : $real($pair['indexes']))) === [] || ($agrees && $real($pair['indexes']) === [])) {
                // Its own place had # here too.
                continue;
            }
            $targets = static fn(array $indexes): int => count(array_unique(array_map(static fn(int $j): string => $earlier[$j]['target'], $indexes)));
            $severalFit = $agrees && ($taken || $targets($pair['indexes']) > 1);
            $more = false;
            if ($pair['certain'] && $agrees && !$severalFit && $targets($alike) <= 1) {
                $from = $pair['indexes'];
                $candidates = $real($from);
                $links[$index]['state'] = 'found';
                $links[$index]['original'] = $candidates[0];
            } else {
                $from = $alike !== [] ? $alike : $same;
                if (count($from) > BMS_LINK_RECOVERY_MAX_CANDIDATES) {
                    // Those next to where it stands.
                    $more = true;
                    $place = $pair['moved'] ? $index : $pair['indexes'][0];
                    $first = 0;
                    $last = count($from);
                    while ($first < $last) {
                        $middle = intdiv($first + $last, 2);
                        [$first, $last] = $from[$middle] < $place ? [$middle + 1, $last] : [$first, $middle];
                    }
                    $from = array_slice($from, max(0, min($first - intdiv(BMS_LINK_RECOVERY_MAX_CANDIDATES, 2), count($from) - BMS_LINK_RECOVERY_MAX_CANDIDATES)), BMS_LINK_RECOVERY_MAX_CANDIDATES);
                }
                $candidates = $real($from);
                $links[$index]['state'] = 'unsure';
                $links[$index]['candidates'] = $candidates;
                $links[$index]['more'] = $more;
                $links[$index]['reason'] = count($candidates) > 1 ? 'ambiguous' : ($severalFit ? 'uneven' : ($agrees || $alike !== [] || (!$often && $pair['moved']) ? 'moved' : 'words'));
            }
            if ($often && $links[$index]['after'] === '') {
                $links[$index]['after'] = bms_link_recovery_line_before($body, $now['places'][$index] ?? null);
            }
            $links[$index]['places'] = [];
            foreach ($from as $j) {
                if (!isset($links[$index]['places'][$earlier[$j]['target']])) {
                    $sentence = bms_link_recovery_sentence($revisionBody, $earlier[$j], $then['places'][$j] ?? null);
                    $links[$index]['places'][$earlier[$j]['target']] = [$sentence, $often || $sentence === '' ? bms_link_recovery_line_before($revisionBody, $then['places'][$j] ?? null) : ''];
                }
            }
            $links[$index]['revision'] = ['id' => $revision['id'], 'created_at' => $revision['created_at'], 'status' => $revision['status']];
            unset($open[$index]);
        }
        unset($earlier, $earlierKeys, $withKey, $hasAddress, $then, $revisionBody);
    }
    return [
        'links' => array_values($links),
        'revisions_read' => $read,
        'revisions_capped' => $open !== [] && count($revisions) >= BMS_LINK_RECOVERY_MAX_REVISIONS,
    ];
}

/** The posts row of a post or Page the screen reads, or null. */
function bms_link_recovery_row(int $postId): ?array
{
    $statement = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . " WHERE id = ? AND post_type IN ('stream', 'page') AND status IN ('published', 'draft', 'scheduled') LIMIT 1");
    $statement->execute([$postId]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    $statement->closeCursor();
    return is_array($row) ? $row : null;
}

/**
 * One page of the screen: the items with # links, their analysis, and the
 * totals. $page counts from 1 and is kept within the pages there are.
 */
function bms_link_recovery_page(int $page, int $perPage = BMS_LINK_RECOVERY_PER_PAGE): array
{
    $counts = bms_link_recovery_item_counts();
    $total = count($counts);
    $pages = max(1, (int)ceil($total / max(1, $perPage)));
    $page = min(max(1, $page), $pages);
    $items = [];
    foreach (array_slice(array_keys($counts), ($page - 1) * $perPage, $perPage) as $id) {
        $row = bms_link_recovery_row((int)$id);
        if ($row === null) {
            continue;
        }
        $content = bms_database_row_to_content_page($row);
        $analysis = bms_link_recovery_analyze($row);
        $items[] = [
            'post_id' => (int)$row['id'],
            'post_type' => (string)$row['post_type'] === 'page' ? 'page' : 'stream',
            'status' => (string)$content['status'],
            'title' => bms_stream_listed_title($content),
            'slug' => (string)$content['slug'],
            'filename' => (string)$content['filename'],
            'updated_at' => (string)($row['updated_at'] ?? ''),
            'content_hash' => bms_link_recovery_content_hash($content),
            'links' => $analysis['links'],
            'revisions_capped' => $analysis['revisions_capped'],
        ];
        unset($row, $content, $analysis);
    }
    return [
        'items' => $items,
        'total_items' => $total,
        'total_links' => array_sum($counts),
        'page' => $page,
        'pages' => $pages,
        'per_page' => $perPage,
    ];
}

/** The hash a restore form carries, so a changed item is never written over. */
function bms_link_recovery_content_hash(array $page): string
{
    return hash('sha256', (string)($page['raw'] ?? bms_database_content_raw($page)));
}

/** The links a restore of $ordinals would write, as ordinal => original address. */
function bms_link_recovery_plan(array $links, array $ordinals): array
{
    $plan = [];
    foreach ($links as $link) {
        if (in_array((int)$link['ordinal'], $ordinals, true) && ($link['state'] ?? '') === 'found') {
            $plan[(int)$link['ordinal']] = (string)$link['original'];
        }
    }
    ksort($plan);
    return $plan;
}

/** A fingerprint of a plan, so a restore writes exactly what the owner saw. */
function bms_link_recovery_plan_fingerprint(int $postId, array $plan): string
{
    return hash('sha256', $postId . "\n" . json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/**
 * Whether Restore is offered for an item: a Stream Post's, and a Page's once
 * Pages keep revisions (migration 0041), since a restore keeps the version
 * before it as a revision.
 */
function bms_link_recovery_item_restorable(array $item): bool
{
    $postType = (string)($item['post_type'] ?? '');
    return $postType === 'stream' || ($postType === 'page' && bms_revisions_post_type_ready());
}

/**
 * Put original addresses back into one Stream Post or Page: the links
 * numbered $ordinals among its # links, as the screen showed them. $contentHash and
 * $fingerprint are the hash and plan fingerprint the screen showed; when
 * either no longer matches, nothing is written. The write itself succeeds
 * only while the post is still exactly as it was read here, so an edit
 * saved in the meantime is never written over: then nothing is written
 * either. The body keeps every other byte. What the site made of the text follows it
 * (bms_values_made_from_body()). The version before is kept as a
 * revision, as a save keeps it.
 *
 * @param list<int> $ordinals
 * @return array{title: string, restored: int}
 */
function bms_link_recovery_restore(int $postId, array $ordinals, string $contentHash, string $fingerprint): array
{
    $row = bms_link_recovery_row($postId);
    if ($row === null) {
        throw new BmsLinkRecoveryRefused('That post was not found. Nothing was restored.');
    }
    $page = bms_database_row_to_content_page($row);
    if (!bms_link_recovery_item_restorable($page)) {
        throw new BmsLinkRecoveryRefused('Pages keep revisions once the upgrade has finished, so Restore is not offered for them yet. Nothing was restored.');
    }
    $title = (string)$page['title'];
    if (!hash_equals(bms_link_recovery_content_hash($page), $contentHash)) {
        throw new BmsLinkRecoveryRefused('“' . $title . '” changed after this page loaded, so nothing was restored. Review its links again.');
    }
    $ordinals = array_values(array_unique(array_map('intval', $ordinals)));
    $analysis = bms_link_recovery_analyze($row);
    $plan = bms_link_recovery_plan($analysis['links'], $ordinals);
    if ($plan === [] || count($plan) !== count($ordinals) || !hash_equals(bms_link_recovery_plan_fingerprint($postId, $plan), $fingerprint)) {
        throw new BmsLinkRecoveryRefused('The links of “' . $title . '” no longer match what this page showed, so nothing was restored. Review them again.');
    }

    $body = (string)$page['body'];
    $positions = [];
    foreach ($analysis['links'] as $link) {
        if (isset($plan[(int)$link['ordinal']])) {
            $positions[(int)$link['target_start']] = [(int)$link['target_length'], $plan[(int)$link['ordinal']]];
        }
    }
    krsort($positions);
    foreach ($positions as $start => [$length, $original]) {
        if (substr($body, $start, $length) !== '#') {
            throw new BmsLinkRecoveryRefused('The links of “' . $title . '” no longer match what this page showed, so nothing was restored. Review them again.');
        }
        $body = substr_replace($body, $original, $start, $length);
    }
    if (strlen($body) > 1024 * 1024 * 2) {
        // The body save takes at most 2 MB; refuse before a revision is kept.
        throw new BmsLinkRecoveryRefused('“' . $title . '” is over 2 MB, more than a restore can save, so nothing was restored. Put the addresses back in the editor.');
    }

    $section = (string)$page['section'];
    $filename = (string)$page['filename'];
    $authorId = bms_content_author_id_for_file($section, $filename);
    if ($authorId === null && (int)($page['author_id'] ?? 0) > 0) {
        $authorId = (int)$page['author_id'];
    }
    try {
        bms_update_post_body($page, $body, ['source' => 'link_recovery', 'exact' => true, 'unchanged' => $row, 'values' => bms_values_made_from_body($page, $body)]);
    } catch (BmsStreamPostChanged $e) {
        throw new BmsLinkRecoveryRefused('“' . $title . '” changed after this page loaded, so nothing was restored. Review its links again.');
    }
    // Kept once the restore is written, so a refused one leaves no revision.
    bms_record_revision_from_page($page, $page['status'] === 'published' ? 'published' : 'draft', $filename, $authorId);
    bms_keep_earlier_autosave($page);
    return ['title' => $title, 'restored' => count($plan)];
}

/** A restore that was refused before anything was written; its message is for the owner. */
final class BmsLinkRecoveryRefused extends RuntimeException
{
}

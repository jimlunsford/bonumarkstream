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
 * found. One that could pair with links of different addresses, or whose
 * text is there only out of order, is unsure: it is listed with what the
 * revision had, and it is not restored.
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
/** The largest revision file read from content/revisions/. */
const BMS_LINK_RECOVERY_MAX_FILE_BYTES = 4194304;

/**
 * The links and images of a Markdown text, in the order they start.
 *
 * Each token has kind ('link' or 'image'), label (the text between the
 * brackets, as written), target (the address as written, trimmed),
 * target_start and target_length (the trimmed address's bytes in $markdown),
 * start, and key (kind and label normalized, for matching).
 *
 * @return list<array{kind:string,label:string,target:string,target_start:int,target_length:int,start:int,key:string}>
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

/** True when a written address is the placeholder # that stands for no address. */
function bms_link_recovery_is_placeholder(string $target): bool
{
    return trim($target) === '#';
}

/**
 * For each current token index in $wanted, the revision token indexes it
 * pairs with in some longest alignment of the two token lists, compared by
 * key. 'moved' is true when the text is in the revision only out of order,
 * so the indexes are every revision token with the same key.
 *
 * @param list<string> $currentKeys
 * @param list<string> $revisionKeys
 * @param list<int> $wanted
 * @return array<int, array{indexes: list<int>, moved: bool}>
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
                $result[$i] = ['indexes' => [], 'moved' => false];
                continue;
            }
            $unique = ($counts[$key] ?? 0) === 1 && ($revisionCounts[$key] ?? 0) === 1;
            $result[$i] = ['indexes' => $sameKey($key), 'moved' => !$unique];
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
            $result[$i] = ['indexes' => [], 'moved' => false];
            continue;
        }
        $place = $currentPlace[$i];
        $key = $current[$place];
        $indexes = [];
        for ($j = 0; $j < $m; $j++) {
            if ($revision[$j] === $key && (int)$forward[$place * $width + $j] + 1 + (int)$backward[($place + 1) * $width + $j + 1] === $longest) {
                $indexes[] = $revisionIndex[$j];
            }
        }
        $result[$i] = $indexes !== [] ? ['indexes' => $indexes, 'moved' => false] : ['indexes' => $sameKey($key), 'moved' => true];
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
 * The revisions that may hold an earlier version of an item, newest first:
 * those recorded for its id, and for a Stream Post those recorded without an
 * id under its slug since it was created (a scheduled post's revisions are).
 * At most $limit of them.
 *
 * @return list<array{id:int, created_at:string, status:string}>
 */
function bms_link_recovery_revision_list(array $row, int $limit = BMS_LINK_RECOVERY_MAX_REVISIONS): array
{
    $postId = (int)($row['id'] ?? 0);
    $sql = 'SELECT id, created_at, status FROM ' . bms_table('revisions') . ' WHERE post_id = ?';
    $parameters = [$postId];
    if ((string)($row['post_type'] ?? '') === 'stream' && trim((string)($row['slug'] ?? '')) !== '') {
        $sql = 'SELECT id, created_at, status FROM ' . bms_table('revisions') . ' WHERE post_id = ? OR (post_id IS NULL AND slug = ? AND created_at >= ?'
            . (bms_revisions_post_type_ready() ? " AND post_type = 'stream'" : '') . ')';
        $parameters = [$postId, (string)$row['slug'], (string)($row['created_at'] ?? '1970-01-01 00:00:00')];
    }
    $statement = bms_db()->prepare($sql . ' ORDER BY id DESC LIMIT ' . max(1, $limit));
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
 * label, target_start, and state: 'found' with original and revision,
 * 'unsure' with candidates (the addresses the revision had) and revision,
 * or 'unknown'. Revisions are read newest first, one at a time; a link is
 * settled by the newest revision that has a real address in its place.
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
        unset($revisionBody);
        if ($earlier === []) {
            continue;
        }
        $pairs = bms_link_recovery_align($keys, array_column($earlier, 'key'), array_keys($open));
        foreach ($pairs as $index => $pair) {
            if ($pair['indexes'] === []) {
                continue;
            }
            $targets = [];
            foreach ($pair['indexes'] as $j) {
                $targets[$earlier[$j]['target']] = true;
            }
            $real = array_values(array_filter(array_keys($targets), static fn(string $target): bool => !bms_link_recovery_is_placeholder($target)));
            if ($real === []) {
                // This revision had # here too; an older one may not.
                continue;
            }
            $source = ['id' => $revision['id'], 'created_at' => $revision['created_at'], 'status' => $revision['status']];
            if (!$pair['moved'] && count($targets) === 1) {
                $links[$index]['state'] = 'found';
                $links[$index]['original'] = $real[0];
            } else {
                $links[$index]['state'] = 'unsure';
                $links[$index]['candidates'] = $real;
                $links[$index]['reason'] = $pair['moved'] ? 'moved' : 'ambiguous';
            }
            $links[$index]['revision'] = $source;
            unset($open[$index]);
        }
        unset($earlier);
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
            'title' => (string)$content['title'],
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
